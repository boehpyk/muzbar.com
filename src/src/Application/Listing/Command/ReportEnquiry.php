<?php

declare(strict_types=1);

namespace App\Application\Listing\Command;

/**
 * The intent "this enquiry was spam". `$sellerId` is who is reporting (from the authenticated user),
 * checked against the enquiry's seller (L-27).
 */
final readonly class ReportEnquiry
{
    public function __construct(
        public string $enquiryId,
        public string $sellerId,
    ) {
    }
}
