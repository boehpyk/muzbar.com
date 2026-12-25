<?php

declare(strict_types=1);

namespace App\Application\Editorial\Handler;

use App\Application\Editorial\Command\DeleteGearModel;
use App\Domain\Editorial\Exception\GearNotFound;
use App\Domain\Editorial\Exception\InvalidGearModelId;
use App\Domain\Editorial\Port\GearModelRepository;
use App\Domain\Editorial\ValueObject\GearModelId;

/** Deletes a model. Nothing refuses it until articles can point at one (gear-reference S3, G-7). */
final readonly class DeleteGearModelHandler
{
    public function __construct(
        private GearModelRepository $models,
    ) {
    }

    /**
     * @throws GearNotFound
     */
    public function __invoke(DeleteGearModel $command): void
    {
        $model = $this->models->find(self::modelId($command->modelId));

        // Another brand's model is as absent as an unknown one.
        if (null === $model || $model->brandId()->toString() !== $command->brandId) {
            throw GearNotFound::create();
        }

        $this->models->remove($model);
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
