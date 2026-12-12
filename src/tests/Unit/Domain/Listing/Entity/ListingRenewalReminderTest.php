<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Listing\Entity;

use App\Domain\Listing\Entity\Listing;
use App\Domain\Listing\ValueObject\AttributeInput;
use App\Domain\Listing\ValueObject\AttributeSchema;
use App\Domain\Listing\ValueObject\CategoryId;
use App\Domain\Listing\ValueObject\CategoryStatus;
use App\Domain\Listing\ValueObject\Currency;
use App\Domain\Listing\ValueObject\ListingDescription;
use App\Domain\Listing\ValueObject\ListingId;
use App\Domain\Listing\ValueObject\ListingTitle;
use App\Domain\Listing\ValueObject\Price;
use App\Domain\Listing\ValueObject\SellerId;
use PHPUnit\Framework\TestCase;

/** listing-renewal-reminder AC-1 … AC-3: L-32 (due window), L-33 (once per period), the constants. */
final class ListingRenewalReminderTest extends TestCase
{
    private const string ANN = '018f5b2a-0000-7000-8000-0000000000a1';
    private const string GEAR = '018f5b2a-0000-7000-8000-0000000000e1';
    private const int DAY = 86400;

    private function t(int $plusSeconds = 0): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-11-20 10:00:00', new \DateTimeZone('UTC'))->modify(\sprintf('%+d seconds', $plusSeconds));
    }

    private function ann(): SellerId
    {
        return SellerId::fromString(self::ANN);
    }

    private function draft(): Listing
    {
        return Listing::draft(
            ListingId::fromString('018f5b2a-0000-7000-8000-000000000001'),
            $this->ann(),
            CategoryId::fromString(self::GEAR),
            CategoryStatus::Leaf,
            ListingTitle::fromString('Fender Precision V'),
            ListingDescription::fromString('Mint'),
            Price::fromMinorUnits(123450, Currency::EUR),
            AttributeSchema::of(),
            AttributeInput::fromArray([]),
            null,
        );
    }

    /** Published at `t`, so `E = t + 30 d`. */
    private function published(): Listing
    {
        $listing = $this->draft();
        $listing->publish($this->ann(), CategoryStatus::Leaf, AttributeSchema::of(), $this->t());
        $listing->releaseEvents();

        return $listing;
    }

    private function e(int $plusSeconds = 0): \DateTimeImmutable
    {
        return $this->t(30 * self::DAY + $plusSeconds);
    }

    private function lead(int $plusSeconds = 0): int
    {
        return -3 * self::DAY + $plusSeconds;
    }

    // ---------------------------------------------------------------- AC-1

    public function testOneSecondBeforeTheWindowOpensNothingIsDueAndNothingChanges(): void
    {
        $listing = $this->published();

        self::assertFalse($listing->remindToRenew($this->e($this->lead(-1))));
        self::assertNull($listing->renewalRemindedFor());
        self::assertSame([], $listing->releaseEvents());
    }

    public function testAtExactlyThreeDaysBeforeExpiryTheListingIsDueAndTheMarkIsTheExpiry(): void
    {
        $listing = $this->published();

        self::assertTrue($listing->remindToRenew($this->e($this->lead())));
        self::assertEquals($this->e(), $listing->renewalRemindedFor());
        self::assertSame([], $listing->releaseEvents());
    }

    public function testOneSecondInsideTheWindowIsDue(): void
    {
        $listing = $this->published();

        self::assertTrue($listing->remindToRenew($this->e($this->lead(1))));
    }

    public function testAtTheExpirySecondItselfAFreshListingIsStillDue(): void
    {
        $listing = $this->published();

        self::assertTrue($listing->remindToRenew($this->e()));
        self::assertEquals($this->e(), $listing->renewalRemindedFor());
    }

    public function testOneSecondAfterExpiryNothingIsDueAndNothingChanges(): void
    {
        $listing = $this->published();

        self::assertFalse($listing->remindToRenew($this->e(1)));
        self::assertNull($listing->renewalRemindedFor());
        self::assertSame([], $listing->releaseEvents());
    }

    public function testADraftIsNeverDue(): void
    {
        $draft = $this->draft();

        self::assertFalse($draft->remindToRenew($this->e()));
        self::assertNull($draft->renewalRemindedFor());
    }

    public function testAWithdrawnListingIsNeverDueEvenInsideItsStoredWindow(): void
    {
        $listing = $this->published();
        $listing->withdraw($this->ann());

        self::assertFalse($listing->remindToRenew($this->e($this->lead())));
        self::assertFalse($listing->remindToRenew($this->e()));
        self::assertNull($listing->renewalRemindedFor());
        self::assertSame([], $listing->releaseEvents());
    }

    // ---------------------------------------------------------------- AC-2

    public function testASecondCallInTheSamePeriodIsFalseAtEveryLaterInstantWhileLive(): void
    {
        $listing = $this->published();
        self::assertTrue($listing->remindToRenew($this->e($this->lead())));

        self::assertFalse($listing->remindToRenew($this->e($this->lead())));
        self::assertFalse($listing->remindToRenew($this->e($this->lead(3600))));
        self::assertFalse($listing->remindToRenew($this->e()));
        self::assertEquals($this->e(), $listing->renewalRemindedFor());
    }

    public function testTheMarkIsComparedByValueNotByIdentity(): void
    {
        $listing = $this->published();
        $listing->remindToRenew($this->e($this->lead()));

        // A hydrated listing holds the mark and the expiry as two instances of one instant.
        $reloaded = new \ReflectionProperty(Listing::class, 'renewalRemindedFor');
        $reloaded->setValue($listing, new \DateTimeImmutable($this->e()->format('c')));

        self::assertFalse($listing->remindToRenew($this->e($this->lead(60))));
    }

    public function testRenewingStartsANewPeriodThatIsRemindedWithoutAnyReset(): void
    {
        $listing = $this->published();
        self::assertTrue($listing->remindToRenew($this->e($this->lead())));

        $renewedAt = $this->e($this->lead(self::DAY));
        $listing->renew($this->ann(), CategoryStatus::Leaf, AttributeSchema::of(), $renewedAt);
        $e2 = $renewedAt->modify('+30 days');

        self::assertEquals($this->e(), $listing->renewalRemindedFor(), 'renew() leaves the old mark alone');
        self::assertFalse($listing->remindToRenew($renewedAt));
        self::assertFalse($listing->remindToRenew($e2->modify('-3 days -1 second')));
        self::assertTrue($listing->remindToRenew($e2->modify('-3 days')));
        self::assertEquals($e2, $listing->renewalRemindedFor());
    }

    public function testWithdrawAndPublishAgainStartsANewPeriod(): void
    {
        $listing = $this->published();
        self::assertTrue($listing->remindToRenew($this->e($this->lead())));

        $listing->withdraw($this->ann());
        $again = $this->e($this->lead(self::DAY));
        $listing->publish($this->ann(), CategoryStatus::Leaf, AttributeSchema::of(), $again);
        $e2 = $again->modify('+30 days');

        self::assertTrue($listing->remindToRenew($e2->modify('-3 days')));
        self::assertEquals($e2, $listing->renewalRemindedFor());
    }

    public function testPublishRenewWithdrawAndReviseNeverChangeTheMark(): void
    {
        $listing = $this->published();
        $listing->remindToRenew($this->e($this->lead()));
        $mark = $listing->renewalRemindedFor();

        $now = $this->e($this->lead(60));
        $listing->renew($this->ann(), CategoryStatus::Leaf, AttributeSchema::of(), $now);
        self::assertEquals($mark, $listing->renewalRemindedFor());

        $listing->revise(
            $this->ann(),
            CategoryId::fromString(self::GEAR),
            CategoryStatus::Leaf,
            AttributeSchema::of(),
            ListingTitle::fromString('Changed'),
            ListingDescription::fromString('Changed'),
            Price::fromMinorUnits(999, Currency::SEK),
            AttributeInput::fromArray([]),
            null,
        );
        self::assertEquals($mark, $listing->renewalRemindedFor());

        $listing->withdraw($this->ann());
        self::assertEquals($mark, $listing->renewalRemindedFor());

        $listing->publish($this->ann(), CategoryStatus::Leaf, AttributeSchema::of(), $now);
        self::assertEquals($mark, $listing->renewalRemindedFor());
    }

    public function testPublishingAFirstTimeLeavesTheMarkNull(): void
    {
        self::assertNull($this->published()->renewalRemindedFor());
    }

    public function testADraftHasNoMark(): void
    {
        self::assertNull($this->draft()->renewalRemindedFor());
    }

    // ---------------------------------------------------------------- AC-3

    public function testTheReminderLeadIsThreeDays(): void
    {
        self::assertSame(3, Listing::RENEWAL_REMINDER_DAYS);
    }

    public function testTheDueByInstantIsExactlyThreeDaysAfterNow(): void
    {
        $dueBy = Listing::renewalReminderDueBy($this->t());

        self::assertSame(259_200, $dueBy->getTimestamp() - $this->t()->getTimestamp());
        self::assertEquals($this->t(3 * self::DAY), $dueBy);
    }

    public function testTheLeadIsShorterThanTheLifetime(): void
    {
        self::assertLessThan(
            Listing::LIFETIME_DAYS,
            Listing::RENEWAL_REMINDER_DAYS,
            'A lead >= the lifetime would make a listing due the moment it is published.',
        );
    }

    public function testAFreshlyPublishedListingIsNotDueAtItsOwnPublishInstant(): void
    {
        self::assertFalse($this->published()->remindToRenew($this->t()));
    }
}
