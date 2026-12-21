<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Listing\Entity;

use App\Domain\Listing\Entity\Listing;
use App\Domain\Listing\Exception\ListingNotPublished;
use App\Domain\Listing\Exception\ListingTakenDown;
use App\Domain\Listing\Exception\NotTheSeller;
use App\Domain\Listing\ValueObject\AttributeInput;
use App\Domain\Listing\ValueObject\AttributeSchema;
use App\Domain\Listing\ValueObject\CategoryId;
use App\Domain\Listing\ValueObject\CategoryStatus;
use App\Domain\Listing\ValueObject\Currency;
use App\Domain\Listing\ValueObject\ListingDescription;
use App\Domain\Listing\ValueObject\ListingId;
use App\Domain\Listing\ValueObject\ListingStatus;
use App\Domain\Listing\ValueObject\ListingTitle;
use App\Domain\Listing\ValueObject\Price;
use App\Domain\Listing\ValueObject\SellerId;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/** admin-moderation AC-23: L-36 (take down), L-37 (the seller cannot leave it), L-38 (reinstate), every status. */
final class ListingModerationTest extends TestCase
{
    private const string ANN = '018f5b2a-0000-7000-8000-0000000000a1';
    private const string BOB = '018f5b2a-0000-7000-8000-0000000000b2';
    private const string GEAR = '018f5b2a-0000-7000-8000-0000000000e1';
    private const string OTHER = '018f5b2a-0000-7000-8000-0000000000e2';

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

    private function publish(Listing $listing, int $at = 0): void
    {
        $listing->publish($this->ann(), CategoryStatus::Leaf, AttributeSchema::of(), $this->t($at));
        $listing->releaseEvents();
    }

    private function inStatus(ListingStatus $status): Listing
    {
        $listing = $this->draft();

        if (ListingStatus::Draft !== $status) {
            $this->publish($listing);
        }
        if (ListingStatus::Withdrawn === $status) {
            $listing->withdraw($this->ann());
        }
        if (ListingStatus::TakenDown === $status) {
            $listing->takeDown($this->t(60));
        }

        return $listing;
    }

    #[TestWith(['published'])]
    #[TestWith(['withdrawn'])]
    public function testAPublishedOrWithdrawnListingIsTakenDownAtTheGivenInstant(string $from): void
    {
        $listing = $this->inStatus(ListingStatus::from($from));
        $publishedAt = $listing->publishedAt();

        self::assertTrue($listing->takeDown($this->t(100)));
        self::assertSame(ListingStatus::TakenDown, $listing->status());
        self::assertEquals($this->t(100), $listing->takenDownAt());
        self::assertSame($publishedAt, $listing->publishedAt());
        self::assertFalse($listing->isLiveAt($this->t(101)));
    }

    public function testAnExpiredPublishedListingCanBeTakenDown(): void
    {
        $listing = $this->inStatus(ListingStatus::Published);

        self::assertTrue($listing->takeDown($this->t(40 * 86400)));
        self::assertSame(ListingStatus::TakenDown, $listing->status());
    }

    public function testADraftIsRefusedAndUnchanged(): void
    {
        $listing = $this->draft();

        try {
            $listing->takeDown($this->t());
            self::fail('A draft was taken down.');
        } catch (ListingNotPublished) {
        }
        self::assertSame(ListingStatus::Draft, $listing->status());
        self::assertNull($listing->takenDownAt());
    }

    public function testTakingDownATakenDownListingIsANoOpKeepingTheFirstInstant(): void
    {
        $listing = $this->inStatus(ListingStatus::TakenDown);

        self::assertFalse($listing->takeDown($this->t(500)));
        self::assertSame(ListingStatus::TakenDown, $listing->status());
        self::assertEquals($this->t(60), $listing->takenDownAt());
    }

    public function testANeverTakenDownListingHasNoInstant(): void
    {
        self::assertNull($this->inStatus(ListingStatus::Published)->takenDownAt());
    }

    public function testTheSellerCannotPublishATakenDownListing(): void
    {
        $listing = $this->inStatus(ListingStatus::TakenDown);

        $this->expectException(ListingTakenDown::class);
        $this->expectExceptionMessage(ListingTakenDown::MESSAGE);
        $this->publish($listing, 200);
    }

    public function testSomeoneElsesPublishIsStillNotTheSellerFirst(): void
    {
        $listing = $this->inStatus(ListingStatus::TakenDown);

        $this->expectException(NotTheSeller::class);
        $listing->publish(SellerId::fromString(self::BOB), CategoryStatus::Leaf, AttributeSchema::of(), $this->t());
    }

    public function testTheSellersWithdrawOfATakenDownListingIsANoOp(): void
    {
        $listing = $this->inStatus(ListingStatus::TakenDown);

        $listing->withdraw($this->ann());

        self::assertSame(ListingStatus::TakenDown, $listing->status());
    }

    public function testATakenDownListingCannotBeRenewed(): void
    {
        $listing = $this->inStatus(ListingStatus::TakenDown);

        $this->expectException(ListingNotPublished::class);
        $listing->renew($this->ann(), CategoryStatus::Leaf, AttributeSchema::of(), $this->t(300));
    }

    public function testTheSellerMayReviseAndReFileATakenDownListingAndItStaysTakenDown(): void
    {
        $listing = $this->inStatus(ListingStatus::TakenDown);

        $listing->revise($this->ann(), CategoryId::fromString(self::OTHER), CategoryStatus::Leaf, AttributeSchema::of(), ListingTitle::fromString('Changed'), ListingDescription::fromString('Changed'), Price::fromMinorUnits(1, Currency::EUR), AttributeInput::fromArray([]), null);

        self::assertSame(ListingStatus::TakenDown, $listing->status());
        self::assertSame('Changed', $listing->title()->toString());
    }

    public function testReinstateGoesToWithdrawnNeverPublishedAndKeepsTheInstant(): void
    {
        $listing = $this->inStatus(ListingStatus::TakenDown);

        self::assertTrue($listing->reinstate());
        self::assertSame(ListingStatus::Withdrawn, $listing->status());
        self::assertEquals($this->t(60), $listing->takenDownAt());
        self::assertSame([], $listing->releaseEvents());

        // …and the seller can publish it again.
        $this->publish($listing, 300);
        self::assertSame(ListingStatus::Published, $listing->status());
    }

    #[TestWith(['draft'])]
    #[TestWith(['published'])]
    #[TestWith(['withdrawn'])]
    public function testReinstatingAnythingNotTakenDownIsANoOp(string $status): void
    {
        $listing = $this->inStatus(ListingStatus::from($status));

        self::assertFalse($listing->reinstate());
        self::assertSame(ListingStatus::from($status), $listing->status());
    }

    public function testTheLabelNeverShowsTheBackingString(): void
    {
        self::assertSame('Taken down by a moderator', ListingStatus::TakenDown->label());
        foreach (ListingStatus::cases() as $case) {
            self::assertStringNotContainsString('_', $case->label());
        }
    }
}
