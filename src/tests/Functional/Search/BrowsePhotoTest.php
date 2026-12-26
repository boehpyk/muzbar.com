<?php

declare(strict_types=1);

namespace App\Tests\Functional\Search;

use App\Application\Listing\Command\MakeListingPhotoCover;
use App\Application\Listing\Command\RemoveListingPhoto;
use App\Application\Listing\Handler\MakeListingPhotoCoverHandler;
use App\Application\Listing\Handler\RemoveListingPhotoHandler;
use App\Tests\Factory\UserFactory;
use App\Tests\Fixture\QueryRecordingStatement;
use App\Tests\Support\BuildsTheFacetFixture;
use App\Tests\Support\ClearsMediaDir;
use App\Tests\Support\HandlesListingPhotos;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * listing-photos AC-28 (the cover on `/browse`, S-23) and AC-29 (the search itself is unchanged), over
 * the facet fixture: published P1, P1b, P2, S, F; a draft and a withdrawn one.
 */
final class BrowsePhotoTest extends WebTestCase
{
    use BuildsTheFacetFixture;
    use ClearsMediaDir;
    use HandlesListingPhotos;

    private KernelBrowser $client;
    private Connection $db;

    protected function setUp(): void
    {
        $this->clearMediaDir();
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->db = $this->facetDb();
        $this->buildTheFacetFixture();
    }

    protected function tearDown(): void
    {
        $this->clearMediaDir();
        parent::tearDown();
    }

    // ---------------------------------------------------------------- helpers

    private function hit(Crawler $page, string $id): Crawler
    {
        $hit = $page->filter('li.search-hit')->reduce(static fn (Crawler $li): bool => $li->filter('a[href="/listings/'.$id.'"]')->count() > 0);
        self::assertCount(1, $hit, 'No hit for '.$id);

        return $hit;
    }

    private function assertCover(Crawler $page, string $id, string $key): void
    {
        $img = $this->hit($page, $id)->filter('a[href="/listings/'.$id.'"] img');
        self::assertCount(1, $img);
        self::assertSame(
            ['/media/listings/'.$key.'-thumb.webp', '', '1600', '900', 'lazy'],
            [$img->attr('src'), $img->attr('alt'), $img->attr('width'), $img->attr('height'), $img->attr('loading')],
        );
        self::assertCount(1, $this->hit($page, $id)->filter('img'));
    }

    private function assertPlaceholder(Crawler $page, string $id): void
    {
        self::assertCount(0, $this->hit($page, $id)->filter('img'));
        self::assertCount(1, $this->hit($page, $id)->filter('[aria-hidden="true"]'));
    }

    /** @return list<string> two keys, cover first */
    private function cover(string $id): array
    {
        $keys = [self::newKey(), self::newKey()];
        $this->writeKeys($id, $keys, 1600, 900);

        return $keys;
    }

    private function sellerOf(string $id): string
    {
        $seller = $this->db->fetchOne('SELECT seller_id FROM listing_listing WHERE id = ?', [$id]);
        self::assertIsString($seller);

        return $seller;
    }

    // ---------------------------------------------------------------- AC-28

    public function testAHitShowsItsCoverInsideTheTitleLinkOrAPlaceholder(): void
    {
        [$first] = $this->cover($this->listingP1);

        foreach (['/browse', '/browse?category='.$this->electric->id()->toString(), '/browse?'.http_build_query(['category' => $this->electric->id()->toString(), 'f' => [$this->brand->id()->toString() => [$this->optionIdOf($this->brand, 'Fender')]]])] as $url) {
            $page = $this->client->request('GET', $url);
            self::assertResponseIsSuccessful();
            $this->assertCover($page, $this->listingP1, $first);
            $this->assertPlaceholder($page, $this->listingS);
        }
    }

    public function testMakingAnotherCoverOrRemovingTheFirstChangesThePictureOnTheNextRequest(): void
    {
        [$first, $second] = $this->cover($this->listingP1);
        $seller = $this->sellerOf($this->listingP1);
        $makeCover = self::getContainer()->get(MakeListingPhotoCoverHandler::class);
        $remove = self::getContainer()->get(RemoveListingPhotoHandler::class);
        self::assertInstanceOf(MakeListingPhotoCoverHandler::class, $makeCover);
        self::assertInstanceOf(RemoveListingPhotoHandler::class, $remove);
        $this->assertCover($this->client->request('GET', '/browse'), $this->listingP1, $first);

        $makeCover(new MakeListingPhotoCover($this->listingP1, $seller, $second));
        $this->assertCover($this->client->request('GET', '/browse'), $this->listingP1, $second);

        $remove(new RemoveListingPhoto($this->listingP1, $seller, $second));
        $this->assertCover($this->client->request('GET', '/browse'), $this->listingP1, $first);

        $remove(new RemoveListingPhoto($this->listingP1, $seller, $first));
        $this->assertPlaceholder($this->client->request('GET', '/browse'), $this->listingP1);
    }

    public function testCoversAreOnPageTwoAndInASimilarTitlesResult(): void
    {
        $seller = UserFactory::createOne();
        for ($i = 0; $i < 21; ++$i) {
            $this->listingOf($seller, $this->electric, $this->electricValues($this->optionIdOf($this->brand, 'Fender')))->titled('Stratocaster 1962')->published()->create();
        }
        $keys = [];
        foreach ($this->db->fetchFirstColumn("SELECT id FROM listing_listing WHERE title = 'Stratocaster 1962'") as $id) {
            self::assertIsString($id);
            $keys[$id] = $this->cover($id)[0];
        }

        foreach (['/browse?page=2', '/browse?q=stratocster'] as $url) {
            $page = $this->client->request('GET', $url);
            self::assertResponseIsSuccessful();
            $checked = 0;
            foreach ($keys as $id => $key) {
                if ($page->filter('li.search-hit a[href="/listings/'.$id.'"]')->count() > 0) {
                    $this->assertCover($page, $id, $key);
                    ++$checked;
                }
            }
            self::assertGreaterThan(0, $checked, $url);
        }
        self::assertCount(1, $this->client->getCrawler()->filter('p.search-similar'), 'The second was a similar-titles page.');
    }

    // ---------------------------------------------------------------- AC-29

    /** @return list<string> */
    private function urls(): array
    {
        $category = $this->electric->id()->toString();

        return [
            '/browse',
            '/browse?category='.$category,
            '/browse?'.http_build_query(['category' => $category, 'f' => [$this->brand->id()->toString() => [$this->optionIdOf($this->brand, 'Fender')]]]),
            '/browse?q=fender',
        ];
    }

    /** @return array{hits: list<string>, total: string, facets: string, statements: int, sql: list<string>} */
    private function snapshot(string $url): array
    {
        $pdo = $this->db->getNativeConnection();
        self::assertInstanceOf(\PDO::class, $pdo);
        QueryRecordingStatement::install($pdo);
        try {
            $page = $this->client->request('GET', $url);
        } finally {
            $sql = QueryRecordingStatement::uninstall($pdo);
        }
        self::assertResponseIsSuccessful();

        return [
            'hits' => $page->filter('li.search-hit a')->each(static fn (Crawler $a): string => (string) $a->attr('href')),
            'total' => trim($page->filter('p.search-total')->text('')),
            'facets' => $page->filter('.search-facets')->text(''),
            'statements' => \count($sql),
            'sql' => $sql,
        ];
    }

    public function testPhotosChangeNoHitOrderTotalFacetOrStatement(): void
    {
        $before = array_map($this->snapshot(...), $this->urls());
        self::assertCount(5, $before[0]['hits'], 'The fixture.');
        self::assertNotSame('', $before[1]['facets']);

        // Some listings get photos and some do not; the hidden ones too.
        $hidden = $this->db->fetchFirstColumn("SELECT id FROM listing_listing WHERE status <> 'published'");
        self::assertCount(2, $hidden);
        $hiddenKeys = [];
        foreach ([$this->listingP1, $this->listingS, ...$hidden] as $id) {
            self::assertIsString($id);
            $keys = $this->cover($id);
            if (\in_array($id, $hidden, true)) {
                array_push($hiddenKeys, ...$keys);
            }
        }

        foreach (array_map($this->snapshot(...), $this->urls()) as $i => $after) {
            $url = $this->urls()[$i];
            foreach (['hits', 'total', 'facets', 'statements'] as $part) {
                self::assertSame($before[$i][$part], $after[$part], $url.': '.$part);
            }
            foreach ($after['sql'] as $statement) {
                self::assertStringNotContainsString('seller_id', $statement, $url);
            }
            foreach ($hiddenKeys as $key) {
                $this->client->request('GET', $url);
                self::assertStringNotContainsString($key, (string) $this->client->getResponse()->getContent(), $url);
            }
        }
    }
}
