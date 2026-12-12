<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Listing\Entity;

use App\Domain\Listing\Entity\Listing;
use App\Domain\Listing\Exception\CategoryIsNotALeaf;
use App\Domain\Listing\Exception\InvalidAttributeValue;
use App\Domain\Listing\Exception\ListingIncomplete;
use App\Domain\Listing\Exception\ListingNotPublished;
use App\Domain\Listing\Exception\NotTheSeller;
use App\Domain\Listing\Exception\PublishedListingCannotBeRefiled;
use App\Domain\Listing\Exception\UnknownCategory;
use App\Domain\Listing\ValueObject\AttributeId;
use App\Domain\Listing\ValueObject\AttributeInput;
use App\Domain\Listing\ValueObject\AttributeOptionId;
use App\Domain\Listing\ValueObject\AttributeRule;
use App\Domain\Listing\ValueObject\AttributeSchema;
use App\Domain\Listing\ValueObject\BuyerId;
use App\Domain\Listing\ValueObject\CategoryId;
use App\Domain\Listing\ValueObject\CategoryStatus;
use App\Domain\Listing\ValueObject\Currency;
use App\Domain\Listing\ValueObject\EnquiryId;
use App\Domain\Listing\ValueObject\ListingDescription;
use App\Domain\Listing\ValueObject\ListingId;
use App\Domain\Listing\ValueObject\ListingStatus;
use App\Domain\Listing\ValueObject\ListingTitle;
use App\Domain\Listing\ValueObject\Price;
use App\Domain\Listing\ValueObject\SellerId;
use PHPUnit\Framework\TestCase;

/** listing-expiry AC-1 … AC-6: `expiresAt`, `isLiveAt()`, `renew()`, L-21 narrowed to live, and an expired listing's writes. */
final class ListingRenewTest extends TestCase
{
    private const string ANN = '018f5b2a-0000-7000-8000-0000000000a1';
    private const string BOB = '018f5b2a-0000-7000-8000-0000000000b2';
    private const string GEAR = '018f5b2a-0000-7000-8000-0000000000e1';
    private const string OTHER = '018f5b2a-0000-7000-8000-0000000000e2';
    private const string CONDITION = '018f5b2a-0000-7000-8000-00000000a001';
    private const string BRAND = '018f5b2a-0000-7000-8000-00000000a002';
    private const string NEW = '018f5b2a-0000-7000-8000-00000000b001';
    private const string USED = '018f5b2a-0000-7000-8000-00000000b002';
    private const string FENDER = '018f5b2a-0000-7000-8000-00000000b003';
    private const string GIBSON = '018f5b2a-0000-7000-8000-00000000b004';

    private const int DAY = 86400;

    /** `t`: a whole-second UTC instant. */
    private function t(int $plusSeconds = 0): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-11-20 10:00:00', new \DateTimeZone('UTC'))->modify(\sprintf('%+d seconds', $plusSeconds));
    }

    private function ann(): SellerId
    {
        return SellerId::fromString(self::ANN);
    }

    private function brand(bool $required, string ...$options): AttributeRule
    {
        return AttributeRule::choice(AttributeId::fromString(self::BRAND), array_map(AttributeOptionId::fromString(...), array_values($options)), $required);
    }

    private function condition(): AttributeRule
    {
        return AttributeRule::choice(AttributeId::fromString(self::CONDITION), [AttributeOptionId::fromString(self::NEW), AttributeOptionId::fromString(self::USED)], true);
    }

    /** Condition and brand, both required, brand offering Fender and Gibson. */
    private function schema(): AttributeSchema
    {
        return AttributeSchema::of($this->condition(), $this->brand(true, self::FENDER, self::GIBSON));
    }

    /** A complete draft: condition and brand stored. */
    private function draft(): Listing
    {
        $listing = Listing::draft(
            ListingId::fromString('018f5b2a-0000-7000-8000-000000000001'),
            $this->ann(),
            CategoryId::fromString(self::GEAR),
            CategoryStatus::Leaf,
            ListingTitle::fromString('Fender Precision V'),
            ListingDescription::fromString('Mint'),
            Price::fromMinorUnits(123450, Currency::EUR),
            $this->schema(),
            AttributeInput::fromArray([self::CONDITION => self::USED, self::BRAND => self::FENDER]),
            null,
        );

        return $listing;
    }

    /** Published at `t`, so `expiresAt = t + 30 d`; events released. */
    private function published(): Listing
    {
        $listing = $this->draft();
        $listing->publish($this->ann(), CategoryStatus::Leaf, $this->schema(), $this->t());
        $listing->releaseEvents();

        return $listing;
    }

    private function renew(Listing $listing, \DateTimeImmutable $now, ?SellerId $by = null, CategoryStatus $status = CategoryStatus::Leaf, ?AttributeSchema $schema = null): void
    {
        $listing->renew($by ?? $this->ann(), $status, $schema ?? $this->schema(), $now);
    }

    private function revise(Listing $listing, string $category = self::GEAR, ?AttributeSchema $schema = null, string $title = 'Changed'): void
    {
        $listing->revise(
            $this->ann(),
            CategoryId::fromString($category),
            CategoryStatus::Leaf,
            $schema ?? $this->schema(),
            ListingTitle::fromString($title),
            ListingDescription::fromString('Changed'),
            Price::fromMinorUnits(999, Currency::SEK),
            AttributeInput::fromArray([self::CONDITION => self::USED, self::BRAND => self::FENDER]),
            null,
        );
    }

    /**
     * @return array{ListingStatus, ?string, ?string}
     */
    private function lifecycle(Listing $listing): array
    {
        return [$listing->status(), $listing->publishedAt()?->format('c'), $listing->expiresAt()?->format('c')];
    }

    // ---------------------------------------------------------------- AC-1

    public function testADraftHasNoExpiry(): void
    {
        self::assertNull($this->draft()->expiresAt());
    }

    public function testPublishingSetsExpiryToExactlyThirtyDaysAfterTheInstantGiven(): void
    {
        $listing = $this->draft();

        $listing->publish($this->ann(), CategoryStatus::Leaf, $this->schema(), $this->t());

        self::assertNotNull($listing->expiresAt());
        self::assertSame(30 * self::DAY, $listing->expiresAt()->getTimestamp() - $this->t()->getTimestamp());
        self::assertEquals($this->t(30 * self::DAY), $listing->expiresAt());
        self::assertEquals($listing->publishedAt()?->modify('+30 days'), $listing->expiresAt());
    }

    public function testTheLifetimeConstantIsThirtyDays(): void
    {
        self::assertSame(30, Listing::LIFETIME_DAYS);
    }

    public function testWithdrawingLeavesExpiryUnchanged(): void
    {
        $listing = $this->published();
        $expiresAt = $listing->expiresAt();

        $listing->withdraw($this->ann());

        self::assertEquals($expiresAt, $listing->expiresAt());
        self::assertEquals($this->t(30 * self::DAY), $listing->expiresAt());
    }

    public function testPublishingAgainAfterAWithdrawMovesBothInstants(): void
    {
        $listing = $this->published();
        $listing->withdraw($this->ann());
        $t2 = $this->t(7 * self::DAY);

        $listing->publish($this->ann(), CategoryStatus::Leaf, $this->schema(), $t2);

        self::assertEquals($t2, $listing->publishedAt());
        self::assertEquals($this->t(37 * self::DAY), $listing->expiresAt());
    }

    public function testRevisingInEveryStatusLeavesExpiryUnchanged(): void
    {
        $draft = $this->draft();
        $this->revise($draft);
        self::assertNull($draft->expiresAt());

        $published = $this->published();
        $this->revise($published);
        self::assertEquals($this->t(30 * self::DAY), $published->expiresAt());

        $withdrawn = $this->published();
        $withdrawn->withdraw($this->ann());
        $this->revise($withdrawn);
        self::assertEquals($this->t(30 * self::DAY), $withdrawn->expiresAt());
    }

    public function testPublishingALiveListingIsANoOpRecordingNothing(): void
    {
        $listing = $this->published();
        $before = $this->lifecycle($listing);

        $listing->publish($this->ann(), CategoryStatus::Leaf, $this->schema(), $this->t(5 * self::DAY));

        self::assertSame($before, $this->lifecycle($listing));
        self::assertSame([], $listing->releaseEvents());
    }

    public function testPublishingAnExpiredListingIsAlsoANoOpRecordingNothing(): void
    {
        $listing = $this->published();
        $before = $this->lifecycle($listing);

        $listing->publish($this->ann(), CategoryStatus::Leaf, $this->schema(), $this->t(40 * self::DAY));

        self::assertSame($before, $this->lifecycle($listing));
        self::assertFalse($listing->isLiveAt($this->t(40 * self::DAY)));
        self::assertSame([], $listing->releaseEvents());
    }

    // ---------------------------------------------------------------- AC-2

    public function testALiveListingIsLiveAtItsExpirySecondAndNotOneSecondLater(): void
    {
        $listing = $this->published();
        $expiresAt = $listing->expiresAt();
        self::assertNotNull($expiresAt);

        self::assertTrue($listing->isLiveAt($expiresAt->modify('-1 second')));
        self::assertTrue($listing->isLiveAt($expiresAt));
        self::assertFalse($listing->isLiveAt($expiresAt->modify('+1 second')));
    }

    public function testADraftIsNeverLive(): void
    {
        $listing = $this->draft();

        self::assertFalse($listing->isLiveAt($this->t()));
        self::assertFalse($listing->isLiveAt($this->t(-self::DAY)));
        self::assertFalse($listing->isLiveAt($this->t(365 * self::DAY)));
    }

    public function testAWithdrawnListingIsNeverLiveEvenBeforeItsStoredExpiry(): void
    {
        $listing = $this->published();
        $listing->withdraw($this->ann());

        self::assertEquals($this->t(30 * self::DAY), $listing->expiresAt());
        self::assertFalse($listing->isLiveAt($this->t(1)));
        self::assertFalse($listing->isLiveAt($this->t(30 * self::DAY)));
    }

    // ---------------------------------------------------------------- AC-3

    public function testRenewingEarlyExtendsFromNowNotFromTheCurrentExpiry(): void
    {
        $listing = $this->published();

        $this->renew($listing, $this->t(5 * self::DAY));

        self::assertEquals($this->t(35 * self::DAY), $listing->expiresAt());
        self::assertNotEquals($this->t(60 * self::DAY), $listing->expiresAt());
        self::assertEquals($this->t(), $listing->publishedAt());
        self::assertSame([], $listing->releaseEvents());
    }

    public function testRenewingAnExpiredListingMakesItLiveAgainFromNow(): void
    {
        $listing = $this->published();
        $this->renew($listing, $this->t(5 * self::DAY));
        $now = $this->t(40 * self::DAY);
        self::assertFalse($listing->isLiveAt($now));

        $this->renew($listing, $now);

        self::assertEquals($this->t(70 * self::DAY), $listing->expiresAt());
        self::assertTrue($listing->isLiveAt($now));
        self::assertEquals($this->t(), $listing->publishedAt());
        self::assertSame(ListingStatus::Published, $listing->status());
        self::assertSame([], $listing->releaseEvents());
    }

    public function testRenewingAtTheSameInstantTwiceIsHarmless(): void
    {
        $listing = $this->published();

        $this->renew($listing, $this->t(40 * self::DAY));
        $this->renew($listing, $this->t(40 * self::DAY + 1));

        self::assertEquals($this->t(70 * self::DAY + 1), $listing->expiresAt());
    }

    // ---------------------------------------------------------------- AC-4

    /**
     * @param \Closure(): void $refused
     * @param class-string     $exception
     */
    private function assertRefusedUnchanged(Listing $listing, \Closure $refused, string $exception): void
    {
        $before = $this->lifecycle($listing);

        try {
            $refused();
            self::fail(\sprintf('Expected %s.', $exception));
        } catch (\DomainException $e) {
            self::assertInstanceOf($exception, $e);
        }

        self::assertSame($before, $this->lifecycle($listing));
        self::assertSame([], $listing->releaseEvents());
    }

    public function testAnotherSellerCannotRenew(): void
    {
        $listing = $this->published();

        $this->assertRefusedUnchanged($listing, fn () => $this->renew($listing, $this->t(40 * self::DAY), SellerId::fromString(self::BOB)), NotTheSeller::class);
    }

    public function testTheSellerCheckComesBeforeTheStatusCheck(): void
    {
        $listing = $this->draft();

        $this->assertRefusedUnchanged($listing, fn () => $this->renew($listing, $this->t(), SellerId::fromString(self::BOB)), NotTheSeller::class);
    }

    public function testTheSellerCheckComesBeforeTheCategoryCheck(): void
    {
        $listing = $this->published();

        $this->assertRefusedUnchanged($listing, fn () => $this->renew($listing, $this->t(), SellerId::fromString(self::BOB), CategoryStatus::Missing), NotTheSeller::class);
    }

    public function testADraftCannotBeRenewed(): void
    {
        $listing = $this->draft();

        $this->assertRefusedUnchanged($listing, fn () => $this->renew($listing, $this->t()), ListingNotPublished::class);
        self::assertNull($listing->expiresAt());
    }

    public function testAWithdrawnListingCannotBeRenewed(): void
    {
        $listing = $this->published();
        $listing->withdraw($this->ann());

        $this->assertRefusedUnchanged($listing, fn () => $this->renew($listing, $this->t(40 * self::DAY)), ListingNotPublished::class);
    }

    public function testRenewingOnABranchOrAMissingCategoryIsRefused(): void
    {
        foreach ([[CategoryStatus::Branch, CategoryIsNotALeaf::class], [CategoryStatus::Missing, UnknownCategory::class]] as [$status, $exception]) {
            $listing = $this->published();

            $this->assertRefusedUnchanged($listing, fn () => $this->renew($listing, $this->t(40 * self::DAY), null, $status), $exception);
        }
    }

    public function testRenewingRefusesAStaleValueWhoseOptionIsNoLongerOffered(): void
    {
        $listing = $this->published();
        // Fender was archived: brand is still in force, but offers Gibson only.
        $schema = AttributeSchema::of($this->condition(), $this->brand(true, self::GIBSON));

        $this->assertRefusedUnchanged($listing, fn () => $this->renew($listing, $this->t(40 * self::DAY), null, CategoryStatus::Leaf, $schema), InvalidAttributeValue::class);
    }

    public function testRenewingNamesEveryMissingRequiredAttributeInOneException(): void
    {
        $listing = $this->published();
        // The schema has since gained two more required attributes the listing has no values for.
        $extraA = '018f5b2a-0000-7000-8000-00000000a0f1';
        $extraB = '018f5b2a-0000-7000-8000-00000000a0f2';
        $schema = AttributeSchema::of(
            $this->condition(),
            $this->brand(true, self::FENDER),
            AttributeRule::text(AttributeId::fromString($extraA), true),
            AttributeRule::boolean(AttributeId::fromString($extraB), true),
        );
        $before = $this->lifecycle($listing);

        try {
            $this->renew($listing, $this->t(40 * self::DAY), null, CategoryStatus::Leaf, $schema);
            self::fail('A listing missing required details was renewed.');
        } catch (ListingIncomplete $e) {
            self::assertEqualsCanonicalizing([$extraA, $extraB], array_map(static fn (AttributeId $id): string => $id->toString(), $e->attributeIds()));
        }

        self::assertSame($before, $this->lifecycle($listing));
        self::assertSame([], $listing->releaseEvents());
    }

    public function testRenewingIgnoresADormantValue(): void
    {
        $listing = $this->published();
        // Brand left the schema (archived or moved out of the lineage): its stored value is dormant.
        $schema = AttributeSchema::of($this->condition());

        $this->renew($listing, $this->t(40 * self::DAY), null, CategoryStatus::Leaf, $schema);

        self::assertEquals($this->t(70 * self::DAY), $listing->expiresAt());
    }

    // ---------------------------------------------------------------- AC-5

    private function enquire(Listing $listing, \DateTimeImmutable $now, string $buyer = self::BOB): void
    {
        $listing->enquire(EnquiryId::fromString('018f5b2a-0000-7000-8000-0000000000f1'), BuyerId::fromString($buyer), $now);
    }

    public function testEnquiringAtTheExpirySecondSucceeds(): void
    {
        $listing = $this->published();
        $expiresAt = $listing->expiresAt();
        self::assertNotNull($expiresAt);

        $enquiry = $listing->enquire(EnquiryId::fromString('018f5b2a-0000-7000-8000-0000000000f1'), BuyerId::fromString(self::BOB), $expiresAt);

        self::assertSame(self::BOB, $enquiry->buyerId()->toString());
    }

    public function testEnquiringOneSecondAfterExpiryIsRefusedAsNotPublished(): void
    {
        $listing = $this->published();
        $expiresAt = $listing->expiresAt();
        self::assertNotNull($expiresAt);

        $this->expectException(ListingNotPublished::class);

        $this->enquire($listing, $expiresAt->modify('+1 second'));
    }

    public function testEnquiringAboutADraftOrAWithdrawnListingIsStillRefused(): void
    {
        $withdrawn = $this->published();
        $withdrawn->withdraw($this->ann());

        foreach ([$this->draft(), $withdrawn] as $listing) {
            try {
                $this->enquire($listing, $this->t(1));
                self::fail('Enquired about a non-public listing.');
            } catch (ListingNotPublished) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testTheOwnListingRefusalStillComesAfterTheLiveCheck(): void
    {
        $live = $this->published();
        $expired = $this->published();

        try {
            $this->enquire($live, $this->t(1), self::ANN);
            self::fail('The seller enquired about their own listing.');
        } catch (\DomainException $e) {
            self::assertSame('This is your own listing.', $e->getMessage());
        }

        // Expired AND own: the L-21 refusal wins, so an expired own listing looks like any other.
        $this->expectException(ListingNotPublished::class);
        $this->enquire($expired, $this->t(31 * self::DAY), self::ANN);
    }

    // ---------------------------------------------------------------- AC-6

    public function testAnExpiredListingIsStillPublishedAndRevisableUnderL13(): void
    {
        $listing = $this->published();
        $now = $this->t(30 * self::DAY + 1);
        self::assertFalse($listing->isLiveAt($now));

        $this->revise($listing, self::GEAR, null, 'Edited after expiry');

        self::assertSame(ListingStatus::Published, $listing->status());
        self::assertSame('Edited after expiry', $listing->title()->toString());
        self::assertEquals($this->t(30 * self::DAY), $listing->expiresAt());
    }

    public function testRevisingAnExpiredListingStillRefusesAMissingRequiredValue(): void
    {
        $listing = $this->published();
        $before = $this->lifecycle($listing);

        try {
            $listing->revise(
                $this->ann(),
                CategoryId::fromString(self::GEAR),
                CategoryStatus::Leaf,
                $this->schema(),
                ListingTitle::fromString('Cleared'),
                ListingDescription::fromString(''),
                Price::fromMinorUnits(1, Currency::EUR),
                AttributeInput::fromArray([self::CONDITION => self::USED]),
                null,
            );
            self::fail('A required value was cleared on a published listing.');
        } catch (ListingIncomplete $e) {
            self::assertSame([self::BRAND], array_map(static fn (AttributeId $id): string => $id->toString(), $e->attributeIds()));
        }

        self::assertSame($before, $this->lifecycle($listing));
        self::assertSame('Fender Precision V', $listing->title()->toString());
    }

    public function testAnExpiredListingCannotBeRefiled(): void
    {
        $listing = $this->published();
        $before = $this->lifecycle($listing);

        try {
            $this->revise($listing, self::OTHER);
            self::fail('A published listing was re-filed.');
        } catch (PublishedListingCannotBeRefiled) {
            self::assertSame($before, $this->lifecycle($listing));
            self::assertSame(self::GEAR, $listing->categoryId()->toString());
        }
    }

    public function testAnExpiredListingCanBeWithdrawnKeepingItsExpiry(): void
    {
        $listing = $this->published();

        $listing->withdraw($this->ann());

        self::assertSame(ListingStatus::Withdrawn, $listing->status());
        self::assertEquals($this->t(30 * self::DAY), $listing->expiresAt());
        self::assertEquals($this->t(), $listing->publishedAt());
    }
}
