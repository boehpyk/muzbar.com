<?php

declare(strict_types=1);

namespace App\Domain\Notification\ValueObject;

/**
 * A listing that matched an alert, as the alert mail shows it: Notification's copy of Search's hit
 * (plan D3). `price` is the decimal string Listing's `Price` reads back, `currency` its ISO code.
 *
 * No validation — it is Search's read output, never input. **There is no seller field to fill**
 * (S-9): Search never selects `seller_id`, so nothing about the seller can reach the mail.
 */
final readonly class MatchedListing
{
    public function __construct(
        public ListingId $id,
        public string $title,
        public string $price,
        public string $currency,
    ) {
    }
}
