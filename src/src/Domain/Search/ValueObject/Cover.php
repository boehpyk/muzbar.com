<?php

declare(strict_types=1);

namespace App\Domain\Search\ValueObject;

/**
 * The picture shown beside a hit (S-23): the listing's first photo. `key` names the stored files; width
 * and height are the large file's. Search's own type, never Listing's `Photo` (ADR-0019 decision 2).
 */
final readonly class Cover
{
    public function __construct(
        private string $key,
        private int $width,
        private int $height,
    ) {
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
