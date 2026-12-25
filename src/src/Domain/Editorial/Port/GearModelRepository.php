<?php

declare(strict_types=1);

namespace App\Domain\Editorial\Port;

use App\Domain\Editorial\Entity\GearModel;
use App\Domain\Editorial\Exception\GearNameTaken;
use App\Domain\Editorial\ValueObject\GearBrandId;
use App\Domain\Editorial\ValueObject\GearModelId;
use App\Domain\Editorial\ValueObject\MatchKey;

interface GearModelRepository
{
    public function nextIdentity(): GearModelId;

    public function find(GearModelId $id): ?GearModel;

    /** G-4's pre-check, within one brand; the unique index is the guarantee. */
    public function findByKey(GearBrandId $brandId, MatchKey $key): ?GearModel;

    /**
     * @throws GearNameTaken when the unique index refuses the write; the EntityManager is closed then
     */
    public function save(GearModel $model): void;

    public function remove(GearModel $model): void;
}
