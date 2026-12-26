<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Listing\Entity;

use App\Domain\Listing\Entity\Listing;
use App\Domain\Listing\Exception\NotTheSeller;
use App\Domain\Listing\ValueObject\AttributeId;
use App\Domain\Listing\ValueObject\AttributeInput;
use App\Domain\Listing\ValueObject\AttributeRule;
use App\Domain\Listing\ValueObject\AttributeSchema;
use App\Domain\Listing\ValueObject\CategoryId;
use App\Domain\Listing\ValueObject\CategoryStatus;
use App\Domain\Listing\ValueObject\Currency;
use App\Domain\Listing\ValueObject\ListingDescription;
use App\Domain\Listing\ValueObject\ListingId;
use App\Domain\Listing\ValueObject\ListingStatus;
use App\Domain\Listing\ValueObject\ListingTitle;
use App\Domain\Listing\ValueObject\Location;
use App\Domain\Listing\ValueObject\Photo;
use App\Domain\Listing\ValueObject\Price;
use App\Domain\Listing\ValueObject\SellerId;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** listing-photos AC-3 (L-40, L-41): the aggregate's photos, in all five states. */
final class ListingPhotoTest extends TestCase
{
    private const string ANN = '018f5b2a-0000-7000-8000-0000000000a1';
    private const string BOB = '018f5b2a-0000-7000-8000-0000000000b2';
    private const string CATEGORY = '018f5b2a-0000-7000-8000-0000000000e1';
    private const string REQUIRED = '018f5b2a-0000-7000-8000-00000000a001';
    private const string PUBLISHED_AT = '2027-01-01T10:00:00+00:00';

    /** @return iterable<string, array{string}> */
    public static function states(): iterable
    {
        foreach (['draft', 'live', 'expired', 'withdrawn', 'taken_down'] as $state) {
            yield $state => [$state];
        }
    }

    private static function photo(string $hex): Photo
    {
        return Photo::of(str_repeat($hex, 32), 1600, 1200);
    }

    private static function ann(): SellerId
    {
        return SellerId::fromString(self::ANN);
    }

    /** A listing in `$state`, with no required detail missing (the schema is empty). */
    private static function listing(string $state): Listing
    {
        $listing = Listing::draft(
            ListingId::fromString('018f5b2a-0000-7000-8000-000000000001'),
            self::ann(),
            CategoryId::fromString(self::CATEGORY),
            CategoryStatus::Leaf,
            ListingTitle::fromString('Fender Precision V'),
            ListingDescription::fromString('Mint'),
            Price::fromMinorUnits(123450, Currency::EUR),
            AttributeSchema::none(),
            AttributeInput::fromArray([]),
            Location::fromInput('52.52', '13.40'),
        );
        $at = new \DateTimeImmutable(self::PUBLISHED_AT);
        if ('draft' !== $state) {
            $listing->publish(self::ann(), CategoryStatus::Leaf, AttributeSchema::none(), 'expired' === $state ? $at->modify('-60 days') : $at);
        }
        if ('withdrawn' === $state) {
            $listing->withdraw(self::ann());
        }
        if ('taken_down' === $state) {
            $listing->takeDown($at);
        }
        $listing->releaseEvents();

        return $listing;
    }

    /** @return array<string, mixed> every property but the photos and the event buffer */
    private static function everythingElse(Listing $listing): array
    {
        $properties = [];
        foreach ((new \ReflectionClass($listing))->getProperties() as $property) {
            if (!\in_array($property->getName(), ['photos', 'recordedEvents'], true)) {
                $properties[$property->getName()] = $property->getValue($listing);
            }
        }

        return $properties;
    }

    /** @return list<string> the first character of every key, in order */
    private static function order(Listing $listing): array
    {
        return array_map(static fn (Photo $photo): string => $photo->key()[0], $listing->photos()->toList());
    }

    #[DataProvider('states')]
    public function testTheSellersThreeOperationsWorkInEveryStateAndChangeNothingElse(string $state): void
    {
        $listing = self::listing($state);
        $before = self::everythingElse($listing);

        foreach (['a', 'b', 'c'] as $hex) {
            $listing->addPhoto(self::ann(), self::photo($hex));
        }
        self::assertSame(['a', 'b', 'c'], self::order($listing));

        $listing->makeCover(self::ann(), self::photo('c')->key());
        self::assertSame(['c', 'a', 'b'], self::order($listing));

        self::assertSame(self::photo('c')->key(), $listing->removePhoto(self::ann(), self::photo('c')->key())?->key());
        self::assertNull($listing->removePhoto(self::ann(), self::photo('c')->key()));
        self::assertSame(['a', 'b'], self::order($listing));

        self::assertEquals($before, self::everythingElse($listing));
        self::assertSame([], $listing->releaseEvents());
    }

    #[DataProvider('states')]
    public function testAModeratorRemovesAPhotoInEveryState(string $state): void
    {
        $listing = self::listing($state);
        $listing->addPhoto(self::ann(), self::photo('a'));
        $listing->addPhoto(self::ann(), self::photo('b'));
        $before = self::everythingElse($listing);

        self::assertSame(self::photo('a')->key(), $listing->removePhotoAsModerator(self::photo('a')->key())?->key());
        self::assertNull($listing->removePhotoAsModerator(self::photo('a')->key()));

        self::assertSame(['b'], self::order($listing));
        self::assertEquals($before, self::everythingElse($listing));
        self::assertSame([], $listing->releaseEvents());
    }

    public function testAPublishedListingMissingARequiredDetailStillAcceptsThePhotoOperations(): void
    {
        // Published while nothing was required; the category gains a required detail afterwards.
        $listing = self::listing('live');
        $required = AttributeSchema::of(AttributeRule::text(AttributeId::fromString(self::REQUIRED), true));
        self::assertNotSame([], $required->missingFrom($listing->attributeValues()), 'The fixture must be incomplete.');

        $listing->addPhoto(self::ann(), self::photo('a'));
        $listing->addPhoto(self::ann(), self::photo('b'));
        $listing->makeCover(self::ann(), self::photo('b')->key());
        $listing->removePhoto(self::ann(), self::photo('a')->key());

        self::assertSame(['b'], self::order($listing));
    }

    /** @return iterable<string, array{string, \Closure(Listing): mixed}> */
    public static function strangersActs(): iterable
    {
        $bob = SellerId::fromString(self::BOB);
        foreach (self::states() as [$state]) {
            // Every case would be refused for another reason too: full list, unknown key.
            yield $state.' add on a full listing' => [$state, static fn (Listing $l) => $l->addPhoto($bob, self::photo('f'))];
            yield $state.' remove an unknown key' => [$state, static fn (Listing $l) => $l->removePhoto($bob, str_repeat('9', 32))];
            yield $state.' cover of an unknown key' => [$state, static fn (Listing $l) => $l->makeCover($bob, str_repeat('9', 32))];
        }
    }

    #[DataProvider('strangersActs')]
    public function testSomeoneElseIsRefusedBeforeAnythingElse(string $state, \Closure $act): void
    {
        $listing = self::listing($state);
        foreach (['a', 'b', 'c', 'd', 'e'] as $hex) {
            $listing->addPhoto(self::ann(), self::photo($hex));
        }

        try {
            $act($listing);
            self::fail('Accepted.');
        } catch (NotTheSeller) {
        }

        self::assertSame(['a', 'b', 'c', 'd', 'e'], self::order($listing));
    }

    public function testEveryOtherTransitionKeepsThePhotos(): void
    {
        $listing = self::listing('draft');
        $listing->addPhoto(self::ann(), self::photo('a'));
        $listing->addPhoto(self::ann(), self::photo('b'));
        $at = new \DateTimeImmutable(self::PUBLISHED_AT);
        $leaf = CategoryStatus::Leaf;
        $none = AttributeSchema::none();

        $listing->revise(self::ann(), CategoryId::fromString(self::CATEGORY), $leaf, $none, ListingTitle::fromString('Other'), ListingDescription::fromString(''), Price::fromMinorUnits(1, Currency::EUR), AttributeInput::fromArray([]), null);
        self::assertSame(['a', 'b'], self::order($listing), 'revise');
        $listing->publish(self::ann(), $leaf, $none, $at);
        self::assertSame(['a', 'b'], self::order($listing), 'publish');
        $listing->renew(self::ann(), $leaf, $none, $at->modify('+1 day'));
        self::assertSame(['a', 'b'], self::order($listing), 'renew');
        $listing->withdraw(self::ann());
        self::assertSame(['a', 'b'], self::order($listing), 'withdraw');
        self::assertTrue($listing->takeDown($at->modify('+2 days')));
        self::assertSame(['a', 'b'], self::order($listing), 'takeDown');
        self::assertTrue($listing->reinstate());
        self::assertSame(['a', 'b'], self::order($listing), 'reinstate');
        self::assertSame(ListingStatus::Withdrawn, $listing->status());
    }
}
