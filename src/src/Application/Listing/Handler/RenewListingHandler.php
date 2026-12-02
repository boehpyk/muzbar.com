<?php

declare(strict_types=1);

namespace App\Application\Listing\Handler;

use App\Application\Listing\Command\RenewListing;
use App\Domain\Listing\Exception\InvalidListingId;
use App\Domain\Listing\Exception\ListingNotFound;
use App\Domain\Listing\Port\Categories;
use App\Domain\Listing\Port\ListingRepository;
use App\Domain\Listing\ValueObject\ListingId;
use App\Domain\Listing\ValueObject\SellerId;
use App\Domain\Shared\Port\Clock;

/**
 * Renews a published listing, live or expired (L-31, plan D11). Renewing an expired listing makes it
 * public again, so it has publish's shape: the category status and schema are read inside
 * `holdSteady()`, which keeps them true until commit (ADR-0019 decision 5, ADR-0020 decision 3).
 * A double submit is two harmless renews — no handler branch. No event (plan D8).
 */
final readonly class RenewListingHandler
{
    public function __construct(
        private ListingRepository $listings,
        private Categories $categories,
        private Clock $clock,
    ) {
    }

    /**
     * @throws ListingNotFound                                     (incl. a malformed id)
     * @throws \App\Domain\Listing\Exception\InvalidSellerId
     * @throws \App\Domain\Listing\Exception\NotTheSeller          (L-6)
     * @throws \App\Domain\Listing\Exception\ListingNotPublished   (L-31)
     * @throws \App\Domain\Listing\Exception\UnknownCategory       (L-2)
     * @throws \App\Domain\Listing\Exception\CategoryIsNotALeaf    (L-2)
     * @throws \App\Domain\Listing\Exception\InvalidAttributeValue (L-9)
     * @throws \App\Domain\Listing\Exception\ListingIncomplete     (L-13)
     */
    public function __invoke(RenewListing $command): void
    {
        // Nothing to dispatch. If item 14 adds `ListingRenewed`, return `releaseEvents()` from this
        // closure and dispatch after `holdSteady()` returns — `ReviseListingHandler`'s shape.
        $this->categories->holdSteady(function () use ($command): void {
            $listing = $this->listings->get(self::listingId($command->listingId));
            $status = $this->categories->statusOf($listing->categoryId());
            $schema = $this->categories->schemaOf($listing->categoryId());

            $listing->renew(SellerId::fromString($command->sellerId), $status, $schema, $this->clock->now());
            $this->listings->save($listing);
        });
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
