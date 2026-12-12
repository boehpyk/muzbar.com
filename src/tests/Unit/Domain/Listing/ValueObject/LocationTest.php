<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Listing\ValueObject;

use App\Domain\Listing\Exception\InvalidLocation;
use App\Domain\Listing\ValueObject\Location;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/** listing-location AC-1 (snap), AC-2 (idempotent), AC-3 (grammar), AC-4 (whole or nothing). */
final class LocationTest extends TestCase
{
    #[TestWith(['59.334567', '18.071234', 59.35, 18.05])]
    #[TestWith(['-33.868', '151.209', -33.85, 151.2])]
    #[TestWith(['89.99', '179.99', 90.0, 180.0])]
    #[TestWith(['-90', '-180', -90.0, -180.0])]
    #[TestWith(['59.324', '18.026', 59.3, 18.05])]
    #[TestWith(['  59.334567 ', '18.071234', 59.35, 18.05])]
    public function testSnapsThePinToTheGrid(string $lat, string $lng, float $expectedLat, float $expectedLng): void
    {
        $location = Location::fromInput($lat, $lng);

        self::assertSame($expectedLat, $location->latitude());
        self::assertSame($expectedLng, $location->longitude());
    }

    public function testASmallNegativeSnapsToZeroNeverNegativeZero(): void
    {
        $location = Location::fromInput('-0.01', '-0.02');

        // `0.0 === -0.0` in PHP, so compare the printed form: `-0.0` prints "-0".
        self::assertSame('0', (string) $location->latitude());
        self::assertSame('0', (string) $location->longitude());
    }

    public function testEveryGridPointSnapsToItself(): void
    {
        $checked = 0;

        // Every latitude cell (paired with longitude 0), then every longitude cell (paired with
        // latitude 0): the whole grid on both axes, odd cells included (18.05, -70.65).
        $points = [];
        for ($i = -1800; $i <= 1800; ++$i) {
            $points[] = [round($i * Location::GRID_DEGREES, 2) + 0.0, 0.0];
        }
        for ($i = -3600; $i <= 3600; ++$i) {
            $points[] = [0.0, round($i * Location::GRID_DEGREES, 2) + 0.0];
        }

        foreach ($points as [$lat, $lng]) {
            $location = Location::fromInput((string) $lat, (string) $lng);

            if ($location->latitude() !== $lat || $location->longitude() !== $lng) {
                self::fail(\sprintf('Grid point %s, %s moved to %s, %s.', $lat, $lng, $location->latitude(), $location->longitude()));
            }

            ++$checked;
        }

        self::assertSame(3601 + 7201, $checked);
    }

    public function testEqualsComparesBothCoordinates(): void
    {
        $location = Location::fromInput('59.334567', '18.071234');

        self::assertTrue($location->equals(Location::fromInput('59.35', '18.05')));
        self::assertFalse($location->equals(Location::fromInput('59.35', '18.1')));
        self::assertFalse($location->equals(Location::fromInput('59.4', '18.05')));
    }

    public function testFromStoredKeepsTheRowAsItIs(): void
    {
        $location = Location::fromStored(59.351, 18.05);

        self::assertSame(59.351, $location->latitude());
        self::assertSame(18.05, $location->longitude());
    }

    public function testAcceptsAnInputOfExactlyThirtyTwoBytes(): void
    {
        $input = '0.'.str_repeat('0', 30);

        self::assertSame(Location::MAX_INPUT_LENGTH, \strlen($input));
        self::assertSame('0', (string) Location::fromInput($input, '0')->latitude());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function malformed(): iterable
    {
        yield 'blank' => [''];
        yield 'letters' => ['abc'];
        yield 'exponent' => ['1e1'];
        yield 'hex' => ['0x1A'];
        yield 'comma' => ['57,7'];
        yield 'leading plus' => ['+57.7'];
        yield 'no integer part' => ['.5'];
        yield 'no fraction digits' => ['5.'];
        yield 'NAN' => ['NAN'];
        yield 'INF' => ['INF'];
        yield 'trailing NUL' => ["57.7\0"];
        yield 'invalid UTF-8' => ["57\xC3"];
        yield 'full-width digits' => ['５７.７'];
        yield 'trailing newline (/D)' => ["57.7\n"];
        yield 'tab' => ["57.7\t"];
        yield 'thirty-three bytes, otherwise a decimal' => ['0.'.str_repeat('0', 31)];
    }

    #[DataProvider('malformed')]
    public function testRefusesAMalformedLatitudeNamingLatitude(string $input): void
    {
        $this->assertRefused($input, '10', 'latitude');
    }

    #[DataProvider('malformed')]
    public function testRefusesAMalformedLongitudeNamingLongitude(string $input): void
    {
        $this->assertRefused('10', $input, 'longitude');
    }

    #[TestWith(['90.01', '0', 'latitude'])]
    #[TestWith(['-90.01', '0', 'latitude'])]
    #[TestWith(['0', '-180.01', 'longitude'])]
    #[TestWith(['0', '180.01', 'longitude'])]
    public function testChecksTheRangeBeforeSnappingNeverSnapsToTheEdge(string $lat, string $lng, string $coordinate): void
    {
        $this->assertRefused($lat, $lng, $coordinate);
    }

    public function testBothCoordinatesWrongReportsLatitudeFirst(): void
    {
        $this->assertRefused('abc', 'def', 'latitude');
    }

    public function testTheMessageNeverEchoesTheInput(): void
    {
        try {
            Location::fromInput('59.334567', '999.123456');
            self::fail('Expected InvalidLocation.');
        } catch (InvalidLocation $e) {
            self::assertStringNotContainsString('999.123456', $e->getMessage());
            self::assertStringNotContainsString('59.334567', $e->getMessage());
        }
    }

    #[TestWith(['', ''])]
    #[TestWith([' ', '  '])]
    public function testABlankPairIsNoLocation(string $lat, string $lng): void
    {
        self::assertNull(Location::optional($lat, $lng));
    }

    public function testOptionalSnapsAWholePair(): void
    {
        $location = Location::optional('59.334567', '18.071234');

        self::assertNotNull($location);
        self::assertTrue($location->equals(Location::fromInput('59.35', '18.05')));
    }

    #[TestWith(['', '18.07', 'latitude'])]
    #[TestWith(['59.33', ' ', 'longitude'])]
    #[TestWith(['', 'abc', 'latitude'])]
    public function testHalfAPairIsRefusedNamingTheBlankOne(string $lat, string $lng, string $blank): void
    {
        try {
            Location::optional($lat, $lng);
            self::fail('Expected InvalidLocation.');
        } catch (InvalidLocation $e) {
            self::assertSame($blank, $e->coordinate());
            self::assertSame('Enter both latitude and longitude, or leave both empty.', $e->getMessage());
        }
    }

    private function assertRefused(string $lat, string $lng, string $coordinate): void
    {
        try {
            Location::fromInput($lat, $lng);
            self::fail('Expected InvalidLocation.');
        } catch (InvalidLocation $e) {
            self::assertSame($coordinate, $e->coordinate());
        }
    }
}
