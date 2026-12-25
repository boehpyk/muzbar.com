<?php

declare(strict_types=1);

namespace App\Infrastructure\Media;

/** What `MediaStore::keep()` stored: the key names both files, the size is the large file's. */
final readonly class StoredImage
{
    public function __construct(
        public string $key,
        public int $width,
        public int $height,
    ) {
    }
}
