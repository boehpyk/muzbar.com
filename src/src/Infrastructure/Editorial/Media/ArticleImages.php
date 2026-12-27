<?php

declare(strict_types=1);

namespace App\Infrastructure\Editorial\Media;

use App\Domain\Editorial\Exception\InvalidHeaderImage;
use App\Domain\Editorial\Port\HeaderImages;
use App\Domain\Editorial\ValueObject\AltText;
use App\Domain\Editorial\ValueObject\HeaderImage;
use App\Infrastructure\Media\MediaReferences;
use App\Infrastructure\Media\MediaStore;
use App\Infrastructure\Media\UnusableUpload;
use Doctrine\DBAL\Connection;
use Twig\Attribute\AsTwigFunction;

/**
 * Editorial's side of the media volume (ADR-0046 decision 2): translates `HeaderImages` to the shared
 * `MediaStore`, owns its directory `articles`, and answers for its own table when the sweep asks
 * which files are in use (ADR-0019: the adapter lives with the data's owner).
 */
final readonly class ArticleImages implements HeaderImages, MediaReferences
{
    private const string DIRECTORY = 'articles';

    public function __construct(
        private MediaStore $store,
        private Connection $connection,
    ) {
    }

    public function keep(string $uploadedFile, AltText $alt): HeaderImage
    {
        try {
            $stored = $this->store->keep(self::DIRECTORY, $uploadedFile);
        } catch (UnusableUpload $e) {
            throw self::refusal($e);
        }

        return HeaderImage::of($stored->key, $stored->width, $stored->height, $alt);
    }

    /** The refusal in Editorial's words, for a header image and for a picture in the text alike. */
    public static function refusal(UnusableUpload $e): InvalidHeaderImage
    {
        return match ($e->reason) {
            'unusable' => InvalidHeaderImage::unusable(),
            'too_large' => InvalidHeaderImage::tooLarge(),
            'too_many_pixels' => InvalidHeaderImage::tooManyPixels(),
        };
    }

    public function discard(HeaderImage $image): void
    {
        $this->store->discard(self::DIRECTORY, $image->key());
    }

    /**
     * The picture's URL path, for the templates.
     *
     * @param 'large'|'thumb' $size
     */
    #[AsTwigFunction('article_image')]
    public function path(HeaderImage $image, string $size): string
    {
        return $this->store->path(self::DIRECTORY, $image->key(), $size);
    }

    public function directory(): string
    {
        return self::DIRECTORY;
    }

    /** Every status: a draft's and an unpublished article's picture is in use too. */
    public function keysInUse(): array
    {
        return array_map(
            static fn (mixed $key): string => \is_string($key) ? $key : throw new \UnexpectedValueException('An article has a header image without a key.'),
            $this->connection->fetchFirstColumn("SELECT header_image->>'key' FROM editorial_article WHERE header_image IS NOT NULL"),
        );
    }
}
