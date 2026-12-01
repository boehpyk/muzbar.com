<?php

declare(strict_types=1);

namespace App\Application\Listing\Command;

/**
 * The intent "send this answer to whoever sent that enquiry". `$sellerId` is who is answering (from
 * the authenticated user), checked against the enquiry's seller (L-23). `$text` is never stored.
 */
final readonly class AnswerEnquiry
{
    public function __construct(
        public string $enquiryId,
        public string $sellerId,
        public string $text,
    ) {
    }
}
