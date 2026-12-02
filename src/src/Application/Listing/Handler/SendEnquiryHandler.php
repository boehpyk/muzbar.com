<?php

declare(strict_types=1);

namespace App\Application\Listing\Handler;

use App\Application\Listing\Command\SendEnquiry;
use App\Domain\Listing\Exception\InvalidListingId;
use App\Domain\Listing\Exception\ListingNotFound;
use App\Domain\Listing\Port\EnquiryRepository;
use App\Domain\Listing\Port\ListingRepository;
use App\Domain\Listing\Port\Relay;
use App\Domain\Listing\ValueObject\BuyerId;
use App\Domain\Listing\ValueObject\ListingId;
use App\Domain\Listing\ValueObject\MessageText;
use App\Domain\Shared\Port\Clock;

/**
 * Sends a member's first message to a listing's seller (ADR-0030). The listing decides whether it
 * may be enquired about (L-21, L-22); the relay delivers it without revealing the buyer (L-25).
 * No event (plan D5): the mail is the use case.
 */
final readonly class SendEnquiryHandler
{
    public function __construct(
        private ListingRepository $listings,
        private EnquiryRepository $enquiries,
        private Relay $relay,
        private Clock $clock,
    ) {
    }

    /**
     * @throws \App\Domain\Listing\Exception\InvalidMessageText           (incl. L-26)
     * @throws ListingNotFound                                            (incl. a malformed id)
     * @throws \App\Domain\Listing\Exception\InvalidBuyerId
     * @throws \App\Domain\Listing\Exception\ListingNotPublished          (L-21)
     * @throws \App\Domain\Listing\Exception\CannotEnquireAboutOwnListing (L-22)
     */
    public function __invoke(SendEnquiry $command): void
    {
        // `firstMessage()`, not `fromString()`: an enquiry is a first message, so L-26 (no links)
        // applies. The answer handler uses `fromString()` on purpose — spam flows buyer → seller
        // (plan D14); never "align" the two. Parsed first, so a refused text loads no listing.
        $text = MessageText::firstMessage($command->text);
        $buyer = BuyerId::fromString($command->buyerId);

        // Deliberately NOT inside `Categories::holdSteady()`: this reads a `Listing` and writes an
        // `Enquiry`, never a `Listing` (plan D10). A withdrawal racing this request is harmless —
        // the enquiry was about a listing that was public when it was read. A listing that expires
        // racing this request is the same harmless case (L-21 amended, ADR-0031).
        $listing = $this->listings->get(self::listingId($command->listingId));
        $enquiry = $listing->enquire($this->enquiries->nextIdentity(), $buyer, $this->clock->now());

        // Save, THEN relay (plan D6). A failure between the two leaves an enquiry no mail points at —
        // inert: the seller never learns of it, the buyer sees an error and retries. The reverse would
        // mail the seller a link to an enquiry that does not exist. `AnswerEnquiryHandler` does the
        // opposite (relay, then save), for the opposite reason — do not "align" them.
        $this->enquiries->save($enquiry);
        $this->relay->forwardEnquiry($enquiry, $listing->title(), $text);
    }

    /** A malformed listing id is a listing that does not exist (a tampered URL). */
    private static function listingId(string $value): ListingId
    {
        try {
            return ListingId::fromString($value);
        } catch (InvalidListingId $e) {
            throw ListingNotFound::withMalformedId($value, $e);
        }
    }
}
