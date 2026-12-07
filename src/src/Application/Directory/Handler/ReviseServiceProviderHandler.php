<?php

declare(strict_types=1);

namespace App\Application\Directory\Handler;

use App\Application\Directory\Command\ReviseServiceProvider;
use App\Domain\Directory\Exception\InvalidProviderKind;
use App\Domain\Directory\Exception\InvalidServiceProviderId;
use App\Domain\Directory\Exception\ServiceProviderNotFound;
use App\Domain\Directory\Port\ServiceProviderRepository;
use App\Domain\Directory\ValueObject\GeoPoint;
use App\Domain\Directory\ValueObject\OwnerId;
use App\Domain\Directory\ValueObject\PhoneNumber;
use App\Domain\Directory\ValueObject\ProviderAddress;
use App\Domain\Directory\ValueObject\ProviderDescription;
use App\Domain\Directory\ValueObject\ProviderKind;
use App\Domain\Directory\ValueObject\ProviderName;
use App\Domain\Directory\ValueObject\ServiceProviderId;
use App\Domain\Directory\ValueObject\TelegramHandle;
use App\Domain\Directory\ValueObject\WebsiteUrl;
use App\Domain\Shared\Port\Clock;

/**
 * Revises a place — every field and tick at once, so a blank channel clears it — and, when asked,
 * publishes it in the same save. Refusals in {@see RegisterServiceProviderHandler}'s form order.
 * Publishing an already-published place is the aggregate's no-op, so "Save and publish" twice is
 * harmless.
 */
final readonly class ReviseServiceProviderHandler
{
    public function __construct(
        private ServiceProviderRepository $providers,
        private Clock $clock,
    ) {
    }

    /**
     * The save may also throw Doctrine's optimistic-lock exception when another save overtook this
     * load (D-13) — the controller's to map to a 409; the Application layer does not name it.
     *
     * @throws ServiceProviderNotFound                                    (incl. a malformed id)
     * @throws \App\Domain\Directory\Exception\InvalidOwnerId
     * @throws InvalidProviderKind
     * @throws \App\Domain\Directory\Exception\InvalidProviderName
     * @throws \App\Domain\Directory\Exception\InvalidProviderDescription
     * @throws \App\Domain\Directory\Exception\InvalidProviderAddress
     * @throws \App\Domain\Directory\Exception\InvalidGeoPoint
     * @throws \App\Domain\Directory\Exception\InvalidPhoneNumber
     * @throws \App\Domain\Directory\Exception\InvalidTelegramHandle
     * @throws \App\Domain\Directory\Exception\InvalidWebsiteUrl
     * @throws \App\Domain\Directory\Exception\NotTheOwner                D-2
     * @throws \App\Domain\Directory\Exception\ContactChannelEmpty        D-8
     */
    public function __invoke(ReviseServiceProvider $command): void
    {
        $provider = $this->providers->find(self::serviceProviderId($command->serviceProviderId))
            ?? throw ServiceProviderNotFound::create();
        $owner = OwnerId::fromString($command->ownerId);
        $kind = ProviderKind::tryFrom($command->kind) ?? throw InvalidProviderKind::create();
        $name = ProviderName::fromString($command->name);
        $description = ProviderDescription::fromString($command->description);
        $address = ProviderAddress::fromString($command->address);
        $point = GeoPoint::fromInput($command->latitude, $command->longitude);
        // Blank (after ASCII spaces only — `trim()`'s default list would eat "\0") is "no handle".
        $phone = '' === trim($command->phone, ' ') ? null : PhoneNumber::fromInput($command->phone);
        $telegram = '' === trim($command->telegram, ' ') ? null : TelegramHandle::fromInput($command->telegram);
        $website = '' === trim($command->website, ' ') ? null : WebsiteUrl::fromInput($command->website);

        // No `holdSteady()` and no lock: this context reads no catalog fact (ADR-0036 decision 10).
        // Two tabs are kept apart by the entity's version, not by a lock (D-13).
        $provider->revise(
            $owner,
            $kind,
            $name,
            $description,
            $address,
            $point,
            $phone,
            $command->showPhone,
            $telegram,
            $command->showTelegram,
            $website,
            $command->showWebsite,
        );

        if ($command->publish) {
            $provider->publish($owner, $this->clock->now());
        }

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
