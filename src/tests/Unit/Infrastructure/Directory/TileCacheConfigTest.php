<?php

declare(strict_types=1);

namespace App\Tests\Unit\Infrastructure\Directory;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * directory-map AC-21: the nginx tile cache (ADR-0038). The one place that decides what the box tells
 * OpenStreetMap about a visitor is a config file, so a config file is what is scanned. Reads
 * `docker/nginx/default.conf` (prod) and `dev.conf`, which sit outside `src/` and so are skipped
 * inside the dev container — CI, a repository checkout, reads them (the `DefaultScheduleTest` shape).
 */
final class TileCacheConfigTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function confs(): iterable
    {
        yield 'default.conf (prod)' => ['default.conf'];
        yield 'dev.conf' => ['dev.conf'];
    }

    private function conf(string $name): string
    {
        $path = \dirname(__DIR__, 5).'/docker/nginx/'.$name;
        if (!is_file($path)) {
            self::markTestSkipped('docker/nginx is outside the dev container; CI (a repository checkout) reads it.');
        }

        // Comments may name a forbidden header to forbid it.
        return preg_replace('/^\s*#.*$/m', '', (string) file_get_contents($path)) ?? '';
    }

    /** @return array{pattern: string, body: string} */
    private function tileLocation(string $name): array
    {
        $conf = $this->conf($name);
        preg_match_all('/location\s+(?:~\*?\s+)?("[^"]*"|\S+)\s*\{(.*?)\n\s{4}\}/s', $conf, $all, \PREG_SET_ORDER);
        $tiles = array_values(array_filter($all, static fn (array $m): bool => str_contains($m[1], '/tiles')));

        self::assertCount(1, $tiles, 'Exactly one location may match /tiles paths.');

        return ['pattern' => trim($tiles[0][1], '"'), 'body' => $tiles[0][2]];
    }

    /** @return list<string> the header names set toward the upstream */
    private function headersSet(string $body): array
    {
        preg_match_all('/proxy_set_header\s+(\S+)/i', $body, $m);

        return $m[1];
    }

    #[DataProvider('confs')]
    public function testTheLocationMatchesZoomZeroToNineteenPngOnly(string $name): void
    {
        $regex = '#'.$this->tileLocation($name)['pattern'].'#';

        foreach (['/tiles/0/0/0.png', '/tiles/9/123/456.png', '/tiles/10/1/1.png', '/tiles/19/524287/524287.png', '/tiles/19/999999/999999.png'] as $path) {
            self::assertSame(1, preg_match($regex, $path), $path.' is a tile');
        }
        foreach (['/tiles/20/0/0.png', '/tiles/0/0/0.jpg', '/tiles/00/0/0.png', '/tiles/a/0/0.png', '/tiles/1/1234567/1.png', '/tiles/1/2/3.png/x', '/tiles/1/2/3.pngx', '/tiles/../0/0.png', '/tiles/1/2/3.png%0a'] as $path) {
            self::assertSame(0, preg_match($regex, $path), $path.' is not a tile');
        }
    }

    #[DataProvider('confs')]
    public function testItProxiesToOsmWithoutForwardingAnyClientHeader(string $name): void
    {
        $body = $this->tileLocation($name)['body'];

        self::assertStringContainsString('proxy_pass https://tile.openstreetmap.org/', $body);
        self::assertMatchesRegularExpression('/^\s*proxy_pass_request_headers\s+off;/m', $body);
        self::assertMatchesRegularExpression('/^\s*proxy_ssl_server_name\s+on;/m', $body);
        self::assertMatchesRegularExpression('/^\s*proxy_ssl_verify\s+on;/m', $body);
        self::assertMatchesRegularExpression('/^\s*limit_except\s+GET\s*\{\s*deny\s+all;\s*\}/m', $body);

        $headers = array_map('strtolower', $this->headersSet($body));
        self::assertEqualsCanonicalizing(['host', 'user-agent', 'referer'], $headers, 'Only these three leave the box.');
        foreach ($headers as $header) {
            self::assertDoesNotMatchRegularExpression('/^(cookie|x-forwarded-.*|forwarded|x-real-ip|authorization|accept-language)$/', $header);
        }
    }

    #[DataProvider('confs')]
    public function testTheUserAgentNamesTheSiteAndTheContactAndTheRefererIsOurs(string $name): void
    {
        $body = $this->tileLocation($name)['body'];

        self::assertMatchesRegularExpression('/proxy_set_header\s+User-Agent\s+"[^"]*muzbar\.com[^"]*\$\{TILE_PROXY_CONTACT\}[^"]*"/', $body);
        self::assertMatchesRegularExpression('#proxy_set_header\s+Referer\s+"https://muzbar\.com/";#', $body);
    }

    #[DataProvider('confs')]
    public function testItCachesFor7DaysAndServesStaleWhenTheUpstreamFails(string $name): void
    {
        $body = $this->tileLocation($name)['body'];

        self::assertMatchesRegularExpression('/^\s*proxy_cache\s+\w+;/m', $body);
        self::assertMatchesRegularExpression('/^\s*proxy_cache_valid\s+200\s+7d;/m', $body);
        self::assertMatchesRegularExpression('#^\s*proxy_cache_key\s+"tiles/\$1/\$2/\$3";#m', $body, 'The key must not include the query string.');
        self::assertMatchesRegularExpression('/^\s*proxy_cache_use_stale\s+[^;]*\berror\b[^;]*\btimeout\b[^;]*\bupdating\b[^;]*;/m', $body);
    }

    #[DataProvider('confs')]
    public function testTheCacheZoneTheLocationUsesIsDeclared(string $name): void
    {
        $conf = $this->conf($name);
        if (1 !== preg_match('/^\s*proxy_cache\s+(\w+);/m', $this->tileLocation($name)['body'], $zone)) {
            self::fail('The tile location names no cache zone.');
        }

        self::assertMatchesRegularExpression('/^\s*proxy_cache_path\s+\S+\s+[^;]*keys_zone='.$zone[1].':/m', $conf);
    }
}
