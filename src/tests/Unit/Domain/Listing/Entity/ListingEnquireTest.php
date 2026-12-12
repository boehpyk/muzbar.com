<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Listing\Entity;

use App\Domain\Listing\Entity\Listing;
use App\Domain\Listing\Exception\CannotEnquireAboutOwnListing;
use App\Domain\Listing\Exception\ListingNotPublished;
use App\Domain\Listing\ValueObject\AttributeInput;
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

/** seller-contact-relay AC-3 and AC-4: `Listing::enquire()` (L-21, L-22). */
final class ListingEnquireTest extends TestCase
{
    private const string ANN = '018f5b2a-0000-7000-8000-0000000000a1';
    private const string BOB = '018f5b2a-0000-7000-8000-0000000000b2';
    private const string LISTING = '018f5b2a-0000-7000-8000-000000000001';
    private const string ENQUIRY = '018f5b2a-0000-7000-8000-0000000000e1';

    private function draft(): Listing
    {
        return Listing::draft(
            ListingId::fromString(self::LISTING),
            SellerId::fromString(self::ANN),
            CategoryId::fromString('018f5b2a-0000-7000-8000-0000000000c1'),
            CategoryStatus::Leaf,
            ListingTitle::fromString('Fender Precision V'),
            ListingDescription::fromString(''),
            Price::fromMinorUnits(123450, Currency::EUR),
            AttributeSchema::none(),
            AttributeInput::fromArray([]),
            null,
        );
    }

    private function published(): Listing
    {
        $listing = $this->draft();
        $listing->publish(SellerId::fromString(self::ANN), CategoryStatus::Leaf, AttributeSchema::none(), new \DateTimeImmutable('2026-11-20 10:00:00'));
        $listing->releaseEvents();

        return $listing;
    }

    private function enquire(Listing $listing, string $buyer = self::BOB): \App\Domain\Listing\Entity\Enquiry
    {
        return $listing->enquire(EnquiryId::fromString(self::ENQUIRY), BuyerId::fromString($buyer), new \DateTimeImmutable('2026-12-01 10:00:00'));
    }

    // ---------------------------------------------------------------- AC-3

    public function testEnquiringAboutAPublishedListingReturnsAnEnquiryHoldingTheIds(): void
    {
        $listing = $this->published();

        $enquiry = $this->enquire($listing);

        self::assertSame(self::ENQUIRY, $enquiry->id()->toString());
        self::assertSame(self::LISTING, $enquiry->listingId()->toString());
        self::assertSame(self::ANN, $enquiry->sellerId()->toString());
        self::assertSame(self::BOB, $enquiry->buyerId()->toString());
        self::assertEquals(new \DateTimeImmutable('2026-12-01 10:00:00'), $enquiry->sentAt());
        self::assertNull($enquiry->answeredAt());
    }

    public function testEnquiringChangesNothingOnTheListingAndRecordsNoEvent(): void
    {
        $listing = $this->published();
        $publishedAt = $listing->publishedAt();

        $this->enquire($listing);

        self::assertSame(ListingStatus::Published, $listing->status());
        self::assertEquals($publishedAt, $listing->publishedAt());
        self::assertSame('Fender Precision V', $listing->title()->toString());
        self::assertSame([], $listing->releaseEvents());
    }

    // ---------------------------------------------------------------- AC-4

    public function testADraftCannotBeEnquiredAbout(): void
    {
        $this->expectException(ListingNotPublished::class);

        $this->enquire($this->draft());
    }

    public function testAWithdrawnListingCannotBeEnquiredAbout(): void
    {
        $listing = $this->published();
        $listing->withdraw(SellerId::fromString(self::ANN));

        $this->expectException(ListingNotPublished::class);

        $this->enquire($listing);
    }

    public function testTheSellerCannotEnquireAboutTheirOwnPublishedListing(): void
    {
        $this->expectException(CannotEnquireAboutOwnListing::class);

        $this->enquire($this->published(), self::ANN);
    }

    public function testTheSellersOwnDraftIsTheNotPublishedRefusalNotTheOwnListingOne(): void
    {
        $this->expectException(ListingNotPublished::class);

        $this->enquire($this->draft(), self::ANN);
    }

    public function testTheSellersOwnWithdrawnListingIsAlsoTheNotPublishedRefusal(): void
    {
        $listing = $this->published();
        $listing->withdraw(SellerId::fromString(self::ANN));

        $this->expectException(ListingNotPublished::class);

        $this->enquire($listing, self::ANN);
    }

    public function testAnotherMemberIsNotMistakenForTheSeller(): void
    {
        $enquiry = $this->enquire($this->published(), '018f5b2a-0000-7000-8000-0000000000c3');

        self::assertSame('018f5b2a-0000-7000-8000-0000000000c3', $enquiry->buyerId()->toString());
    }

    public function testTheOwnListingRefusalSaysItsFixedSentence(): void
    {
        try {
            $this->enquire($this->published(), self::ANN);
            self::fail('Expected CannotEnquireAboutOwnListing.');
        } catch (CannotEnquireAboutOwnListing $e) {
            self::assertSame('This is your own listing.', $e->getMessage());
        }
    }
}
