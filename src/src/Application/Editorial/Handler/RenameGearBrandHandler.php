<?php

declare(strict_types=1);

namespace App\Application\Editorial\Handler;

use App\Application\Editorial\Command\RenameGearBrand;
use App\Domain\Editorial\Exception\GearNameTaken;
use App\Domain\Editorial\Exception\GearNotFound;
use App\Domain\Editorial\Exception\InvalidGearBrandId;
use App\Domain\Editorial\Exception\InvalidGearName;
use App\Domain\Editorial\Port\GearBrandRepository;
use App\Domain\Editorial\ValueObject\GearBrandId;
use App\Domain\Editorial\ValueObject\GearName;

/** Renames a brand. A new spelling of its own name is fine: the pre-check skips the brand itself. */
final readonly class RenameGearBrandHandler
{
    public function __construct(
        private GearBrandRepository $brands,
    ) {
    }

    /**
     * @throws GearNotFound
     * @throws InvalidGearName
     * @throws GearNameTaken
     */
    public function __invoke(RenameGearBrand $command): void
    {
        $brand = $this->brands->find(self::brandId($command->brandId)) ?? throw GearNotFound::create();
        $name = GearName::fromString($command->name);
        $taken = $this->brands->findByKey($name->key());

        if (null !== $taken && !$taken->id()->equals($brand->id())) {
            throw GearNameTaken::by($taken->name());
        }

        $brand->rename($name);
        $this->brands->save($brand);
    }

    /** A malformed id is a row that does not exist (a tampered URL). */
    private static function brandId(string $value): GearBrandId
    {
        try {
            return GearBrandId::fromString($value);
        } catch (InvalidGearBrandId $e) {
            throw GearNotFound::create($e);
        }
    }
}
