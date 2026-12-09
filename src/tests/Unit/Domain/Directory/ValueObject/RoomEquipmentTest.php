<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Directory\ValueObject;

use App\Domain\Directory\Exception\InvalidRoomEquipment;
use App\Domain\Directory\ValueObject\RoomEquipment;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** directory-rooms-equipment AC-3. */
final class RoomEquipmentTest extends TestCase
{
    public function testEmptyIsAllowedAndIsTheEmptyString(): void
    {
        self::assertSame('', RoomEquipment::fromString('')->toString());
        self::assertSame('', RoomEquipment::fromString(" \t\n\r ")->toString());
    }

    public function testKeepsLineBreaksAndTabsInsideAndTrimsTheEdges(): void
    {
        self::assertSame("Kit\r\n\tAmp\nBass", RoomEquipment::fromString("\n Kit\r\n\tAmp\nBass \r\n")->toString());
    }

    public function testAcceptsTwoThousandEmojiAndRefusesTwoThousandAndOne(): void
    {
        self::assertSame(2000, mb_strlen(RoomEquipment::fromString(str_repeat('🥁', 2000))->toString()));

        try {
            RoomEquipment::fromString(str_repeat('🥁', 2001));
            self::fail('Expected InvalidRoomEquipment.');
        } catch (InvalidRoomEquipment $e) {
            self::assertSame('Keep the equipment list under 2,000 characters.', $e->getMessage());
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refused(): iterable
    {
        yield 'trailing NUL is refused, not trimmed' => ["Kit\0"];
        yield 'NUL inside' => ["Kit\0Amp"];
        yield 'escape' => ["Kit\x1BAmp"];
        yield 'DEL' => ["Kit\x7FAmp"];
        yield 'invalid UTF-8' => ["ab\xC3"];
    }

    #[DataProvider('refused')]
    public function testRefusesOtherControlCharactersAndInvalidUtf8(string $raw): void
    {
        try {
            RoomEquipment::fromString($raw);
            self::fail('Expected InvalidRoomEquipment.');
        } catch (InvalidRoomEquipment $e) {
            self::assertSame('The equipment list contains characters that aren\'t allowed.', $e->getMessage());
        }
    }

    public function testEqualsComparesTheText(): void
    {
        self::assertTrue(RoomEquipment::fromString('a')->equals(RoomEquipment::fromString(' a ')));
        self::assertFalse(RoomEquipment::fromString('a')->equals(RoomEquipment::fromString('b')));
    }
}
