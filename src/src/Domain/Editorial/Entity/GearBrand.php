<?php

declare(strict_types=1);

namespace App\Domain\Editorial\Entity;

use App\Domain\Editorial\Exception\GearNotDeletable;
use App\Domain\Editorial\ValueObject\GearBrandId;
use App\Domain\Editorial\ValueObject\GearModelId;
use App\Domain\Editorial\ValueObject\GearName;

/**
 * A brand in the curated gear list (ADR-0045). It exists once, whatever the number of root
 * categories; Catalog's Brand **option** is a different thing (what a seller picks, one per root) and
 * the two meet only by name, on read.
 *
 * G-3 (one brand per match key) is kept by the unique index. `matchKey` is stored beside the name
 * and only ever set with it.
 *
 * Properties are plain `private` (ADR-0007): Doctrine hydrates them.
 */
final class GearBrand
{
    private string $matchKey;

    private function __construct(
        private GearBrandId $id,
        private GearName $name,
    ) {
        $this->matchKey = $name->key()->toString();
    }

    public static function add(GearBrandId $id, GearName $name): self
    {
        return new self($id, $name);
    }

    /** The factory of models, so a model cannot exist without a brand (G-5). */
    public function newModel(GearModelId $id, GearName $name): GearModel
    {
        return GearModel::create($id, $this->id, $name);
    }

    public function rename(GearName $name): void
    {
        $this->name = $name;
        $this->matchKey = $name->key()->toString();
    }

    /**
     * G-6 and G-7, on facts the caller reads. No lock: one admin, and a lost race leaves a model
     * without a brand or a subject without a row, which every join drops.
     *
     * @throws GearNotDeletable
     */
    public function assertDeletable(bool $hasModels, bool $isSubject): void
    {
        if ($hasModels) {
            throw GearNotDeletable::hasModels();
        }

        if ($isSubject) {
            throw GearNotDeletable::isSubject();
        }
    }

    public function id(): GearBrandId
    {
        return $this->id;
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
