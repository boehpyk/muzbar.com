<?php

declare(strict_types=1);

namespace App\Tests\Functional\Editorial;

use App\Tests\Factory\ArticleFactory;
use App\Tests\Support\ClearsRateLimiters;
use App\Tests\Support\RegistersAUserWithKnownCredentials;
use App\Tests\Support\SignsInThroughTheLoginForm;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * editorial-articles AC-24 ("the Umami snippet present when configured") and the admin pages' silence.
 * The vars reach the container through `$_ENV`/`$_SERVER` set before `createClient()` boots the
 * kernel, as `AnalyticsSnippetTest` does; the unconfigured case is its control.
 */
final class ArticleAnalyticsTest extends WebTestCase
{
    use ClearsRateLimiters;
    use RegistersAUserWithKnownCredentials;
    use SignsInThroughTheLoginForm;

    private const string URL = 'https://umami.example.test/script.js';
    private const string ID = '7b6c2f0e-0000-4000-8000-000000000001';
    private const string SNIPPET = 'head script[data-website-id]';

    /** @var array<string, array{0: bool, 1: mixed, 2: bool, 3: mixed}> */
    private array $saved = [];

    protected function setUp(): void
    {
        foreach (['UMAMI_SCRIPT_URL', 'UMAMI_WEBSITE_ID'] as $name) {
            $this->saved[$name] = [\array_key_exists($name, $_ENV), $_ENV[$name] ?? null, \array_key_exists($name, $_SERVER), $_SERVER[$name] ?? null];
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->saved as $name => [$inEnv, $env, $inServer, $server]) {
            $inEnv ? $_ENV[$name] = $env : $_ENV = array_diff_key($_ENV, [$name => 1]);
            $inServer ? $_SERVER[$name] = $server : $_SERVER = array_diff_key($_SERVER, [$name => 1]);
        }
        parent::tearDown();
    }

    private function boot(string $url, string $id): KernelBrowser
    {
        foreach (['UMAMI_SCRIPT_URL' => $url, 'UMAMI_WEBSITE_ID' => $id] as $name => $value) {
            $_ENV[$name] = $_SERVER[$name] = $value;
        }
        $client = static::createClient();
        $client->disableReboot();
        $this->clearRateLimiterPool();

        return $client;
    }

    public function testTheArticleAndIndexPagesRenderOneSnippetInTheHeadWhenConfigured(): void
    {
        $client = $this->boot(self::URL, self::ID);
        ArticleFactory::new()->slugged('store')->published()->create();

        foreach (['/news/store', '/news'] as $path) {
            $page = $client->request('GET', $path);

            self::assertCount(1, $page->filter('script[data-website-id]'), $path);
            self::assertSame(self::URL, $page->filter(self::SNIPPET)->attr('src'), $path);
        }
    }

    public function testNoArticlePageRendersTheSnippetWhenUnconfigured(): void
    {
        $client = $this->boot('', '');
        ArticleFactory::new()->slugged('store')->published()->create();

        self::assertCount(0, $client->request('GET', '/news/store')->filter('script[data-website-id]'));
    }

    public function testTheAdminArticlePagesRenderNoSnippetEvenWhenConfigured(): void
    {
        $client = $this->boot(self::URL, self::ID);
        $this->registerUserWithKnownCredentials('ada@example.com', 'a-correct-password-1', verified: true, admin: true);
        $id = ArticleFactory::new()->create()->id()->toString();
        $this->signInThroughTheLoginForm($client, 'ada@example.com', 'a-correct-password-1');

        foreach (['/admin/articles', '/admin/articles/new', '/admin/articles/'.$id.'/edit'] as $path) {
            self::assertCount(0, $client->request('GET', $path)->filter('script[data-website-id]'), $path);
        }
    }
}
