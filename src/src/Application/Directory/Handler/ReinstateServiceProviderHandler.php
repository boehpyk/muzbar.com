<?php

declare(strict_types=1);

namespace App\Application\Directory\Handler;

use App\Application\Directory\Command\ReinstateServiceProvider;
use App\Domain\Directory\Exception\InvalidServiceProviderId;
use App\Domain\Directory\Exception\ServiceProviderNotFound;
use App\Domain\Directory\Port\ServiceProviderRepository;
use App\Domain\Directory\ValueObject\ServiceProviderId;

/**
 * A moderator undoes a take-down (D-25, ADR-0042): `TakenDown → Withdrawn`, never `Published` (D3).
 * Anything not taken down is a no-op. Saved under the `version`, like every place write (D7).
 */
final readonly class ReinstateServiceProviderHandler
{
    public function __construct(
        private ServiceProviderRepository $providers,
    ) {
    }

    /** @throws ServiceProviderNotFound (incl. a malformed id) */
    public function __invoke(ReinstateServiceProvider $command): void
    {
        $provider = $this->providers->find(self::serviceProviderId($command->serviceProviderId))
            ?? throw ServiceProviderNotFound::create();

        if ($provider->reinstate()) {
            $this->providers->save($provider);
        }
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
