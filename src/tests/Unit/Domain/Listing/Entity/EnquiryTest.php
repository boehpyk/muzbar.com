<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Listing\Entity;

use App\Domain\Listing\Entity\Enquiry;
use App\Domain\Listing\Exception\EnquiryAlreadyAnswered;
use App\Domain\Listing\Exception\NotTheSeller;
use App\Domain\Listing\ValueObject\BuyerId;
use App\Domain\Listing\ValueObject\EnquiryId;
use App\Domain\Listing\ValueObject\ListingId;
use App\Domain\Listing\ValueObject\SellerId;
use PHPUnit\Framework\TestCase;

/** seller-contact-relay AC-5 (L-23, L-24) and AC-25 (L-27, L-28). */
final class EnquiryTest extends TestCase
{
    private const string ANN = '018f5b2a-0000-7000-8000-0000000000a1';
    private const string BOB = '018f5b2a-0000-7000-8000-0000000000b2';

    private function enquiry(): Enquiry
    {
        return Enquiry::open(
            EnquiryId::fromString('018f5b2a-0000-7000-8000-0000000000e1'),
            ListingId::fromString('018f5b2a-0000-7000-8000-000000000001'),
            SellerId::fromString(self::ANN),
            BuyerId::fromString(self::BOB),
            new \DateTimeImmutable('2026-12-01 10:00:00'),
        );
    }

    private function at(string $time): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-12-01 '.$time);
    }

    public function testAFreshEnquiryIsNeitherAnsweredNorReported(): void
    {
        $enquiry = $this->enquiry();

        self::assertNull($enquiry->answeredAt());
        self::assertNull($enquiry->reportedAt());
        self::assertFalse($enquiry->isAnswered());
        self::assertSame(self::ANN, $enquiry->sellerId()->toString());
        self::assertSame(self::BOB, $enquiry->buyerId()->toString());
    }

    // ---------------------------------------------------------------- AC-5

    public function testTheSellerAnsweringSetsAnsweredAt(): void
    {
        $enquiry = $this->enquiry();

        $enquiry->answer(SellerId::fromString(self::ANN), $this->at('11:00:00'));

        self::assertEquals($this->at('11:00:00'), $enquiry->answeredAt());
        self::assertTrue($enquiry->isAnswered());
    }

    public function testAnyoneButTheSellerAnsweringIsRefusedAndNothingChanges(): void
    {
        $enquiry = $this->enquiry();

        try {
            $enquiry->answer(SellerId::fromString(self::BOB), $this->at('11:00:00'));
            self::fail('Expected NotTheSeller.');
        } catch (NotTheSeller) {
            self::assertNull($enquiry->answeredAt());
        }
    }

    public function testASecondAnswerIsRefusedAndTheFirstInstantStays(): void
    {
        $enquiry = $this->enquiry();
        $enquiry->answer(SellerId::fromString(self::ANN), $this->at('11:00:00'));

        try {
            $enquiry->answer(SellerId::fromString(self::ANN), $this->at('12:00:00'));
            self::fail('Expected EnquiryAlreadyAnswered.');
        } catch (EnquiryAlreadyAnswered) {
            self::assertEquals($this->at('11:00:00'), $enquiry->answeredAt());
        }
    }

    public function testTheSellerCheckComesBeforeTheAlreadyAnsweredCheck(): void
    {
        $enquiry = $this->enquiry();
        $enquiry->answer(SellerId::fromString(self::ANN), $this->at('11:00:00'));

        $this->expectException(NotTheSeller::class);

        $enquiry->answer(SellerId::fromString(self::BOB), $this->at('12:00:00'));
    }

    // ---------------------------------------------------------------- AC-25

    public function testTheSellerReportingSetsReportedAt(): void
    {
        $enquiry = $this->enquiry();

        $enquiry->report(SellerId::fromString(self::ANN), $this->at('11:00:00'));

        self::assertEquals($this->at('11:00:00'), $enquiry->reportedAt());
    }

    public function testASecondReportIsANoOpThatKeepsTheFirstInstant(): void
    {
        $enquiry = $this->enquiry();
        $enquiry->report(SellerId::fromString(self::ANN), $this->at('11:00:00'));

        $enquiry->report(SellerId::fromString(self::ANN), $this->at('12:00:00'));

        self::assertEquals($this->at('11:00:00'), $enquiry->reportedAt());
    }

    public function testAnyoneButTheSellerReportingIsRefusedAndNothingChanges(): void
    {
        $enquiry = $this->enquiry();

        try {
            $enquiry->report(SellerId::fromString(self::BOB), $this->at('11:00:00'));
            self::fail('Expected NotTheSeller.');
        } catch (NotTheSeller) {
            self::assertNull($enquiry->reportedAt());
        }
    }

    public function testAnAnsweredEnquiryCanStillBeReportedAndNeitherTimestampMovesTheOther(): void
    {
        $enquiry = $this->enquiry();
        $enquiry->answer(SellerId::fromString(self::ANN), $this->at('11:00:00'));

        $enquiry->report(SellerId::fromString(self::ANN), $this->at('12:00:00'));

        self::assertEquals($this->at('11:00:00'), $enquiry->answeredAt());
        self::assertEquals($this->at('12:00:00'), $enquiry->reportedAt());
    }

    public function testAReportedEnquiryCanStillBeAnsweredAndNeitherTimestampMovesTheOther(): void
    {
        $enquiry = $this->enquiry();
        $enquiry->report(SellerId::fromString(self::ANN), $this->at('11:00:00'));

        $enquiry->answer(SellerId::fromString(self::ANN), $this->at('12:00:00'));

        self::assertEquals($this->at('11:00:00'), $enquiry->reportedAt());
        self::assertEquals($this->at('12:00:00'), $enquiry->answeredAt());
        self::assertTrue($enquiry->isAnswered());
    }

    public function testAnEnquiryRecordsNoEvents(): void
    {
        self::assertArrayNotHasKey(
            \App\Domain\Shared\Event\RecordsEvents::class,
            class_uses(Enquiry::class),
            'An Enquiry records no events (plan D5, D15): a report is a fact, not a trigger.',
        );
    }
}
