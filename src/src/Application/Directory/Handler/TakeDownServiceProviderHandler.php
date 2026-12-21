<?php

declare(strict_types=1);

namespace App\Application\Directory\Handler;

use App\Application\Directory\Command\TakeDownServiceProvider;
use App\Domain\Directory\Exception\InvalidServiceProviderId;
use App\Domain\Directory\Exception\ServiceProviderNotFound;
use App\Domain\Directory\Port\ServiceProviderRepository;
use App\Domain\Directory\ValueObject\ServiceProviderId;
use App\Domain\Shared\Port\Clock;

/**
 * A moderator takes a place down (D-23, ADR-0042). An ordinary save under the `version` (D7): a
 * save overtaken by another one is refused by the persistence layer — the caller answers it (every
 * write path of a place does, ADR-0036 footgun). A repeat is the aggregate's no-op: nothing is written.
 */
final readonly class TakeDownServiceProviderHandler
{
    public function __construct(
        private ServiceProviderRepository $providers,
        private Clock $clock,
    ) {
    }

    /**
     * @throws ServiceProviderNotFound                                     (incl. a malformed id)
     * @throws \App\Domain\Directory\Exception\ServiceProviderNotPublished D-23 (a draft)
     */
    public function __invoke(TakeDownServiceProvider $command): void
    {
        $provider = $this->providers->find(self::serviceProviderId($command->serviceProviderId))
            ?? throw ServiceProviderNotFound::create();

        if ($provider->takeDown($this->clock->now())) {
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
