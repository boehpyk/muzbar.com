<?php

declare(strict_types=1);

namespace App\Domain\Notification\Port;

use App\Domain\Notification\ValueObject\AlertCriteria;
use App\Domain\Notification\ValueObject\ListingId;
use App\Domain\Notification\ValueObject\MatchedListing;

/**
 * Notification's need of Search, in Notification's words (ADR-0019, ADR-0033 d.4): **what Search
 * keeps of these criteria against today's schema.** The adapter lives with the policy's owner, in
 * `Infrastructure/Search/Integration`, and resolves the criteria exactly as the browse page does.
 *
 * Reads only, no lock (ADR-0023 D6). Hand the answer to `AlertCriteria::droppedFrom()` — the one
 * definition of dormant (N-8); never decide dormancy from anything else.
 */
interface SearchCriteria
{
    /**
     * The surviving query, in `AlertCriteria::toQuery()` shape (bounds may be ints), **plus** an `f`
     * key with `[]` for each attribute Search still offers but whose every value it dropped. An
     * unknown category is `[]`.
     *
     * @return array<string, mixed>
     */
    public function keptOf(AlertCriteria $criteria): array;

    /**
     * Whether `$listing` is in the criteria's result set **today** — Search's one matching fragment,
     * published and live, the exact text match only (S-20) — and what a results page shows for it.
     * `null` for no match, and for an unknown category.
     *
     * **Call only for an alert that is not dormant** (N-9): on a dormant alert this answers for the
     * broader, *surviving* query. Decide dormancy first, with `keptOf()` and `droppedFrom()`.
     */
    public function matching(AlertCriteria $criteria, ListingId $listing): ?MatchedListing;
}
