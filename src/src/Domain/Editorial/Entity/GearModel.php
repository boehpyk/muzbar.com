<?php

declare(strict_types=1);

namespace App\Domain\Editorial\Entity;

use App\Domain\Editorial\Exception\GearNotDeletable;
use App\Domain\Editorial\ValueObject\GearBrandId;
use App\Domain\Editorial\ValueObject\GearModelId;
use App\Domain\Editorial\ValueObject\GearName;

/**
 * A model of exactly one gear brand, fixed at birth (G-5: no method changes it). Its own aggregate,
 * not a part of `GearBrand`: a brand can have hundreds, and articles point at one (ADR-0017's
 * test, ADR-0045). G-4 (one model per key within its brand) is kept by the unique index.
 */
final class GearModel
{
    private string $matchKey;

    private function __construct(
        private GearModelId $id,
        private GearBrandId $brandId,
        private GearName $name,
    ) {
        $this->matchKey = $name->key()->toString();
    }

    /** @internal use `GearBrand::newModel()`; public only because PHP has no package visibility */
    public static function create(GearModelId $id, GearBrandId $brandId, GearName $name): self
    {
        return new self($id, $brandId, $name);
    }

    public function rename(GearName $name): void
    {
        $this->name = $name;
        $this->matchKey = $name->key()->toString();
    }

    /**
     * G-7, on a fact the caller reads (`GearBrand::assertDeletable()`'s reason for no lock).
     *
     * @throws GearNotDeletable
     */
    public function assertDeletable(bool $isSubject): void
    {
        if ($isSubject) {
            throw GearNotDeletable::isSubject();
        }
    }

    public function id(): GearModelId
    {
        return $this->id;
    }

    public function brandId(): GearBrandId
    {
        return $this->brandId;
    }

    public function name(): GearName
    {
        return $this->name;
    }

    public function matchKey(): string
    {
        return $this->matchKey;
    }
}
