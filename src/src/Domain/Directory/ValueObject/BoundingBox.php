<?php

declare(strict_types=1);

namespace App\Domain\Directory\ValueObject;

/**
 * The map's viewport on `/places`: `west,south,east,north` in decimal degrees (D-19, D-20) — Leaflet's
 * `toBBoxString()` order, also OGC's. A read's answer to a bad URL is the unfiltered page, so the one
 * door, {@see fromQuery()}, **drops** (returns null) and never throws — Search's S-5 shape.
 *
 * - **D-19 grammar:** exactly four comma-separated parts; each, after `trim(' ')` (ASCII space only —
 *   a bare `trim()` would eat `\0`), at most 32 bytes and matching `^-?[0-9]{1,3}(\.[0-9]+)?$` with
 *   `/D` and **without `/u`**. This is {@see GeoPoint}'s grammar, **copied, not reused**:
 *   `GeoPoint::parse()` is private and its door *refuses* out-of-range values, while this one clamps.
 *   Change one, look at the other.
 * - **D-19 clamp:** latitude to [-90, 90], longitude to [-180, 180], then rounded to 6 decimals and
 *   `+ 0.0` against `-0.0` (GeoPoint's rounding). Clamping is safe here where S-12 forbids it for
 *   `NumberRules`: a read must never hide a stored row, and `NumberRules` can narrow under stored
 *   values — but the planet's bounds cannot narrow, and every stored `GeoPoint` lies inside them, so
 *   a clamped viewport selects exactly what the unclamped one would. Leaflet's bounds exceed ±180 at
 *   low zoom on a wide screen; the clamp absorbs that.
 * - **D-20 no crossing:** after the clamp, `west ≤ east` and `south ≤ north` (equal is accepted), else
 *   null. A crossing box is dropped, never reinterpreted as wrapping the antimeridian.
 *
 * There is no `contains()`: the SQL is the one definition of "inside the viewport" (D-21).
 */
final readonly class BoundingBox
{
    /** Longest accepted part, in bytes, after trimming ASCII spaces — GeoPoint's limit. */
    public const int MAX_PART_LENGTH = 32;

    private const int PRECISION = 6;

    private function __construct(
        private float $west,
        private float $south,
        private float $east,
        private float $north,
    ) {
    }

    public static function fromQuery(string $raw): ?self
    {
        $parts = explode(',', $raw);

        if (4 !== \count($parts)) {
            return null;
        }

        $degrees = [];

        foreach ($parts as $part) {
            $value = self::parse($part);

            if (null === $value) {
                return null;
            }

            $degrees[] = $value;
        }

        [$west, $south, $east, $north] = $degrees;

        $west = self::clamped($west, 180.0);
        $south = self::clamped($south, 90.0);
        $east = self::clamped($east, 180.0);
        $north = self::clamped($north, 90.0);

        if ($west > $east || $south > $north) {
            return null;
        }

        return new self($west, $south, $east, $north);
    }

    public function west(): float
    {
        return $this->west;
    }

    public function south(): float
    {
        return $this->south;
    }

    public function east(): float
    {
        return $this->east;
    }

    public function north(): float
    {
        return $this->north;
    }

    /**
     * Canonical `west,south,east,north`, fixed-point without trailing zeros — the same format as
     * `DbalPlaces::degrees()`, so `fromQuery(toQuery())` is the same box.
     */
    public function toQuery(): string
    {
        return implode(',', array_map(
            self::degrees(...),
            [$this->west, $this->south, $this->east, $this->north],
        ));
    }

    /** GeoPoint's grammar, copied (see the class docblock). */
    private static function parse(string $raw): ?float
    {
        $trimmed = trim($raw, ' ');

        if (\strlen($trimmed) > self::MAX_PART_LENGTH || 1 !== preg_match('/^-?[0-9]{1,3}(?:\.[0-9]+)?$/D', $trimmed)) {
            return null;
        }

        return (float) $trimmed;
    }

    private static function clamped(float $degrees, float $limit): float
    {
        return round(max(-$limit, min($limit, $degrees)), self::PRECISION) + 0.0;
    }

    private static function degrees(float $value): string
    {
        $fixed = rtrim(rtrim(\sprintf('%.6F', $value), '0'), '.');

        return '-0' === $fixed ? '0' : $fixed;
    }
}
