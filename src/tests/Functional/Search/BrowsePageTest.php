<?php

declare(strict_types=1);

namespace App\Tests\Functional\Search;

use App\Application\Listing\Command\ChangeSellerContacts;
use App\Application\Listing\Handler\ChangeSellerContactsHandler;
use App\Domain\Catalog\ValueObject\CategoryName;
use App\Domain\Catalog\ValueObject\CategorySlug;
use App\Tests\Factory\AttributeFactory;
use App\Tests\Factory\CategoryFactory;
use App\Tests\Factory\ListingFactory;
use App\Tests\Factory\UserFactory;
use App\Tests\Fixture\QueryRecordingStatement;
use App\Tests\Support\BuildsTheFacetFixture;
use App\Tests\Support\ReadsListingPages;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Uid\Uuid;

/**
 * search-browse AC-19 … AC-24: `GET /browse` through the kernel, as a guest. The fixture is the lifted
 * one (`BuildsTheFacetFixture`): at Guitars, Brand is `Fender 3, Gibson 1`, Fretboard wood `Maple 1,
 * Rosewood 2`, Condition `Used 4`, Finish `Gloss 1`; four listings (P1, P1b, S, F).
 */
final class BrowsePageTest extends WebTestCase
{
    use BuildsTheFacetFixture;
    use ReadsListingPages;

    private KernelBrowser $client;
    private Connection $db;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->db = $this->facetDb();
        $this->buildTheFacetFixture();
    }

    // ---------------------------------------------------------------- helpers

    /**
     * @param array<string, mixed> $query
     */
    private function browseUrl(array $query = []): string
    {
        return '/browse'.([] === $query ? '' : '?'.http_build_query($query));
    }

    /**
     * @return list<string> every SQL statement the GET sent
     */
    private function recordedGet(string $uri): array
    {
        $pdo = $this->db->getNativeConnection();
        self::assertInstanceOf(\PDO::class, $pdo);

        QueryRecordingStatement::install($pdo);
        try {
            $this->client->request('GET', $uri);
        } finally {
            $sql = QueryRecordingStatement::uninstall($pdo);
        }

        return $sql;
    }

    /**
     * @param list<string> $sql
     *
     * @return list<string> the statements that read Search's tables (the adapter's own, not the outline's)
     */
    private function searchStatements(array $sql): array
    {
        return array_values(array_filter($sql, static fn (string $q): bool => 1 === preg_match('/\b(?:listing_listing|listing_attribute_value|catalog_attribute\w*)\b/', $q)));
    }

    /**
     * @param list<string> $sql
     */
    private function assertNoWrite(array $sql): void
    {
        foreach ($sql as $query) {
            self::assertSame(0, preg_match('/\b(?:INSERT\s+INTO|UPDATE\s+\w+\s+SET|DELETE\s+FROM|TRUNCATE|ALTER\s+TABLE|DROP\s+TABLE)\b/i', $query), 'A write statement: '.$query);
        }
    }

    private function brandId(): string
    {
        return $this->brand->id()->toString();
    }

    private function mainOf(Crawler $page): string
    {
        return $page->filter('main.search-browse')->outerHtml();
    }

    /**
     * @return array<int|string, mixed> the decoded query string of a link
     */
    private function queryOf(string $href): array
    {
        parse_str((string) parse_url($href, \PHP_URL_QUERY), $query);

        return $query;
    }

    // ---------------------------------------------------------------- AC-19

    public function testAGuestSeesTheBreadcrumbChildLinksFacetFormTotalAndHits(): void
    {
        $page = $this->client->request('GET', $this->browseUrl(['category' => $this->guitars->id()->toString()]));

        self::assertResponseStatusCodeSame(200);
        self::assertSame('Guitars', trim($page->filter('main.search-browse h1')->text()));
        $crumbs = $page->filter('nav.search-breadcrumb a')->each(static fn (Crawler $a): array => [trim($a->text()), (string) $a->attr('href')]);
        self::assertSame(
            [['Instruments', $this->browseUrl(['category' => $this->instruments->id()->toString()])], ['Guitars', $this->browseUrl(['category' => $this->guitars->id()->toString()])]],
            \array_slice($crumbs, -2),
        );
        self::assertSame(
            [['Electric', $this->browseUrl(['category' => $this->electric->id()->toString()])]],
            $page->filter('ul.search-categories a')->each(static fn (Crawler $a): array => [trim($a->text()), (string) $a->attr('href')]),
        );
        self::assertSame('4 listings', trim($page->filter('section.search-results > p')->first()->text()));
        self::assertCount(4, $page->filter('ol li.search-hit'));
        self::assertSame('noindex', $page->filter('meta[name="robots"]')->attr('content'));
        self::assertCount(0, $page->filter('main.search-browse script'), 'Facets work by submitting the form: no script is needed.');
    }

    public function testTheFacetFormIsOneGetFormWithAFieldsetPerFacetAndACheckboxPerBucket(): void
    {
        $page = $this->client->request('GET', $this->browseUrl(['category' => $this->guitars->id()->toString()]));

        $forms = $page->filter('form[method="get"][action="/browse"]');
        self::assertCount(1, $forms);
        self::assertSame($this->guitars->id()->toString(), $forms->filter('input[type="hidden"][name="category"]')->attr('value'));
        self::assertCount(1, $forms->filter('button[type="submit"]'));
        self::assertSame($this->browseUrl(['category' => $this->guitars->id()->toString()]), $forms->filter('a')->last()->attr('href'));
        self::assertSame('Clear filters', trim($forms->filter('a')->last()->text()));

        $fieldsets = $forms->filter('fieldset.search-facet');
        self::assertSame(['Condition', 'Finish', 'Fretboard wood', 'Brand'], $fieldsets->each(static fn (Crawler $f): string => trim($f->filter('legend')->text())));
        $brand = $fieldsets->eq(3);
        self::assertSame(['Fender (3)', 'Gibson (1)'], $brand->filter('label')->each(static fn (Crawler $l): string => preg_replace('/\s+/', ' ', trim($l->text())) ?? ''));
        self::assertSame(
            [[\sprintf('f[%s][]', $this->brandId()), $this->optionIdOf($this->brand, 'Fender')], [\sprintf('f[%s][]', $this->brandId()), $this->optionIdOf($this->brand, 'Gibson')]],
            $brand->filter('input[type="checkbox"]')->each(static fn (Crawler $i): array => [(string) $i->attr('name'), (string) $i->attr('value')]),
        );
        self::assertCount(0, $brand->filter('input[checked]'), 'Nothing selected, nothing checked.');
    }

    public function testASelectedBucketIsCheckedAndTheTotalAndHitsNarrow(): void
    {
        $page = $this->client->request('GET', $this->browseUrl(['category' => $this->guitars->id()->toString(), 'f' => [$this->brandId() => [$this->optionIdOf($this->brand, 'Gibson')]]]));

        self::assertResponseStatusCodeSame(200);
        self::assertSame(
            [$this->optionIdOf($this->brand, 'Gibson')],
            $page->filter('input[type="checkbox"][checked]')->each(static fn (Crawler $i): string => (string) $i->attr('value')),
        );
        self::assertSame('1 listing', trim($page->filter('section.search-results > p')->first()->text()));
        self::assertSame($this->listingP1b, basename((string) $page->filter('li.search-hit a')->attr('href')));
    }

    /** seller-contact-handles AC-19: a seller's shown handles are on the listing page and nowhere in Search. */
    public function testASellersShownHandlesAppearNeitherInBrowseNorInItsStatements(): void
    {
        $sellerId = $this->db->fetchOne('SELECT seller_id FROM listing_listing LIMIT 1');
        self::assertIsString($sellerId);
        $handler = self::getContainer()->get(ChangeSellerContactsHandler::class);
        self::assertInstanceOf(ChangeSellerContactsHandler::class, $handler);
        $handler(new ChangeSellerContacts($sellerId, '+46 70 123 45 67', true, 'BassMaxUnique', true));
        $this->client->request('GET', '/listings/'.$this->listingP1);
        self::assertStringContainsString('BassMaxUnique', (string) $this->client->getResponse()->getContent(), 'Control: the handles are public on the listing page.');

        $sql = $this->recordedGet($this->browseUrl(['category' => $this->guitars->id()->toString()]));
        $html = (string) $this->client->getResponse()->getContent();

        self::assertResponseStatusCodeSame(200);
        self::assertStringContainsString('Fender', $html, 'Control: the page rendered its hits.');
        foreach (['BassMaxUnique', '+46701234567', '46701234567', 'tel:', 't.me'] as $handle) {
            self::assertStringNotContainsString($handle, $html);
        }
        self::assertNotSame([], $this->searchStatements($sql));
        self::assertSame([], array_values(array_filter($sql, static fn (string $q): bool => str_contains($q, 'listing_seller_profile'))));
    }

    public function testEachHitLinksTheListingWithTitlePriceAndDate(): void
    {
        $page = $this->client->request('GET', $this->browseUrl(['category' => $this->guitars->id()->toString()]));

        $hit = $page->filter('li.search-hit')->reduce(fn (Crawler $li): bool => str_ends_with((string) $li->filter('a')->attr('href'), $this->listingF))->first();
        self::assertSame('/listings/'.$this->listingF, $hit->filter('a')->attr('href'));
        self::assertSame('Fender Precision V', trim($hit->filter('a')->text()));
        self::assertSame('1234.50 EUR', trim($hit->filter('span')->text()));
        self::assertSame(ListingFactory::defaultPublishedAt()->format('j M Y'), trim($hit->filter('time')->text()));
        self::assertNotSame('', (string) $hit->filter('time')->attr('datetime'));
    }

    public function testACategoryWithNoPublishedListingsSaysSoShowsNoFacetsAndStillLinksItsChildren(): void
    {
        $parent = CategoryFactory::createOne(['name' => CategoryName::fromString('Empty parent'), 'slug' => CategorySlug::fromString('empty-parent')]);
        CategoryFactory::new(['name' => CategoryName::fromString('Empty child'), 'slug' => CategorySlug::fromString('empty-child')])->childOf($parent)->create();

        $page = $this->client->request('GET', $this->browseUrl(['category' => $parent->id()->toString()]));

        self::assertResponseStatusCodeSame(200);
        self::assertStringContainsString('No listings found.', $page->filter('section.search-results')->text());
        self::assertCount(0, $page->filter('form.search-facets fieldset.search-facet'));
        self::assertCount(1, $page->filter('form.search-facets fieldset.search-price'));
        self::assertSame(['Empty child'], $page->filter('ul.search-categories a')->each(static fn (Crawler $a): string => trim($a->text())));
    }

    public function testWithNoCategoryThePageListsEveryPublishedListingTheRootsAndOnlyThePriceFilter(): void
    {
        $page = $this->client->request('GET', '/browse');

        self::assertResponseStatusCodeSame(200);
        self::assertSame('All categories', trim($page->filter('main.search-browse h1')->text()));
        self::assertCount(5, $page->filter('li.search-hit'));
        self::assertCount(0, $page->filter('form.search-facets fieldset.search-facet'));
        self::assertCount(1, $page->filter('form.search-facets fieldset.search-price'));
        self::assertSame(['Instruments'], $page->filter('ul.search-categories a')->each(static fn (Crawler $a): string => trim($a->text())));
    }

    /**
     * 21 published listings in one category, each holding Finish = Gloss: two pages under one selection.
     *
     * @return array{string, string, string} category id, Finish attribute id, Gloss option id
     */
    private function twentyOneGlossy(): array
    {
        $category = CategoryFactory::createOne(['name' => CategoryName::fromString('Pedals'), 'slug' => CategorySlug::fromString('pedals')]);
        $finish = AttributeFactory::new()->inCategory($category)->coded('pedal-finish')->labelled('Pedal finish')->choice(['Gloss'])->create();
        $gloss = $this->optionIdOf($finish, 'Gloss');
        for ($i = 0; $i < 21; ++$i) {
            ListingFactory::new()->inCategory($category)->withValues([$finish->id()->toString() => $gloss])->published()->create();
        }

        return [$category->id()->toString(), $finish->id()->toString(), $gloss];
    }

    public function testPreviousAndNextKeepTheCategoryAndTheSelection(): void
    {
        [$category, $finish, $gloss] = $this->twentyOneGlossy();
        $selection = ['category' => $category, 'f' => [$finish => [$gloss]]];

        $first = $this->client->request('GET', $this->browseUrl($selection));
        self::assertCount(20, $first->filter('li.search-hit'));
        self::assertCount(0, $first->filter('nav.search-pager a[rel="prev"]'));
        self::assertSame($selection + ['page' => '2'], $this->queryOf((string) $first->filter('nav.search-pager a[rel="next"]')->attr('href')));

        $second = $this->client->request('GET', $this->browseUrl($selection + ['page' => 2]));
        self::assertCount(1, $second->filter('li.search-hit'));
        self::assertCount(0, $second->filter('nav.search-pager a[rel="next"]'));
        self::assertSame($selection + ['page' => '1'], $this->queryOf((string) $second->filter('nav.search-pager a[rel="prev"]')->attr('href')));
    }

    public function testAPagePastTheEndIsAnEmptyPageWithTheTotalAndALinkToTheFirstPage(): void
    {
        [$category, $finish, $gloss] = $this->twentyOneGlossy();
        $selection = ['category' => $category, 'f' => [$finish => [$gloss]]];

        $page = $this->client->request('GET', $this->browseUrl($selection + ['page' => 3]));

        self::assertResponseStatusCodeSame(200);
        self::assertCount(0, $page->filter('li.search-hit'));
        self::assertStringContainsString('No listings found.', $page->filter('section.search-results')->text());
        self::assertSame('21 listings', trim($page->filter('section.search-results > p')->first()->text()));
        $first = $page->filter('nav.search-pager a')->reduce(static fn (Crawler $a): bool => 'First page' === trim($a->text()));
        self::assertCount(1, $first);
        self::assertSame($selection, $this->queryOf((string) $first->attr('href')));
        self::assertCount(0, $page->filter('nav.search-pager a[rel="next"]'));
    }

    public function testNextIsHiddenOnTheLastReachablePageEvenWhenMoreListingsExist(): void
    {
        // A thousand more published listings (raw rows, test-only; browsing with no category needs no values).
        $this->db->executeStatement(
            "INSERT INTO listing_listing (id, seller_id, category_id, title, description, price_amount, price_currency, status, published_at, expires_at)
             SELECT gen_random_uuid(), gen_random_uuid(), ?, 'Bulk ' || n, '', 100, 'EUR', 'published', now() - n * interval '1 second', now() + interval '29 days'
             FROM generate_series(1, 1001) AS n",
            [$this->electric->id()->toString()],
        );
        $total = $this->db->fetchOne("SELECT count(*) FROM listing_listing WHERE status = 'published'");
        self::assertIsInt($total);
        self::assertGreaterThan(50 * 20, $total, 'Control: more listings exist than page 50 can reach.');

        $before = $this->client->request('GET', '/browse?page=49');
        self::assertSame('/browse?page=50', $before->filter('nav.search-pager a[rel="next"]')->attr('href'), 'Control: page 49 links to page 50.');

        $last = $this->client->request('GET', '/browse?page=50');

        self::assertResponseStatusCodeSame(200);
        self::assertCount(20, $last->filter('li.search-hit'));
        self::assertCount(0, $last->filter('nav.search-pager a[rel="next"]'));
        self::assertCount(1, $last->filter('nav.search-pager a[rel="prev"]'));
        $beyond = $this->client->request('GET', '/browse?page=51');
        self::assertCount(20, $beyond->filter('li.search-hit'), 'A page past MAX_PAGE is clamped to it.');
        self::assertCount(0, $beyond->filter('nav.search-pager a[rel="next"]'));
    }

    // ---------------------------------------------------------------- AC-20

    public function testNoStatementTheGetSendsNamesSellerId(): void
    {
        $sql = $this->recordedGet($this->browseUrl(['category' => $this->guitars->id()->toString(), 'f' => [$this->brandId() => [$this->optionIdOf($this->brand, 'Gibson')]]]));

        self::assertResponseStatusCodeSame(200);
        self::assertNotSame([], $this->searchStatements($sql), 'The recorder saw no Search statement, so "never seller_id" would pass vacuously.');
        foreach ($sql as $query) {
            self::assertStringNotContainsString('seller_id', $query);
            // `SELECT l.*` reads seller_id without naming it, so the substring check above cannot see it.
            self::assertSame(0, preg_match('/\bSELECT\s+\*|\b\w+\.\*/i', $query), 'A select-star reads every column, seller_id included: '.$query);
        }
        $hits = array_values(array_filter($sql, static fn (string $q): bool => str_contains($q, 'ORDER BY l.published_at')));
        self::assertCount(1, $hits, 'The recorder did not see the hits statement.');
        self::assertMatchesRegularExpression('/^\s*(?:WITH .*\)\s+)?SELECT l\.id, l\.title, l\.price_amount, l\.price_currency, l\.published_at, l\.photos->0 AS cover FROM listing_listing l\b/s', $hits[0]);
    }

    public function testThePageContainsNothingFromTheSellersAccount(): void
    {
        $account = $this->db->fetchAssociative('SELECT * FROM identity_user LIMIT 1');
        self::assertIsArray($account);
        $secrets = [];
        foreach ($account as $value) {
            if (\is_string($value) && \strlen($value) >= 4) {
                $secrets[] = $value;
            }
        }
        self::assertGreaterThan(2, \count($secrets), 'The account row gave nothing to look for: the scan below would prove nothing.');
        self::assertSame(1, $this->db->fetchOne('SELECT count(DISTINCT seller_id) FROM listing_listing'), 'Control: every listing belongs to this one seller.');

        $this->client->request('GET', $this->browseUrl(['category' => $this->guitars->id()->toString()]));
        $html = (string) $this->client->getResponse()->getContent();

        self::assertResponseStatusCodeSame(200);
        self::assertStringContainsString('Fender Precision V', $html, 'Control: the hits are on the page.');
        foreach ($secrets as $secret) {
            self::assertStringNotContainsString($secret, $html);
        }
    }

    // ---------------------------------------------------------------- AC-21

    /**
     * @return array<string, array{string}>
     */
    public static function badCategories(): array
    {
        return [
            'malformed string' => ['category=not-a-uuid'],
            'uuid with a trailing newline' => ['category=018f5b2a-0000-7000-8000-000000000000%0A'],
            'an array' => ['category[]=x'],
            'an array of arrays' => ['category[a][b]=x'],
        ];
    }

    public function testAnUnknownMalformedNewlineAndArrayCategoryAreOneIdentical404(): void
    {
        $unknown = Uuid::v7()->toRfc4122();
        $queries = ['category='.$unknown, ...array_column(self::badCategories(), 0)];
        $ids = [$unknown, 'not-a-uuid', '018f5b2a-0000-7000-8000-000000000000'];

        $bodies = [];
        foreach ($queries as $query) {
            $this->client->request('GET', '/browse?'.$query);
            self::assertResponseStatusCodeSame(404, $query);
            // The test-env debug 404 also embeds the request URL the test itself sent (BrowserKit's call trace).
            $body = preg_replace("#'http://localhost/browse[^']*'#", "'URL'", (string) $this->client->getResponse()->getContent()) ?? '';
            $bodies[] = $this->normalised($body, $ids);
        }

        self::assertCount(1, array_unique($bodies), 'The 404 bodies differ, so one of them says whether the category exists.');
    }

    #[DataProvider('badCategories')]
    public function testAMalformedCategoryIssuesNoSearchStatement(string $query): void
    {
        $sql = $this->recordedGet('/browse?'.$query);

        self::assertResponseStatusCodeSame(404);
        self::assertSame([], $this->searchStatements($sql), "Statements:\n".implode("\n", $sql));
        self::assertSame([], array_values(array_filter($sql, static fn (string $q): bool => str_contains($q, 'catalog_') || str_contains($q, 'listing_'))));
    }

    public function testAnEmptyCategoryParameterIsNotAnErrorItBrowsesEverything(): void
    {
        $this->client->request('GET', '/browse?category=');

        self::assertResponseStatusCodeSame(200);
    }

    // ---------------------------------------------------------------- AC-22

    /**
     * @return iterable<string, array{string}>
     */
    public static function hostileQueries(): iterable
    {
        $uuid = '018f5b2a-0000-7000-8000-0000000000aa';
        $thirty = implode('&', array_map(static fn (int $i): string => \sprintf('f[018f5b2a-0000-7000-8000-%012d][]=yes', $i), range(1, 30)));

        yield 'f is a string' => ['f=x'];
        yield 'f is a list' => ['f[]=x'];
        yield 'f nested three deep' => ['f[a][b][c]=1'];
        yield 'an attribute holding a string' => ['f['.$uuid.']=not-an-array'];
        yield 'page is an array' => ['page[]=1'];
        yield 'page is not a number' => ['page=abc'];
        yield 'page is negative' => ['page=-1'];
        yield 'page overflows an integer' => ['page=99999999999999999999'];
        yield 'thirty unknown attributes (the cap itself: FilterRequestTest)' => [$thirty];
        yield 'NUL in a key and a value' => ['f[%00][]=%00'];
        yield 'NUL in a value of a well-formed attribute' => ['f['.$uuid.'][]=%00'];
        yield 'invalid UTF-8 in a key and a value' => ['f[%FF%FE][]=%FF%FE'];
        yield 'invalid UTF-8 in a value of a well-formed attribute' => ['f['.$uuid.'][]=%FF%FE'];
    }

    #[DataProvider('hostileQueries')]
    public function testAHostileParameterIsA200AndTheDroppedPartsAreIgnored(string $hostile): void
    {
        $category = $this->guitars->id()->toString();
        $baseline = $this->mainOf($this->client->request('GET', $this->browseUrl(['category' => $category])));
        self::assertResponseStatusCodeSame(200);

        $page = $this->client->request('GET', '/browse?category='.$category.'&'.$hostile);

        self::assertResponseStatusCodeSame(200);
        self::assertSame($baseline, $this->mainOf($page), 'Everything dropped, so the page is the unfiltered page.');
    }

    public function testAHostileFilterBesideAGoodOneKeepsOnlyTheGoodOne(): void
    {
        $category = $this->guitars->id()->toString();
        $good = $this->mainOf($this->client->request('GET', $this->browseUrl(['category' => $category, 'f' => [$this->brandId() => [$this->optionIdOf($this->brand, 'Gibson')]]])));

        $page = $this->client->request('GET', '/browse?'.http_build_query(['category' => $category, 'f' => [$this->brandId() => [$this->optionIdOf($this->brand, 'Gibson')]]]).'&f[%FF][]=x&page[]=2');

        self::assertResponseStatusCodeSame(200);
        self::assertSame($good, $this->mainOf($page));
    }

    // ---------------------------------------------------------------- AC-23

    /**
     * @return array<string, mixed> a query selecting Brand = Fender (k = 1)
     */
    private function oneSelection(): array
    {
        return ['category' => $this->guitars->id()->toString(), 'f' => [$this->brandId() => [$this->optionIdOf($this->brand, 'Fender')]]];
    }

    public function testTheGetSendsAtMostFivePlusOneStatementPerSelectedFacetAndNoneWrites(): void
    {
        $category = $this->guitars->id()->toString();
        $two = ['category' => $category, 'f' => [$this->brandId() => [$this->optionIdOf($this->brand, 'Fender')], $this->fretboardWood => [$this->wood('Rosewood')]]];

        foreach ([[0, ['category' => $category]], [1, $this->oneSelection()], [2, $two]] as [$k, $query]) {
            $sql = $this->recordedGet($this->browseUrl($query));

            self::assertResponseStatusCodeSame(200);
            self::assertNotSame([], $this->searchStatements($sql), 'The recorder saw no Search statement, so the bound proves nothing.');
            self::assertLessThanOrEqual(5 + $k, \count($sql), "k = $k, statements:\n".implode("\n", $sql));
            $this->assertNoWrite($sql);
        }
    }

    public function testTheStatementCountIsTheSameForABrandOfTwoOptionsAndOfFifty(): void
    {
        $counts = [];
        foreach ([2, 50] as $options) {
            $category = CategoryFactory::createOne(['name' => CategoryName::fromString('Cat '.$options), 'slug' => CategorySlug::fromString('cat-'.$options)]);
            $labels = array_map(static fn (int $i): string => 'Brand '.$i, range(1, $options));
            $wide = AttributeFactory::new()->inCategory($category)->coded('wide-'.$options)->labelled('Wide '.$options)->choice($labels)->create();
            $pick = $this->optionIdOf($wide, 'Brand '.$options);
            foreach ([$pick, $this->optionIdOf($wide, 'Brand 1'), $pick] as $value) {
                ListingFactory::new()->inCategory($category)->withValues([$wide->id()->toString() => $value])->published()->create();
            }
            self::assertSame($options, $this->db->fetchOne('SELECT count(*) FROM catalog_attribute_option WHERE attribute_id = ?', [$wide->id()->toString()]));

            $sql = $this->recordedGet($this->browseUrl(['category' => $category->id()->toString(), 'f' => [$wide->id()->toString() => [$pick]]]));

            self::assertResponseStatusCodeSame(200);
            self::assertCount(2, $this->client->getCrawler()->filter('li.search-hit'), 'Control: the selection narrows three listings to two.');
            self::assertSame([], array_values(array_filter($sql, static fn (string $q): bool => 1 === preg_match('/FROM catalog_attribute_option\s+WHERE attribute_id/i', $q))), 'Something loaded an attribute\'s whole option list.');
            $counts[$options] = $sql;
        }

        self::assertSame(\count($counts[2]), \count($counts[50]), "Two options:\n".implode("\n", $counts[2])."\nFifty:\n".implode("\n", $counts[50]));
    }

    public function testBrowsingWithNoCategorySendsAtMostThreeStatements(): void
    {
        $sql = $this->recordedGet('/browse');

        self::assertResponseStatusCodeSame(200);
        self::assertNotSame([], $this->searchStatements($sql), 'The recorder saw no Search statement, so the bound proves nothing.');
        self::assertLessThanOrEqual(3, \count($sql), "Statements:\n".implode("\n", $sql));
        $this->assertNoWrite($sql);
    }

    // ---------------------------------------------------------------- AC-24

    public function testASelectionTravelsToAChildCategoryWhereItsFacetIsInheritedAndIsDroppedAtAnAncestorWhereItIsNot(): void
    {
        $fender = $this->optionIdOf($this->brand, 'Fender');
        $atGuitars = $this->client->request('GET', $this->browseUrl($this->oneSelection()));
        self::assertSame(3, $atGuitars->filter('li.search-hit')->count());

        // Guitars -> Electric: the link carries f, and Brand (defined on Guitars) is in Electric's lineage.
        $toElectric = $atGuitars->filter('ul.search-categories a')->first();
        self::assertSame(['category' => $this->electric->id()->toString(), 'f' => [$this->brandId() => [$fender]]], $this->queryOf((string) $toElectric->attr('href')));
        $atElectric = $this->client->click($toElectric->link());
        self::assertResponseStatusCodeSame(200);
        self::assertSame([$fender], $atElectric->filter('input[type="checkbox"][checked]')->each(static fn (Crawler $i): string => (string) $i->attr('value')));
        self::assertSame(3, $atElectric->filter('li.search-hit')->count());

        // Electric -> Instruments: the breadcrumb carries f too, but Brand is not in Instruments' lineage.
        $toInstruments = $atElectric->filter('nav.search-breadcrumb a')->reduce(static fn (Crawler $a): bool => 'Instruments' === trim($a->text()));
        self::assertSame(['category' => $this->instruments->id()->toString(), 'f' => [$this->brandId() => [$fender]]], $this->queryOf((string) $toInstruments->attr('href')));
        $atInstruments = $this->client->click($toInstruments->link());
        self::assertResponseStatusCodeSame(200);
        self::assertCount(0, $atInstruments->filter('input[type="checkbox"][checked]'));
        self::assertCount(0, $atInstruments->filter(\sprintf('input[name="f[%s][]"]', $this->brandId())));
        self::assertSame(5, $atInstruments->filter('li.search-hit')->count(), 'The dropped selection no longer narrows.');
        foreach ($atInstruments->filter('a')->each(static fn (Crawler $a): string => (string) $a->attr('href')) as $href) {
            self::assertArrayNotHasKey('f', $this->queryOf($href), 'A link on the page still carries the dropped selection: '.$href);
        }
    }

    // ---------------------------------------------------------------- search-full-text helpers

    /**
     * Publishes `$count` listings called `$title` on Electric under Brand = Fender (search-full-text's
     * pages need titles the lifted fixture does not have; adding them in `setUp()` would move every
     * older count).
     */
    private function publishTitled(string $title, int $count = 1): void
    {
        $seller = UserFactory::createOne();
        for ($i = 0; $i < $count; ++$i) {
            $this->listingOf($seller, $this->electric, $this->electricValues($this->optionIdOf($this->brand, 'Fender')))->titled($title)->published()->create();
        }
    }

    /**
     * @param list<string> $sql
     *
     * @return list<string> the statements that read the text index
     */
    private function textStatements(array $sql): array
    {
        return array_values(array_filter($sql, static fn (string $q): bool => str_contains($q, 'search_listing_text')));
    }

    /**
     * @param list<string> $sql
     */
    private function assertOnlyTheTwoFunctions(array $sql): void
    {
        $this->assertNoWrite($sql);
        foreach ($sql as $query) {
            self::assertStringNotContainsString('seller_id', $query);
            self::assertSame(0, preg_match('/(?:to_tsquery|plainto_tsquery|websearch_to_tsquery|phraseto_tsquery|unaccent)\s*\(/i', $query), 'A query function the adapter must not call: '.$query);
        }
        foreach ($this->textStatements($sql) as $query) {
            self::assertSame(1, preg_match('/search_(?:tsquery|fold)\(/', $query), 'A statement on the text index without search_tsquery()/search_fold(): '.$query);
        }
    }

    // ---------------------------------------------------------------- AC-17 (search-full-text)

    public function testTheSearchBoxIsOneSearchInputInTheGetFormWithAndWithoutACategory(): void
    {
        foreach ([[], ['category' => $this->guitars->id()->toString()]] as $query) {
            $page = $this->client->request('GET', $this->browseUrl($query));

            self::assertResponseStatusCodeSame(200);
            $input = $page->filter('form[method="get"][action="/browse"] input[type="search"][name="q"]');
            self::assertCount(1, $input);
            self::assertSame('100', $input->attr('maxlength'));
            self::assertSame('', $input->attr('value'));
        }
    }

    public function testTheSearchBoxShowsTheSurvivingTermsNotWhatWasTyped(): void
    {
        $page = $this->client->request('GET', '/browse?q='.rawurlencode('fender & strat:*'));

        self::assertSame('fender strat', $page->filter('input[type="search"][name="q"]')->attr('value'));
    }

    public function testASimilarPageSaysSoWithTheTermsAndAnExactPageDoesNot(): void
    {
        $this->publishTitled('Fender Stratocaster 1962');

        $similar = $this->client->request('GET', $this->browseUrl(['q' => 'stratocster']));
        self::assertCount(1, $similar->filter('p.search-similar'));
        $notice = $similar->filter('p.search-similar')->text();
        self::assertStringContainsString('stratocster', $notice);
        self::assertStringContainsString('similar titles', $notice);
        self::assertSame(1, $similar->filter('li.search-hit')->count(), 'The typo finds the one stratocaster.');

        $exact = $this->client->request('GET', $this->browseUrl(['q' => 'stratocaster']));
        self::assertCount(0, $exact->filter('.search-similar'));
        self::assertSame(1, $exact->filter('li.search-hit')->count());

        $none = $this->client->request('GET', $this->browseUrl([]));
        self::assertCount(0, $none->filter('.search-similar'));
    }

    // ---------------------------------------------------------------- AC-18 (search-full-text)

    /**
     * @return array<string, array{string}> raw query strings
     */
    public static function hostileSearchTexts(): array
    {
        $texts = ['ʼfoo', 'fooː1', 'x ː y', 'ŉ x¼', "a & b | !c <-> (d):* 'e' \\f", "'", '\\', "''''", ':*', 'fender:*A', '!fender', 'fender | gibson', str_repeat('x', 10000)];
        $cases = [
            'array' => ['q[]=x'],
            'keyed array' => ['q[a]=x'],
            'NUL' => ['q=%00'],
            'invalid UTF-8' => ['q=%C3%28'],
            'modifier letter apostrophe' => ['q=%CA%BCfoo'],
            'blank' => ['q='],
            '100 000 bytes' => ['q='.str_repeat('a', 100000)],
        ];
        foreach ($texts as $i => $text) {
            $cases['text #'.$i] = ['q='.rawurlencode($text)];
        }

        return $cases;
    }

    #[DataProvider('hostileSearchTexts')]
    public function testAHostileSearchTextIsAnOrdinary200(string $query): void
    {
        $this->client->request('GET', '/browse?'.$query);
        self::assertResponseStatusCodeSame(200);

        $this->client->request('GET', '/browse?category='.$this->guitars->id()->toString().'&'.$query);
        self::assertResponseStatusCodeSame(200);
    }

    public function testABlankSearchTextBehavesAsIfItWasNotThere(): void
    {
        $filter = 'f['.$this->brandId().'][]='.$this->optionIdOf($this->brand, 'Gibson');
        $category = 'category='.$this->guitars->id()->toString();

        $with = $this->mainOf($this->client->request('GET', '/browse?q=&'.$category.'&'.$filter));
        $without = $this->mainOf($this->client->request('GET', '/browse?'.$category.'&'.$filter));

        self::assertSame($without, $with);
    }

    // ---------------------------------------------------------------- AC-19 (search-full-text)

    public function testAnExactTextBrowseSendsAtMostFivePlusKStatementsAndOnlyReadsWithTheTwoFunctions(): void
    {
        $this->publishTitled('Fender Stratocaster 1962');
        $category = $this->guitars->id()->toString();
        $fender = [$this->brandId() => [$this->optionIdOf($this->brand, 'Fender')]];

        foreach ([[0, ['category' => $category, 'q' => 'stratocaster']], [1, ['category' => $category, 'q' => 'stratocaster', 'f' => $fender]]] as [$k, $query]) {
            $sql = $this->recordedGet($this->browseUrl($query));

            self::assertResponseStatusCodeSame(200);
            self::assertCount(0, $this->client->getCrawler()->filter('.search-similar'), 'Control: this must be the exact path.');
            self::assertNotSame([], $this->textStatements($sql), 'The recorder saw no statement on the text index, so the bound proves nothing.');
            self::assertLessThanOrEqual(5 + $k, \count($sql), "k = $k, statements:\n".implode("\n", $sql));
            $this->assertOnlyTheTwoFunctions($sql);
        }
    }

    public function testASimilarTextBrowseSendsAtMostSixPlusKStatements(): void
    {
        $this->publishTitled('Fender Stratocaster 1962');
        $category = $this->guitars->id()->toString();
        $fender = [$this->brandId() => [$this->optionIdOf($this->brand, 'Fender')]];

        foreach ([[0, ['category' => $category, 'q' => 'stratocster']], [1, ['category' => $category, 'q' => 'stratocster', 'f' => $fender]]] as [$k, $query]) {
            $sql = $this->recordedGet($this->browseUrl($query));

            self::assertResponseStatusCodeSame(200);
            self::assertCount(1, $this->client->getCrawler()->filter('.search-similar'), 'Control: this must be the similar path.');
            self::assertLessThanOrEqual(6 + $k, \count($sql), "k = $k, statements:\n".implode("\n", $sql));
            $this->assertOnlyTheTwoFunctions($sql);
        }
    }

    public function testATextBrowseWithoutACategorySendsAtMostThreeStatementsExactAndFourSimilar(): void
    {
        $this->publishTitled('Fender Stratocaster 1962');

        $exact = $this->recordedGet($this->browseUrl(['q' => 'stratocaster']));
        self::assertCount(0, $this->client->getCrawler()->filter('.search-similar'));
        self::assertNotSame([], $this->textStatements($exact));
        self::assertLessThanOrEqual(3, \count($exact), "Statements:\n".implode("\n", $exact));
        $this->assertOnlyTheTwoFunctions($exact);

        $similar = $this->recordedGet($this->browseUrl(['q' => 'stratocster']));
        self::assertCount(1, $this->client->getCrawler()->filter('.search-similar'));
        self::assertLessThanOrEqual(4, \count($similar), "Statements:\n".implode("\n", $similar));
        $this->assertOnlyTheTwoFunctions($similar);
    }

    // ---------------------------------------------------------------- AC-20 (search-full-text)

    public function testEveryLinkCarriesTheSurvivingTermsAndClearFiltersDropsThem(): void
    {
        $this->publishTitled('Fender Stratocaster 1962', 21);
        $category = $this->guitars->id()->toString();

        $page = $this->client->request('GET', $this->browseUrl(['category' => $category, 'q' => 'Fender: Strat!']));
        self::assertResponseStatusCodeSame(200);
        self::assertSame(20, $page->filter('li.search-hit')->count(), 'Control: 20 per page, so the pager shows.');

        $hrefs = $page->filter('nav.search-breadcrumb a, ul.search-categories a, nav.search-pager a')->each(static fn (Crawler $a): string => (string) $a->attr('href'));
        self::assertGreaterThanOrEqual(4, \count($hrefs), 'All-categories and Instruments and Guitars crumbs, Electric, and Next.');
        foreach ($hrefs as $href) {
            self::assertSame('Fender Strat', $this->queryOf($href)['q'] ?? null, 'A link lost the search terms (or echoed the raw text): '.$href);
        }

        $next = $page->filter('nav.search-pager a[rel="next"]');
        self::assertCount(1, $next);
        $second = $this->client->click($next->link());
        $previous = $second->filter('nav.search-pager a[rel="prev"]');
        self::assertCount(1, $previous);
        self::assertSame('Fender Strat', $this->queryOf((string) $previous->attr('href'))['q'] ?? null);

        $clear = $page->filter('form.search-facets a')->reduce(static fn (Crawler $a): bool => 'Clear filters' === trim($a->text()));
        self::assertSame($this->browseUrl(['category' => $category]), $clear->attr('href'));
    }

    public function testACategoryLinkFromASimilarPageDecidesTheMatchAgainForTheNewCategory(): void
    {
        $this->publishTitled('Fender Stratocaster 1962');

        $atBass = $this->client->request('GET', $this->browseUrl(['category' => $this->bass->id()->toString(), 'q' => 'stratocaster']));
        self::assertCount(1, $atBass->filter('.search-similar'), 'Control: nothing exact at Bass.');

        $toInstruments = $atBass->filter('nav.search-breadcrumb a')->reduce(static fn (Crawler $a): bool => 'Instruments' === trim($a->text()));
        self::assertSame(['category' => $this->instruments->id()->toString(), 'q' => 'stratocaster'], $this->queryOf((string) $toInstruments->attr('href')), 'Only the terms travel; no match mode.');
        $atInstruments = $this->client->click($toInstruments->link());

        self::assertCount(0, $atInstruments->filter('.search-similar'));
        self::assertSame(1, $atInstruments->filter('li.search-hit')->count());
    }
}
