<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Directory\ValueObject;

use App\Domain\Directory\Exception\InvalidRoomName;
use App\Domain\Directory\ValueObject\RoomName;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** directory-rooms-equipment AC-1. */
final class RoomNameTest extends TestCase
{
    public function testTrimsAsciiSpacesAndKeepsTheRest(): void
    {
        self::assertSame('Live room', RoomName::fromString('  Live room  ')->toString());
    }

    public function testAcceptsOneAndSixtyCharacters(): void
    {
        $sixty = str_repeat('ж', RoomName::MAX_LENGTH);

        self::assertSame('A', RoomName::fromString('A')->toString());
        self::assertSame($sixty, RoomName::fromString($sixty)->toString());
    }

    public function testRefusesBlankAndSixtyOneCharactersWithAFixedMessage(): void
    {
        foreach (['', '   ', str_repeat('ж', 61)] as $input) {
            try {
                RoomName::fromString($input);
                self::fail('Expected InvalidRoomName for length '.mb_strlen($input));
            } catch (InvalidRoomName $e) {
                self::assertSame('Enter a room name of 1–60 characters.', $e->getMessage());
            }
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refused(): iterable
    {
        yield 'trailing NUL is refused, not trimmed' => ["Live room\0"];
        yield 'leading NUL' => ["\0Live room"];
        yield 'NUL inside' => ["Live\0room"];
        yield 'tab' => ["Live\troom"];
        yield 'newline inside' => ["Live\nroom"];
        yield 'trailing newline' => ["Live room\n"];
        yield 'DEL' => ["Live\x7Froom"];
        yield 'invalid UTF-8' => ["Live roo\xC3"];
    }

    #[DataProvider('refused')]
    public function testRefusesControlCharactersAndInvalidUtf8WithoutEchoingTheInput(string $input): void
    {
        try {
            RoomName::fromString($input);
            self::fail('Expected InvalidRoomName.');
        } catch (InvalidRoomName $e) {
            self::assertStringNotContainsString('Live', $e->getMessage());
            self::assertContains($e->getMessage(), [
                'The room name contains characters that aren\'t allowed.',
                'Enter a room name of 1–60 characters.',
            ]);
        }
    }

    public function testKeyFoldsCaseSoTwoSpellingsShareIt(): void
    {
        self::assertSame(RoomName::fromString('LIVE Room')->key(), RoomName::fromString('live room')->key());
        self::assertNotSame(RoomName::fromString('Live room')->key(), RoomName::fromString('Live rooms')->key());
    }

    public function testKeyOfASixtyCharacterNameWithDottedCapitalIStaysSixtyCharacters(): void
    {
        $name = RoomName::fromString('İ'.str_repeat('a', 59));

        self::assertSame(60, mb_strlen($name->toString()));
        self::assertSame(60, mb_strlen($name->key()));
    }

    public function testEqualsComparesTheTrimmedTextCaseSensitively(): void
    {
        self::assertTrue(RoomName::fromString(' Live room')->equals(RoomName::fromString('Live room')));
        self::assertFalse(RoomName::fromString('Live room')->equals(RoomName::fromString('live room')));
    }
}
