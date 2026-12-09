<?php

declare(strict_types=1);

namespace App\Application\Directory\Handler;

use App\Application\Directory\Command\RemoveRoom;
use App\Domain\Directory\Exception\InvalidRoomId;
use App\Domain\Directory\Exception\InvalidServiceProviderId;
use App\Domain\Directory\Exception\RoomNotFound;
use App\Domain\Directory\Exception\ServiceProviderNotFound;
use App\Domain\Directory\Port\ServiceProviderRepository;
use App\Domain\Directory\ValueObject\OwnerId;
use App\Domain\Directory\ValueObject\RoomId;
use App\Domain\Directory\ValueObject\ServiceProviderId;

/**
 * Removes one room of a place. Idempotent: a room already gone is the aggregate's no-op (D-18), so
 * the save that follows writes nothing — a repeated remove is harmless. A **malformed** room id is
 * still a 404, like on every room route.
 */
final readonly class RemoveRoomHandler
{
    public function __construct(
        private ServiceProviderRepository $providers,
    ) {
    }

    /**
     * The save may also throw Doctrine's optimistic-lock exception when another save overtook this
     * load (D-13) — the controller's to map (a 303 and a flash); the Application layer does not name it.
     *
     * @throws ServiceProviderNotFound                        (incl. a malformed id)
     * @throws RoomNotFound                                   a malformed room id only
     * @throws \App\Domain\Directory\Exception\InvalidOwnerId
     * @throws \App\Domain\Directory\Exception\NotTheOwner    D-2
     */
    public function __invoke(RemoveRoom $command): void
    {
        $provider = $this->providers->find(self::serviceProviderId($command->serviceProviderId))
            ?? throw ServiceProviderNotFound::create();
        $roomId = self::roomId($command->roomId);
        $owner = OwnerId::fromString($command->ownerId);

        $provider->removeRoom($owner, $roomId);

        // The version guards rooms because the list is replaced (ADR-0037 D4): a concurrent room or
        // place write makes this flush fail rather than overwrite it. After a no-op nothing changed,
        // so the flush issues no UPDATE.
        $this->providers->save($provider);
    }

    /** A malformed id is a place that does not exist (a tampered URL). */
    private static function serviceProviderId(string $value): ServiceProviderId
    {
        try {
            return ServiceProviderId::fromString($value);
        } catch (InvalidServiceProviderId $e) {
            throw ServiceProviderNotFound::create($e);
        }
    }

    /** A malformed room id is a room that does not exist (a tampered URL) — the same 404. */
    private static function roomId(string $value): RoomId
    {
        try {
            return RoomId::fromString($value);
        } catch (InvalidRoomId $e) {
            throw RoomNotFound::create($e);
        }
    }
}
