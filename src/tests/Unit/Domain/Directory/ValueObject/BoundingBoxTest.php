<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Directory\ValueObject;

use App\Domain\Directory\ValueObject\BoundingBox;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/** directory-map AC-1 (grammar), AC-2 (clamp), AC-3 (no crossing), AC-4 (canonical form). */
final class BoundingBoxTest extends TestCase
{
    // ---------------------------------------------------------------- AC-1

    #[TestWith(['11.9,57.6,12.1,57.8', 11.9, 57.6, 12.1, 57.8])]
    #[TestWith([' 11.9 ,57.6,12.1,57.8', 11.9, 57.6, 12.1, 57.8])]
    #[TestWith(['-10,-5,10,5', -10.0, -5.0, 10.0, 5.0])]
    #[TestWith(['11.12345649,57.1234565,12,58', 11.123456, 57.123457, 12.0, 58.0])]
    public function testAcceptsFourDecimalDegreesAndRoundsToSixPlaces(string $raw, float $west, float $south, float $east, float $north): void
    {
        $box = BoundingBox::fromQuery($raw);

        self::assertNotNull($box);
        self::assertSame($west, $box->west());
        self::assertSame($south, $box->south());
        self::assertSame($east, $box->east());
        self::assertSame($north, $box->north());
    }

    public function testATinyNegativeBecomesZeroNeverNegativeZero(): void
    {
        $box = BoundingBox::fromQuery('-0.0000001,-0.0000001,1,1');

        self::assertNotNull($box);
        // `0.0 === -0.0` in PHP, so compare the printed form: `-0.0` prints "-0".
        self::assertSame('0', (string) $box->west());
        self::assertSame('0', (string) $box->south());
        self::assertSame('0,0,1,1', $box->toQuery());
    }

    /** @return iterable<string, array{string}> */
    public static function malformed(): iterable
    {
        yield 'three parts' => ['1,2,3'];
        yield 'five parts' => ['1,2,3,4,5'];
        yield 'empty string' => [''];
        yield 'an empty part' => ['1,,3,4'];
        yield 'a trailing comma' => ['1,2,3,'];
        yield 'exponent' => ['1e1,2,3,4'];
        yield 'hex' => ['0x1A,2,3,4'];
        yield 'leading dot' => ['.5,2,3,4'];
        yield 'trailing dot' => ['5.,2,3,4'];
        yield 'plus sign' => ['+5,2,3,4'];
        yield 'NAN' => ['NAN,2,3,4'];
        yield 'INF' => ['1,2,INF,4'];
        yield 'decimal comma' => ['11,9,57,6,12,1'];
        yield 'a part of 33 bytes' => ['1.'.str_repeat('0', 31).',2,3,4'];
        yield 'non-ASCII digits' => ['١١,2,3,4'];
        yield 'a newline after a part' => ["11.9\n,57.6,12.1,57.8"];
        yield 'a trailing NUL' => ["11.9,57.6,12.1,57.8\0"];
        yield 'invalid UTF-8' => ["11.9,57.6,12.1,57.\xC3"];
        yield 'a four-digit integer part' => ['1000,2,3,4'];
        yield 'a tab around a part' => ["\t11.9,57.6,12.1,57.8"];
    }

    #[DataProvider('malformed')]
    public function testMalformedInputIsDroppedNotThrown(string $raw): void
    {
        self::assertNull(BoundingBox::fromQuery($raw));
    }

    public function testAPartOfExactlyThirtyTwoBytesIsAccepted(): void
    {
        $part = '1.'.str_repeat('0', 30);
        self::assertSame(32, \strlen($part));

        self::assertNotNull(BoundingBox::fromQuery($part.',2,3,4'));
    }

    // ---------------------------------------------------------------- AC-2

    public function testOutOfRangeValuesAreClampedToThePlanet(): void
    {
        $box = BoundingBox::fromQuery('-200,-95,200,95');

        self::assertNotNull($box);
        self::assertSame('-180,-90,180,90', $box->toQuery());
    }

    public function testAnEastBeyondTheAntimeridianIsClamped(): void
    {
        $box = BoundingBox::fromQuery('170,10,185,20');

        self::assertNotNull($box);
        self::assertSame(180.0, $box->east());
        self::assertSame('170,10,180,20', $box->toQuery());
    }

    public function testAWholeBoxBeyondOneEdgeCollapsesOntoItRatherThanBeingRefused(): void
    {
        // Clamping runs before D-20's comparison: both longitudes become 180, which is a valid line.
        $box = BoundingBox::fromQuery('190,10,200,20');

        self::assertNotNull($box);
        self::assertSame('180,10,180,20', $box->toQuery());
    }

    /**
     * Clamping runs BEFORE D-20's comparison (mutation (g)): these are inverted until clamped, and
     * valid after — a compare-then-clamp would drop them.
     */
    #[TestWith(['200,10,190,20', '180,10,180,20'])]
    #[TestWith(['0,100,10,95', '0,90,10,90'])]
    #[TestWith(['-190,-95,-200,-100', '-180,-90,-180,-90'])]
    public function testAnInvertedBoxThatClampsToAValidOneIsAcceptedAfterTheClamp(string $raw, string $canonical): void
    {
        $box = BoundingBox::fromQuery($raw);

        self::assertNotNull($box);
        self::assertSame($canonical, $box->toQuery());
    }

    // ---------------------------------------------------------------- AC-3

    #[TestWith(['170,10,-170,20'])]
    #[TestWith(['0,20,10,10'])]
    #[TestWith(['11.900001,57.6,11.9,57.8'])]
    public function testACrossingOrInvertedBoxIsDropped(string $raw): void
    {
        self::assertNull(BoundingBox::fromQuery($raw));
    }

    public function testAZeroWidthAndZeroHeightBoxIsAccepted(): void
    {
        $line = BoundingBox::fromQuery('5,10,5,20');
        $point = BoundingBox::fromQuery('5,10,5,10');

        self::assertNotNull($line);
        self::assertNotNull($point);
        self::assertSame('5,10,5,10', $point->toQuery());
    }

    // ---------------------------------------------------------------- AC-4

    public function testToQueryIsFixedPointWithoutTrailingZeros(): void
    {
        $box = BoundingBox::fromQuery(' 11.90 ,57.6,12.1,57.8');

        self::assertNotNull($box);
        self::assertSame('11.9,57.6,12.1,57.8', $box->toQuery());
    }

    #[TestWith(['11.9,57.6,12.1,57.8'])]
    #[TestWith(['-180,-90,180,90'])]
    #[TestWith(['0.000001,0.000002,0.000003,0.000004'])]
    #[TestWith(['-0.000001,-0.5,0,1'])]
    public function testTheCanonicalFormRoundTrips(string $raw): void
    {
        $box = BoundingBox::fromQuery($raw);
        self::assertNotNull($box);

        $again = BoundingBox::fromQuery($box->toQuery());

        self::assertEquals($box, $again);
        self::assertSame($box->toQuery(), $again?->toQuery());
    }

    public function testASmallValueIsNeverPrintedInExponentForm(): void
    {
        $box = BoundingBox::fromQuery('0.000001,0.000001,1,1');

        self::assertNotNull($box);
        self::assertSame('0.000001,0.000001,1,1', $box->toQuery());
    }
}
