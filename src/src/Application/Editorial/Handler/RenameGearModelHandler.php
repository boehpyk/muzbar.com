<?php

declare(strict_types=1);

namespace App\Application\Editorial\Handler;

use App\Application\Editorial\Command\RenameGearModel;
use App\Domain\Editorial\Exception\GearNameTaken;
use App\Domain\Editorial\Exception\GearNotFound;
use App\Domain\Editorial\Exception\InvalidGearModelId;
use App\Domain\Editorial\Exception\InvalidGearName;
use App\Domain\Editorial\Port\GearModelRepository;
use App\Domain\Editorial\ValueObject\GearModelId;
use App\Domain\Editorial\ValueObject\GearName;

/** Renames a model within its brand (G-4, G-5). */
final readonly class RenameGearModelHandler
{
    public function __construct(
        private GearModelRepository $models,
    ) {
    }

    /**
     * @throws GearNotFound
     * @throws InvalidGearName
     * @throws GearNameTaken
     */
    public function __invoke(RenameGearModel $command): void
    {
        $model = $this->models->find(self::modelId($command->modelId));

        // Another brand's model is as absent as an unknown one.
        if (null === $model || $model->brandId()->toString() !== $command->brandId) {
            throw GearNotFound::create();
        }

        $name = GearName::fromString($command->name);
        $taken = $this->models->findByKey($model->brandId(), $name->key());

        if (null !== $taken && !$taken->id()->equals($model->id())) {
            throw GearNameTaken::by($taken->name());
        }

        $model->rename($name);
        $this->models->save($model);
    }

    /** A malformed id is a row that does not exist (a tampered URL). */
    private static function modelId(string $value): GearModelId
    {
        try {
            return GearModelId::fromString($value);
        } catch (InvalidGearModelId $e) {
            throw GearNotFound::create($e);
        }
    }
}
