<?php

declare(strict_types=1);

namespace App\Application\Listing\Handler;

use App\Application\Listing\Command\ReportEnquiry;
use App\Domain\Listing\Exception\EnquiryNotFound;
use App\Domain\Listing\Exception\InvalidEnquiryId;
use App\Domain\Listing\Port\EnquiryRepository;
use App\Domain\Listing\ValueObject\EnquiryId;
use App\Domain\Listing\ValueObject\SellerId;
use App\Domain\Shared\Port\Clock;

/**
 * Records the seller's spam report on an enquiry (plan D15) — a fact, not a verdict: no mail, no
 * event, no block. A repeat is the aggregate's no-op (L-28), so a double-click needs no branch here.
 * One write, no relay, no lock.
 */
final readonly class ReportEnquiryHandler
{
    public function __construct(
        private EnquiryRepository $enquiries,
        private Clock $clock,
    ) {
    }

    /**
     * @throws EnquiryNotFound                               (incl. a malformed id)
     * @throws \App\Domain\Listing\Exception\InvalidSellerId
     * @throws \App\Domain\Listing\Exception\NotTheSeller    (L-27)
     */
    public function __invoke(ReportEnquiry $command): void
    {
        $seller = SellerId::fromString($command->sellerId);

        $enquiry = $this->enquiries->get(self::enquiryId($command->enquiryId));
        $enquiry->report($seller, $this->clock->now());
        $this->enquiries->save($enquiry);
    }

    /** A malformed enquiry id is an enquiry that does not exist (a tampered URL): one 404 path. */
    private static function enquiryId(string $value): EnquiryId
    {
        try {
            return EnquiryId::fromString($value);
        } catch (InvalidEnquiryId $e) {
            throw EnquiryNotFound::withMalformedId($value, $e);
        }
    }
}
