<?php

declare(strict_types=1);

namespace App\Application\Directory\Handler;

use App\Application\Directory\Command\WithdrawServiceProvider;
use App\Domain\Directory\Exception\InvalidServiceProviderId;
use App\Domain\Directory\Exception\ServiceProviderNotFound;
use App\Domain\Directory\Port\ServiceProviderRepository;
use App\Domain\Directory\ValueObject\OwnerId;
use App\Domain\Directory\ValueObject\ServiceProviderId;

/**
 * Takes a published place down (D-9). Withdrawing an already-withdrawn place is the aggregate's
 * no-op, so a double-submit needs no branch here.
 */
final readonly class WithdrawServiceProviderHandler
{
    public function __construct(
        private ServiceProviderRepository $providers,
    ) {
    }

    /**
     * @throws ServiceProviderNotFound                                     (incl. a malformed id)
     * @throws \App\Domain\Directory\Exception\InvalidOwnerId
     * @throws \App\Domain\Directory\Exception\NotTheOwner                 D-2
     * @throws \App\Domain\Directory\Exception\ServiceProviderNotPublished D-9
     */
    public function __invoke(WithdrawServiceProvider $command): void
    {
        $provider = $this->providers->find(self::serviceProviderId($command->serviceProviderId))
            ?? throw ServiceProviderNotFound::create();

        // No `holdSteady()` and no lock: this context reads no catalog fact (ADR-0036 decision 10).
        $provider->withdraw(OwnerId::fromString($command->ownerId));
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
