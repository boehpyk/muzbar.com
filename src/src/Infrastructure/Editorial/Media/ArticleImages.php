<?php

declare(strict_types=1);

namespace App\Infrastructure\Editorial\Media;

use App\Domain\Editorial\Exception\InvalidHeaderImage;
use App\Domain\Editorial\Port\HeaderImages;
use App\Domain\Editorial\ValueObject\AltText;
use App\Domain\Editorial\ValueObject\HeaderImage;
use App\Infrastructure\Media\MediaStore;
use App\Infrastructure\Media\UnusableUpload;
use Twig\Attribute\AsTwigFunction;

/**
 * Editorial's side of the media volume (ADR-0046 decision 2): translates `HeaderImages` to the shared
 * `MediaStore` and owns its directory `articles`.
 */
final readonly class ArticleImages implements HeaderImages
{
    private const string DIRECTORY = 'articles';

    public function __construct(
        private MediaStore $store,
    ) {
    }

    public function keep(string $uploadedFile, AltText $alt): HeaderImage
    {
        try {
            $stored = $this->store->keep(self::DIRECTORY, $uploadedFile);
        } catch (UnusableUpload $e) {
            throw match ($e->reason) {
                'unusable' => InvalidHeaderImage::unusable(),
                'too_large' => InvalidHeaderImage::tooLarge(),
                'too_many_pixels' => InvalidHeaderImage::tooManyPixels(),
            };
        }

        return HeaderImage::of($stored->key, $stored->width, $stored->height, $alt);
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
}
