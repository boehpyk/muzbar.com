<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Tests\Support\ClearsMediaDir;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** article-header-image AC-23: `disk` on `/health/ready` is reported, never gated on. */
final class DiskHealthTest extends WebTestCase
{
    use ClearsMediaDir;

    protected function setUp(): void
    {
        $this->clearMediaDir();
    }

    protected function tearDown(): void
    {
        $this->clearMediaDir();
        parent::tearDown();
    }

    private function ready(): string
    {
        $client = static::createClient();
        $client->request('GET', '/health/ready');
        self::assertResponseStatusCodeSame(200);

        return (string) $client->getResponse()->getContent();
    }

    public function testAReadableDiskReportsItsUseInPercent(): void
    {
        mkdir(self::mediaDir(), 0o755, true);

        $body = $this->ready();

        self::assertSame(1, preg_match('/"disk":\{"low":(true|false),"used_percent":(\d{1,3})\}/', $body, $m), $body);
        $expected = (int) floor(100 * (1 - (float) disk_free_space(self::mediaDir()) / (float) disk_total_space(self::mediaDir())));
        self::assertEqualsWithDelta($expected, (int) ($m[2] ?? -1), 1);
        self::assertSame((int) ($m[2] ?? -1) >= 90 ? 'true' : 'false', $m[1] ?? null);
    }

    public function testAnUnreadableDiskIsLowAndStillReady(): void
    {
        self::assertDirectoryDoesNotExist(self::mediaDir());

        self::assertStringContainsString('"disk":{"low":true,"used_percent":null}', $this->ready());
    }
}
