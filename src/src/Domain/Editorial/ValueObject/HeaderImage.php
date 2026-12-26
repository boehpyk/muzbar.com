<?php

declare(strict_types=1);

namespace App\Domain\Editorial\ValueObject;

use App\Domain\Editorial\Exception\InvalidHeaderImage;

/**
 * The one optional picture of an article (ADR-0046). A part of `Article`, not an aggregate: nothing
 * points at it and there is at most one. E-14: always complete — key, size and alt text together.
 *
 * The key names the stored files and is new for every upload, so two images with the same key are the
 * same files. Width and height are the large file's.
 */
final readonly class HeaderImage
{
    private function __construct(
        private string $key,
        private int $width,
        private int $height,
        private AltText $alt,
    ) {
    }

    /**
     * @throws InvalidHeaderImage
     */
    public static function of(string $key, int $width, int $height, AltText $alt): self
    {
        // The key becomes a file name. `D`: without it `$` also accepts a trailing newline.
        if (1 !== preg_match('/^[0-9a-f]{32}$/D', $key) || $width < 1 || $height < 1) {
            throw InvalidHeaderImage::malformed();
        }

        return new self($key, $width, $height, $alt);
    }

    /** The same picture, described differently: no file changes. */
    public function describedAs(AltText $alt): self
    {
        return new self($this->key, $this->width, $this->height, $alt);
    }

    public function key(): string
    {
        return $this->key;
    }

    public function width(): int
    {
        return $this->width;
    }

    public function height(): int
    {
        return $this->height;
    }

    public function alt(): AltText
    {
        return $this->alt;
    }
}
