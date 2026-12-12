<?php

declare(strict_types=1);

namespace App\Tests\Functional\Search;

use App\Domain\Search\ValueObject\Near;
use App\Tests\Factory\ListingFactory;
use App\Tests\Factory\UserFactory;
use App\Tests\Support\BuildsTheValuesTree;
use App\Tests\Support\ClearsRateLimiters;
use App\Tests\Support\ReadsSentryEvents;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * search-near AC-10 … AC-14 and AC-16: `/browse` with a near filter. Values tree (Instruments ›
 * Guitars › Electric; Bass), so Guitars has a breadcrumb and a child.
 */
final class BrowseNearPageTest extends WebTestCase
{
    use BuildsTheValuesTree;
    use ClearsRateLimiters;
    use ReadsSentryEvents;

    private const array PRECISE = ['lat' => '59.334567', 'lng' => '18.071234', 'km' => '25'];
    private const string CARRIED = 'near%5Blat%5D=59.35&near%5Blng%5D=18.05&near%5Bkm%5D=25';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->clearRateLimiterPool();
        $this->buildTheValuesTree();
    }

    protected function tearDown(): void
    {
        $this->clearRateLimiterPool();
        parent::tearDown();
    }

    /**
     * @param array<string, mixed> $query
     */
    private function browse(array $query): Crawler
    {
        $crawler = $this->client->request('GET', '/browse?'.http_build_query($query));
        self::assertResponseStatusCodeSame(200);

        return $crawler;
    }

    private function electricListings(int $count): void
    {
        $seller = UserFactory::createOne();
        for ($i = 0; $i < $count; ++$i) {
            ListingFactory::new()->soldBy($seller)->inCategory($this->electric)->withValues([
                $this->condition->id()->toString() => $this->optionIdOf($this->condition, 'Used'),
                $this->brand->id()->toString() => $this->optionIdOf($this->brand, 'Fender'),
            ])->titled("Near guitar {$i}")->pricedAt('100.00')->locatedAt('59.35', '18.05')
                ->published(ListingFactory::yesterdayAt(\sprintf('10:%02d:00', $i)))->create();
        }
    }

    /**
     * @return list<string> every href under `<main>` that points at /browse
     */
    private function browseLinks(Crawler $crawler): array
    {
        return array_values(array_filter(
            $crawler->filter('main.search-browse a[href]')->each(static fn (Crawler $a): string => (string) $a->attr('href')),
            static fn (string $href): bool => str_starts_with($href, '/browse'),
        ));
    }

    // ---------------------------------------------------------------- AC-10

    public function testThePreciseCentreIsShownAndCarriedSnapped(): void
    {
        $crawler = $this->browse(['near' => self::PRECISE]);

        $url = (string) $crawler->filter('main.search-browse')->attr('data-search-url');
        self::assertStringContainsString(self::CARRIED, $url);
        self::assertSame('59.35', $crawler->filter('#search-near-lat')->attr('value'));
        self::assertSame('18.05', $crawler->filter('#search-near-lng')->attr('value'));
        self::assertSame('25', $crawler->filter('#search-near-km option[selected]')->attr('value'));
        self::assertStringNotContainsString('59.334567', (string) $this->client->getResponse()->getContent());
        self::assertStringNotContainsString('18.071234', (string) $this->client->getResponse()->getContent());
    }

    // ---------------------------------------------------------------- AC-11

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function hostile(): iterable
    {
        yield 'near is a string' => [['near' => 'x']];
        yield 'lat is an array' => [['near' => ['lat' => ['1'], 'lng' => '18.05', 'km' => '25']]];
        yield 'a radius not offered' => [['near' => ['lat' => '59.35', 'lng' => '18.05', 'km' => '7']]];
        yield 'latitude out of range' => [['near' => ['lat' => '91', 'lng' => '18.05', 'km' => '25']]];
        yield 'no longitude' => [['near' => ['lat' => '59.35', 'km' => '25']]];
    }

    /**
     * @param array<string, mixed> $query
     */
    #[DataProvider('hostile')]
    public function testABadNearIsDroppedNeverRefused(array $query): void
    {
        $this->electricListings(1);
        $without = $this->browse(['category' => $this->guitars->id()->toString()])->filter('main.search-browse')->outerHtml();

        $with = $this->browse(['category' => $this->guitars->id()->toString()] + $query)->filter('main.search-browse');

        self::assertSame($without, $with->outerHtml());
        self::assertStringNotContainsString('near', (string) $with->attr('data-search-url'));
    }

    // ---------------------------------------------------------------- AC-12

    public function testEveryCarriedLinkCarriesNearAndClearFiltersDoesNot(): void
    {
        // No listing: the 0-result state (Clear filters, Search all categories) and, on page 2, "First page".
        $crawler = $this->browse(['category' => $this->guitars->id()->toString(), 'near' => self::PRECISE, 'page' => '2']);
        $links = $this->browseLinks($crawler);

        $clear = '/browse?category='.$this->guitars->id()->toString();
        $carried = array_values(array_filter($links, static fn (string $href): bool => $href !== $clear));
        self::assertContains($clear, $links, 'Clear filters is present and carries nothing.');
        self::assertGreaterThanOrEqual(5, \count($carried), 'All categories, two crumbs, the child, Search all categories, First page.');
        foreach ($carried as $href) {
            self::assertStringContainsString(self::CARRIED, $href, $href);
        }
        self::assertCount(1, $crawler->filter('main a:contains("Search all categories")'));
        self::assertCount(1, $crawler->filter('main a:contains("First page")'));
    }

    public function testThePagerLinksCarryNear(): void
    {
        $this->electricListings(21);

        $next = $this->browse(['near' => self::PRECISE])->filter('main a[rel="next"]');
        self::assertCount(1, $next);
        self::assertStringContainsString(self::CARRIED, (string) $next->attr('href'));

        $prev = $this->browse(['near' => self::PRECISE, 'page' => '2'])->filter('main a[rel="prev"]');
        self::assertCount(1, $prev);
        self::assertStringContainsString(self::CARRIED, (string) $prev->attr('href'));
    }

    // ---------------------------------------------------------------- AC-13, AC-14

    public function testTheControls(): void
    {
        $crawler = $this->browse([]);

        foreach (['#search-near-lat' => 'near[lat]', '#search-near-lng' => 'near[lng]'] as $id => $name) {
            $input = $crawler->filter('form.search-facets '.$id);
            self::assertCount(1, $input);
            self::assertSame($name, $input->attr('name'));
            self::assertSame('text', $input->attr('type'));
            self::assertSame('decimal', $input->attr('inputmode'));
            self::assertSame('', $input->attr('value'));
            foreach (['min', 'max', 'pattern', 'step'] as $attribute) {
                self::assertNull($input->attr($attribute), "{$id} must leave parsing to Near ({$attribute}).");
            }
        }

        $select = $crawler->filter('form.search-facets select#search-near-km');
        self::assertSame('near[km]', $select->attr('name'));
        self::assertSame(array_map('strval', Near::RADII_KM), $select->filter('option')->each(static fn (Crawler $o): string => (string) $o->attr('value')));
        self::assertSame(['25'], $select->filter('option[selected]')->each(static fn (Crawler $o): string => (string) $o->attr('value')));

        $help = $crawler->filter('fieldset.search-near p')->text();
        self::assertStringContainsString('rounded to about 5 km', $help);
        self::assertStringContainsString('only listings with a location are shown', $help);

        $button = $crawler->filter('button#search-near-locate');
        self::assertCount(1, $button);
        self::assertNotNull($button->attr('hidden'));
        self::assertSame('button', $button->attr('type'));
    }

    public function testTheFormWorksWithoutJavascript(): void
    {
        $this->electricListings(1);
        $crawler = $this->browse([]);

        $form = $crawler->filter('form.search-facets')->form();
        $form['near[lat]'] = '59.334567';
        $form['near[lng]'] = '18.071234';
        $form['near[km]'] = '10';
        $result = $this->client->submit($form);

        self::assertResponseStatusCodeSame(200);
        self::assertSame('1 listing', trim($result->filter('.search-total')->text()));
        self::assertStringContainsString('near%5Blat%5D=59.35&near%5Blng%5D=18.05&near%5Bkm%5D=10', (string) $result->filter('main')->attr('data-search-url'));
        self::assertSame(['10'], $result->filter('#search-near-km option[selected]')->each(static fn (Crawler $o): string => (string) $o->attr('value')));
    }

    // ---------------------------------------------------------------- AC-16

    /**
     * Reads the test `TestHandler` (every record, every channel, every level), so the scan does not
     * depend on `fingers_crossed` flushing. It first proves the request's own URI — which does carry
     * the precise value — was captured, so an empty capture cannot pass. Then it asserts nothing the
     * box can emit (the `app` channel, or warning+ on any channel: GoogleSignInPrivacyTest's set)
     * names it. Umami's `data-exclude-search` is AnalyticsSnippetTest's (unchanged).
     */
    public function testThePrecisePositionReachesNoLogAndNoSentryEvent(): void
    {
        $this->browse(['near' => self::PRECISE]);

        // Registered by config/packages/test/ only; PHPStan's container is the dev one.
        // @phpstan-ignore symfonyContainer.serviceNotFound
        $handler = self::getContainer()->get(TestHandler::class);
        self::assertInstanceOf(TestHandler::class, $handler);
        $flat = static fn (LogRecord $r): string => $r->message.' '.json_encode($r->context).' '.json_encode($r->extra);
        $records = $handler->getRecords();

        self::assertNotEmpty(
            array_filter($records, static fn (LogRecord $r): bool => str_contains(urldecode($flat($r)), '59.334567')),
            'the capture must see this request (its request_uri carries the precise value)',
        );
        foreach ($records as $record) {
            if ('app' === $record->channel || $record->level->value >= Level::Warning->value) {
                self::assertStringNotContainsString('59.334567', urldecode($flat($record)), $record->channel.': '.$record->message);
            }
        }
        foreach ($this->sentryEvents() as $event) {
            self::assertStringNotContainsString('59.334567', (string) json_encode([$event->getRequest(), $event->getExtra(), $event->getMessage()]));
        }
    }
}
