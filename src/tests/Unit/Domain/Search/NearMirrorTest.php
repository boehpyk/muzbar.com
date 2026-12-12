<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Search;

use App\Domain\Listing\ValueObject\Location;
use App\Domain\Search\ValueObject\Near;
use PHPUnit\Framework\TestCase;

/**
 * search-near AC-3: Search's `Near` copies Listing's grid and snap (its Domain may not import
 * Listing's, ADR-0019 d.1). The tolerance stated to visitors (≤ 7.9 km, ADR-0040 D5) holds only while
 * both ends sit on **one** grid, so this test reads both classes — a drift on either side fails it.
 */
final class NearMirrorTest extends TestCase
{
    public function testTheGridIsListingsGrid(): void
    {
        self::assertSame(Location::GRID_DEGREES, Near::GRID_DEGREES);
        self::assertSame(Location::MAX_INPUT_LENGTH, Near::MAX_INPUT_LENGTH);
    }

    public function testBothSnapASweepOfInputsToTheSamePoint(): void
    {
        $checked = 0;

        for ($i = 0; $i < 2400; ++$i) {
            // A deterministic spread over the whole range, with 1–6 decimals.
            $lat = \sprintf('%.'.(1 + $i % 6).'F', -90 + fmod($i * 0.0757, 180.0));
            $lng = \sprintf('%.'.(1 + ($i * 7) % 6).'F', -180 + fmod($i * 0.1513, 360.0));

            $location = Location::fromInput($lat, $lng);
            $near = Near::fromRequest(['lat' => $lat, 'lng' => $lng, 'km' => '25']);

            self::assertNotNull($near, "{$lat}, {$lng}");
            self::assertSame($location->latitude(), $near->latitude(), "{$lat}, {$lng}");
            self::assertSame($location->longitude(), $near->longitude(), "{$lat}, {$lng}");
            ++$checked;
        }

        self::assertGreaterThanOrEqual(2000, $checked);
    }
}
