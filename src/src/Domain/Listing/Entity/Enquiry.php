<?php

declare(strict_types=1);

namespace App\Domain\Listing\Entity;

use App\Domain\Listing\Exception\EnquiryAlreadyAnswered;
use App\Domain\Listing\Exception\NotTheSeller;
use App\Domain\Listing\ValueObject\BuyerId;
use App\Domain\Listing\ValueObject\EnquiryId;
use App\Domain\Listing\ValueObject\ListingId;
use App\Domain\Listing\ValueObject\SellerId;

/**
 * A signed-in member's first message to the seller of a published listing, relayed by muzbar
 * (ADR-0030). It refers to the listing, its seller and its buyer **by id** (ADR-0009 decision 4).
 *
 * It **holds no text and no address** (plan D2): the message goes from the command to the `Relay`
 * port and nowhere else, and the addresses exist only inside the relay's adapter. What is stored is
 * who asked whom about what, and when.
 *
 * THE RULES (the Listing series continues after L-20):
 * - L-21, an enquiry is sent only about a **published** listing — decided by the listing, in
 *   `Listing::enquire()`, at send. An enquiry outlives a later withdrawal ("sorry, sold").
 * - L-22, a member cannot enquire about their own listing — `Listing::enquire()` again.
 * - L-23, only the enquiry's seller may answer it — `answer()`.
 * - L-24, an enquiry is answered at most once — `answer()`.
 * - L-25, the relay reveals an address only by answering: the enquiry mail carries no address, name
 *   or id of the buyer and no `Reply-To`; the answer mail carries the seller's address as `Reply-To`;
 *   muzbar never sends the buyer's address to anyone. **Kept by the `Relay` adapter**, because
 *   headers are where it lives; stated here so nobody "simplifies" the adapter.
 * - L-26, a first message contains no link — kept by `MessageText::firstMessage()`. An answer is
 *   exempt (`MessageText::fromString()`), on purpose.
 * - L-27, only the enquiry's seller may report it as spam — `report()`.
 * - L-28, an enquiry is reported at most once; a repeat changes nothing and is not an error.
 *   Reporting and answering are independent, and a report triggers nothing.
 *
 * TWO WRITES, TWO ORDERS (plan D6, ADR-0009). Sending saves the enquiry **then** relays (a saved
 * enquiry no mail points at is inert); answering relays **then** saves (a saved answer with no mail
 * would make L-24 refuse every retry while the buyer never hears back). Each handler names the other.
 *
 * Built only by `Listing::enquire()`, the parent that decides L-21/L-22 (the `Attribute::newOption()`
 * shape, ADR-0017). No events (plan D5): the mail *is* the use case, not a consequence of one.
 *
 * Properties are plain `private`, not `readonly` (ADR-0007): Doctrine hydrates them.
 */
final class Enquiry
{
    private ?\DateTimeImmutable $answeredAt = null;

    private ?\DateTimeImmutable $reportedAt = null;

    private function __construct(
        private EnquiryId $id,
        private ListingId $listingId,
        private SellerId $sellerId,
        private BuyerId $buyerId,
        private \DateTimeImmutable $sentAt,
    ) {
    }

    /**
     * @internal call `Listing::enquire()`, which decides L-21 and L-22. Public only because PHP has
     *           no package visibility — a convention, not an enforcement (ADR-0017, Consequences).
     */
    public static function open(EnquiryId $id, ListingId $listingId, SellerId $sellerId, BuyerId $buyerId, \DateTimeImmutable $sentAt): self
    {
        return new self($id, $listingId, $sellerId, $buyerId, $sentAt);
    }

    /**
     * Order: L-23 → L-24 → assign, so a refused answer mutates nothing.
     *
     * @param \DateTimeImmutable $at the `Clock` port's now (whole seconds, ADR-0007)
     *
     * @throws NotTheSeller           L-23
     * @throws EnquiryAlreadyAnswered L-24
     */
    public function answer(SellerId $by, \DateTimeImmutable $at): void
    {
        if (!$this->sellerId->equals($by)) {
            throw NotTheSeller::cannotAnswer($this->id);
        }

        if ($this->isAnswered()) {
            throw EnquiryAlreadyAnswered::for($this->id);
        }

        $this->answeredAt = $at;
    }

    /**
     * The seller's record that this enquiry was spam (plan D15) — a fact, not a verdict: no event, no
     * mail, no block. Not blocked by an answer, and does not block one. On a reported enquiry a
     * no-op that **keeps the first instant** (L-28: a double-click is not an error).
     *
     * Order: L-27 → L-28 → assign.
     *
     * @param \DateTimeImmutable $at the `Clock` port's now (whole seconds, ADR-0007)
     *
     * @throws NotTheSeller L-27
     */
    public function report(SellerId $by, \DateTimeImmutable $at): void
    {
        if (!$this->sellerId->equals($by)) {
            throw NotTheSeller::cannotReport($this->id);
        }

        if (null !== $this->reportedAt) {
            return;
        }

        $this->reportedAt = $at;
    }

    public function id(): EnquiryId
    {
        return $this->id;
    }

    public function listingId(): ListingId
    {
        return $this->listingId;
    }

    public function sellerId(): SellerId
    {
        return $this->sellerId;
    }

    public function buyerId(): BuyerId
    {
        return $this->buyerId;
    }

    public function sentAt(): \DateTimeImmutable
    {
        return $this->sentAt;
    }

    /** Null until the seller answers (L-24: set once). */
    public function answeredAt(): ?\DateTimeImmutable
    {
        return $this->answeredAt;
    }

    public function isAnswered(): bool
    {
        return null !== $this->answeredAt;
    }

    /** Null until the seller reports it as spam (L-28: set once). */
    public function reportedAt(): ?\DateTimeImmutable
    {
        return $this->reportedAt;
    }
}
