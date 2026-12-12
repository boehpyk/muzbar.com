<?php

declare(strict_types=1);

namespace App\Domain\Notification\ValueObject;

use App\Domain\Notification\Exception\InvalidAlertCriteria;

/**
 * What a member asked to be told about: the browse URL's **surviving parameters** (ADR-0033 d.2) —
 * `category`, `f`, `r`, `price`, `q`, `near`, typed and canonical. No page (an alert has no page) and no kind
 * (which attribute is a choice is Search's fact, not Notification's).
 *
 * ```
 * category: ?uuid
 * f:        { <attribute uuid>: [ <option uuid> | "yes" | "no", … ] }   sorted keys, sorted unique values
 * r:        { <attribute uuid>: { min?: "<int>", max?: "<int>" } }     sorted keys, min ≤ max
 * price:    ?{ currency: "<AAA>", min?: "<whole units>", max?: "…" }   min ≤ max
 * q:        ?string                                                     1–100 chars, no \p{Cc}, UTF-8
 * near:     ?{ lat: "<-?d{1,3}.dd>", lng: "…", km: "<int>" }           all three or none (N-12)
 * ```
 *
 * `near` is **last** and absent when absent, so every criteria without it has the `toQuery()` — and
 * the `key()` — it had before `near` existed (no `criteria_key` backfill). Shape only: whether the
 * centre is in range or the radius allowed is Search's fact (a forged one makes the alert dormant).
 *
 * - **N-2 — well-formed and canonical, or refused.** Ids lower-cased, keys sorted, values sorted and
 *   de-duplicated, bounds in their shortest digit form, blank bounds absent, every scalar a string.
 *   So `toQuery()` is the one stored form (jsonb) and `fromQuery()` the one parser, for the POST and
 *   for hydration alike, and `key()` identifies "the same search" (N-4's dedupe key — not a secret;
 *   `label_key`'s precedent, ADR-0017).
 * - **N-3 — never empty.**
 * - **Ids are validated strings, not id value objects**: references inside a value, never passed
 *   around alone. ponytail: promote them to VOs if Notification ever handles an attribute id outside
 *   the criteria.
 * - **Search's facts are not checked here** — that the currency is on Search's allow-list, that the
 *   category exists, that an option belongs to its attribute, that a value's kind fits. Checking them
 *   would be a second definition; a criterion that fails them makes its alert dormant (N-8,
 *   {@see self::droppedFrom()}).
 * - The caps mirror `FilterRequest::MAX_ATTRIBUTES` / `MAX_VALUES` and `SearchTerms::MAX_LENGTH`
 *   (`AlertCriteriaMirrorTest`): a drift would make an honest alert born dormant.
 */
final readonly class AlertCriteria
{
    public const int MAX_ATTRIBUTES = 20;
    public const int MAX_VALUES = 50;
    public const int MAX_TEXT_LENGTH = 100;

    /** Applied after `strtolower()`, so lower-case only. `D`: a bare `$` would accept `"<uuid>\n"`. */
    private const string UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';

    /** Search's own bound formats (`FilterRequest::bound()` / `priceFilter()`); no `u`, so ASCII digits only. */
    private const string RANGE_BOUND = '/^-?[0-9]{1,18}$/D';
    private const string PRICE_BOUND = '/^[0-9]{1,7}$/D';
    private const string CURRENCY = '/^[A-Z]{3}$/D';

    /** N-12: Search's surviving centre is a grid point printed with two decimals; `km` is digits. */
    private const string COORDINATE = '/^-?[0-9]{1,3}(?:\.[0-9]{1,2})?$/D';
    private const string RADIUS = '/^[0-9]{1,4}$/D';

    /**
     * @param array<string, list<string>>                              $filters each with at least one value
     * @param array<string, array{min?: string, max?: string}>         $ranges  each with at least one bound
     * @param array{currency: string, min?: string, max?: string}|null $price
     * @param array{lat: string, lng: string, km: string}|null         $near
     */
    private function __construct(
        private ?string $category,
        private array $filters,
        private array $ranges,
        private ?array $price,
        private ?string $text,
        private ?array $near,
    ) {
    }

    /**
     * Parses the surviving query's shapes — as `BrowseParameters` reads them from a POST body, or as
     * `toQuery()` stored them.
     *
     * Refuses, never drops (ADR-0033 d.3). This is the opposite of `FilterRequest::parse()` on
     * purpose: Search drops what it cannot use, because a hostile URL then costs one page view a
     * slightly broader result; here a dropped criterion would broaden **every future mail** of the
     * alert. Honest input — the surviving query the page showed — never trips a refusal.
     *
     * @param array<array-key, mixed> $f     attribute id => list of values (option ids, `yes`, `no`)
     * @param array<array-key, mixed> $r     attribute id => `{min?, max?}`; a blank (`''`/null) bound is absent
     * @param array<array-key, mixed> $price `{currency?, min?, max?}`; absent with no currency and no bound
     * @param array<array-key, mixed> $near  `{lat, lng, km}`; absent when every part is absent or blank. No
     *                                       default: a caller that forgets it would save a broader alert
     *
     * @throws InvalidAlertCriteria on anything malformed, and on empty criteria (N-2, N-3)
     */
    public static function fromQuery(?string $category, array $f, array $r, array $price, ?string $q, array $near): self
    {
        if (null !== $category) {
            $category = self::id($category) ?? throw InvalidAlertCriteria::refused();
        }

        $filters = [];
        foreach ($f as $key => $values) {
            $attribute = self::id($key);

            if (null === $attribute || !\is_array($values) || [] === $values) {
                throw InvalidAlertCriteria::refused();
            }

            foreach ($values as $value) {
                $filters[$attribute][] = self::value($value) ?? throw InvalidAlertCriteria::refused();
            }
        }
        $filters = self::sortedSets($filters);

        $ranges = [];
        foreach ($r as $key => $bounds) {
            $attribute = self::id($key);
            $range = \is_array($bounds) ? self::bounds($bounds, [], self::RANGE_BOUND) : null;

            // Two keys naming one attribute (hex case) would be two ranges: Search keeps the first,
            // which is a drop — so refuse. One attribute in both `f` and `r` is a kind mismatch.
            if (null === $attribute || null === $range || [] === $range || isset($ranges[$attribute]) || isset($filters[$attribute])) {
                throw InvalidAlertCriteria::refused();
            }

            $ranges[$attribute] = $range;
        }
        ksort($ranges, \SORT_STRING);

        if (\count($filters) + \count($ranges) > self::MAX_ATTRIBUTES) {
            throw InvalidAlertCriteria::refused();
        }

        foreach ($filters as $values) {
            if (\count($values) > self::MAX_VALUES) {
                throw InvalidAlertCriteria::refused();
            }
        }

        $priceFilter = self::price($price);

        if (null !== $q && !self::isText($q)) {
            throw InvalidAlertCriteria::refused();
        }

        $nearFilter = self::near($near);

        if (null === $category && [] === $filters && [] === $ranges && null === $priceFilter && null === $q && null === $nearFilter) {
            throw InvalidAlertCriteria::refused();
        }

        return new self($category, $filters, $ranges, $priceFilter, $q, $nearFilter);
    }

    /**
     * The canonical surviving parameters — what is stored, what `path('app_browse', …)` takes for
     * "View search", and what `key()` hashes. Absent parts are absent keys.
     *
     * @return array{category?: string, f?: array<string, list<string>>, r?: array<string, array{min?: string, max?: string}>, price?: array{currency: string, min?: string, max?: string}, q?: string, near?: array{lat: string, lng: string, km: string}}
     */
    public function toQuery(): array
    {
        $query = [];

        if (null !== $this->category) {
            $query['category'] = $this->category;
        }
        if ([] !== $this->filters) {
            $query['f'] = $this->filters;
        }
        if ([] !== $this->ranges) {
            $query['r'] = $this->ranges;
        }
        if (null !== $this->price) {
            $query['price'] = $this->price;
        }
        if (null !== $this->text) {
            $query['q'] = $this->text;
        }
        // Last, and only when present: everything before it — and so every older key() — stays put.
        if (null !== $this->near) {
            $query['near'] = $this->near;
        }

        return $query;
    }

    /** N-4's dedupe key: 64 lower-case hex characters, equal exactly when the criteria are equal. */
    public function key(): string
    {
        return hash('sha256', json_encode($this->toQuery(), \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR));
    }

    public function equals(self $other): bool
    {
        return $this->toQuery() === $other->toQuery();
    }

    /**
     * What Search no longer keeps of these criteria (N-8): **the one definition of dormant** — an
     * alert is dormant exactly when `[] !== $criteria->droppedFrom($searchCriteria->keptOf($criteria))`.
     * `/alerts` shows it as "Paused"; slice 14 matches it to nothing. Never stored: restoring an
     * option or undoing a move un-pauses the alert with no code.
     *
     * `$kept` is Search's surviving query for these criteria (`SearchCriteria::keptOf()`), **plus** an
     * `f` key with `[]` for an attribute Search still offers but whose every value it dropped — so
     * "the option went" and "the filter went" are told apart. It is canonicalised here (ids
     * lower-cased, ints stringified, order ignored) without `fromQuery()`'s refusals: it may be empty
     * or partial, and this never throws.
     *
     * - a dropped category is reported **alone** — nothing else of the search means anything then;
     * - an attribute whose key Search dropped, or whose range it changed, is one `attribute` entry;
     * - an option Search dropped from a kept attribute is an `option` entry, its id the option's;
     *   a dropped `yes`/`no` is reported as its attribute;
     * - a price Search dropped or changed is one `price` entry, its id the currency;
     * - text Search reshaped or dropped is one `text` entry, id null;
     * - a near filter Search dropped or changed is one `near` entry, id null.
     *
     * Order: category, attributes and options in canonical (sorted id) order, price, text, near.
     *
     * @param array<array-key, mixed> $kept
     *
     * @return list<array{kind: 'category'|'attribute'|'option'|'price'|'text'|'near', id: ?string}>
     */
    public function droppedFrom(array $kept): array
    {
        if (null !== $this->category && $this->category !== self::id($kept['category'] ?? null)) {
            return [['kind' => 'category', 'id' => $this->category]];
        }

        $keptFilters = self::keptSets($kept['f'] ?? null);
        $keptRanges = self::keptRanges($kept['r'] ?? null);

        $attributes = array_keys($this->filters + $this->ranges);
        sort($attributes, \SORT_STRING);

        $dropped = [];
        foreach ($attributes as $attribute) {
            if (isset($this->ranges[$attribute])) {
                if (($keptRanges[$attribute] ?? null) !== $this->ranges[$attribute]) {
                    $dropped[] = ['kind' => 'attribute', 'id' => $attribute];
                }
                continue;
            }

            if (!isset($keptFilters[$attribute])) {
                $dropped[] = ['kind' => 'attribute', 'id' => $attribute];
                continue;
            }

            $lost = array_values(array_diff($this->filters[$attribute], $keptFilters[$attribute]));

            if ([] !== array_intersect($lost, ['yes', 'no'])) {
                $dropped[] = ['kind' => 'attribute', 'id' => $attribute];
                continue;
            }

            foreach ($lost as $option) {
                $dropped[] = ['kind' => 'option', 'id' => $option];
            }
        }

        if (null !== $this->price && self::keptPrice($kept['price'] ?? null) !== $this->price) {
            $dropped[] = ['kind' => 'price', 'id' => $this->price['currency']];
        }

        if (null !== $this->text && ($kept['q'] ?? null) !== $this->text) {
            $dropped[] = ['kind' => 'text', 'id' => null];
        }

        if (null !== $this->near && self::keptNear($kept['near'] ?? null) !== $this->near) {
            $dropped[] = ['kind' => 'near', 'id' => null];
        }

        return $dropped;
    }

    /** A lower-cased UUID, or null. Takes `array-key` because PHP turns a numeric string key into an int. */
    private static function id(mixed $raw): ?string
    {
        if (!\is_string($raw)) {
            return null;
        }

        $id = strtolower($raw);

        return 1 === preg_match(self::UUID, $id) ? $id : null;
    }

    /**
     * `droppedFrom()`'s tolerant reading of a kept `f`: lower-cased keys (merged), the values that
     * parse, sorted and unique. A key with `[]` stays — it means "attribute kept, values dropped".
     *
     * @return array<string, list<string>>
     */
    private static function keptSets(mixed $raw): array
    {
        $sets = [];

        foreach (\is_array($raw) ? $raw : [] as $key => $values) {
            $attribute = self::id($key);

            if (null === $attribute) {
                continue;
            }

            $sets[$attribute] ??= [];
            foreach (\is_array($values) ? $values : [] as $value) {
                $parsed = self::value($value);
                if (null !== $parsed) {
                    $sets[$attribute][] = $parsed;
                }
            }
        }

        return self::sortedSets($sets);
    }

    /**
     * `droppedFrom()`'s tolerant reading of a kept `r`, in the canonical bounds form.
     *
     * @return array<string, array{min?: string, max?: string}>
     */
    private static function keptRanges(mixed $raw): array
    {
        $ranges = [];

        foreach (\is_array($raw) ? $raw : [] as $key => $bounds) {
            $attribute = self::id($key);
            $range = \is_array($bounds) ? self::bounds($bounds, [], self::RANGE_BOUND) : null;

            if (null !== $attribute && null !== $range) {
                $ranges[$attribute] ??= $range;
            }
        }

        return $ranges;
    }

    /**
     * `droppedFrom()`'s tolerant reading of a kept `price`, in the canonical form — null when absent
     * or unreadable.
     *
     * @return array{currency: string, min?: string, max?: string}|null
     */
    private static function keptPrice(mixed $raw): ?array
    {
        if (!\is_array($raw) || !\is_string($raw['currency'] ?? null)) {
            return null;
        }

        $bounds = self::bounds($raw, ['currency'], self::PRICE_BOUND);

        return null === $bounds ? null : ['currency' => $raw['currency'], ...$bounds];
    }

    /**
     * `droppedFrom()`'s tolerant reading of a kept `near`, in the canonical form — null when absent or
     * unreadable. Never throws.
     *
     * @return array{lat: string, lng: string, km: string}|null
     */
    private static function keptNear(mixed $raw): ?array
    {
        try {
            return \is_array($raw) ? self::near($raw) : null;
        } catch (InvalidAlertCriteria) {
            return null;
        }
    }

    /** An option id (lower-cased) or exactly `yes`/`no` — `YES`, `true`, `" yes"` are not values. */
    private static function value(mixed $raw): ?string
    {
        return 'yes' === $raw || 'no' === $raw ? $raw : self::id($raw);
    }

    /**
     * Sorted keys, sorted unique values.
     *
     * @param array<string, list<string>> $sets
     *
     * @return array<string, list<string>>
     */
    private static function sortedSets(array $sets): array
    {
        foreach ($sets as $key => $values) {
            $values = array_values(array_unique($values));
            sort($values, \SORT_STRING);
            $sets[$key] = $values;
        }
        ksort($sets, \SORT_STRING);

        return $sets;
    }

    /**
     * `min`/`max` (plus any `$extra` keys, which the caller reads) in canonical form: blank is absent,
     * a bound is its shortest digit string, min ≤ max. Null when malformed: an unknown key, a bound
     * off `$pattern`, an inverted pair. An int bound is accepted and stringified (Search's surviving
     * query carries ints).
     *
     * @param array<array-key, mixed> $raw
     * @param list<string>            $extra
     *
     * @return array{min?: string, max?: string}|null
     */
    private static function bounds(array $raw, array $extra, string $pattern): ?array
    {
        $bounds = [];

        foreach ($raw as $key => $value) {
            if (\in_array($key, $extra, true)) {
                continue;
            }
            if ('min' !== $key && 'max' !== $key) {
                return null;
            }
            if (null === $value || '' === $value) {
                continue;
            }
            if (\is_int($value)) {
                $value = (string) $value;
            }
            if (!\is_string($value) || 1 !== preg_match($pattern, $value)) {
                return null;
            }

            $bounds[$key] = (string) (int) $value;
        }

        if (isset($bounds['min'], $bounds['max']) && (int) $bounds['min'] > (int) $bounds['max']) {
            return null;
        }

        $canonical = []; // key order: min, then max
        foreach (['min', 'max'] as $key) {
            if (isset($bounds[$key])) {
                $canonical[$key] = $bounds[$key];
            }
        }

        return $canonical;
    }

    /**
     * Absent when there is no currency (null) and no bound (the shape `BrowseParameters` gives for no
     * price). A bound without a currency, and a currency that is not three upper-case letters (`''`
     * included), are refused — Search would drop the whole price filter (Q1b), broadening the alert.
     *
     * @param array<array-key, mixed> $raw
     *
     * @return array{currency: string, min?: string, max?: string}|null
     */
    private static function price(array $raw): ?array
    {
        $currency = $raw['currency'] ?? null;
        $bounds = self::bounds($raw, ['currency'], self::PRICE_BOUND) ?? throw InvalidAlertCriteria::refused();

        if (null === $currency && [] === $bounds) {
            return null;
        }

        if (!\is_string($currency) || 1 !== preg_match(self::CURRENCY, $currency)) {
            throw InvalidAlertCriteria::refused();
        }

        return ['currency' => $currency, ...$bounds];
    }

    /**
     * N-12: absent when every part is absent or blank; otherwise exactly `lat`, `lng` and `km`, each
     * present. `lat`/`lng` at most two decimals, printed `%.2F` — exact, no rounding: `59.3` → `59.30`,
     * and `-0.00` → `0.00` because `%.2F` never prints a negative zero. `km` digits (an int from
     * Search's surviving query too), shortest form.
     * Anything else is refused — dropping it would mail about the whole map.
     *
     * @param array<array-key, mixed> $raw
     *
     * @return array{lat: string, lng: string, km: string}|null
     */
    private static function near(array $raw): ?array
    {
        if ([] !== array_diff(array_map('strval', array_keys($raw)), ['lat', 'lng', 'km'])) {
            throw InvalidAlertCriteria::refused();
        }

        if ([] === array_filter($raw, static fn (mixed $v): bool => null !== $v && '' !== $v)) {
            return null;
        }

        $coordinate = static fn (mixed $v): string => \is_string($v) && 1 === preg_match(self::COORDINATE, $v)
            ? \sprintf('%.2F', (float) $v)
            : throw InvalidAlertCriteria::refused();
        $km = $raw['km'] ?? null;
        $km = \is_int($km) ? (string) $km : $km;

        if (!\is_string($km) || 1 !== preg_match(self::RADIUS, $km)) {
            throw InvalidAlertCriteria::refused();
        }

        return ['lat' => $coordinate($raw['lat'] ?? null), 'lng' => $coordinate($raw['lng'] ?? null), 'km' => (string) (int) $km];
    }

    /**
     * 1–`MAX_TEXT_LENGTH` characters of valid UTF-8, no control character, no leading or trailing
     * whitespace (non-canonical — Search's surviving terms never have it). Not trimmed: a trim
     * would be a silent rewrite. `preg_match()` returns false on invalid UTF-8, which refuses too.
     */
    private static function isText(string $q): bool
    {
        return '' !== $q
            && 0 === preg_match('/\p{Cc}/u', $q)
            && mb_strlen($q, 'UTF-8') <= self::MAX_TEXT_LENGTH
            && 0 === preg_match('/^\p{Z}|\p{Z}$/uD', $q);
    }
}
