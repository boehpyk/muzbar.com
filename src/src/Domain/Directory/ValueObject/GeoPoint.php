<?php

declare(strict_types=1);

namespace App\Domain\Directory\ValueObject;

use App\Domain\Directory\Exception\InvalidGeoPoint;

/**
 * Where a place is: latitude and longitude in decimal degrees (D-6, ADR-0036 decision 5). A point is
 * a value, not two numbers — the range checks and the rounding live here, so "latitude 91" or a
 * swapped pair outside the ranges cannot exist past the form.
 *
 * - **Decimal notation only**, after `trim(' ')`: `^-?[0-9]{1,3}(\.[0-9]+)?$`, at most 32 bytes. A
 *   closed ASCII whitelist with `/D` and **without `/u`**, so exponents (`1e1`), hex (`0x1A`), `.5`,
 *   `5.`, `+57.7`, `NAN`, `INF`, a decimal comma, NUL, invalid UTF-8 and non-ASCII digits all fail
 *   one pattern. Never `is_numeric()` or a bare `(float)` cast: both accept forms this refuses.
 * - **Ranges inclusive**: latitude [-90, 90], longitude [-180, 180], checked on the parsed value
 *   **before** rounding (90.0000001 is refused, not rounded to 90). Latitude is parsed and checked
 *   first, so with both wrong the latitude is reported. A swapped pair is refused when it leaves the
 *   ranges, never swapped back.
 * - **Rounded to 6 decimals** (~0.1 m), then `+ 0.0`, which turns `-0.0` into `0.0` — so the stored
 *   double reloads as the same float and "-0" is never shown.
 *
 * Mapped as a readonly `<embeddable>` over two `double precision` columns (ADR-0007's 2026-11-17
 * amendment). **Never nullable**: Doctrine hydrates a null embeddable as an object of nulls, a
 * `TypeError` on these typed properties.
 *
 * Twin: Listing's `Location` copies this input grammar (never imports it, ADR-0019 d.1) and snaps to a grid.
 */
final readonly class GeoPoint
{
    /** Longest accepted coordinate, in bytes, after trimming ASCII spaces. */
    public const int MAX_INPUT_LENGTH = 32;

    private const int PRECISION = 6;

    private function __construct(
        private float $latitude,
        private float $longitude,
    ) {
    }

    /**
     * @throws InvalidGeoPoint naming the coordinate it refuses (latitude first)
     */
    public static function fromInput(string $latitude, string $longitude): self
    {
        $lat = self::parse($latitude);

        if (null === $lat || $lat < -90.0 || $lat > 90.0) {
            throw InvalidGeoPoint::latitude();
        }

        $lng = self::parse($longitude);

        if (null === $lng || $lng < -180.0 || $lng > 180.0) {
            throw InvalidGeoPoint::longitude();
        }

        return new self(self::rounded($lat), self::rounded($lng));
    }

    public function latitude(): float
    {
        return $this->latitude;
    }

    public function longitude(): float
    {
        return $this->longitude;
    }

    public function equals(self $other): bool
    {
        return $this->latitude === $other->latitude && $this->longitude === $other->longitude;
    }

    private static function parse(string $raw): ?float
    {
        $trimmed = trim($raw, ' ');

        if (\strlen($trimmed) > self::MAX_INPUT_LENGTH || 1 !== preg_match('/^-?[0-9]{1,3}(?:\.[0-9]+)?$/D', $trimmed)) {
            return null;
        }

        return (float) $trimmed;
    }

    private static function rounded(float $degrees): float
    {
        return round($degrees, self::PRECISION) + 0.0;
    }
}
