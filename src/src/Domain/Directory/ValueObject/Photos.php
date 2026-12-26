<?php

declare(strict_types=1);

namespace App\Domain\Directory\ValueObject;

use App\Domain\Directory\Exception\PhotoNotFound;
use App\Domain\Directory\Exception\TooManyPhotos;

/**
 * A place's photos in order (D-26): at most `MAX`, with distinct keys; the first is the cover, a
 * position and not a flag.
 *
 * Immutable, and it must stay so: Doctrine sees a change of `ServiceProvider::$photos`, and so bumps the
 * `version`, only when the object is replaced.
 *
 * **Copied, not shared** — its twin is Listing's `Photos` (ADR-0036 decision 1). Two differences: the
 * limit, and `withCover()`, which here returns the same object when nothing changes. Do not align them.
 */
final readonly class Photos
{
    public const int MAX = 10;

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
     *                                   files, and these would be the files of a photo already listed (D-29)
     */
    public static function of(Photo ...$photos): self
    {
        $photos = array_values($photos);

        if (\count($photos) > self::MAX) {
            throw TooManyPhotos::create();
        }

        $keys = array_map(static fn (Photo $photo): string => $photo->key(), $photos);

        if (\count(array_unique($keys, \SORT_STRING)) !== \count($keys)) {
            throw new \InvalidArgumentException('A place has two photos with the same key (D-26).');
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

    /** Without a photo of that key, an equal list. */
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
     * For the current cover it returns **this same object**, unlike Listing's twin. A new object would be
     * a change to Doctrine: there that costs one harmless `UPDATE`, here it would bump the `version` and
     * refuse somebody else's save (D-27).
     *
     * @throws PhotoNotFound
     */
    public function withCover(string $key): self
    {
        $cover = $this->find($key) ?? throw PhotoNotFound::create();

        if ($cover === $this->cover()) {
            return $this;
        }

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
