<?php

declare(strict_types=1);

namespace App\Domain\Listing\ValueObject;

use App\Domain\Listing\Exception\InvalidPhoto;

/**
 * One picture of the gear on a listing (ADR-0047). A value, not an entity: a new upload is a new key, so
 * a photo never changes while staying itself.
 *
 * The key names the stored files. Width and height are the large file's.
 */
final readonly class Photo
{
    private function __construct(
        private string $key,
        private int $width,
        private int $height,
    ) {
    }

    /**
     * @throws InvalidPhoto
     */
    public static function of(string $key, int $width, int $height): self
    {
        // The key becomes a file name. `D`: without it `$` also accepts a trailing newline.
        if (1 !== preg_match('/^[0-9a-f]{32}$/D', $key) || $width < 1 || $height < 1) {
            throw InvalidPhoto::malformed();
        }

        return new self($key, $width, $height);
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
}
