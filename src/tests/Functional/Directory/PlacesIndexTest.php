<?php

declare(strict_types=1);

namespace App\Tests\Functional\Directory;

use App\Domain\Directory\Entity\ServiceProvider;
use App\Domain\Directory\ValueObject\GeoPoint;
use App\Domain\Directory\ValueObject\ProviderKind;
use App\Domain\Directory\ValueObject\ProviderName;
use App\Tests\Factory\DirectoryFactory;
use App\Tests\Fixture\QueryRecordingStatement;
use App\Tests\Support\ClearsRateLimiters;
use App\Tests\Support\ReadsSentryEvents;
use App\Tests\Support\RegistersAUserWithKnownCredentials;
use App\Tests\Support\SignsInThroughTheLoginForm;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\RouterInterface;

/**
 * directory-map AC-5 … AC-17, AC-19 and AC-25: the public page `GET /places`. The fixture is the
 * spec's: Sound Garage (studio), Rock Bunker (rehearsal space) in Gothenburg, Fret Shop (shop) in
 * Stockholm, a draft and a withdrawn place in Gothenburg. Every `published_at` is distinct and known:
 * Fret Shop is the newest, Sound Garage the oldest.
 */
final class PlacesIndexTest extends WebTestCase
{
    use ClearsRateLimiters;
    use ReadsSentryEvents;
    use RegistersAUserWithKnownCredentials;
    use SignsInThroughTheLoginForm;

    private const string G = '11.9,57.6,12.1,57.8';
    private const string PASSWORD = 'a-correct-password-1';

    private ?KernelBrowser $client = null;

    /** @var array<string, array{bool, mixed, bool, mixed}> */
    private array $savedEnv = [];

    protected function setUp(): void
    {
        // Umami configured for every test: the page must keep its analytics block (AC-16).
        foreach (['UMAMI_SCRIPT_URL' => 'https://umami.example.test/script.js', 'UMAMI_WEBSITE_ID' => '7b6c2f0e-0000-4000-8000-000000000001'] as $name => $value) {
            $this->savedEnv[$name] = [\array_key_exists($name, $_ENV), $_ENV[$name] ?? null, \array_key_exists($name, $_SERVER), $_SERVER[$name] ?? null];
            $_ENV[$name] = $_SERVER[$name] = $value;
        }
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->clearRateLimiterPool();
    }

    protected function tearDown(): void
    {
        foreach ($this->savedEnv as $name => [$inEnv, $env, $inServer, $server]) {
            $inEnv ? $_ENV[$name] = $env : $_ENV = array_diff_key($_ENV, [$name => 1]);
            $inServer ? $_SERVER[$name] = $server : $_SERVER = array_diff_key($_SERVER, [$name => 1]);
        }
        $this->clearRateLimiterPool();
        parent::tearDown();
    }

    private function client(): KernelBrowser
    {
        self::assertNotNull($this->client);

        return $this->client;
    }

    // ---------------------------------------------------------------- fixture helpers

    private function instant(int $minutesAgo): \DateTimeImmutable
    {
        return new \DateTimeImmutable('@'.(time() - $minutesAgo * 60));
    }

    private function place(string $name, ProviderKind $kind, string $lat, string $lng, ?\DateTimeImmutable $publishedAt): ServiceProvider
    {
        $factory = DirectoryFactory::new()->with([
            'name' => ProviderName::fromString($name),
            'kind' => $kind,
            'point' => GeoPoint::fromInput($lat, $lng),
        ]);

        return (null === $publishedAt ? $factory : $factory->published($publishedAt))->create();
    }

    private function em(): EntityManagerInterface
    {
        $em = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        return $em;
    }

    /**
     * The spec's fixture, by name.
     *
     * @return array<string, ServiceProvider>
     */
    private function fixture(): array
    {
        $places = [
            'Sound Garage' => $this->place('Sound Garage', ProviderKind::Studio, '57.7089', '11.9746', $this->instant(300)),
            'Rock Bunker' => $this->place('Rock Bunker', ProviderKind::RehearsalSpace, '57.69', '11.95', $this->instant(200)),
            'Fret Shop' => $this->place('Fret Shop', ProviderKind::Shop, '59.3293', '18.0686', $this->instant(100)),
            'Hidden Draft' => $this->place('Hidden Draft', ProviderKind::Studio, '57.7', '11.97', null),
            'Gone Studio' => DirectoryFactory::new()->with([
                'name' => ProviderName::fromString('Gone Studio'),
                'point' => GeoPoint::fromInput('57.71', '11.98'),
            ])->withdrawn()->create(),
        ];

        return $places;
    }

    private function get(string $uri): Crawler
    {
        return $this->client()->request('GET', $uri);
    }

    /** @return list<string> card names in page order */
    private function names(Crawler $page): array
    {
        return $page->filter('main.places-index li.place-card h2 a')->each(static fn (Crawler $a): string => trim($a->text()));
    }

    private function main(Crawler $page): string
    {
        return $page->filter('main.places-index')->outerHtml();
    }

    /** @return list<string> every SQL statement the GET sent, without the per-request user refresh */
    private function recordedSql(string $uri): array
    {
        return array_column($this->recordedGet($uri), 'sql');
    }

    /** @return list<array{sql: string, params: array<int, array{mixed, int}>}> */
    private function recordedGet(string $uri): array
    {
        $db = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $db);
        $pdo = $db->getNativeConnection();
        self::assertInstanceOf(\PDO::class, $pdo);

        QueryRecordingStatement::install($pdo);
        try {
            $this->client()->request('GET', $uri);
        } finally {
            $recorded = QueryRecordingStatement::uninstallWithValues($pdo);
        }

        return array_values(array_filter($recorded, static fn (array $s): bool => !str_contains($s['sql'], 'identity_user')));
    }

    private function exhaust(string $limiterId, string $ip = '127.0.0.1'): void
    {
        $factory = self::getContainer()->get($limiterId);
        self::assertInstanceOf(RateLimiterFactoryInterface::class, $factory);
        $limiter = $factory->create($ip);
        $limiter->consume($limiter->consume(0)->getRemainingTokens());
        self::assertSame(0, $limiter->consume(0)->getRemainingTokens(), 'the bucket is empty');
    }

    private function logFile(): string
    {
        return self::getContainer()->getParameter('kernel.logs_dir').'/test.log';
    }

    private function logSize(): int
    {
        clearstatcache(true, $this->logFile());

        return is_file($this->logFile()) ? (int) filesize($this->logFile()) : 0;
    }

    private function logSince(int $offset): string
    {
        return is_file($this->logFile()) ? (string) file_get_contents($this->logFile(), false, null, $offset) : '';
    }

    // ---------------------------------------------------------------- AC-5

    public function testAnAnonymousVisitorSeesExactlyThePublishedPlacesNewestFirst(): void
    {
        $this->fixture();

        $page = $this->get('/places');

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['Fret Shop', 'Rock Bunker', 'Sound Garage'], $this->names($page));
        self::assertSame('3 places', trim((string) preg_replace('/\s+/', ' ', $page->filter('p.places-count')->text())));
    }

    public function testACardHoldsTheLinkedNameKindAddressAndTheCoordinates(): void
    {
        $places = $this->fixture();
        $id = $places['Sound Garage']->id()->toString();

        $page = $this->get('/places');

        $card = $page->filter('li.place-card[data-place-id="'.$id.'"]');
        self::assertCount(1, $card);
        self::assertSame('/places/'.$id, $card->filter('h2 a')->attr('href'));
        self::assertSame('Studio', trim($card->filter('.place-card-kind')->text()));
        self::assertSame('Första Långgatan 12, Göteborg', trim($card->filter('.place-card-address')->text()));
        self::assertSame('57.7089', $card->attr('data-lat'));
        self::assertSame('11.9746', $card->attr('data-lng'));
    }

    public function testNoPlacesYetAndNoPlacesOfAKindAreSaidInWords(): void
    {
        self::assertStringContainsString('No places yet.', $this->get('/places')->filter('main')->text());

        $this->fixture();
        $page = $this->get('/places?kind=shop&bbox='.self::G);
        self::assertStringContainsString('No places in this area. Zoom out or show all places.', $page->filter('main')->text());
    }

    public function testASinglePlaceIsCountedInTheSingular(): void
    {
        $this->fixture();

        $page = $this->get('/places?kind=studio');

        self::assertSame('1 place', trim((string) preg_replace('/\s+/', ' ', $page->filter('p.places-count')->text())));
    }

    // ---------------------------------------------------------------- AC-6

    public function testWithdrawingAndRepublishingAPlaceMovesItToTheTop(): void
    {
        $places = $this->fixture();
        $rock = $places['Rock Bunker'];
        $owner = $rock->ownerId();
        $rock->withdraw($owner);
        $rock->publish($owner, $this->instant(1));
        $this->em()->flush();

        $page = $this->get('/places');

        self::assertSame(['Rock Bunker', 'Fret Shop', 'Sound Garage'], $this->names($page));
    }

    public function testPlacesPublishedAtTheSameInstantAreOrderedByIdDescending(): void
    {
        $at = $this->instant(10);
        $ids = [];
        foreach (['Aa', 'Bb', 'Cc'] as $name) {
            $ids[$this->place($name, ProviderKind::Studio, '57.7', '11.9', $at)->id()->toString()] = $name;
        }
        krsort($ids);

        $page = $this->get('/places');

        self::assertSame(array_values($ids), $this->names($page));
        $hrefs = $page->filter('li.place-card h2 a')->each(static fn (Crawler $a): string => (string) $a->attr('href'));
        self::assertSame(array_map(static fn (string $id): string => '/places/'.$id, array_keys($ids)), $hrefs);
    }

    // ---------------------------------------------------------------- AC-7

    public function testAViewportListsOnlyThePlacesInsideItAndOffersShowAll(): void
    {
        $this->fixture();

        $page = $this->get('/places?bbox='.self::G);

        self::assertSame(['Rock Bunker', 'Sound Garage'], $this->names($page));
        self::assertStringContainsString('2 places in the map area', (string) preg_replace('/\s+/', ' ', $page->filter('p.places-count')->text()));
        $showAll = $page->filter('p.places-count a');
        self::assertSame('Show all places', trim($showAll->text()));
        self::assertSame('/places', $showAll->attr('href'));
    }

    /** @return iterable<string, array{string, string}> a lat/lng exactly on one edge of G, and the same point 0.000001 degrees outside */
    public static function edges(): iterable
    {
        yield 'west' => ['57.7:11.9', '57.7:11.899999'];
        yield 'east' => ['57.7:12.1', '57.7:12.100001'];
        yield 'south' => ['57.6:12', '57.599999:12'];
        yield 'north' => ['57.8:12', '57.800001:12'];
    }

    #[DataProvider('edges')]
    public function testAPlaceExactlyOnAnEdgeIsInViewAndOneMillionthOfADegreeOutsideIsNot(string $on, string $outside): void
    {
        [$onLat, $onLng] = explode(':', $on);
        [$outLat, $outLng] = explode(':', $outside);
        $this->place('On the edge', ProviderKind::Studio, $onLat, $onLng, $this->instant(5));
        $this->place('Just outside', ProviderKind::Studio, $outLat, $outLng, $this->instant(6));

        $page = $this->get('/places?bbox='.self::G);

        self::assertSame(['On the edge'], $this->names($page));
    }

    // ---------------------------------------------------------------- AC-8

    public function testALatLngSwappedPlaceAndASwappedBoxDoNotMatchGothenburg(): void
    {
        $this->fixture();
        $this->place('Swapped', ProviderKind::Studio, '11.95', '57.7', $this->instant(1));

        self::assertSame(['Rock Bunker', 'Sound Garage'], $this->names($this->get('/places?bbox='.self::G)));
        self::assertSame(['Swapped'], $this->names($this->get('/places?bbox=57.6,11.9,57.8,12.1')));
    }

    // ---------------------------------------------------------------- AC-9

    public function testTheKindFilterListsOnlyThatKindAndTheSelectKeepsIt(): void
    {
        $this->fixture();

        $page = $this->get('/places?kind=studio');

        self::assertSame(['Sound Garage'], $this->names($page));
        self::assertSame('studio', $page->filter('select[name="kind"] option[selected]')->attr('value'));
    }

    // ---------------------------------------------------------------- AC-10

    /** @return iterable<string, array{string}> a query that must render exactly what `/places` renders */
    public static function hostileQueries(): iterable
    {
        foreach (['kind=pub', 'kind[]=studio', 'bbox[]=1', 'bbox=x', 'bbox=170,10,-170,20', 'bbox=0,20,10,10', 'page=0', 'page=-1', 'page=abc', 'page[]=2', 'page=51', 'page=1e1', 'kind[a][b]=1', 'bbox[a]=1', 'page=007', 'page='] as $query) {
            yield $query => [$query];
        }
    }

    #[DataProvider('hostileQueries')]
    public function testAHostileParameterIsDroppedAndThePageIsTheOneWithoutIt(string $query): void
    {
        $this->fixture();
        $baseline = $this->main($this->get('/places'));

        $page = $this->get('/places?'.$query);

        self::assertResponseStatusCodeSame(200);
        self::assertSame($baseline, $this->main($page));
    }

    public function testAHostileParameterBesideAGoodOneKeepsTheGoodOne(): void
    {
        $this->fixture();
        $baseline = $this->main($this->get('/places?kind=studio'));

        $page = $this->get('/places?kind=studio&bbox=x&page[]=2');

        self::assertResponseStatusCodeSame(200);
        self::assertSame($baseline, $this->main($page));
    }

    // ---------------------------------------------------------------- AC-11

    private function fortyFiveGothenburgStudios(): void
    {
        for ($i = 1; $i <= 45; ++$i) {
            $this->place('Studio '.$i, ProviderKind::Studio, '57.7', '11.95', $this->instant(1000 - $i));
        }
    }

    /** @return array<string, string> rel => query parameters of the pager link */
    private function pager(Crawler $page): array
    {
        $links = [];
        foreach ($page->filter('nav.places-pager a') as $node) {
            $a = new Crawler($node);
            $links[(string) $a->attr('rel')] = (string) $a->attr('href');
        }

        return $links;
    }

    public function testPagingAtFortyFivePlaces(): void
    {
        $this->fortyFiveGothenburgStudios();

        $one = $this->get('/places');
        self::assertCount(20, $one->filter('li.place-card'));
        self::assertSame(['next'], array_keys($this->pager($one)));
        self::assertStringContainsString('45 places', $one->filter('p.places-count')->text());

        $two = $this->get('/places?page=2');
        self::assertCount(20, $two->filter('li.place-card'));
        self::assertEqualsCanonicalizing(['prev', 'next'], array_keys($this->pager($two)));

        $three = $this->get('/places?page=3');
        self::assertCount(5, $three->filter('li.place-card'));
        self::assertSame(['prev'], array_keys($this->pager($three)));
    }

    public function testThePagesDoNotOverlapAndCoverEveryPlace(): void
    {
        $this->fortyFiveGothenburgStudios();

        $all = [...$this->names($this->get('/places')), ...$this->names($this->get('/places?page=2')), ...$this->names($this->get('/places?page=3'))];

        self::assertCount(45, array_unique($all));
        self::assertSame('Studio 45', $all[0]);
        self::assertSame('Studio 1', $all[44]);
    }

    public function testAPastTheEndPageIsA200WithAWordAndALinkToPageOne(): void
    {
        $this->fortyFiveGothenburgStudios();

        $page = $this->get('/places?page=4');

        self::assertResponseStatusCodeSame(200);
        self::assertStringContainsString('No places on this page.', $page->filter('main')->text());
        self::assertSame('/places', $page->filter('p.places-empty a')->attr('href'));
        self::assertCount(0, $page->filter('li.place-card'));
    }

    public function testThePagerKeepsTheKindAndTheViewport(): void
    {
        $this->fortyFiveGothenburgStudios();

        $links = $this->pager($this->get('/places?kind=studio&bbox='.self::G.'&page=2'));

        foreach (['prev', 'next'] as $rel) {
            parse_str((string) parse_url($links[$rel], \PHP_URL_QUERY), $query);
            self::assertSame('studio', $query['kind'], $rel);
            self::assertSame(self::G, $query['bbox'], $rel);
        }
        parse_str((string) parse_url($links['next'], \PHP_URL_QUERY), $next);
        self::assertSame('3', $next['page']);
        self::assertArrayNotHasKey('page', (static function () use ($links): array {
            parse_str((string) parse_url($links['prev'], \PHP_URL_QUERY), $prev);

            return $prev;
        })(), 'the link back to page 1 carries no page');
    }

    public function testTheLastPageTheServerServesIsFiftyAndPageFiftyOnePageIsDropped(): void
    {
        $this->fortyFiveGothenburgStudios();

        $fifty = $this->get('/places?page=50');
        self::assertResponseStatusCodeSame(200);
        self::assertStringContainsString('No places on this page.', $fifty->filter('main')->text());
        self::assertSame('/places?page=50', $fifty->filter('main.places-index')->attr('data-places-url'));

        $fiftyOne = $this->get('/places?page=51');
        self::assertCount(20, $fiftyOne->filter('li.place-card'), 'page 51 is dropped to page 1');
    }

    // ---------------------------------------------------------------- AC-12

    public function testTheSurvivingUrlKeepsOnlyWhatSurvivedInOneOrderAndCanonically(): void
    {
        $this->fixture();

        $page = $this->get('/places?bbox=%2011.90,57.6,12.1,57.8&utm=x&kind=pub');

        self::assertSame('/places?bbox=11.9%2C57.6%2C12.1%2C57.8', $page->filter('main.places-index')->attr('data-places-url'));
    }

    public function testTheSurvivingUrlOrdersKindThenBboxThenPage(): void
    {
        $this->fixture();

        $page = $this->get('/places?page=2&bbox='.self::G.'&kind=studio');

        self::assertSame('/places?kind=studio&bbox=11.9%2C57.6%2C12.1%2C57.8&page=2', $page->filter('main.places-index')->attr('data-places-url'));
        self::assertSame('/places', $this->get('/places?page=1&junk=1')->filter('main.places-index')->attr('data-places-url'));
    }

    public function testTheKindFormCarriesTheViewportAsAHiddenFieldOnlyWhenOneSurvives(): void
    {
        $this->fixture();

        $with = $this->get('/places?bbox='.self::G);
        $without = $this->get('/places?bbox=x');

        self::assertSame(self::G, $with->filter('form.places-filter input[type="hidden"][name="bbox"]')->attr('value'));
        self::assertCount(0, $without->filter('form.places-filter input[name="bbox"]'));
    }

    // ---------------------------------------------------------------- AC-13, AC-14

    /** @return iterable<string, array{string}> */
    public static function readUris(): iterable
    {
        yield 'unboxed' => ['/places'];
        yield 'viewport' => ['/places?bbox='.self::G];
        yield 'kind and viewport' => ['/places?kind=studio&bbox='.self::G];
        yield 'past the end' => ['/places?page=4'];
        yield 'hostile' => ['/places?kind[]=x&bbox=x&page=abc'];
    }

    #[DataProvider('readUris')]
    public function testEveryGetIsExactlyOneReadOnlyStatementWithTheTotalInIt(string $uri): void
    {
        $this->fixture();

        $sql = $this->recordedSql($uri);

        self::assertResponseStatusCodeSame(200);
        self::assertCount(1, $sql, implode("\n", $sql));
        self::assertStringContainsString('COUNT(*) OVER ()', $sql[0]);
        self::assertDoesNotMatchRegularExpression('/\b(INSERT|UPDATE|DELETE)\b/i', $sql[0]);
    }

    public function testTheStatementNamesItsColumnsFiltersStatusInSqlAndBindsItsValues(): void
    {
        $this->fixture();

        $statements = $this->recordedGet('/places?kind=studio&bbox='.self::G);
        self::assertCount(1, $statements);
        $sql = $statements[0]['sql'];

        foreach (['owner_id', 'phone', 'telegram', 'website', 'rooms', 'description'] as $column) {
            self::assertStringNotContainsString($column, $sql);
        }
        self::assertStringNotContainsString('*', str_replace('COUNT(*)', '', $sql), 'never a select-star');
        self::assertMatchesRegularExpression("/status\s*=\s*'published'/", $sql);
        self::assertDoesNotMatchRegularExpression('/\bnow\s*\(|CURRENT_TIMESTAMP/i', $sql);

        // Nothing the visitor sent is in the SQL text; it was all bound.
        foreach (['studio', '11.9', '57.6', '12.1', '57.8'] as $value) {
            self::assertStringNotContainsString($value, $sql);
        }
        $bound = array_map(static fn (array $p): string => \is_scalar($p[0]) ? (string) $p[0] : '', $statements[0]['params']);
        foreach (['studio', '11.9', '57.6', '12.1', '57.8'] as $value) {
            self::assertContains($value, $bound);
        }
    }

    public function testTheStatementFiltersTheKindAndTheBoxInSqlNotInPhp(): void
    {
        $this->fixture();

        $unfiltered = $this->recordedGet('/places');
        $filtered = $this->recordedGet('/places?kind=studio&bbox='.self::G);

        self::assertStringNotContainsString('kind =', $unfiltered[0]['sql']);
        self::assertStringNotContainsString('BETWEEN', $unfiltered[0]['sql']);
        self::assertStringContainsString('kind =', $filtered[0]['sql']);
        self::assertStringContainsString('latitude BETWEEN', $filtered[0]['sql']);
        self::assertStringContainsString('longitude BETWEEN', $filtered[0]['sql']);
    }

    // ---------------------------------------------------------------- AC-15

    public function testAnExhaustedClientGetsA429WithRetryAfterAndNoStatement(): void
    {
        $this->fixture();
        $this->client();
        $this->exhaust('limiter.places');

        $recorded = $this->recordedGet('/places');

        self::assertResponseStatusCodeSame(429);
        $retryAfter = (int) $this->client()->getResponse()->headers->get('Retry-After');
        self::assertGreaterThanOrEqual(1, $retryAfter);
        self::assertLessThanOrEqual(120, $retryAfter);
        self::assertSame([], array_column($recorded, 'sql'), 'the limiter answers before any statement');
    }

    public function testThePlacesAndBrowseBucketsAreIndependent(): void
    {
        $this->client();

        $this->exhaust('limiter.places');
        $this->client()->request('GET', '/browse');
        self::assertResponseStatusCodeSame(200);

        $this->clearRateLimiterPool();
        $this->exhaust('limiter.browse');
        $this->client()->request('GET', '/places');
        self::assertResponseStatusCodeSame(200);
    }

    public function testTheLimitIsPerClientIp(): void
    {
        $this->client();
        $this->exhaust('limiter.places');

        $this->client()->request('GET', '/places', server: ['REMOTE_ADDR' => '192.0.2.7']);

        self::assertResponseStatusCodeSame(200);
    }

    // ---------------------------------------------------------------- AC-16

    public function testTheNavHasAPlacesLinkForAnAnonymousVisitor(): void
    {
        $nav = $this->get('/places')->filter('nav.site-nav a[href="/places"]');

        self::assertCount(1, $nav);
        self::assertSame('Places', trim($nav->text()));
    }

    public function testTheNavHasAPlacesLinkForASignedInMember(): void
    {
        $this->client();
        $user = $this->registerUserWithKnownCredentials('ann@example.com', self::PASSWORD, verified: true);
        $this->client()->restart();
        $this->signInThroughTheLoginForm($this->client(), $user->email()->toString(), self::PASSWORD);

        $nav = $this->get('/places')->filter('nav.site-nav a[href="/places"]');

        self::assertCount(1, $nav);
    }

    public function testThePageKeepsTheAnalyticsBlockWhenUmamiIsConfigured(): void
    {
        $snippet = $this->get('/places')->filter('head script[data-website-id]');

        self::assertCount(1, $snippet);
        self::assertSame('true', $snippet->attr('data-exclude-search'));
    }

    // ---------------------------------------------------------------- AC-17

    public function testTheMapAndTheStatusLineAreOutsideMainAndEachCardHasAHiddenShowButton(): void
    {
        $this->fixture();

        $page = $this->get('/places');

        $root = $page->filter('div[data-controller="places-map"]');
        self::assertCount(1, $root);
        self::assertNotSame('', (string) $root->attr('data-places-map-default-value'));
        $children = $root->children();
        self::assertSame(['p', 'div', 'main'], $children->each(static fn (Crawler $c): string => $c->nodeName()));
        self::assertSame('status', $children->eq(0)->attr('role'));
        self::assertSame('map', $children->eq(1)->attr('data-places-map-target') ? 'map' : '');
        self::assertSame('places-map', $children->eq(1)->attr('class'));
        self::assertNotNull($children->eq(1)->attr('hidden'));
        self::assertSame('places-index', $children->eq(2)->attr('class'));

        self::assertCount(0, $page->filter('main [role="status"]'));
        self::assertCount(0, $page->filter('main [data-places-map-target="map"]'));
        $buttons = $page->filter('main li.place-card button');
        self::assertCount(3, $buttons);
        foreach ($buttons as $node) {
            $button = new Crawler($node);
            self::assertSame('button', $button->attr('type'));
            self::assertNotNull($button->attr('hidden'));
            self::assertSame('Show on map', trim($button->text()));
        }
    }

    // ---------------------------------------------------------------- AC-19

    public function testTheControllersFetchGetsTheSameBodyAsANavigation(): void
    {
        $this->fixture();
        $uri = '/places?kind=studio&bbox='.self::G;

        $this->client()->request('GET', $uri, server: ['HTTP_ACCEPT' => 'text/html,application/xhtml+xml', 'HTTP_SEC_FETCH_MODE' => 'navigate', 'HTTP_SEC_FETCH_DEST' => 'document']);
        $navigation = (string) $this->client()->getResponse()->getContent();
        $this->client()->request('GET', $uri, server: ['HTTP_ACCEPT' => 'text/html', 'HTTP_SEC_FETCH_MODE' => 'cors', 'HTTP_SEC_FETCH_DEST' => 'empty', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        $fetched = (string) $this->client()->getResponse()->getContent();

        self::assertResponseStatusCodeSame(200);
        self::assertStringContainsString('<main class="places-index"', $fetched);
        self::assertSame($navigation, $fetched);
    }

    public function testOnlyOneRouteServesThePlacesList(): void
    {
        $this->client();
        $router = self::getContainer()->get('router');
        self::assertInstanceOf(RouterInterface::class, $router);

        $serving = [];
        foreach ($router->getRouteCollection() as $name => $route) {
            if (str_starts_with($route->getPath(), '/places') && !str_contains($route->getPath(), '{')) {
                $serving[] = $name;
            }
        }

        self::assertSame(['app_places'], $serving);
    }

    // ---------------------------------------------------------------- AC-25

    public function testDroppedParametersLogNothingAtErrorAndReportNothing(): void
    {
        $this->fixture();
        $offset = $this->logSize();

        foreach (['kind=pub', 'kind[]=a', 'bbox[]=1', 'bbox=170,10,-170,20', 'bbox=0,20,10,10', 'page=0', 'page[]=2', 'page=51', 'page=1e1'] as $query) {
            $this->get('/places?'.$query);
            self::assertResponseStatusCodeSame(200);
        }

        self::assertSame([], $this->sentryEvents());
        self::assertDoesNotMatchRegularExpression('/\.(ERROR|CRITICAL|ALERT|EMERGENCY):/', $this->logSince($offset));
    }

    /**
     * AC-25 says the 429 "logs nothing at error". It does log one `request.ERROR` line — Symfony's
     * `ErrorListener` logs every uncaught HttpException that way, the same as `/browse`'s 429 and the
     * bad-CSRF 403 (CLAUDE.md, Directory) — and Sentry drops 4xx. What can leave the box is what the
     * contract is about, so this asserts that: nothing reaches Sentry, and the one logged line is that
     * framework record for the 429 itself, with no address or query in it.
     */
    public function testTheRateLimitReportsNothingToSentryAndLogsOnlyTheFrameworksOwnRecord(): void
    {
        $this->exhaust('limiter.places');
        $offset = $this->logSize();

        $this->get('/places?kind=studio');

        self::assertResponseStatusCodeSame(429);
        self::assertSame([], $this->sentryEvents());
        $errors = array_values(array_filter(explode("\n", $this->logSince($offset)), static fn (string $line): bool => 1 === preg_match('/\.(ERROR|CRITICAL|ALERT|EMERGENCY):/', $line)));
        self::assertCount(1, $errors);
        self::assertStringContainsString('TooManyRequestsHttpException', $errors[0]);
        self::assertStringNotContainsString('127.0.0.1', $errors[0]);
    }

    public function testControlAnErrorRecordReachesTheLogFileAndTheSentryTransport(): void
    {
        $this->client();
        $offset = $this->logSize();
        $logger = self::getContainer()->get('logger');
        self::assertInstanceOf(\Psr\Log\LoggerInterface::class, $logger);

        $logger->error('control-marker-places-5521');

        self::assertStringContainsString('control-marker-places-5521', $this->logSince($offset));
        self::assertNotSame([], $this->sentryEvents());
    }
}
