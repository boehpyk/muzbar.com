<?php

declare(strict_types=1);

namespace App\Application\Listing\Handler;

use App\Application\Listing\Command\AnswerEnquiry;
use App\Domain\Listing\Exception\EnquiryNotFound;
use App\Domain\Listing\Exception\InvalidEnquiryId;
use App\Domain\Listing\Port\EnquiryRepository;
use App\Domain\Listing\Port\ListingRepository;
use App\Domain\Listing\Port\Relay;
use App\Domain\Listing\ValueObject\EnquiryId;
use App\Domain\Listing\ValueObject\MessageText;
use App\Domain\Listing\ValueObject\SellerId;
use App\Domain\Shared\Port\Clock;

/**
 * Sends the seller's one answer to an enquiry (ADR-0030), with the seller's address as `Reply-To`
 * — the reveal the seller chose by answering (L-25). After this, muzbar is out of the conversation.
 */
final readonly class AnswerEnquiryHandler
{
    public function __construct(
        private EnquiryRepository $enquiries,
        private ListingRepository $listings,
        private Relay $relay,
        private Clock $clock,
    ) {
    }

    /**
     * @throws \App\Domain\Listing\Exception\InvalidMessageText
     * @throws EnquiryNotFound                                      (incl. a malformed id)
     * @throws \App\Domain\Listing\Exception\InvalidSellerId
     * @throws \App\Domain\Listing\Exception\NotTheSeller           (L-23)
     * @throws \App\Domain\Listing\Exception\EnquiryAlreadyAnswered (L-24)
     */
    public function __invoke(AnswerEnquiry $command): void
    {
        // `fromString()`, not `firstMessage()`: an answer is exempt from L-26 on purpose (plan D14) —
        // the seller is the abuse target, not the source, and a link to their shop or more photos is
        // the most useful thing an answer can hold. `SendEnquiryHandler` uses `firstMessage()`.
        $text = MessageText::fromString($command->text);
        $seller = SellerId::fromString($command->sellerId);

        $enquiry = $this->enquiries->get(self::enquiryId($command->enquiryId));
        $enquiry->answer($seller, $this->clock->now());
        $listing = $this->listings->get($enquiry->listingId());

        // Relay, THEN save (plan D6) — the opposite of `SendEnquiryHandler`, for the opposite reason.
        // A failure between the two leaves a queued answer with `answered_at` still NULL: the seller
        // may answer again and the buyer may get two answers (benign). The reverse would leave
        // `answered_at` set with no mail — L-24 then refuses every retry and the buyer never hears
        // back while the seller believes they answered (harmful). The same benign duplicate is the
        // accepted double-click race.
        // ponytail: upgrade to a conditional `UPDATE … WHERE answered_at IS NULL` + the enqueue in one
        // transaction (both are on the default connection — `doctrine://default`) if duplicates are
        // ever reported.
        $this->relay->forwardAnswer($enquiry, $listing->title(), $text);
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
