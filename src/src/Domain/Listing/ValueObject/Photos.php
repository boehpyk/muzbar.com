<?php

declare(strict_types=1);

namespace App\Domain\Listing\ValueObject;

use App\Domain\Listing\Exception\PhotoNotFound;
use App\Domain\Listing\Exception\TooManyPhotos;

/**
 * A listing's photos in order (L-39): at most `MAX`, with distinct keys; the first is the cover, a
 * position and not a flag.
 *
 * Immutable, and it must stay so: Doctrine sees a change of `Listing::$photos` only when the object is
 * replaced (ADR-0047 decision 2).
 */
final readonly class Photos
{
    public const int MAX = 5;

    /**
     * @param list<Photo> $photos
     */
    private function __construct(
        private array $photos,
    ) {
    }

    public static function none(): self
    {
        return new self([]);
    }

    /**
     * @throws TooManyPhotos
     * @throws \InvalidArgumentException two photos with one key — a bug or a broken row, never an upload.
     *                                   Not a `\DomainException` on purpose: a refused add discards its
     *                                   files, and these would be the files of a photo already listed (L-42)
     */
    public static function of(Photo ...$photos): self
    {
        $photos = array_values($photos);

        if (\count($photos) > self::MAX) {
            throw TooManyPhotos::create();
        }

        $keys = array_map(static fn (Photo $photo): string => $photo->key(), $photos);

        if (\count(array_unique($keys, \SORT_STRING)) !== \count($keys)) {
            throw new \InvalidArgumentException('A listing has two photos with the same key (L-39).');
        }

        return new self($photos);
    }

    /**
     * Adds the photo in the last place.
     *
     * @throws TooManyPhotos
     */
    public function with(Photo $photo): self
    {
        return self::of(...[...$this->photos, $photo]);
    }

    /** Without a photo of that key, the same list. */
    public function without(string $key): self
    {
        return new self(array_values(array_filter(
            $this->photos,
            static fn (Photo $photo): bool => $photo->key() !== $key,
        )));
    }

    /**
     * Moves the photo to the first place; the others keep their order.
     *
     * @throws PhotoNotFound
     */
    public function withCover(string $key): self
    {
        $cover = $this->find($key) ?? throw PhotoNotFound::create();

        return new self([$cover, ...$this->without($key)->photos]);
    }

    public function find(string $key): ?Photo
    {
        return array_find($this->photos, static fn (Photo $photo): bool => $photo->key() === $key);
    }

    public function cover(): ?Photo
    {
        return $this->photos[0] ?? null;
    }

    public function isFull(): bool
    {
        return \count($this->photos) >= self::MAX;
    }

    /**
     * @return list<Photo> the cover first
     */
    public function toList(): array
    {
        return $this->photos;
    }
}
