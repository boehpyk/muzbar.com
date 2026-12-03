<?php

declare(strict_types=1);

namespace App\Infrastructure\Search\Integration;

use App\Domain\Notification\Port\SearchCriteria;
use App\Domain\Notification\ValueObject\AlertCriteria;
use App\Domain\Search\Exception\InvalidCategoryId;
use App\Domain\Search\Port\SearchPort;
use App\Domain\Search\ValueObject\CategoryId;
use App\Domain\Search\ValueObject\FacetedQuery;
use App\Domain\Search\ValueObject\FilterRequest;
use App\Infrastructure\Search\Http\BrowseParameters;

/**
 * Notification's `SearchCriteria` port (ADR-0033 d.4), with the policy's owner (ADR-0019 d.4):
 * **what Search keeps of an alert's criteria against today's schema** — resolved exactly as the
 * browse page resolves a URL: `BrowseParameters::fromArray()` → `FilterRequest::parse()` →
 * `SearchPort::facetSchemaFor()` → `FacetedQuery::resolve()` → `BrowseParameters::survivingOf()`.
 * No second definition of "what survives" exists; slice 14's matching takes the same path.
 *
 * One addition to the surviving query (plan D4): an `f` key with `[]` for each attribute the alert
 * names that is **still a facet** but whose every value was dropped, so `droppedFrom()` can tell
 * "the option went" from "the filter went" without a second schema read.
 *
 * Reads only, no lock, no transaction (ADR-0023 D6). An alert with no category costs no statement
 * (`facetSchemaFor(null, …)` is `FacetSchema::none()`); one with a category costs what the browse
 * page's schema read costs (≤ 2). An unknown category is `[]`.
 */
final readonly class SearchCriteriaForNotification implements SearchCriteria
{
    public function __construct(
        private SearchPort $search,
    ) {
    }

    public function keptOf(AlertCriteria $criteria): array
    {
        $stored = $criteria->toQuery();
        $params = BrowseParameters::fromArray($stored);

        try {
            $category = null === $params->category ? null : CategoryId::fromString($params->category);
        } catch (InvalidCategoryId) {
            return [];
        }

        $request = FilterRequest::parse($params->filters, $params->ranges, $params->price, $params->text);
        $schema = $this->search->facetSchemaFor($category, $request);

        if (null === $schema) {
            return [];
        }

        $kept = BrowseParameters::survivingOf(FacetedQuery::resolve($category, $request, $schema, 1));

        $facets = [];
        foreach ($schema->facets() as $facet) {
            $facets[$facet->attributeId()->toString()] = true;
        }

        foreach (array_keys($stored['f'] ?? []) as $attribute) {
            if (isset($facets[$attribute]) && !isset($kept['f'][$attribute])) {
                $kept['f'][$attribute] = [];
            }
        }

        return array_filter($kept, static fn (mixed $part): bool => null !== $part && [] !== $part);
    }
}
