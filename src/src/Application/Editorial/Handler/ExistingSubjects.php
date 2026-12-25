<?php

declare(strict_types=1);

namespace App\Application\Editorial\Handler;

use App\Domain\Editorial\Exception\InvalidGearBrandId;
use App\Domain\Editorial\Exception\InvalidGearModelId;
use App\Domain\Editorial\Exception\UnknownGear;
use App\Domain\Editorial\Port\GearBrandRepository;
use App\Domain\Editorial\Port\GearModelRepository;
use App\Domain\Editorial\ValueObject\GearBrandId;
use App\Domain\Editorial\ValueObject\GearModelId;
use App\Domain\Editorial\ValueObject\Subjects;

/**
 * Raw ids to `Subjects` whose gear exists now (G-8): the step both article handlers share. No lock —
 * gear deleted after this check leaves a dangling id, which every join drops (ADR-0045).
 */
final readonly class ExistingSubjects
{
    public function __construct(
        private GearBrandRepository $brands,
        private GearModelRepository $models,
    ) {
    }

    /**
     * @param list<string> $brandIds
     * @param list<string> $modelIds
     *
     * @throws \App\Domain\Editorial\Exception\TooManySubjects
     * @throws UnknownGear                                     (incl. a malformed id)
     */
    public function of(array $brandIds, array $modelIds): Subjects
    {
        try {
            $subjects = Subjects::of(
                array_map(GearBrandId::fromString(...), $brandIds),
                array_map(GearModelId::fromString(...), $modelIds),
            );
        } catch (InvalidGearBrandId|InvalidGearModelId $e) {
            throw UnknownGear::create($e);
        }

        if (!$this->brands->allExist($subjects->brands()) || !$this->models->allExist($subjects->models())) {
            throw UnknownGear::create();
        }

        return $subjects;
    }
}
