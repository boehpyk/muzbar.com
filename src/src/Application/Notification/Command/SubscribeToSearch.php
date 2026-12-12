<?php

declare(strict_types=1);

namespace App\Application\Notification\Command;

/**
 * The intent "tell me when a listing matching this search is published". `$subscriberId` comes from
 * the session only, never the request body. The criteria are the browse URL's surviving parameters
 * in `BrowseListings`' shapes, without a page (an alert has none). No defaults: a caller says what
 * the search is.
 */
final readonly class SubscribeToSearch
{
    /**
     * @param array<array-key, mixed> $filters `f`: attribute id => values
     * @param array<array-key, mixed> $ranges  `r`: attribute id => `{min, max}`
     * @param array<array-key, mixed> $price   `price`: `{currency, min, max}`
     * @param array<array-key, mixed> $near    `near`: `{lat, lng, km}`; `[]` for none
     */
    public function __construct(
        public string $subscriberId,
        public ?string $category,
        public array $filters,
        public array $ranges,
        public array $price,
        public ?string $text,
        public array $near,
    ) {
    }
}
