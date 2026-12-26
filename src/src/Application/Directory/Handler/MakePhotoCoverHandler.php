<?php

declare(strict_types=1);

namespace App\Application\Directory\Handler;

use App\Application\Directory\Command\MakePhotoCover;
use App\Domain\Directory\Exception\InvalidServiceProviderId;
use App\Domain\Directory\Exception\ServiceProviderNotFound;
use App\Domain\Directory\Port\ServiceProviderRepository;
use App\Domain\Directory\ValueObject\OwnerId;
use App\Domain\Directory\ValueObject\ServiceProviderId;

/**
 * The owner chooses the cover, in every status (D-27). Repeating it changes nothing, so the flush writes
 * nothing.
 *
 * It rewrites the list without new files, so an old copy could name files another request has discarded
 * (D-29). Listing's twin prevents that with a row lock; here the `version` does: such a save is refused.
 */
final readonly class MakePhotoCoverHandler
{
    public function __construct(
        private ServiceProviderRepository $providers,
    ) {
    }

    /**
     * The save may also throw Doctrine's optimistic-lock exception (D-13) — the controller's to map (a
     * 303 and a flash).
     *
     * @throws ServiceProviderNotFound                        (incl. a malformed id)
     * @throws \App\Domain\Directory\Exception\InvalidOwnerId
     * @throws \App\Domain\Directory\Exception\NotTheOwner    D-2
     * @throws \App\Domain\Directory\Exception\PhotoNotFound
     */
    public function __invoke(MakePhotoCover $command): void
    {
        $provider = $this->providers->find(self::serviceProviderId($command->serviceProviderId))
            ?? throw ServiceProviderNotFound::create();
        $provider->makePhotoCover(OwnerId::fromString($command->ownerId), $command->key);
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
}
