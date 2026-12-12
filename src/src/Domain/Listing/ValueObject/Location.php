<?php

declare(strict_types=1);

namespace App\Domain\Listing\ValueObject;

use App\Domain\Listing\Exception\InvalidLocation;

/**
 * The **area** a listing is offered from (L-34, ADR-0039): the seller's pin snapped to a grid of
 * `GRID_DEGREES`. There is **no constructor from input that keeps the pin** — `fromInput()` parses,
 * range-checks, then snaps — so the precise point of a private seller's home cannot reach the
 * aggregate, the row, a log line or the public page.
 *
 * The input grammar is a **copy** of Directory's `GeoPoint` (its twin — never imported, ADR-0019
 * d.1), and the pattern and `MAX_INPUT_LENGTH` must stay byte-identical: the one pin picker judges
 * both forms by that grammar (a scan pins it). A different name, because a different concept: a
 * business's exact public address there, a private seller's rough area here.
 *
 * - **Decimal notation only**, after `trim(' ')`: `^-?[0-9]{1,3}(\.[0-9]+)?$`, at most 32 bytes,
 *   `/D`, no `/u` — exponents, hex, `.5`, `5.`, `+57.7`, `NAN`, `INF`, commas, NUL, invalid UTF-8
 *   and non-ASCII digits all fail one pattern. Never `is_numeric()` or a bare `(float)`.
 * - **Ranges inclusive, checked before snapping** (90.01 is refused, not snapped to 90); latitude
 *   first, so with both wrong the latitude is reported.
 * - **Snapped with `round()`, never `floor()`**: `59.35 / 0.05` is `1186.9999…`, so `floor` would
 *   move a stored area one cell south on every save. The outer `round(…, 2)` removes the float noise
 *   of `n * 0.05` (`59.35000000000001`), so a grid point re-snaps to itself exactly (an edit page
 *   saved unchanged never moves the area), and `+ 0.0` turns `-0.0` into `0.0`.
 *
 * Optional and whole (L-35): `optional()` maps a blank pair to null and refuses half a pair.
 */
final readonly class Location
{
    /** The grid: about 5.6 km north–south. */
    public const float GRID_DEGREES = 0.05;

    /** Longest accepted coordinate, in bytes, after trimming ASCII spaces. */
    public const int MAX_INPUT_LENGTH = 32;

    private function __construct(
        private float $latitude,
        private float $longitude,
    ) {
    }

    /**
     * @throws InvalidLocation naming the coordinate it refuses (latitude first)
     */
    public static function fromInput(string $latitude, string $longitude): self
    {
        $lat = self::parse($latitude);

        if (null === $lat || $lat < -90.0 || $lat > 90.0) {
            throw InvalidLocation::latitude();
        }

        $lng = self::parse($longitude);

        if (null === $lng || $lng < -180.0 || $lng > 180.0) {
            throw InvalidLocation::longitude();
        }

        return new self(self::snapped($lat), self::snapped($lng));
    }

    /**
     * L-35: both blank (after `trim(' ')`) is no location; exactly one blank is refused, naming it.
     *
     * @throws InvalidLocation
     */
    public static function optional(string $latitude, string $longitude): ?self
    {
        $latBlank = '' === trim($latitude, ' ');
        $lngBlank = '' === trim($longitude, ' ');

        if ($latBlank && $lngBlank) {
            return null;
        }

        if ($latBlank) {
            throw InvalidLocation::incomplete('latitude');
        }

        if ($lngBlank) {
            throw InvalidLocation::incomplete('longitude');
        }

        return self::fromInput($latitude, $longitude);
    }

    /**
     * Reconstitution for the aggregate from its two stored columns. Trusts the row like every
     * hydration: an off-grid value written by hand is shown as stored and re-snapped by the next save.
     *
     * @internal only `Listing::location()` calls this
     */
    public static function fromStored(float $latitude, float $longitude): self
    {
        return new self($latitude, $longitude);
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

    private static function snapped(float $degrees): float
    {
        return round(round($degrees / self::GRID_DEGREES) * self::GRID_DEGREES, 2) + 0.0;
    }
}
