<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Directory\ValueObject;

use App\Domain\Directory\Exception\InvalidProviderAddress;
use App\Domain\Directory\ValueObject\ProviderAddress;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** directory-provider-profile AC-3 (address) — D-5. */
final class ProviderAddressTest extends TestCase
{
    public function testAcceptsThreeAndTwoHundredCharactersAndTrimsSpaces(): void
    {
        self::assertSame('abc', ProviderAddress::fromString(' abc ')->toString());
        $max = str_repeat('ö', 200);
        self::assertSame($max, ProviderAddress::fromString($max)->toString());
        self::assertSame('Första Långgatan 12, Göteborg', ProviderAddress::fromString('Första Långgatan 12, Göteborg')->toString());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refused(): iterable
    {
        yield 'two characters' => ['ab'];
        yield 'blank' => ['   '];
        yield 'two hundred and one' => [str_repeat('ö', 201)];
        yield 'newline (one line only)' => ["Gatan 1\nGöteborg"];
        yield 'tab' => ["Gatan\t1"];
        yield 'NUL' => ["Gatan 1\0"];
        yield 'invalid UTF-8' => ["Gatan \xC3"];
    }

    #[DataProvider('refused')]
    public function testRefusesWithOneFixedMessage(string $input): void
    {
        try {
            ProviderAddress::fromString($input);
            self::fail('Expected InvalidProviderAddress.');
        } catch (InvalidProviderAddress $e) {
            self::assertSame('Enter the address on one line, 3–200 characters.', $e->getMessage());
        }
    }
}
