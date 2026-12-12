<?php

declare(strict_types=1);

namespace App\Infrastructure\Search\Http;

use App\Domain\Search\ValueObject\FacetedQuery;

/**
 * The browse URL's format, in one place (ADR-0033 d.8): **the one shape parser** and **the one
 * surviving-query builder**. The format is Search's, so this lives in Search's Infrastructure;
 * Notification's controller and adapter use it Infrastructure → Infrastructure (ADR-0023 amendment).
 *
 * - `fromArray()` reads shapes only, from an array read **once** (`$request->query->all()` or
 *   `$request->request->all()`). Never `InputBag::all('f')`, `get()` or `getInt()`: each throws
 *   `BadRequestException` — a 400 — on a hostile shape (`f=x`, `price[currency][]=EUR`, `q[]=x`).
 *   Every *meaning* (formats, caps, schema, currency, whole units) is the Domain's.
 * - `survivingOf()` rebuilds what survived resolution — what every browse link carries (AC-24), and
 *   what Search keeps of an alert (`SearchCriteriaForNotification`). One builder, so "the search the
 *   member saw" and "what Search keeps of it" cannot drift apart (AC-26).
 * - `$wellShaped` says whether `fromArray()` kept every shape it was given. `/browse` ignores it — a
 *   hostile shape there is a 200 with fewer filters (S-5); an alert refuses on it, because a dropped
 *   shape would broaden every future mail (ADR-0033 d.3).
 */
final readonly class BrowseParameters
{
    /**
     * @param array<string, list<string>>                          $filters
     * @param array<string, array{min: ?string, max: ?string}>     $ranges
     * @param array{currency: ?string, min: ?string, max: ?string} $price
     * @param array{lat: ?string, lng: ?string, km: ?string}       $near
     */
    private function __construct(
        public ?string $category,
        public array $filters,
        public array $ranges,
        public array $price,
        public ?string $text,
        public array $near,
        public int $page,
        public bool $wellShaped,
    ) {
    }

    /**
     * @param array<array-key, mixed> $raw the whole query string or body; unknown keys are ignored
     */
    public static function fromArray(array $raw): self
    {
        return new self(
            self::category($raw['category'] ?? null),
            self::filters($raw['f'] ?? null),
            self::ranges($raw['r'] ?? null),
            self::price($raw['price'] ?? null),
            \is_string($raw['q'] ?? null) ? $raw['q'] : null,
            self::near($raw['near'] ?? null),
            self::page($raw['page'] ?? null),
            self::wellShaped($raw),
        );
    }

    /**
     * The surviving selections, as the query string carries them (AC-24): `f`, `r`, `price` (whole
     * units), `q` and `near` (the **snapped** centre, `%.2F`, and the radius) rebuilt from the
     * resolved query — never echoed from the request, so a typed precise position never reaches a link.
     *
     * @return array{category: ?string, f: array<string, list<string>>, r: array<string, array{min?: int, max?: int}>, price: array{currency?: string, min?: int, max?: int}, q: ?string, near: array{lat?: string, lng?: string, km?: int}}
     */
    public static function survivingOf(FacetedQuery $query): array
    {
        $f = [];
        $r = [];
        foreach ($query->selections() as $selection) {
            $range = $selection->range();
            if (null !== $range) {
                $r[$selection->attributeId()->toString()] = array_filter(
                    ['min' => $range->min(), 'max' => $range->max()],
                    static fn (?int $bound): bool => null !== $bound,
                );
                continue;
            }
            $f[$selection->attributeId()->toString()] = [
                ...array_map(static fn ($id): string => $id->toString(), $selection->optionIds()),
                ...array_map(static fn (bool $b): string => $b ? 'yes' : 'no', $selection->booleans()),
            ];
        }

        // Back to whole units: exact, because every surviving bound was typed in whole units.
        $price = [];
        $priceFilter = $query->price();
        if (null !== $priceFilter) {
            $scale = 10 ** $priceFilter->currency()->minorUnits();
            $price = array_filter([
                'currency' => $priceFilter->currency()->value,
                'min' => null === $priceFilter->range()?->min() ? null : intdiv($priceFilter->range()->min(), $scale),
                'max' => null === $priceFilter->range()?->max() ? null : intdiv($priceFilter->range()->max(), $scale),
            ], static fn (string|int|null $v): bool => null !== $v);
        }

        $near = $query->near();

        return [
            'category' => $query->category()?->toString(),
            'f' => $f,
            'r' => $r,
            'price' => $price,
            'q' => $query->text()?->toString(),
            'near' => null === $near ? [] : ['lat' => \sprintf('%.2F', $near->latitude()), 'lng' => \sprintf('%.2F', $near->longitude()), 'km' => $near->km()],
        ];
    }

    /** Absent or empty → all categories; anything else but a string → a malformed id (the 404). */
    private static function category(mixed $raw): ?string
    {
        return match (true) {
            null === $raw, '' === $raw => null,
            \is_string($raw) => $raw,
            default => '',
        };
    }

    /**
     * Keeps string-keyed arrays of string values; everything else is dropped.
     *
     * @return array<string, list<string>>
     */
    private static function filters(mixed $raw): array
    {
        if (!\is_array($raw)) {
            return [];
        }

        $filters = [];
        foreach ($raw as $key => $values) {
            if (\is_string($key) && \is_array($values)) {
                $filters[$key] = array_values(array_filter($values, \is_string(...)));
            }
        }

        return $filters;
    }

    /**
     * Keeps string-keyed arrays; from each, `min`/`max` only when strings. Everything else is dropped.
     *
     * @return array<string, array{min: ?string, max: ?string}>
     */
    private static function ranges(mixed $raw): array
    {
        if (!\is_array($raw)) {
            return [];
        }

        $ranges = [];
        foreach ($raw as $key => $bounds) {
            if (\is_string($key) && \is_array($bounds)) {
                $ranges[$key] = ['min' => self::string($bounds['min'] ?? null), 'max' => self::string($bounds['max'] ?? null)];
            }
        }

        return $ranges;
    }

    /**
     * `currency`/`min`/`max` only when strings; anything else, or a non-array, is absent.
     *
     * @return array{currency: ?string, min: ?string, max: ?string}
     */
    private static function price(mixed $raw): array
    {
        $raw = \is_array($raw) ? $raw : [];

        return ['currency' => self::string($raw['currency'] ?? null), 'min' => self::string($raw['min'] ?? null), 'max' => self::string($raw['max'] ?? null)];
    }

    /**
     * `lat`/`lng`/`km` only when strings; anything else, or a non-array, is absent.
     *
     * @return array{lat: ?string, lng: ?string, km: ?string}
     */
    private static function near(mixed $raw): array
    {
        $raw = \is_array($raw) ? $raw : [];

        return ['lat' => self::string($raw['lat'] ?? null), 'lng' => self::string($raw['lng'] ?? null), 'km' => self::string($raw['km'] ?? null)];
    }

    private static function string(mixed $raw): ?string
    {
        return \is_string($raw) ? $raw : null;
    }

    /** The Domain clamps; here only "an integer, or 1". */
    private static function page(mixed $raw): int
    {
        $page = \is_string($raw) ? filter_var($raw, \FILTER_VALIDATE_INT) : false;

        return false === $page ? 1 : $page;
    }

    /**
     * Whether the parsers above dropped nothing: `category` and `q` strings, `f` string-keyed lists of
     * strings, `r` string-keyed `{min?, max?}` of strings, `price` `{currency?, min?, max?}` of
     * strings, `near` `{lat?, lng?, km?}` of strings — each when present. `page` and unknown keys are not judged.
     *
     * @param array<array-key, mixed> $raw
     */
    private static function wellShaped(array $raw): bool
    {
        foreach (['category', 'q'] as $key) {
            if (\array_key_exists($key, $raw) && !\is_string($raw[$key])) {
                return false;
            }
        }

        if (\array_key_exists('price', $raw) && !self::isStringMap($raw['price'], ['currency', 'min', 'max'])) {
            return false;
        }

        if (\array_key_exists('near', $raw) && !self::isStringMap($raw['near'], ['lat', 'lng', 'km'])) {
            return false;
        }

        foreach (['f', 'r'] as $key) {
            if (!\array_key_exists($key, $raw)) {
                continue;
            }
            if (!\is_array($raw[$key])) {
                return false;
            }
            foreach ($raw[$key] as $attribute => $value) {
                $ok = 'f' === $key
                    ? \is_array($value) && array_is_list($value) && $value === array_filter($value, \is_string(...))
                    : self::isStringMap($value, ['min', 'max']);

                if (!\is_string($attribute) || !$ok) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * An array whose keys are among `$keys` and whose values are all strings.
     *
     * @param list<string> $keys
     */
    private static function isStringMap(mixed $map, array $keys): bool
    {
        return \is_array($map)
            && [] === array_diff(array_map('strval', array_keys($map)), $keys)
            && $map === array_filter($map, \is_string(...));
    }
}
