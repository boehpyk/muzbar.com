<?php

declare(strict_types=1);

namespace App\Domain\Directory\Port;

use App\Domain\Directory\Entity\ServiceProvider;
use App\Domain\Directory\ValueObject\OwnerId;
use App\Domain\Directory\ValueObject\RoomId;
use App\Domain\Directory\ValueObject\ServiceProviderId;

/**
 * The collection of places. No lock and no `holdSteady()`: a place reads no other context's fact
 * (ADR-0036 decisions 1 and 10).
 */
interface ServiceProviderRepository
{
    /** Mints the identity for a place that does not exist yet (UUIDv7 in the adapter). */
    public function nextIdentity(): ServiceProviderId;

    /**
     * Mints the identity for a room that does not exist yet (UUIDv7 in the adapter) — D-14. The
     * Domain cannot mint a UUID itself; a room's id is local to its place but unique by construction.
     */
    public function nextRoomIdentity(): RoomId;

    /** Null for an unknown id. */
    public function find(ServiceProviderId $id): ?ServiceProvider;

    /**
     * Persists the aggregate, new or changed, in one flush. Doctrine's version check makes a save
     * whose load another save has overtaken fail and write nothing (D-13); that exception is
     * Doctrine's and the caller's (the controller's) to map — the port does not name it.
     */
    public function save(ServiceProvider $provider): void;

    /** How many places the owner holds, **every status** — D-11's fact. */
    public function countOwnedBy(OwnerId $owner): int;
}
