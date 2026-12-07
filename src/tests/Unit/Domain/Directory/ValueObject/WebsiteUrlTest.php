<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Directory\ValueObject;

use App\Domain\Directory\Exception\InvalidWebsiteUrl;
use App\Domain\Directory\ValueObject\WebsiteUrl;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/** directory-provider-profile AC-4 (website) — plan D7. */
final class WebsiteUrlTest extends TestCase
{
    #[TestWith(['https://soundgarage.se', 'https://soundgarage.se'])]
    #[TestWith(['http://soundgarage.se/book?room=2#top', 'http://soundgarage.se/book?room=2#top'])]
    #[TestWith(['HTTPS://Sound-Garage.se', 'HTTPS://Sound-Garage.se'])]
    #[TestWith(['soundgarage.se/book', 'https://soundgarage.se/book'])]
    #[TestWith(['  soundgarage.se  ', 'https://soundgarage.se'])]
    #[TestWith(['https://studio.example.com:8443/x', 'https://studio.example.com:8443/x'])]
    #[TestWith(['https://xn--bcher-kva.de', 'https://xn--bcher-kva.de'])]
    public function testAcceptsAndStoresTheCanonicalString(string $input, string $stored): void
    {
        self::assertSame($stored, WebsiteUrl::fromInput($input)->toString());
    }

    public function testAcceptsTwoHundredBytesAndRefusesTwoHundredAndOne(): void
    {
        $prefix = 'https://x.se/';
        $ok = $prefix.str_repeat('a', WebsiteUrl::MAX_LENGTH - \strlen($prefix));
        self::assertSame(200, \strlen($ok));
        self::assertSame($ok, WebsiteUrl::fromInput($ok)->toString());

        $this->expectException(InvalidWebsiteUrl::class);
        WebsiteUrl::fromInput($ok.'a');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refused(): iterable
    {
        yield 'javascript' => ['javascript:alert(1)'];
        yield 'mixed-case javascript' => ['JaVaScRiPt:alert(1)'];
        yield 'data' => ['data:text/html,<script>alert(1)</script>'];
        yield 'ftp' => ['ftp://x.se'];
        yield 'no host' => ['https://'];
        yield 'localhost' => ['https://localhost'];
        yield 'leading hyphen label' => ['https://-bad.se'];
        yield 'single label' => ['https://soundgarage'];
        yield 'space in host' => ['https://sound garage.se'];
        yield 'double quote in path' => ['https://x.se/"onmouseover='];
        yield 'angle bracket in path' => ['https://x.se/<b>'];
        yield 'backslash in path' => ['https://x.se/\\'];
        yield 'IDN host (punycode only)' => ['https://bücher.de'];
        yield 'trailing NUL' => ["https://x.se\0"];
        yield 'trailing newline' => ["https://x.se\n"];
        yield 'empty' => [''];
    }

    #[DataProvider('refused')]
    public function testRefusesEverythingOutsideTheWhitelist(string $input): void
    {
        $this->expectException(InvalidWebsiteUrl::class);

        WebsiteUrl::fromInput($input);
    }

    public function testTheRefusalMessageIsFixedAndEchoesNoInput(): void
    {
        $messages = [];
        foreach (['javascript:MARKER(8855)', "https://x.se/MARKER\0", 'https://MARKER'] as $input) {
            try {
                WebsiteUrl::fromInput($input);
                self::fail('Expected a refusal for '.$input);
            } catch (InvalidWebsiteUrl $e) {
                $messages[] = $e->getMessage();
                self::assertStringNotContainsString('MARKER', $e->getMessage());
                self::assertStringNotContainsString('8855', $e->getMessage());
            }
        }

        self::assertCount(1, array_unique($messages));
        self::assertSame('Enter a web address starting with https:// — e.g. https://example.com.', $messages[0]);
    }

    public function testEqualsComparesTheCanonicalString(): void
    {
        self::assertTrue(WebsiteUrl::fromInput('x.se')->equals(WebsiteUrl::fromInput('https://x.se')));
        self::assertFalse(WebsiteUrl::fromInput('x.se')->equals(WebsiteUrl::fromInput('http://x.se')));
    }
}
