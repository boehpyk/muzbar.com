<?php

declare(strict_types=1);

namespace App\Domain\Directory\Entity;

use App\Domain\Directory\ValueObject\Price;
use App\Domain\Directory\ValueObject\RoomArea;
use App\Domain\Directory\ValueObject\RoomCapacity;
use App\Domain\Directory\ValueObject\RoomEquipment;
use App\Domain\Directory\ValueObject\RoomId;
use App\Domain\Directory\ValueObject\RoomName;

/**
 * One bookable room of a place — an **inner entity** of `ServiceProvider` (ADR-0037 decisions 1
 * and 2): it has an identity, local to its place (D-14), and is reached only through its root. Not
 * Doctrine-mapped: the place's `rooms` jsonb holds it.
 *
 * Immutable on purpose: a revise **replaces** the room with a new instance carrying the same id, and
 * the place assigns a new list — that is what lets Doctrine's `===` change detection, and so the
 * place's `version`, see every room write (D4). Size, capacity and rate are optional (Q4);
 * equipment is `""` when none is listed.
 */
final readonly class Room
{
    private function __construct(
        private RoomId $id,
        private RoomName $name,
        private ?RoomArea $area,
        private ?RoomCapacity $capacity,
        private ?Price $hourlyRate,
        private RoomEquipment $equipment,
    ) {
    }

    /**
     * Builds a room from already-valid parts. Used by `ServiceProvider` (the only place a room is
     * born or revised — the rules are the place's, not the room's) and by the DBAL type that reads
     * the stored list. Anyone else calling it bypasses D-15 and D-16: a reviewer must catch it.
     *
     * @internal
     */
    public static function reconstitute(
        RoomId $id,
        RoomName $name,
        ?RoomArea $area,
        ?RoomCapacity $capacity,
        ?Price $hourlyRate,
        RoomEquipment $equipment,
    ): self {
        return new self($id, $name, $area, $capacity, $hourlyRate, $equipment);
    }

    public function id(): RoomId
    {
        return $this->id;
    }

    public function name(): RoomName
    {
        return $this->name;
    }

    public function area(): ?RoomArea
    {
        return $this->area;
    }

    public function capacity(): ?RoomCapacity
    {
        return $this->capacity;
    }

    public function hourlyRate(): ?Price
    {
        return $this->hourlyRate;
    }

    public function equipment(): RoomEquipment
    {
        return $this->equipment;
    }
}
