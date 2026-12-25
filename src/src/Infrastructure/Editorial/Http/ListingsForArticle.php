<?php

declare(strict_types=1);

namespace App\Infrastructure\Editorial\Http;

use App\Domain\Editorial\ValueObject\MatchKey;
use App\Domain\Editorial\ValueObject\Subjects;
use App\Infrastructure\Catalog\Persistence\Doctrine\DbalAttributeSchema;
use App\Infrastructure\Editorial\Persistence\Doctrine\DbalGear;
use App\Infrastructure\Listing\Persistence\Doctrine\DbalSellerDrafts;

/**
 * The live listings an article page shows (G-9, ADR-0045): those of any of its models or, when there
 * are none, those of any of its brands. Matched by name on this read; nothing is stored. Three
 * statements at most, each in the read model of the context that owns the tables, and none for an
 * article without subjects.
 *
 * Names are folded here, in PHP: neither Catalog's `label_key` nor a listing's raw Model text is a
 * match key, and a second fold in SQL would drift from `MatchKey`.
 *
 * ponytail: reads every Brand option (about 800) and every live listing of the article's brands to
 * show six. Cache the folded options, or select the distinct Model texts first, once it measures slow.
 */
final readonly class ListingsForArticle
{
    private const int LIMIT = 6;

    public function __construct(
        private DbalGear $gear,
        private DbalAttributeSchema $schema,
        private DbalSellerDrafts $listings,
    ) {
    }

    /** @return list<array{id: string, title: string, price: string, currency: string}> newest first */
    public function __invoke(Subjects $subjects): array
    {
        $brands = [];
        $models = [];
        foreach ($this->gear->subjectsOf($subjects) as $row) {
            if (null === $row['modelKey']) {
                $brands[$row['brandKey']] = true;
            } else {
                $models[$row['brandKey']][$row['modelKey']] = true;
            }
        }

        if ([] === $brands && [] === $models) {
            return [];
        }

        $attributes = $this->schema->gearAttributes();
        $brandAttributes = [];
        $keyOfOption = [];
        foreach ($attributes['brandOptions'] as $option) {
            $key = MatchKey::of($option['label'])?->toString();
            // Archived options too: a listing that holds one still shows it (ADR-0022).
            if (null !== $key && (isset($brands[$key]) || isset($models[$key]))) {
                $brandAttributes[$option['attributeId']] = $option['attributeId'];
                $keyOfOption[$option['id']] = $key;
            }
        }

        $ofModel = [];
        $ofBrand = [];
        // Keyed by listing: one with a dormant second Model value comes back twice.
        foreach ($this->listings->liveWithBrand(array_values($brandAttributes), array_keys($keyOfOption), $attributes['modelAttributes']) as $row) {
            $brand = $keyOfOption[$row['optionId']];
            $model = null === $row['model'] ? null : MatchKey::of($row['model'])?->toString();
            $listing = ['id' => $row['id'], 'title' => $row['title'], 'price' => $row['price'], 'currency' => $row['currency']];

            if (null !== $model && isset($models[$brand][$model])) {
                $ofModel[$row['id']] = $listing;
            }
            if (isset($brands[$brand])) {
                $ofBrand[$row['id']] = $listing;
            }
        }

        return \array_slice(array_values([] === $ofModel ? $ofBrand : $ofModel), 0, self::LIMIT);
    }
}
