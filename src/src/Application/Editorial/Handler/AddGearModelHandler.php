<?php

declare(strict_types=1);

namespace App\Application\Editorial\Handler;

use App\Application\Editorial\Command\AddGearModel;
use App\Domain\Editorial\Exception\GearNameTaken;
use App\Domain\Editorial\Exception\GearNotFound;
use App\Domain\Editorial\Exception\InvalidGearBrandId;
use App\Domain\Editorial\Exception\InvalidGearName;
use App\Domain\Editorial\Port\GearBrandRepository;
use App\Domain\Editorial\Port\GearModelRepository;
use App\Domain\Editorial\ValueObject\GearBrandId;
use App\Domain\Editorial\ValueObject\GearName;

/** Adds a model to a brand (G-1, G-4). */
final readonly class AddGearModelHandler
{
    public function __construct(
        private GearBrandRepository $brands,
        private GearModelRepository $models,
    ) {
    }

    /**
     * @return string the new model's id
     *
     * @throws GearNotFound
     * @throws InvalidGearName
     * @throws GearNameTaken
     */
    public function __invoke(AddGearModel $command): string
    {
        $brand = $this->brands->find(self::brandId($command->brandId)) ?? throw GearNotFound::create();
        $name = GearName::fromString($command->name);

        if (null !== $taken = $this->models->findByKey($brand->id(), $name->key())) {
            throw GearNameTaken::by($taken->name());
        }

        $model = $brand->newModel($this->models->nextIdentity(), $name);
        $this->models->save($model);

        return $model->id()->toString();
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
