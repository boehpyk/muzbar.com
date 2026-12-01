<?php

declare(strict_types=1);

namespace App\Domain\Listing\Port;

use App\Domain\Listing\Entity\Enquiry;
use App\Domain\Listing\ValueObject\ListingTitle;
use App\Domain\Listing\ValueObject\MessageText;

/**
 * muzbar forwarding an enquiry or an answer by email (ADR-0030). A port that **delivers**, not one
 * that returns addresses (plan D4): Listing needs "tell the seller this", and the addresses stay in
 * the adapter, which lives with their owner (Identity) and holds them for one method call.
 *
 * L-25 — the relay reveals an address only by answering — is kept **here**, by the adapter, because
 * headers are where it lives:
 * - the enquiry mail carries no address, name or id of the buyer, and no `Reply-To`;
 * - the answer mail carries the seller's address as `Reply-To`, the reveal the seller chose;
 * - muzbar never sends the buyer's address to anyone.
 *
 * The text goes into the mail body only, and nowhere else — never a log line (plan D2, D12).
 */
interface Relay
{
    /** To the enquiry's seller. Carries no address, name or id of the buyer, and no Reply-To (L-25). */
    public function forwardEnquiry(Enquiry $enquiry, ListingTitle $title, MessageText $text): void;

    /** To the enquiry's buyer, Reply-To the seller's address — the reveal the seller chose (L-25). */
    public function forwardAnswer(Enquiry $enquiry, ListingTitle $title, MessageText $text): void;
}
