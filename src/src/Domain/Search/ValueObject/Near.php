<?php

declare(strict_types=1);

namespace App\Domain\Search\ValueObject;

/**
 * A "near" filter (S-21, S-22, ADR-0040): a **centre**, snapped to the listings' grid, and a
 * **radius** from a fixed set.
 *
 * Its twin is Listing's `Location` — the grammar, the range check (before the snap) and the snap
 * formula are **copied**, never imported (ADR-0019 d.1), and `NearMirrorTest` pins the grid and the
 * snap to it. Where `Location` **refuses** (a write), `Near` **drops** (a read, S-12's distinction):
 * `fromRequest()` never throws, and anything malformed, out of range, or a radius outside `RADII_KM`
 * is no filter at all — never clamped, never the nearest allowed radius (S-5's rule).
 *
 * - **S-21:** the centre is a grid area, like every position on muzbar — there is no accessor for an
 *   unsnapped value. The browser snaps before it writes (privacy); this snap is the authority.
 * - **S-22:** a listing is within when the haversine of the great-circle distance between its stored
 *   area and the centre is ≤ `haversineBound()`. Comparing haversines, never distances, keeps
 *   `asin`/`acos` (and their SQL domain errors) out of the query.
 */
final readonly class Near
{
    /** Listing's grid (`Location::GRID_DEGREES`): about 5.6 km north–south. */
    public const float GRID_DEGREES = 0.05;

    /** Longest accepted coordinate, in bytes, after trimming ASCII spaces. */
    public const int MAX_INPUT_LENGTH = 32;

    /** The IUGG mean Earth radius. */
    public const float EARTH_RADIUS_KM = 6371.0088;

    /** Both ends are grid areas (≤ 7.9 km off), so nothing below 10 km is offered (Q3). */
    public const array RADII_KM = [10, 25, 50, 100, 250];

    private function __construct(
        private float $latitude,
        private float $longitude,
        private int $km,
    ) {
    }

    /**
     * @param array{lat?: ?string, lng?: ?string, km?: ?string} $raw as `near[lat|lng|km]`; a missing part is a blank one
     */
    public static function fromRequest(array $raw): ?self
    {
        $lat = self::parse($raw['lat'] ?? null);

        if (null === $lat || $lat < -90.0 || $lat > 90.0) {
            return null;
        }

        $lng = self::parse($raw['lng'] ?? null);

        if (null === $lng || $lng < -180.0 || $lng > 180.0) {
            return null;
        }

        $km = trim($raw['km'] ?? '', ' ');

        if (1 !== preg_match('/^[0-9]{1,4}$/D', $km) || !\in_array((int) $km, self::RADII_KM, true)) {
            return null;
        }

        return new self(self::snapped($lat), self::snapped($lng), (int) $km);
    }

    public function latitude(): float
    {
        return $this->latitude;
    }

    public function longitude(): float
    {
        return $this->longitude;
    }

    public function km(): int
    {
        return $this->km;
    }

    /** `sin²(km / 2R)` — the haversine of the radius's central angle (S-22). */
    public function haversineBound(): float
    {
        return sin($this->km / (2 * self::EARTH_RADIUS_KM)) ** 2;
    }

    private static function parse(?string $raw): ?float
    {
        $trimmed = trim($raw ?? '', ' ');

        if (\strlen($trimmed) > self::MAX_INPUT_LENGTH || 1 !== preg_match('/^-?[0-9]{1,3}(?:\.[0-9]+)?$/D', $trimmed)) {
            return null;
        }

        return (float) $trimmed;
    }

    private static function snapped(float $degrees): float
    {
        return round(round($degrees / self::GRID_DEGREES) * self::GRID_DEGREES, 2) + 0.0;
    }
}
