<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Directory\Entity;

use App\Domain\Directory\Entity\ServiceProvider;
use App\Domain\Directory\Exception\ContactChannelEmpty;
use App\Domain\Directory\Exception\NotTheOwner;
use App\Domain\Directory\Exception\ServiceProviderNotPublished;
use App\Domain\Directory\Exception\TooManyServiceProviders;
use App\Domain\Directory\ValueObject\GeoPoint;
use App\Domain\Directory\ValueObject\OwnerId;
use App\Domain\Directory\ValueObject\PhoneNumber;
use App\Domain\Directory\ValueObject\ProviderAddress;
use App\Domain\Directory\ValueObject\ProviderDescription;
use App\Domain\Directory\ValueObject\ProviderKind;
use App\Domain\Directory\ValueObject\ProviderName;
use App\Domain\Directory\ValueObject\ProviderStatus;
use App\Domain\Directory\ValueObject\ServiceProviderId;
use App\Domain\Directory\ValueObject\TelegramHandle;
use App\Domain\Directory\ValueObject\WebsiteUrl;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/** directory-provider-profile AC-6 … AC-9a: register, lifecycle, ownership, revise, D-8. */
final class ServiceProviderTest extends TestCase
{
    private const string ANN = '0193a000-0000-7000-8000-000000000001';
    private const string BOB = '0193a000-0000-7000-8000-000000000002';
    private const string PLACE = '0193a000-0000-7000-8000-0000000000a1';

    private function ann(): OwnerId
    {
        return OwnerId::fromString(self::ANN);
    }

    private function bob(): OwnerId
    {
        return OwnerId::fromString(self::BOB);
    }

    private function register(int $held = 0, bool $showPhone = true, bool $showTelegram = true, bool $showWebsite = true, bool $withHandles = true): ServiceProvider
    {
        return ServiceProvider::register(
            ServiceProviderId::fromString(self::PLACE),
            $this->ann(),
            $held,
            ProviderKind::Studio,
            ProviderName::fromString('Sound Garage'),
            ProviderDescription::fromString('Two rooms.'),
            ProviderAddress::fromString('Första Långgatan 12, Göteborg'),
            GeoPoint::fromInput('57.699124', '11.94738'),
            $withHandles ? PhoneNumber::fromInput('+46 31 123 45 67') : null,
            $showPhone && $withHandles,
            $withHandles ? TelegramHandle::fromInput('@soundgarage') : null,
            $showTelegram && $withHandles,
            $withHandles ? WebsiteUrl::fromInput('soundgarage.se/book') : null,
            $showWebsite && $withHandles,
        );
    }

    /**
     * @return array{OwnerId, ProviderKind, ProviderName, ProviderDescription, ProviderAddress, GeoPoint, ?PhoneNumber, bool, ?TelegramHandle, bool, ?WebsiteUrl, bool}
     */
    private function revision(?PhoneNumber $phone = null, bool $showPhone = false, ?TelegramHandle $telegram = null, bool $showTelegram = false, ?WebsiteUrl $website = null, bool $showWebsite = false, ?OwnerId $by = null): array
    {
        return [
            $by ?? $this->ann(),
            ProviderKind::Shop,
            ProviderName::fromString('Garage Shop'),
            ProviderDescription::fromString('Gear.'),
            ProviderAddress::fromString('Andra Långgatan 1'),
            GeoPoint::fromInput('58', '12'),
            $phone,
            $showPhone,
            $telegram,
            $showTelegram,
            $website,
            $showWebsite,
        ];
    }

    // ---------------------------------------------------------------- AC-6

    public function testRegisteringYieldsADraftOfTheGivenOwnerWithTheGivenValues(): void
    {
        $place = $this->register();

        self::assertSame(ProviderStatus::Draft, $place->status());
        self::assertNull($place->publishedAt());
        self::assertTrue($place->isOwnedBy($this->ann()));
        self::assertFalse($place->isOwnedBy($this->bob()));
        self::assertSame(ProviderKind::Studio, $place->kind());
        self::assertSame('Sound Garage', $place->name()->toString());
        self::assertSame('+46311234567', $place->phone()?->toString());
        self::assertTrue($place->showsPhone());
        self::assertSame(1, $place->version());
    }

    public function testRegisteringWithNoContactsAndNothingShownIsFine(): void
    {
        $place = $this->register(withHandles: false);

        self::assertNull($place->phone());
        self::assertNull($place->telegram());
        self::assertNull($place->website());
        self::assertFalse($place->showsPhone());
        self::assertFalse($place->showsTelegram());
        self::assertFalse($place->showsWebsite());
    }

    public function testNinePlacesHeldStillAllowsATenth(): void
    {
        self::assertSame(ProviderStatus::Draft, $this->register(held: 9)->status());
    }

    #[TestWith([10])]
    #[TestWith([11])]
    public function testTenOrMorePlacesHeldRefusesAnother(int $held): void
    {
        try {
            $this->register(held: $held);
            self::fail('Expected TooManyServiceProviders.');
        } catch (TooManyServiceProviders $e) {
            self::assertSame('You already have 10 places — the most one account can hold.', $e->getMessage());
        }
    }

    public function testTheCapIsTenAndTheCapIsCheckedBeforeTheContactRule(): void
    {
        self::assertSame(10, ServiceProvider::MAX_PLACES);

        $this->expectException(TooManyServiceProviders::class);
        ServiceProvider::register(
            ServiceProviderId::fromString(self::PLACE),
            $this->ann(),
            10,
            ProviderKind::Studio,
            ProviderName::fromString('Sound Garage'),
            ProviderDescription::fromString(''),
            ProviderAddress::fromString('Gatan 1'),
            GeoPoint::fromInput('1', '1'),
            null,
            true,
            null,
            false,
            null,
            false,
        );
    }

    // ---------------------------------------------------------------- AC-7

    public function testPublishingADraftPublishesItAtTheGivenInstant(): void
    {
        $place = $this->register();
        $t1 = new \DateTimeImmutable('2026-12-07 10:00:00+00:00');

        $place->publish($this->ann(), $t1);

        self::assertSame(ProviderStatus::Published, $place->status());
        self::assertSame($t1, $place->publishedAt());
    }

    public function testPublishingAPublishedPlaceIsANoOpAndKeepsTheFirstInstant(): void
    {
        $place = $this->register();
        $t1 = new \DateTimeImmutable('2026-12-07 10:00:00+00:00');
        $place->publish($this->ann(), $t1);

        $place->publish($this->ann(), new \DateTimeImmutable('2026-12-08 10:00:00+00:00'));

        self::assertSame(ProviderStatus::Published, $place->status());
        self::assertSame($t1, $place->publishedAt());
    }

    public function testWithdrawingKeepsPublishedAtAndWithdrawingAgainIsANoOp(): void
    {
        $place = $this->register();
        $t1 = new \DateTimeImmutable('2026-12-07 10:00:00+00:00');
        $place->publish($this->ann(), $t1);

        $place->withdraw($this->ann());
        $place->withdraw($this->ann());

        self::assertSame(ProviderStatus::Withdrawn, $place->status());
        self::assertSame($t1, $place->publishedAt());
    }

    public function testPublishingAWithdrawnPlaceMovesPublishedAtForward(): void
    {
        $place = $this->register();
        $place->publish($this->ann(), new \DateTimeImmutable('2026-12-07 10:00:00+00:00'));
        $place->withdraw($this->ann());
        $t2 = new \DateTimeImmutable('2026-12-09 10:00:00+00:00');

        $place->publish($this->ann(), $t2);

        self::assertSame(ProviderStatus::Published, $place->status());
        self::assertSame($t2, $place->publishedAt());
    }

    public function testWithdrawingADraftIsRefusedAndChangesNothing(): void
    {
        $place = $this->register();

        try {
            $place->withdraw($this->ann());
            self::fail('Expected ServiceProviderNotPublished.');
        } catch (ServiceProviderNotPublished $e) {
            self::assertSame('This place is not published.', $e->getMessage());
        }

        self::assertSame(ProviderStatus::Draft, $place->status());
        self::assertNull($place->publishedAt());
    }

    public function testNoPublicMethodReturnsAPlaceToDraftOrChangesItsOwner(): void
    {
        $methods = array_map(
            static fn (\ReflectionMethod $m): string => $m->getName(),
            (new \ReflectionClass(ServiceProvider::class))->getMethods(\ReflectionMethod::IS_PUBLIC),
        );
        sort($methods);

        self::assertSame(
            ['addPhoto', 'addRoom', 'address', 'description', 'id', 'isOwnedBy', 'kind', 'makePhotoCover', 'name', 'ownerId', 'phone', 'photos', 'point', 'publish', 'publishedAt', 'register', 'reinstate', 'removePhoto', 'removePhotoAsModerator', 'removeRoom', 'revise', 'reviseRoom', 'rooms', 'showsPhone', 'showsTelegram', 'showsWebsite', 'status', 'takeDown', 'takenDownAt', 'telegram', 'version', 'website', 'withdraw'],
            $methods,
        );
    }

    // ---------------------------------------------------------------- AC-8

    public function testBobCannotReviseOrPublishOrWithdrawAnnsPlace(): void
    {
        $place = $this->register();

        foreach ([
            fn () => $place->revise(...$this->revision(by: $this->bob())),
            fn () => $place->publish($this->bob(), new \DateTimeImmutable()),
            fn () => $place->withdraw($this->bob()),
        ] as $attempt) {
            try {
                $attempt();
                self::fail('Expected NotTheOwner.');
            } catch (NotTheOwner) {
                // expected
            }
        }

        self::assertSame('Sound Garage', $place->name()->toString());
        self::assertSame(ProviderStatus::Draft, $place->status());
        self::assertNull($place->publishedAt());
        self::assertTrue($place->isOwnedBy($this->ann()));
    }

    public function testOwnershipIsCheckedBeforeTheStatusSoBobsWithdrawOfADraftIsNotTheOwner(): void
    {
        $this->expectException(NotTheOwner::class);

        $this->register()->withdraw($this->bob());
    }

    public function testOwnershipIsCheckedBeforeTheContactRuleOnRevise(): void
    {
        $this->expectException(NotTheOwner::class);

        $this->register()->revise(...$this->revision(showPhone: true, by: $this->bob()));
    }

    // ---------------------------------------------------------------- AC-9

    public function testReviseReplacesEveryFieldAndANullChannelClearsIt(): void
    {
        $place = $this->register();

        $place->revise(...$this->revision(telegram: TelegramHandle::fromInput('garageshop'), showTelegram: true));

        self::assertSame(ProviderKind::Shop, $place->kind());
        self::assertSame('Garage Shop', $place->name()->toString());
        self::assertSame('Gear.', $place->description()->toString());
        self::assertSame('Andra Långgatan 1', $place->address()->toString());
        self::assertSame(58.0, $place->point()->latitude());
        self::assertNull($place->phone());
        self::assertFalse($place->showsPhone());
        self::assertSame('garageshop', $place->telegram()?->toString());
        self::assertTrue($place->showsTelegram());
        self::assertNull($place->website());
        self::assertFalse($place->showsWebsite());
    }

    public function testReviseWorksInEveryStatusAndNeverChangesStatusOrPublishedAt(): void
    {
        $place = $this->register();
        $t1 = new \DateTimeImmutable('2026-12-07 10:00:00+00:00');

        $place->revise(...$this->revision());
        self::assertSame(ProviderStatus::Draft, $place->status());
        self::assertNull($place->publishedAt());

        $place->publish($this->ann(), $t1);
        $place->revise(...$this->revision());
        self::assertSame(ProviderStatus::Published, $place->status());
        self::assertSame($t1, $place->publishedAt());

        $place->withdraw($this->ann());
        $place->revise(...$this->revision());
        self::assertSame(ProviderStatus::Withdrawn, $place->status());
        self::assertSame($t1, $place->publishedAt());
    }

    // ---------------------------------------------------------------- AC-9a

    public function testRegisterRefusesAShownChannelWithNoHandle(): void
    {
        foreach ([
            ['phone', [true, false, false]],
            ['telegram', [false, true, false]],
            ['website', [false, false, true]],
        ] as [$channel, [$phone, $telegram, $website]]) {
            try {
                ServiceProvider::register(
                    ServiceProviderId::fromString(self::PLACE),
                    $this->ann(),
                    0,
                    ProviderKind::Studio,
                    ProviderName::fromString('Sound Garage'),
                    ProviderDescription::fromString(''),
                    ProviderAddress::fromString('Gatan 1'),
                    GeoPoint::fromInput('1', '1'),
                    null,
                    $phone,
                    null,
                    $telegram,
                    null,
                    $website,
                );
                self::fail('Expected ContactChannelEmpty for '.$channel);
            } catch (ContactChannelEmpty $e) {
                self::assertSame($channel, $e->channel());
            }
        }
    }

    public function testReviseRefusesAShownChannelWithNoHandleNamingThatChannel(): void
    {
        $place = $this->register();

        foreach ([
            ['phone', $this->revision(showPhone: true)],
            ['telegram', $this->revision(showTelegram: true)],
            ['website', $this->revision(showWebsite: true)],
        ] as [$channel, $args]) {
            try {
                $place->revise(...$args);
                self::fail('Expected ContactChannelEmpty for '.$channel);
            } catch (ContactChannelEmpty $e) {
                self::assertSame($channel, $e->channel());
            }
        }
    }

    public function testWithSeveralWrongTheFirstInFormOrderIsReported(): void
    {
        $place = $this->register();

        try {
            $place->revise(...$this->revision(showPhone: true, showTelegram: true, showWebsite: true));
            self::fail('Expected ContactChannelEmpty.');
        } catch (ContactChannelEmpty $e) {
            self::assertSame('phone', $e->channel());
        }

        try {
            $place->revise(...$this->revision(phone: PhoneNumber::fromInput('+46311234567'), showPhone: true, showTelegram: true, showWebsite: true));
            self::fail('Expected ContactChannelEmpty.');
        } catch (ContactChannelEmpty $e) {
            self::assertSame('telegram', $e->channel());
        }
    }

    public function testAThrowingReviseAssignsNothing(): void
    {
        $place = $this->register();

        try {
            // Everything differs from the current state, and only the last tick is wrong.
            $place->revise(...$this->revision(phone: PhoneNumber::fromInput('+46701234567'), showPhone: true, showWebsite: true));
            self::fail('Expected ContactChannelEmpty.');
        } catch (ContactChannelEmpty) {
            // expected
        }

        self::assertSame(ProviderKind::Studio, $place->kind());
        self::assertSame('Sound Garage', $place->name()->toString());
        self::assertSame('Two rooms.', $place->description()->toString());
        self::assertSame('Första Långgatan 12, Göteborg', $place->address()->toString());
        self::assertSame(57.699124, $place->point()->latitude());
        self::assertSame('+46311234567', $place->phone()?->toString());
        self::assertSame('soundgarage', $place->telegram()?->toString());
        self::assertSame('https://soundgarage.se/book', $place->website()?->toString());
        self::assertTrue($place->showsTelegram());
    }

    public function testAHandleWithItsTickOffIsStoredAndNotShown(): void
    {
        $place = $this->register(showPhone: false, showTelegram: false, showWebsite: false);

        self::assertSame('+46311234567', $place->phone()?->toString());
        self::assertFalse($place->showsPhone());
        self::assertFalse($place->showsTelegram());
        self::assertFalse($place->showsWebsite());

        $place->revise(...$this->revision(phone: PhoneNumber::fromInput('+46701234567'), showPhone: false));
        self::assertSame('+46701234567', $place->phone()?->toString());
        self::assertFalse($place->showsPhone());
    }
}
