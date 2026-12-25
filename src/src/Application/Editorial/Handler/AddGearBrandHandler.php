<?php

declare(strict_types=1);

namespace App\Application\Editorial\Handler;

use App\Application\Editorial\Command\AddGearBrand;
use App\Domain\Editorial\Entity\GearBrand;
use App\Domain\Editorial\Exception\GearNameTaken;
use App\Domain\Editorial\Exception\InvalidGearName;
use App\Domain\Editorial\Port\GearBrandRepository;
use App\Domain\Editorial\ValueObject\GearName;

/** Adds a brand to the gear list (G-1, G-3). No lock and no event: one admin (ADR-0045). */
final readonly class AddGearBrandHandler
{
    public function __construct(
        private GearBrandRepository $brands,
    ) {
    }

    /**
     * @return string the new brand's id
     *
     * @throws InvalidGearName
     * @throws GearNameTaken
     */
    public function __invoke(AddGearBrand $command): string
    {
        $name = GearName::fromString($command->name);

        if (null !== $taken = $this->brands->findByKey($name->key())) {
            throw GearNameTaken::by($taken->name());
        }

        $brand = GearBrand::add($this->brands->nextIdentity(), $name);
        $this->brands->save($brand);

        return $brand->id()->toString();
    }
}
