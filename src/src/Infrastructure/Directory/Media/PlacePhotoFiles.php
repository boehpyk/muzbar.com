<?php

declare(strict_types=1);

namespace App\Infrastructure\Directory\Media;

use App\Domain\Directory\Exception\InvalidPhoto;
use App\Domain\Directory\Port\PhotoFiles;
use App\Domain\Directory\ValueObject\Photo;
use App\Infrastructure\Media\MediaReferences;
use App\Infrastructure\Media\MediaStore;
use App\Infrastructure\Media\UnusableUpload;
use Doctrine\DBAL\Connection;
use Twig\Attribute\AsTwigFunction;

/**
 * Directory's side of the media volume (ADR-0046 decision 2): translates `PhotoFiles` to the shared
 * `MediaStore`, owns its directory `places`, and answers for its own table when the sweep asks which
 * files are in use.
 *
 * **Copied, not shared** — its twin is Listing's `ListingPhotoFiles` (ADR-0036 decision 1).
 */
final readonly class PlacePhotoFiles implements PhotoFiles, MediaReferences
{
    private const string DIRECTORY = 'places';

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
     * A photo's URL path, for the templates.
     *
     * @param 'large'|'thumb' $size
     */
    #[AsTwigFunction('place_photo')]
    public function path(string $key, string $size): string
    {
        return $this->store->path(self::DIRECTORY, $key, $size);
    }

    public function directory(): string
    {
        return self::DIRECTORY;
    }

    /** Every status: the photos of a draft, a withdrawn or a taken-down place are in use too. */
    public function keysInUse(): array
    {
        return array_map(
            static fn (mixed $key): string => \is_string($key) ? $key : throw new \UnexpectedValueException('A place has a photo without a key.'),
            $this->connection->fetchFirstColumn("SELECT p->>'key' FROM directory_service_provider, jsonb_array_elements(photos) p"),
        );
    }
}
