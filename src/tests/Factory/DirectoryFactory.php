<?php

declare(strict_types=1);

namespace App\Tests\Factory;

use App\Domain\Directory\Entity\ServiceProvider;
use App\Domain\Directory\ValueObject\Currency;
use App\Domain\Directory\ValueObject\GeoPoint;
use App\Domain\Directory\ValueObject\OwnerId;
use App\Domain\Directory\ValueObject\PhoneNumber;
use App\Domain\Directory\ValueObject\Price;
use App\Domain\Directory\ValueObject\ProviderAddress;
use App\Domain\Directory\ValueObject\ProviderDescription;
use App\Domain\Directory\ValueObject\ProviderKind;
use App\Domain\Directory\ValueObject\ProviderName;
use App\Domain\Directory\ValueObject\RoomArea;
use App\Domain\Directory\ValueObject\RoomCapacity;
use App\Domain\Directory\ValueObject\RoomEquipment;
use App\Domain\Directory\ValueObject\RoomId;
use App\Domain\Directory\ValueObject\RoomName;
use App\Domain\Directory\ValueObject\ServiceProviderId;
use App\Domain\Directory\ValueObject\TelegramHandle;
use App\Domain\Directory\ValueObject\WebsiteUrl;
use Symfony\Component\Uid\Uuid;
use Zenstruck\Foundry\Persistence\PersistentObjectFactory;

/**
 * Builds `ServiceProvider` aggregates through `ServiceProvider::register()` — the only door the
 * aggregate has — with `held: 0`, so **it bypasses D-11** (the cap): a test of the cap builds ten
 * rows with it and asks the real handler or `register()` for the eleventh. `published()` and
 * `withdrawn()` go through `publish()`/`withdraw()` as the owner. Foundry persists with a plain
 * `persist` + `flush` — the same two calls `DoctrineServiceProviderRepository::save()` makes, and
 * `directory_service_provider` has no unmapped part (unlike `listing_attribute_value`).
 *
 * The defaults are the spec's valid input with every contact **held and shown**; build with
 * `->withContacts(null, false, null, false, null, false)` for a place that holds none, or the
 * `phone: …, showPhone: false` attributes to hold one without showing it.
 *
 * @extends PersistentObjectFactory<ServiceProvider>
 */
final class DirectoryFactory extends PersistentObjectFactory
{
    public static function class(): string
    {
        return ServiceProvider::class;
    }

    /**
     * @return array<string, mixed>
     */
    protected function defaults(): array
    {
        return [
            'id' => ServiceProviderId::fromString(Uuid::v7()->toRfc4122()),
            'ownerId' => OwnerId::fromString(Uuid::v7()->toRfc4122()),
            'kind' => ProviderKind::Studio,
            'name' => ProviderName::fromString('Sound Garage'),
            'description' => ProviderDescription::fromString("Two rooms.\nBacklined."),
            'address' => ProviderAddress::fromString('Första Långgatan 12, Göteborg'),
            'point' => GeoPoint::fromInput('57.699124', '11.947380'),
            'phone' => PhoneNumber::fromInput('+46 31 123 45 67'),
            'showPhone' => true,
            'telegram' => TelegramHandle::fromInput('@soundgarage'),
            'showTelegram' => true,
            'website' => WebsiteUrl::fromInput('https://soundgarage.se/book'),
            'showWebsite' => true,
        ];
    }

    protected function initialize(): static
    {
        return $this->instantiateWith(static function (array $attributes): ServiceProvider {
            /** @var ServiceProviderId $id */
            $id = $attributes['id'];
            /** @var OwnerId $ownerId */
            $ownerId = $attributes['ownerId'];
            /** @var ProviderKind $kind */
            $kind = $attributes['kind'];
            /** @var ProviderName $name */
            $name = $attributes['name'];
            /** @var ProviderDescription $description */
            $description = $attributes['description'];
            /** @var ProviderAddress $address */
            $address = $attributes['address'];
            /** @var GeoPoint $point */
            $point = $attributes['point'];
            /** @var ?PhoneNumber $phone */
            $phone = $attributes['phone'];
            /** @var ?TelegramHandle $telegram */
            $telegram = $attributes['telegram'];
            /** @var ?WebsiteUrl $website */
            $website = $attributes['website'];

            return ServiceProvider::register(
                $id,
                $ownerId,
                0,
                $kind,
                $name,
                $description,
                $address,
                $point,
                $phone,
                (bool) $attributes['showPhone'],
                $telegram,
                (bool) $attributes['showTelegram'],
                $website,
                (bool) $attributes['showWebsite'],
            );
        });
    }

    /** The owner, by the user's id (`$user->id()->toString()`). */
    public function ownedBy(string $userId): static
    {
        return $this->with(['ownerId' => OwnerId::fromString($userId)]);
    }

    public function named(string $name): static
    {
        return $this->with(['name' => ProviderName::fromString($name)]);
    }

    public function withContacts(?PhoneNumber $phone, bool $showPhone, ?TelegramHandle $telegram, bool $showTelegram, ?WebsiteUrl $website, bool $showWebsite): static
    {
        return $this->with([
            'phone' => $phone,
            'showPhone' => $showPhone,
            'telegram' => $telegram,
            'showTelegram' => $showTelegram,
            'website' => $website,
            'showWebsite' => $showWebsite,
        ]);
    }

    /**
     * Rooms added through `addRoom()` as the owner, so D-15/D-16 apply (a list that breaks them
     * throws). Each spec holds the raw strings the owner would type — `name` (required), and
     * optionally `id`, `area`, `capacity`, `rate`, `currency` (default `EUR`), `equipment`.
     * Foundry's persist + flush writes the `rooms` jsonb in the same INSERT.
     *
     * @param list<array{name: string, id?: string, area?: string, capacity?: string, rate?: string, currency?: string, equipment?: string}> $rooms
     */
    public function withRooms(array $rooms): static
    {
        return $this->afterInstantiate(static function (ServiceProvider $place) use ($rooms): void {
            foreach ($rooms as $spec) {
                $rate = $spec['rate'] ?? '';
                $area = $spec['area'] ?? '';
                $capacity = $spec['capacity'] ?? '';
                $place->addRoom(
                    $place->ownerId(),
                    RoomId::fromString($spec['id'] ?? Uuid::v7()->toRfc4122()),
                    RoomName::fromString($spec['name']),
                    '' === $area ? null : RoomArea::fromInput($area),
                    '' === $capacity ? null : RoomCapacity::fromInput($capacity),
                    '' === $rate ? null : Price::fromDecimal($rate, Currency::fromCode($spec['currency'] ?? 'EUR')),
                    RoomEquipment::fromString($spec['equipment'] ?? ''),
                );
            }
        });
    }

    /** `$count` rooms named "Room 1" … "Room n" (capped at 20 by D-15 — more throws). */
    public function withRoomCount(int $count): static
    {
        return $this->withRooms(array_map(static fn (int $i): array => ['name' => 'Room '.$i], range(1, $count)));
    }

    /** Published by its owner, at `$at` (default: an hour ago, whole seconds, UTC). */
    public function published(?\DateTimeImmutable $at = null): static
    {
        return $this->afterInstantiate(static function (ServiceProvider $place) use ($at): void {
            $place->publish($place->ownerId(), $at ?? new \DateTimeImmutable('@'.(time() - 3600)));
        });
    }

    /** Published, then withdrawn by its owner. */
    public function withdrawn(): static
    {
        return $this->published()->afterInstantiate(static function (ServiceProvider $place): void {
            $place->withdraw($place->ownerId());
        });
    }

    /** Published, then taken down by a moderator (D-23), now. */
    public function takenDown(): static
    {
        return $this->published()->afterInstantiate(static function (ServiceProvider $place): void {
            $place->takeDown(new \DateTimeImmutable('@'.(time() - 60)));
        });
    }
}
