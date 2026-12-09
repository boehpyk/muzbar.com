<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Directory\ValueObject;

use App\Domain\Directory\Exception\InvalidRoomCapacity;
use App\Domain\Directory\ValueObject\RoomCapacity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** directory-rooms-equipment AC-2 (RoomCapacity). */
final class RoomCapacityTest extends TestCase
{
    /**
     * @return iterable<string, array{string, int}>
     */
    public static function accepted(): iterable
    {
        yield 'one' => ['1', 1];
        yield 'the maximum' => ['999', 999];
        yield 'surrounding spaces' => [' 25 ', 25];
        yield 'leading zeros' => ['007', 7];
    }

    #[DataProvider('accepted')]
    public function testParsesWholeNumbers(string $raw, int $expected): void
    {
        self::assertSame($expected, RoomCapacity::fromInput($raw)->toInt());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refused(): iterable
    {
        yield 'zero' => ['0'];
        yield 'above the maximum' => ['1000'];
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
            RoomCapacity::fromInput($raw);
            self::fail('Expected InvalidRoomCapacity.');
        } catch (InvalidRoomCapacity $e) {
            self::assertSame('Enter how many people fit, from 1 to 999.', $e->getMessage());
        }
    }

    public function testFromIntEnforcesTheSameRange(): void
    {
        self::assertSame(999, RoomCapacity::fromInt(999)->toInt());
        foreach ([0, -1, 1000] as $bad) {
            try {
                RoomCapacity::fromInt($bad);
                self::fail('Expected InvalidRoomCapacity for '.$bad);
            } catch (InvalidRoomCapacity) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testEqualsComparesTheNumber(): void
    {
        self::assertTrue(RoomCapacity::fromInt(5)->equals(RoomCapacity::fromInt(5)));
        self::assertFalse(RoomCapacity::fromInt(5)->equals(RoomCapacity::fromInt(6)));
    }
}
