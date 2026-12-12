<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Search;

use App\Domain\Search\ValueObject\Near;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * search-near AC-1, AC-2, AC-4 (S-21, S-22): the centre is snapped to the grid, anything malformed
 * drops the whole filter without throwing, and the bound is `sin²(km / 2R)`.
 */
final class NearTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, string, float, float, int}>
     */
    public static function snapped(): iterable
    {
        yield 'Stockholm, precise' => ['59.334567', '18.071234', '25', 59.35, 18.05, 25];
        yield 'just below zero is zero, never -0' => ['-0.01', '-0.02', '10', 0.0, 0.0, 10];
        yield 'near the corner snaps onto the edge' => ['89.99', '179.99', '250', 90.0, 180.0, 250];
        yield 'a grid point stays put (no floor drift)' => ['59.35', '18.05', '50', 59.35, 18.05, 50];
        yield 'negative coordinates' => ['-33.87', '151.21', '100', -33.85, 151.2, 100];
        yield 'leading zeros on km are format only' => ['1', '2', '025', 1.0, 2.0, 25];
        yield 'ASCII spaces are trimmed' => [' 59.35 ', ' 18.05', '25 ', 59.35, 18.05, 25];
    }

    #[DataProvider('snapped')]
    public function testTheCentreIsSnappedToTheGrid(string $lat, string $lng, string $km, float $wantLat, float $wantLng, int $wantKm): void
    {
        $near = Near::fromRequest(['lat' => $lat, 'lng' => $lng, 'km' => $km]);

        self::assertNotNull($near);
        self::assertSame($wantLat, $near->latitude());
        self::assertSame($wantLng, $near->longitude());
        self::assertSame($wantKm, $near->km());
        // `-0.0 === 0.0` in PHP; the sign shows only when printed.
        self::assertSame(\sprintf('%.2F,%.2F', $wantLat, $wantLng), \sprintf('%.2F,%.2F', $near->latitude(), $near->longitude()));
        self::assertStringNotContainsString('-0', var_export([$near->latitude(), $near->longitude()], true));
    }

    /**
     * @return iterable<string, array{array{lat?: ?string, lng?: ?string, km?: ?string}}>
     */
    public static function dropped(): iterable
    {
        $ok = ['lat' => '59.35', 'lng' => '18.05', 'km' => '25'];

        foreach (['lat', 'lng', 'km'] as $part) {
            $missing = $ok;
            unset($missing[$part]);
            yield "{$part} missing" => [$missing];
            yield "{$part} null" => [[$part => null] + $ok];
            yield "{$part} blank" => [[$part => ''] + $ok];
            yield "{$part} spaces" => [[$part => '   '] + $ok];
        }

        foreach (['5', '7', '0', '-25', '25.0', '1000', '1e1', 'x', '25 km', "25\n", '+25', '00000025'] as $km) {
            yield "km {$km}" => [['km' => $km] + $ok];
        }

        foreach (['lat', 'lng'] as $part) {
            foreach (['1e1', '0x1A', '.5', '5.', '+57.7', 'NAN', 'INF', '57,7', "57.7\n", "57.7\0", '٥٧', '1234', '1.'.str_repeat('1', 31)] as $bad) {
                yield "{$part} ".json_encode($bad) => [[$part => $bad] + $ok];
            }
        }

        yield 'lat above 90 before snapping' => [['lat' => '90.01'] + $ok];
        yield 'lat below -90' => [['lat' => '-90.01'] + $ok];
        yield 'lng above 180 before snapping' => [['lng' => '180.01'] + $ok];
        yield 'lng below -180' => [['lng' => '-180.001'] + $ok];
    }

    /**
     * @param array{lat?: ?string, lng?: ?string, km?: ?string} $raw
     */
    #[DataProvider('dropped')]
    public function testAnythingMalformedDropsTheWholeFilterWithoutThrowing(array $raw): void
    {
        self::assertNull(Near::fromRequest($raw));
    }

    public function testThe32ByteCoordinateIsTheLongestAccepted(): void
    {
        $ok = '1.'.str_repeat('1', 30);
        self::assertSame(Near::MAX_INPUT_LENGTH, \strlen($ok));
        self::assertNotNull(Near::fromRequest(['lat' => $ok, 'lng' => '1', 'km' => '10']));
        self::assertNull(Near::fromRequest(['lat' => $ok.'1', 'lng' => '1', 'km' => '10']));
    }

    public function testTheRangeEdgesAreInclusive(): void
    {
        $near = Near::fromRequest(['lat' => '-90', 'lng' => '-180', 'km' => '10']);

        self::assertNotNull($near);
        self::assertSame(-90.0, $near->latitude());
        self::assertSame(-180.0, $near->longitude());
    }

    public function testEveryRadiusIsAccepted(): void
    {
        self::assertSame([10, 25, 50, 100, 250], Near::RADII_KM);

        foreach (Near::RADII_KM as $km) {
            self::assertSame($km, Near::fromRequest(['lat' => '0', 'lng' => '0', 'km' => (string) $km])?->km());
        }
    }

    public function testTheBoundIsTheHaversineOfHalfTheCentralAngle(): void
    {
        foreach (Near::RADII_KM as $km) {
            $near = Near::fromRequest(['lat' => '0', 'lng' => '0', 'km' => (string) $km]);
            self::assertNotNull($near);

            $expected = sin($km / (2 * 6371.0088)) ** 2;
            self::assertEqualsWithDelta($expected, $near->haversineBound(), $expected * 1e-15, (string) $km);
        }

        self::assertSame(6371.0088, Near::EARTH_RADIUS_KM);
    }
}
