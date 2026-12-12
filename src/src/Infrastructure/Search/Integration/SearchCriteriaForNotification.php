<?php

declare(strict_types=1);

namespace App\Infrastructure\Search\Integration;

use App\Domain\Notification\Port\SearchCriteria;
use App\Domain\Notification\ValueObject\AlertCriteria;
use App\Domain\Notification\ValueObject\ListingId;
use App\Domain\Notification\ValueObject\MatchedListing;
use App\Domain\Search\Exception\InvalidCategoryId;
use App\Domain\Search\Port\SearchPort;
use App\Domain\Search\ValueObject\CategoryId;
use App\Domain\Search\ValueObject\FacetedQuery;
use App\Domain\Search\ValueObject\FacetSchema;
use App\Domain\Search\ValueObject\FilterRequest;
use App\Infrastructure\Search\Http\BrowseParameters;

/**
 * Notification's `SearchCriteria` port (ADR-0033 d.4), with the policy's owner (ADR-0019 d.4):
 * **what Search keeps of an alert's criteria against today's schema** — resolved exactly as the
 * browse page resolves a URL: `BrowseParameters::fromArray()` → `FilterRequest::parse()` →
 * `SearchPort::facetSchemaFor()` → `FacetedQuery::resolve()` → `BrowseParameters::survivingOf()`.
 * No second definition of "what survives" exists; `matching()` takes the same path (`resolve()`).
 *
 * One addition to the surviving query (plan D4): an `f` key with `[]` for each attribute the alert
 * names that is **still a facet** but whose every value was dropped, so `droppedFrom()` can tell
 * "the option went" from "the filter went" without a second schema read.
 *
 * Reads only, no lock, no transaction (ADR-0023 D6). An alert with no category costs no statement
 * (`facetSchemaFor(null, …)` is `FacetSchema::none()`); one with a category costs what the browse
 * page's schema read costs (≤ 2). An unknown category is `[]`.
 *
 * `matching()` (ADR-0034 d.3) resolves the same way, then asks `SearchPort::hit()` — S-20, one
 * listing, exact text — and copies the hit into Notification's `MatchedListing` (no seller field).
 */
final readonly class SearchCriteriaForNotification implements SearchCriteria
{
    public function __construct(
        private SearchPort $search,
    ) {
    }

    public function keptOf(AlertCriteria $criteria): array
    {
        $resolved = $this->resolve($criteria);

        if (null === $resolved) {
            return [];
        }

        [$query, $schema] = $resolved;
        $kept = BrowseParameters::survivingOf($query);

        $facets = [];
        foreach ($schema->facets() as $facet) {
            $facets[$facet->attributeId()->toString()] = true;
        }

        foreach (array_keys($criteria->toQuery()['f'] ?? []) as $attribute) {
            if (isset($facets[$attribute]) && !isset($kept['f'][$attribute])) {
                $kept['f'][$attribute] = [];
            }
        }

        return array_filter($kept, static fn (mixed $part): bool => null !== $part && [] !== $part);
    }

    // ponytail: a live alert's schema is resolved twice per run (keptOf, then matching). Return the
    // resolved query from one call, or memo the schema per category per run, if the match run ever
    // shows in the slow log (ADR-0034 d.3).
    public function matching(AlertCriteria $criteria, ListingId $listing): ?MatchedListing
    {
        $resolved = $this->resolve($criteria);
        $hit = null === $resolved ? null : $this->search->hit($resolved[0], $listing->toString());

        return null === $hit ? null : new MatchedListing(ListingId::fromString($hit->id()), $hit->title(), $hit->price(), $hit->currency());
    }

    /**
     * The browse page's path, the one definition both methods share: `BrowseParameters::fromArray()`
     * → `FilterRequest::parse()` → `SearchPort::facetSchemaFor()` → `FacetedQuery::resolve()`. `null`
     * for a malformed or unknown category.
     *
     * @return array{FacetedQuery, FacetSchema}|null
     */
    private function resolve(AlertCriteria $criteria): ?array
    {
        $params = BrowseParameters::fromArray($criteria->toQuery());

        try {
            $category = null === $params->category ? null : CategoryId::fromString($params->category);
        } catch (InvalidCategoryId) {
            return null;
        }

        $request = FilterRequest::parse($params->filters, $params->ranges, $params->price, $params->text, $params->near);
        $schema = $this->search->facetSchemaFor($category, $request);

        return null === $schema ? null : [FacetedQuery::resolve($category, $request, $schema, 1), $schema];
    }
}
