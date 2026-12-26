<?php

declare(strict_types=1);

namespace App\Infrastructure\Listing\Media;

use App\Domain\Listing\Exception\InvalidPhoto;
use App\Domain\Listing\Port\PhotoFiles;
use App\Domain\Listing\ValueObject\Photo;
use App\Infrastructure\Media\MediaReferences;
use App\Infrastructure\Media\MediaStore;
use App\Infrastructure\Media\UnusableUpload;
use Doctrine\DBAL\Connection;
use Twig\Attribute\AsTwigFunction;

/**
 * Listing's side of the media volume (ADR-0046 decision 2, `ArticleImages`' shape): translates
 * `PhotoFiles` to the shared `MediaStore`, owns its directory `listings`, and answers for its own
 * table when the sweep asks which files are in use.
 */
final readonly class ListingPhotoFiles implements PhotoFiles, MediaReferences
{
    private const string DIRECTORY = 'listings';

    public function __construct(
        private MediaStore $store,
        private Connection $connection,
    ) {
    }

    public function keep(string $uploadedFile): Photo
    {
        try {
            $stored = $this->store->keep(self::DIRECTORY, $uploadedFile);
        } catch (UnusableUpload $e) {
            throw match ($e->reason) {
                'unusable' => InvalidPhoto::unusable(),
                'too_large' => InvalidPhoto::tooLarge(),
                'too_many_pixels' => InvalidPhoto::tooManyPixels(),
            };
        }

        return Photo::of($stored->key, $stored->width, $stored->height);
    }

    public function discard(Photo ...$photos): void
    {
        foreach ($photos as $photo) {
            $this->store->discard(self::DIRECTORY, $photo->key());
        }
    }

    /**
     * A photo's URL path, for the templates. Takes the key, not a `Photo`: Search's `Cover` names the
     * same files (plan D14).
     *
     * @param 'large'|'thumb' $size
     */
    #[AsTwigFunction('listing_photo')]
    public function path(string $key, string $size): string
    {
        return $this->store->path(self::DIRECTORY, $key, $size);
    }

    public function directory(): string
    {
        return self::DIRECTORY;
    }

    /** Every status: the photos of a draft, an expired or a taken-down listing are in use too. */
    public function keysInUse(): array
    {
        return array_map(
            static fn (mixed $key): string => \is_string($key) ? $key : throw new \UnexpectedValueException('A listing has a photo without a key.'),
            $this->connection->fetchFirstColumn("SELECT p->>'key' FROM listing_listing, jsonb_array_elements(photos) p"),
        );
    }
}
