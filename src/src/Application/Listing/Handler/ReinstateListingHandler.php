<?php

declare(strict_types=1);

namespace App\Application\Listing\Handler;

use App\Application\Listing\Command\ReinstateListing;
use App\Domain\Listing\Exception\InvalidListingId;
use App\Domain\Listing\Exception\ListingNotFound;
use App\Domain\Listing\Port\Categories;
use App\Domain\Listing\Port\ListingRepository;
use App\Domain\Listing\ValueObject\ListingId;

/**
 * A moderator undoes a take-down (L-38, ADR-0042): `TakenDown → Withdrawn`, never `Published` — the
 * seller decides whether to publish again (D3). The `TakeDownListingHandler` shape: inside
 * `holdSteady()`, persisted by the claim, never `save()` (D6). Anything not taken down is a no-op.
 */
final readonly class ReinstateListingHandler
{
    public function __construct(
        private ListingRepository $listings,
        private Categories $categories,
    ) {
    }

    /**
     * @return bool false = overtaken: the status changed between the load and the write, nothing written
     *
     * @throws ListingNotFound (incl. a malformed id)
     */
    public function __invoke(ReinstateListing $command): bool
    {
        return $this->categories->holdSteady(function () use ($command): bool {
            $listing = $this->listings->get(self::listingId($command->listingId));
            $from = $listing->status();

            if (!$listing->reinstate()) {
                return true;
            }

            return $this->listings->saveModeration($listing, $from);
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
