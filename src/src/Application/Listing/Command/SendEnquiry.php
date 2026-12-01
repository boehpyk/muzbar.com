<?php

declare(strict_types=1);

namespace App\Application\Listing\Command;

/**
 * The intent "send this message to the seller of that listing". `$buyerId` is who is asking (from
 * the authenticated user, never a request parameter). `$text` is never stored (ADR-0030).
 */
final readonly class SendEnquiry
{
    public function __construct(
        public string $listingId,
        public string $buyerId,
        public string $text,
    ) {
    }
}
