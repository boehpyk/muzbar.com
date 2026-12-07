<?php

declare(strict_types=1);

namespace App\Application\Directory\Handler;

use App\Application\Directory\Command\RegisterServiceProvider;
use App\Domain\Directory\Entity\ServiceProvider;
use App\Domain\Directory\Exception\InvalidProviderKind;
use App\Domain\Directory\Port\ServiceProviderRepository;
use App\Domain\Directory\ValueObject\GeoPoint;
use App\Domain\Directory\ValueObject\OwnerId;
use App\Domain\Directory\ValueObject\PhoneNumber;
use App\Domain\Directory\ValueObject\ProviderAddress;
use App\Domain\Directory\ValueObject\ProviderDescription;
use App\Domain\Directory\ValueObject\ProviderKind;
use App\Domain\Directory\ValueObject\ProviderName;
use App\Domain\Directory\ValueObject\TelegramHandle;
use App\Domain\Directory\ValueObject\WebsiteUrl;
use App\Domain\Shared\Port\Clock;

/**
 * Registers a place as a draft and, when asked, publishes it in the same save — one flush, so there
 * is never a moment with a draft row. Refusals come in form order (kind, name, description, address,
 * latitude, longitude, phone, Telegram, website, then D-8's ticks); the first one wins. No event
 * (ADR-0036 decision 9).
 */
final readonly class RegisterServiceProviderHandler
{
    public function __construct(
        private ServiceProviderRepository $providers,
        private Clock $clock,
    ) {
    }

    /**
     * @return string the new place's id
     *
     * @throws \App\Domain\Directory\Exception\InvalidOwnerId
     * @throws InvalidProviderKind
     * @throws \App\Domain\Directory\Exception\InvalidProviderName
     * @throws \App\Domain\Directory\Exception\InvalidProviderDescription
     * @throws \App\Domain\Directory\Exception\InvalidProviderAddress
     * @throws \App\Domain\Directory\Exception\InvalidGeoPoint
     * @throws \App\Domain\Directory\Exception\InvalidPhoneNumber
     * @throws \App\Domain\Directory\Exception\InvalidTelegramHandle
     * @throws \App\Domain\Directory\Exception\InvalidWebsiteUrl
     * @throws \App\Domain\Directory\Exception\TooManyServiceProviders    D-11
     * @throws \App\Domain\Directory\Exception\ContactChannelEmpty        D-8
     */
    public function __invoke(RegisterServiceProvider $command): string
    {
        $owner = OwnerId::fromString($command->ownerId);
        $kind = ProviderKind::tryFrom($command->kind) ?? throw InvalidProviderKind::create();
        $name = ProviderName::fromString($command->name);
        $description = ProviderDescription::fromString($command->description);
        $address = ProviderAddress::fromString($command->address);
        $point = GeoPoint::fromInput($command->latitude, $command->longitude);
        // Blank (after ASCII spaces only — `trim()`'s default list would eat "\0") is "no handle";
        // the value objects are never handed a blank string.
        $phone = '' === trim($command->phone, ' ') ? null : PhoneNumber::fromInput($command->phone);
        $telegram = '' === trim($command->telegram, ' ') ? null : TelegramHandle::fromInput($command->telegram);
        $website = '' === trim($command->website, ' ') ? null : WebsiteUrl::fromInput($command->website);

        // No `holdSteady()` and no lock: this context reads no catalog fact (ADR-0036 decision 10).
        // ponytail: D-11's count is read without a lock — two concurrent creates at MAX_PLACES - 1 may
        // both pass and make 11 (plan D4, accepted: only a member racing themselves can). Take a
        // per-owner `pg_advisory_xact_lock(hashtext(owner_id))` around count + insert if it ever matters.
        $provider = ServiceProvider::register(
            $this->providers->nextIdentity(),
            $owner,
            $this->providers->countOwnedBy($owner),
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

        return $provider->id()->toString();
    }
}
