<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Directory\ValueObject;

use App\Domain\Directory\Exception\InvalidGeoPoint;
use App\Domain\Directory\ValueObject\GeoPoint;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/** directory-provider-profile AC-1 (accepted) and AC-2 (refused). */
final class GeoPointTest extends TestCase
{
    #[TestWith(['90', '180', 90.0, 180.0])]
    #[TestWith(['-90', '-180', -90.0, -180.0])]
    #[TestWith(['0', '0', 0.0, 0.0])]
    #[TestWith(['57.699124', '11.94738', 57.699124, 11.94738])]
    #[TestWith(['57.7', '11.9', 57.7, 11.9])]
    #[TestWith(['  57.7 ', '11.9', 57.7, 11.9])]
    #[TestWith(['57.69912449', '11.94738051', 57.699124, 11.947381])]
    // directory-pin-picker: the controller's `toFixed(6)` shapes near zero.
    #[TestWith(['-0.000000', '0.000004', 0.0, 0.000004])]
    #[TestWith(['0.000004', '-0.000003', 0.000004, -0.000003])]
    public function testAcceptsDecimalDegreesAndRoundsToSixPlaces(string $lat, string $lng, float $expectedLat, float $expectedLng): void
    {
        $point = GeoPoint::fromInput($lat, $lng);

        self::assertSame($expectedLat, $point->latitude());
        self::assertSame($expectedLng, $point->longitude());
    }

    public function testATinyNegativeBecomesZeroNeverNegativeZero(): void
    {
        $point = GeoPoint::fromInput('-0.0000001', '-0.0000001');

        // `0.0 === -0.0` in PHP, so compare the printed form: `-0.0` prints "-0".
        self::assertSame('0', (string) $point->latitude());
        self::assertSame('0', (string) $point->longitude());
    }

    public function testEqualsComparesBothCoordinates(): void
    {
        $point = GeoPoint::fromInput('57.7', '11.9');

        self::assertTrue($point->equals(GeoPoint::fromInput('57.700000', '11.9')));
        self::assertFalse($point->equals(GeoPoint::fromInput('57.7', '11.8')));
        self::assertFalse($point->equals(GeoPoint::fromInput('57.6', '11.9')));
    }

    public function testAcceptsAnInputOfExactlyThirtyTwoBytes(): void
    {
        $input = '0.'.str_repeat('0', 30);

        self::assertSame(GeoPoint::MAX_INPUT_LENGTH, \strlen($input));
        self::assertSame('0', (string) GeoPoint::fromInput($input, '0')->latitude());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function malformed(): iterable
    {
        yield 'blank' => [''];
        yield 'spaces only' => ['   '];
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
        try {
            GeoPoint::fromInput($input, '10');
            self::fail('Expected InvalidGeoPoint.');
        } catch (InvalidGeoPoint $e) {
            self::assertSame('latitude', $e->coordinate());
        }
    }

    #[DataProvider('malformed')]
    public function testRefusesAMalformedLongitudeNamingLongitude(string $input): void
    {
        try {
            GeoPoint::fromInput('10', $input);
            self::fail('Expected InvalidGeoPoint.');
        } catch (InvalidGeoPoint $e) {
            self::assertSame('longitude', $e->coordinate());
        }
    }

    #[TestWith(['90.000001', '0'])]
    #[TestWith(['-90.000001', '0'])]
    #[TestWith(['91', '0'])]
    #[TestWith(['120', '45'])]
    #[TestWith(['-120', '45'])]
    public function testRefusesALatitudeOutOfRangeIncludingASwappedPair(string $lat, string $lng): void
    {
        try {
            GeoPoint::fromInput($lat, $lng);
            self::fail('Expected InvalidGeoPoint.');
        } catch (InvalidGeoPoint $e) {
            self::assertSame('latitude', $e->coordinate());
        }
    }

    #[TestWith(['0', '180.000001'])]
    #[TestWith(['0', '-180.000001'])]
    #[TestWith(['0', '-181'])]
    #[TestWith(['0', '181'])]
    public function testRefusesALongitudeOutOfRange(string $lat, string $lng): void
    {
        try {
            GeoPoint::fromInput($lat, $lng);
            self::fail('Expected InvalidGeoPoint.');
        } catch (InvalidGeoPoint $e) {
            self::assertSame('longitude', $e->coordinate());
        }
    }

    public function testBothCoordinatesWrongReportsLatitudeFirst(): void
    {
        try {
            GeoPoint::fromInput('abc', 'def');
            self::fail('Expected InvalidGeoPoint.');
        } catch (InvalidGeoPoint $e) {
            self::assertSame('latitude', $e->coordinate());
        }
    }

    public function testTheRefusalMessagesAreFixedAndEchoNoInput(): void
    {
        foreach (['MARKER-8855', "57.7\0MARKER", '9999'] as $input) {
            foreach ([[$input, '1'], ['1', $input]] as [$lat, $lng]) {
                try {
                    GeoPoint::fromInput($lat, $lng);
                    self::fail('Expected InvalidGeoPoint.');
                } catch (InvalidGeoPoint $e) {
                    self::assertStringNotContainsString('MARKER', $e->getMessage());
                    self::assertStringNotContainsString('8855', $e->getMessage());
                    self::assertStringNotContainsString('9999', $e->getMessage());
                }
            }
        }
    }

    public function testTheContractWordingIsExact(): void
    {
        try {
            GeoPoint::fromInput('x', '0');
        } catch (InvalidGeoPoint $e) {
            self::assertSame('Enter a latitude between -90 and 90 in decimal degrees, e.g. 57.699124.', $e->getMessage());
        }
        try {
            GeoPoint::fromInput('0', 'x');
        } catch (InvalidGeoPoint $e) {
            self::assertSame('Enter a longitude between -180 and 180 in decimal degrees, e.g. 11.947380.', $e->getMessage());
        }
    }

    public function testTheSourceParsesWithTheRegexNotIsNumericAndNoPatternCarriesTheUnicodeFlag(): void
    {
        $source = (string) file_get_contents(\dirname(__DIR__, 5).'/src/Domain/Directory/ValueObject/GeoPoint.php');
        $code = '';
        $patterns = [];
        foreach (token_get_all($source) as $token) {
            if (\is_array($token) && \in_array($token[0], [\T_COMMENT, \T_DOC_COMMENT], true)) {
                continue;
            }
            $code .= \is_array($token) ? $token[1] : $token;
            if (\is_array($token) && \T_CONSTANT_ENCAPSED_STRING === $token[0] && str_starts_with($token[1], "'/")) {
                $patterns[] = $token[1];
            }
        }

        self::assertStringNotContainsString('is_numeric', $code);
        self::assertCount(1, $patterns, 'The scan did not find the one pattern, so it proves nothing.');
        $flags = substr($patterns[0], (int) strrpos($patterns[0], '/') + 1, -1);
        self::assertStringNotContainsString('u', $flags);
        self::assertStringContainsString('D', $flags);
    }
}
