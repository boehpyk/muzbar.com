<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Directory\ValueObject;

use App\Domain\Directory\Exception\InvalidRoomArea;
use App\Domain\Directory\ValueObject\RoomArea;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** directory-rooms-equipment AC-2 (RoomArea). */
final class RoomAreaTest extends TestCase
{
    /**
     * @return iterable<string, array{string, int}>
     */
    public static function accepted(): iterable
    {
        yield 'one' => ['1', 1];
        yield 'the maximum' => ['9999', 9999];
        yield 'surrounding spaces' => [' 25 ', 25];
        yield 'leading zeros' => ['007', 7];
    }

    #[DataProvider('accepted')]
    public function testParsesWholeNumbers(string $raw, int $expected): void
    {
        self::assertSame($expected, RoomArea::fromInput($raw)->toInt());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refused(): iterable
    {
        yield 'zero' => ['0'];
        yield 'above the maximum' => ['10000'];
        yield 'decimal point' => ['12.5'];
        yield 'decimal comma' => ['12,5'];
        yield 'exponent' => ['1e3'];
        yield 'hex' => ['0x10'];
        yield 'negative' => ['-5'];
        yield 'plus sign' => ['+5'];
        yield 'arabic-indic digits' => ['٢٥'];
        yield 'trailing NUL' => ["25\0"];
        yield 'trailing newline' => ["25\n"];
        yield 'letters' => ['abc'];
        yield 'empty' => [''];
    }

    #[DataProvider('refused')]
    public function testRefusesAnythingElseWithAFixedMessage(string $raw): void
    {
        try {
            RoomArea::fromInput($raw);
            self::fail('Expected InvalidRoomArea.');
        } catch (InvalidRoomArea $e) {
            self::assertSame('Enter the size in whole square metres, from 1 to 9999.', $e->getMessage());
        }
    }

    public function testFromIntEnforcesTheSameRange(): void
    {
        self::assertSame(9999, RoomArea::fromInt(9999)->toInt());
        foreach ([0, -1, 10000] as $bad) {
            try {
                RoomArea::fromInt($bad);
                self::fail('Expected InvalidRoomArea for '.$bad);
            } catch (InvalidRoomArea) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testEqualsComparesTheNumber(): void
    {
        self::assertTrue(RoomArea::fromInt(5)->equals(RoomArea::fromInt(5)));
        self::assertFalse(RoomArea::fromInt(5)->equals(RoomArea::fromInt(6)));
    }
}
