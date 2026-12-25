<?php

declare(strict_types=1);

namespace App\Domain\Editorial\ValueObject;

use App\Domain\Editorial\Exception\TooManySubjects;

/**
 * The gear an article is about (ADR-0045): ids of gear brands and models, chosen by the admin. Parts
 * of `Article`, not an aggregate: nothing points at one and there are few (G-8: at most 20 of each,
 * without repeats). That each id exists is a fact the handlers check.
 *
 * A model subject does **not** make its brand a subject; the admin adds the brand for that.
 */
final readonly class Subjects
{
    public const int MAX_EACH = 20;

    /**
     * @param list<GearBrandId> $brands
     * @param list<GearModelId> $models
     */
    private function __construct(
        private array $brands,
        private array $models,
    ) {
    }

    /**
     * Repeats collapse before the count.
     *
     * @param list<GearBrandId> $brands
     * @param list<GearModelId> $models
     *
     * @throws TooManySubjects
     */
    public static function of(array $brands, array $models): self
    {
        // Compared as strings; array_unique keeps the first of each.
        $brands = array_values(array_unique($brands));
        $models = array_values(array_unique($models));

        if (\count($brands) > self::MAX_EACH || \count($models) > self::MAX_EACH) {
            throw TooManySubjects::create();
        }

        return new self($brands, $models);
    }

    public static function none(): self
    {
        return new self([], []);
    }

    public function isEmpty(): bool
    {
        return [] === $this->brands && [] === $this->models;
    }

    /** @return list<GearBrandId> */
    public function brands(): array
    {
        return $this->brands;
    }

    /** @return list<GearModelId> */
    public function models(): array
    {
        return $this->models;
    }
}
