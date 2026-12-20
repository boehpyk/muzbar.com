<?php

declare(strict_types=1);

namespace App\Tests\Functional\Editorial;

use App\Domain\Editorial\ValueObject\ArticleKind;
use App\Tests\Factory\ArticleFactory;
use App\Tests\Fixture\QueryRecordingStatement;
use App\Tests\Support\ClearsRateLimiters;
use App\Tests\Support\RegistersAUserWithKnownCredentials;
use App\Tests\Support\SignsInThroughTheLoginForm;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * editorial-articles AC-24 … AC-30: the public pages `/{section}` and `/{section}/{slug}`. The
 * fixture article is the spec's valid input, published; Bob is a member, Ada an admin — the 404 is
 * the same for both, and for a visitor.
 */
final class PublicArticleTest extends WebTestCase
{
    use ClearsRateLimiters;
    use RegistersAUserWithKnownCredentials;
    use SignsInThroughTheLoginForm;

    private const string PASSWORD = 'a-correct-password-1';
    private const string SLUG = 'fender-opens-a-gothenburg-store';
    private const string TITLE = 'Fender opens a Gothenburg store';
    private const string LEDE = 'The first Fender-run shop in Scandinavia opens on Saturday.';

    private KernelBrowser $client;
    private Connection $db;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->clearRateLimiterPool();
        $db = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $db);
        $this->db = $db;
    }

    // ---------------------------------------------------------------- helpers

    private function fixture(ArticleKind $kind = ArticleKind::News, string $slug = self::SLUG): string
    {
        return ArticleFactory::new()
            ->ofKind($kind)
            ->slugged($slug)
            ->titled(self::TITLE)
            ->ledeOf(self::LEDE)
            ->withText("## Opening day\n\nDoors open at **10:00**. See [the map](https://www.openstreetmap.org/).")
            ->published(new \DateTimeImmutable('2026-03-04 10:00:00+00:00'))
            ->create()
            ->id()
            ->toString();
    }

    private function signInAs(string $email, bool $admin): void
    {
        $this->client->restart();
        $this->registerUserWithKnownCredentials($email, self::PASSWORD, verified: true, admin: $admin);
        $this->signInThroughTheLoginForm($this->client, $email, self::PASSWORD);
    }

    /**
     * @return list<string> every SQL statement the GET sent, without the per-request user refresh
     */
    private function recorded(string $path): array
    {
        $pdo = $this->db->getNativeConnection();
        self::assertInstanceOf(\PDO::class, $pdo);

        QueryRecordingStatement::install($pdo);
        try {
            $this->client->request('GET', $path);
        } finally {
            $sql = QueryRecordingStatement::uninstall($pdo);
        }

        return array_values(array_filter($sql, static fn (string $s): bool => !str_contains($s, 'identity_user')));
    }

    /**
     * @return list<string> the article titles of an index page, in order
     */
    private function titlesOn(Crawler $page): array
    {
        return $page->filter('li.article-list-item h2 a')->each(static fn (Crawler $a): string => $a->text());
    }

    /**
     * @param list<string> $titles in the order they should be listed
     */
    private function publishedNews(array $titles, ArticleKind $kind = ArticleKind::News): void
    {
        $now = time();
        foreach ($titles as $i => $title) {
            ArticleFactory::new()->ofKind($kind)->titled($title)->slugged('s-'.$i.'-'.bin2hex(random_bytes(3)))
                ->published(new \DateTimeImmutable('@'.($now - 3600 - $i * 86400)))->create();
        }
    }

    // ---------------------------------------------------------------- AC-24

    public function testTheArticlePageShowsTheTitleLedeDateAndRenderedBody(): void
    {
        $this->fixture();

        $page = $this->client->request('GET', '/news/'.self::SLUG);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(self::TITLE, $page->filter('h1')->text());
        self::assertSame(self::LEDE, $page->filter('p.article-lede')->text());
        self::assertStringStartsWith('2026-03-04T10:00:00', (string) $page->filter('time')->attr('datetime'));
        self::assertSame('Opening day', $page->filter('.article-body h2')->text());
        self::assertSame('10:00', $page->filter('.article-body strong')->text());
        self::assertSame('noopener', $page->filter('.article-body a[href="https://www.openstreetmap.org/"]')->attr('rel'));
    }

    public function testTheHeadCarriesTheTitleDescriptionOpenGraphAndAnAbsoluteCanonicalAndIsIndexable(): void
    {
        $this->fixture();

        $page = $this->client->request('GET', '/news/'.self::SLUG);

        self::assertSame(self::TITLE.' — muzbar', $page->filter('title')->text());
        self::assertSame(self::LEDE, $page->filter('meta[name="description"]')->attr('content'));
        self::assertSame(self::TITLE, $page->filter('meta[property="og:title"]')->attr('content'));
        self::assertSame(self::LEDE, $page->filter('meta[property="og:description"]')->attr('content'));
        self::assertSame('http://localhost/news/'.self::SLUG, $page->filter('link[rel="canonical"]')->attr('href'));
        self::assertCount(0, $page->filter('meta[name="robots"]'), 'An article is indexable.');
        self::assertStringNotContainsString('noindex', (string) $this->client->getResponse()->getContent());
    }

    public function testAQuoteInTheLedeIsAttributeEscaped(): void
    {
        ArticleFactory::new()->slugged('quoted')->ledeOf('He said "hello" & left.')->published()->create();

        $page = $this->client->request('GET', '/news/quoted');

        self::assertSame('He said "hello" & left.', $page->filter('meta[name="description"]')->attr('content'));
        self::assertStringContainsString('content="He said &quot;hello&quot; &amp; left."', (string) $this->client->getResponse()->getContent());
    }

    public function testTitleAndLedeAreEscapedNotRendered(): void
    {
        ArticleFactory::new()->slugged('markup')->titled('<b>Title</b>')->ledeOf('<i>Lede</i>')->published()->create();

        $page = $this->client->request('GET', '/news/markup');

        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('&lt;b&gt;Title&lt;/b&gt;', $html);
        self::assertStringContainsString('&lt;i&gt;Lede&lt;/i&gt;', $html);
        self::assertCount(0, $page->filter('h1 b'));
        self::assertCount(0, $page->filter('p.article-lede i'));
    }

    public function testABrandPageHasNoDateButANewsAndAGeneralPageDo(): void
    {
        $this->fixture(ArticleKind::Brand, 'fender');
        $this->fixture(ArticleKind::Model, 'stratocaster');
        $this->fixture(ArticleKind::General, 'how-to-buy');
        $this->fixture(ArticleKind::News);

        self::assertCount(0, $this->client->request('GET', '/brands/fender')->filter('time'));
        self::assertCount(0, $this->client->request('GET', '/models/stratocaster')->filter('time'));
        self::assertCount(1, $this->client->request('GET', '/articles/how-to-buy')->filter('time'));
        self::assertCount(1, $this->client->request('GET', '/news/'.self::SLUG)->filter('time'));
    }

    public function testASignedInMemberSeesTheSamePageAsAVisitor(): void
    {
        $this->fixture();
        $anonymous = $this->client->request('GET', '/news/'.self::SLUG)->filter('article.article')->html();

        $this->signInAs('bob@example.com', false);
        $signedIn = $this->client->request('GET', '/news/'.self::SLUG)->filter('article.article')->html();

        self::assertResponseStatusCodeSame(200);
        self::assertSame($anonymous, $signedIn);
    }

    // ---------------------------------------------------------------- AC-25

    /**
     * Each case is `[section, slug]` of a URL that must be the one 404; the real article is a
     * published news article `fixture-slug` and these point at it or away from it.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function nonPublicUrls(): iterable
    {
        yield 'a draft' => ['news', 'a-draft'];
        yield 'an unpublished article' => ['news', 'taken-down'];
        yield 'an unknown slug' => ['news', 'nothing-here'];
        yield 'another kind\'s section' => ['brands', 'fixture-slug'];
        yield 'an upper-case slug' => ['news', 'Fixture-Slug'];
        yield 'a padded slug' => ['news', 'fixture-slug%20'];
        yield 'a double hyphen' => ['news', 'a--b'];
        yield 'an underscore' => ['news', 'a_b'];
        yield 'a 101-character slug' => ['news', 'a000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000'];
    }

    public function testEveryNonPublicUrlIsTheSame404ForAVisitorBobAndAda(): void
    {
        ArticleFactory::new()->slugged('fixture-slug')->published()->create();
        ArticleFactory::new()->slugged('a-draft')->create();
        ArticleFactory::new()->slugged('taken-down')->unpublished()->create();

        foreach (['visitor' => null, 'Bob' => ['bob@example.com', false], 'Ada' => ['ada@example.com', true]] as $who => $member) {
            if (null !== $member) {
                $this->signInAs(...$member);
            }
            foreach (['news', 'brands'] as $section) {
                // Like with like: the baseline is a plainly unknown slug in the same section. What is
                // compared is what the 404 *says* (title and exception heading), because the test-env
                // debug page also embeds this test's own call trace.
                $baseline = $this->says($this->client->request('GET', '/'.$section.'/baseline-unknown'));
                self::assertResponseStatusCodeSame(404);

                foreach (self::nonPublicUrls() as $label => [$caseSection, $slug]) {
                    if ($caseSection !== $section) {
                        continue;
                    }
                    $page = $this->client->request('GET', '/'.$section.'/'.$slug);

                    self::assertResponseStatusCodeSame(404, $who.' '.$label);
                    self::assertCount(0, $page->filter('article.article'), $who.' '.$label);
                    self::assertSame($baseline, $this->says($page), $who.' '.$label.' is a different 404.');
                }
            }
        }
    }

    private function says(Crawler $page): string
    {
        return trim($page->filter('title')->text()).' | '.trim($page->filter('h1')->first()->text());
    }

    public function testAnArticleOfAnotherKindIsNotServedUnderThisSection(): void
    {
        $this->fixture(ArticleKind::News, 'store');

        $this->client->request('GET', '/brands/store');
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', '/news/store');
        self::assertResponseStatusCodeSame(200);
    }

    public function testAMalformedOrUpperCaseSlugIssuesNoStatement(): void
    {
        $this->fixture();

        foreach (['/news/'.strtoupper(self::SLUG), '/news/a--b', '/news/a_b', '/news/'.str_repeat('a', 101), '/news/'.self::SLUG.'%20'] as $path) {
            self::assertSame([], $this->recorded($path), $path);
            self::assertResponseStatusCodeSame(404, $path);
        }
    }

    public function testAWellFormedUnknownSlugIsAlsoA404NotAServerError(): void
    {
        $this->client->request('GET', '/news/never-written');

        self::assertResponseStatusCodeSame(404);
    }

    public function testAnUnknownSectionIsNotAnArticleRoute(): void
    {
        $this->fixture();

        $this->client->request('GET', '/reviews/'.self::SLUG);

        self::assertResponseStatusCodeSame(404);
    }

    // ---------------------------------------------------------------- AC-26 / AC-29

    public function testTheArticlePageIsExactlyOneStatementFilteringStatusKindAndSlugInSql(): void
    {
        $this->fixture();

        $sql = $this->recorded('/news/'.self::SLUG);

        self::assertCount(1, $sql, implode(' | ', $sql));
        self::assertStringContainsString("status = 'published'", $sql[0]);
        self::assertMatchesRegularExpression('/\bkind = /', $sql[0]);
        self::assertMatchesRegularExpression('/\bslug = /', $sql[0]);
        self::assertStringNotContainsString('owner_id', $sql[0]);
    }

    public function testTheArticlePageIsOneStatementForASignedInAdminToo(): void
    {
        $this->fixture();
        $this->signInAs('ada@example.com', true);

        self::assertCount(1, $this->recorded('/news/'.self::SLUG));
    }

    public function testNoPublicArticleOrIndexGetWritesAnything(): void
    {
        $this->fixture();
        $this->publishedNews(['One', 'Two']);

        foreach (['/news/'.self::SLUG, '/news', '/news?page=2', '/articles', '/brands', '/models', '/news/nothing-here'] as $path) {
            foreach ($this->recorded($path) as $statement) {
                self::assertDoesNotMatchRegularExpression('/\b(INSERT|UPDATE|DELETE)\b/i', $statement, $path);
            }
        }
    }

    // ---------------------------------------------------------------- AC-27

    public function testNewsListsPublishedNewsNewestFirstWithLinkLedeAndDate(): void
    {
        $now = time();
        ArticleFactory::new()->titled('Oldest')->slugged('oldest')->published(new \DateTimeImmutable('@'.($now - 5 * 86400)))->create();
        ArticleFactory::new()->titled('Newest')->slugged('newest')->ledeOf('Fresh lede.')->published(new \DateTimeImmutable('@'.($now - 3600)))->create();
        ArticleFactory::new()->titled('Middle')->slugged('middle')->published(new \DateTimeImmutable('@'.($now - 2 * 86400)))->create();
        ArticleFactory::new()->titled('A draft')->slugged('draft')->create();
        ArticleFactory::new()->titled('Taken down')->slugged('down')->unpublished()->create();
        ArticleFactory::new()->titled('A brand')->slugged('brand')->ofKind(ArticleKind::Brand)->published()->create();
        ArticleFactory::new()->titled('A general')->slugged('general')->ofKind(ArticleKind::General)->published()->create();

        $page = $this->client->request('GET', '/news');

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['Newest', 'Middle', 'Oldest'], $this->titlesOn($page));
        $first = $page->filter('li.article-list-item')->first();
        self::assertSame('/news/newest', $first->filter('h2 a')->attr('href'));
        self::assertSame('Fresh lede.', $first->filter('p.article-lede')->text());
        self::assertCount(1, $first->filter('time'));
    }

    public function testNewsWithTheSameFirstPublishInstantTieBreaksByIdDescending(): void
    {
        $at = new \DateTimeImmutable('@'.(time() - 7200));
        ArticleFactory::new()->titled('Created first')->slugged('a')->published($at)->create();
        ArticleFactory::new()->titled('Created second')->slugged('b')->published($at)->create();

        self::assertSame(['Created second', 'Created first'], $this->titlesOn($this->client->request('GET', '/news')));
    }

    public function testArticlesListsGeneralOnlyAndDated(): void
    {
        ArticleFactory::new()->titled('A guide')->slugged('guide')->ofKind(ArticleKind::General)->published()->create();
        ArticleFactory::new()->titled('A story')->slugged('story')->published()->create();

        $page = $this->client->request('GET', '/articles');

        self::assertSame(['A guide'], $this->titlesOn($page));
        self::assertCount(1, $page->filter('li.article-list-item time'));
    }

    /**
     * @return iterable<string, array{string, ArticleKind}>
     */
    public static function alphabeticalSections(): iterable
    {
        yield 'brands' => ['/brands', ArticleKind::Brand];
        yield 'models' => ['/models', ArticleKind::Model];
    }

    #[DataProvider('alphabeticalSections')]
    public function testBrandsAndModelsAreAlphabeticalByLowerCaseTitleWithoutDatesWhateverTheirPublishOrder(string $path, ArticleKind $kind): void
    {
        $now = time();
        // Newest is last alphabetically (`cherry`), so ordering newest-first by date would reverse the list.
        foreach (['apple' => 3, 'Banana' => 2, 'cherry' => 1] as $title => $daysAgo) {
            ArticleFactory::new()->ofKind($kind)->titled($title)->slugged(strtolower($title))->published(new \DateTimeImmutable('@'.($now - $daysAgo * 86400)))->create();
        }
        ArticleFactory::new()->ofKind($kind)->titled('Zeta draft')->slugged('zeta')->create();

        $page = $this->client->request('GET', $path);

        self::assertSame(['apple', 'Banana', 'cherry'], $this->titlesOn($page));
        self::assertCount(0, $page->filter('time'));
    }

    public function testAnEmptySectionIs200WithNothingHereYet(): void
    {
        foreach (['/news', '/articles', '/brands', '/models'] as $path) {
            $page = $this->client->request('GET', $path);

            self::assertResponseStatusCodeSame(200, $path);
            self::assertSame('Nothing here yet.', $page->filter('p.article-empty')->text(), $path);
        }
    }

    public function testTwentyPerPageWithNewerAndOlderLinksAndPageTwoShowsTwentyOneToForty(): void
    {
        $titles = array_map(static fn (int $n): string => \sprintf('Story %02d', $n), range(1, 45));
        $this->publishedNews($titles);

        $one = $this->client->request('GET', '/news');
        self::assertSame(\array_slice($titles, 0, 20), $this->titlesOn($one));
        self::assertCount(0, $one->filter('nav.article-pager a[rel="prev"]'));
        self::assertSame('/news?page=2', $one->filter('nav.article-pager a[rel="next"]')->attr('href'));
        self::assertSame('Older', $one->filter('nav.article-pager a[rel="next"]')->text());

        $two = $this->client->request('GET', '/news?page=2');
        self::assertSame(\array_slice($titles, 20, 20), $this->titlesOn($two));
        self::assertSame('/news', $two->filter('nav.article-pager a[rel="prev"]')->attr('href'));
        self::assertSame('Newer', $two->filter('nav.article-pager a[rel="prev"]')->text());
        self::assertSame('/news?page=3', $two->filter('nav.article-pager a[rel="next"]')->attr('href'));

        $three = $this->client->request('GET', '/news?page=3');
        self::assertSame(\array_slice($titles, 40), $this->titlesOn($three));
        self::assertCount(0, $three->filter('nav.article-pager a[rel="next"]'));
        self::assertSame('/news?page=2', $three->filter('nav.article-pager a[rel="prev"]')->attr('href'));
    }

    public function testBrandsPageThroughPreviousAndNext(): void
    {
        $this->publishedNews(array_map(static fn (int $n): string => \sprintf('Brand %02d', $n), range(1, 21)), ArticleKind::Brand);

        $page = $this->client->request('GET', '/brands?page=2');

        self::assertSame(['Brand 21'], $this->titlesOn($page));
        self::assertSame('Previous', $page->filter('nav.article-pager a[rel="prev"]')->text());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function badPages(): iterable
    {
        yield 'zero' => ['?page=0'];
        yield 'text' => ['?page=x'];
        yield 'array' => ['?page[]=1'];
        yield 'over the maximum' => ['?page=51'];
        yield 'negative' => ['?page=-1'];
        yield 'leading zero' => ['?page=02'];
    }

    #[DataProvider('badPages')]
    public function testABadPageIsDroppedToPageOne(string $query): void
    {
        $this->publishedNews(array_map(static fn (int $n): string => \sprintf('Story %02d', $n), range(1, 25)));

        $page = $this->client->request('GET', '/news'.$query);

        self::assertResponseStatusCodeSame(200);
        self::assertCount(20, $this->titlesOn($page));
        self::assertSame('Story 01', $this->titlesOn($page)[0]);
    }

    public function testAWellFormedPagePastTheEndIs404ButPageOneOfAnEmptySectionIs200(): void
    {
        $this->publishedNews(array_map(static fn (int $n): string => \sprintf('Story %02d', $n), range(1, 21)));

        $this->client->request('GET', '/news?page=3');
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', '/brands?page=2');
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', '/news?page=2');
        self::assertResponseStatusCodeSame(200);
    }

    public function testTheIndexCanonicalIsTheBarePathOnPageOneAndCarriesThePageOtherwise(): void
    {
        $this->publishedNews(array_map(static fn (int $n): string => \sprintf('Story %02d', $n), range(1, 25)));

        self::assertSame('http://localhost/news', $this->client->request('GET', '/news')->filter('link[rel="canonical"]')->attr('href'));
        self::assertSame('http://localhost/news', $this->client->request('GET', '/news?page=0')->filter('link[rel="canonical"]')->attr('href'));
        self::assertSame('http://localhost/news?page=2', $this->client->request('GET', '/news?page=2')->filter('link[rel="canonical"]')->attr('href'));
    }

    public function testEachSectionHasItsOwnFixedMetaDescriptionAndHeading(): void
    {
        $descriptions = [];
        foreach (['news' => 'News', 'articles' => 'Articles', 'brands' => 'Brands', 'models' => 'Models'] as $section => $heading) {
            $page = $this->client->request('GET', '/'.$section);

            self::assertSame($heading, $page->filter('h1')->text(), $section);
            $description = (string) $page->filter('meta[name="description"]')->attr('content');
            self::assertNotSame('', $description, $section);
            $descriptions[] = $description;
        }

        self::assertCount(4, array_unique($descriptions));
    }

    // ---------------------------------------------------------------- AC-28

    public function testEveryIndexIsExactlyOneStatementEvenPastTheFirstPageAndWhenEmpty(): void
    {
        $this->publishedNews(array_map(static fn (int $n): string => \sprintf('Story %02d', $n), range(1, 25)));
        $this->publishedNews(['Fender'], ArticleKind::Brand);

        foreach (['/news', '/news?page=2', '/articles', '/brands', '/models'] as $path) {
            $sql = $this->recorded($path);

            self::assertCount(1, $sql, $path.': '.implode(' | ', $sql));
            self::assertStringContainsString("status = 'published'", $sql[0], $path);
        }
    }

    // ---------------------------------------------------------------- AC-30

    public function testTheNavHasExactlyOneNewsLinkForAVisitorAndForAMemberAndNoLinkToTheOtherSections(): void
    {
        foreach ([null, ['bob@example.com', false]] as $member) {
            if (null !== $member) {
                $this->signInAs(...$member);
            }
            // `/browse` has no `/news` link of its own, so the whole page is the nav's.
            $page = $this->client->request('GET', '/browse');

            self::assertResponseIsSuccessful();
            self::assertCount(1, $page->filter('a[href="/news"]'));
            self::assertSame('News', $page->filter('a[href="/news"]')->text());
            foreach (['/articles', '/brands', '/models'] as $other) {
                self::assertCount(0, $page->filter('nav.site-nav a[href="'.$other.'"]'), $other);
            }
        }
    }

    public function testTheNewsLinkIsInTheNavOfAnArticlePageToo(): void
    {
        $this->fixture();

        $page = $this->client->request('GET', '/news/'.self::SLUG);

        self::assertCount(1, $page->filter('nav.site-nav a[href="/news"]'));
        self::assertSame('News', $page->filter('nav.site-nav a[href="/news"]')->text());
    }
}
