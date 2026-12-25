<?php

declare(strict_types=1);

namespace App\Domain\Editorial\Port;

use App\Domain\Editorial\Entity\GearBrand;
use App\Domain\Editorial\Exception\GearNameTaken;
use App\Domain\Editorial\ValueObject\GearBrandId;
use App\Domain\Editorial\ValueObject\MatchKey;

interface GearBrandRepository
{
    public function nextIdentity(): GearBrandId;

    public function find(GearBrandId $id): ?GearBrand;

    /** G-3's pre-check, for a clean refusal; the unique index is the guarantee. */
    public function findByKey(MatchKey $key): ?GearBrand;

    /** G-6's fact. */
    public function hasModels(GearBrandId $id): bool;

    /**
     * G-8's fact. True for an empty list.
     *
     * @param list<GearBrandId> $ids without repeats
     */
    public function allExist(array $ids): bool;

    /**
     * @throws GearNameTaken when the unique index refuses the write; the EntityManager is closed then
     */
    public function save(GearBrand $brand): void;

    /** The caller has asked `assertDeletable()` first. */
    public function remove(GearBrand $brand): void;
}
