<?php

declare(strict_types=1);

namespace App\Tests\Functional\Listing;

use App\Application\Catalog\Command\ArchiveAttribute;
use App\Application\Catalog\Command\ArchiveAttributeOption;
use App\Application\Catalog\Command\DefineAttribute;
use App\Application\Catalog\Command\EditAttribute;
use App\Application\Catalog\Command\EditCategory;
use App\Application\Catalog\Command\RestoreAttribute;
use App\Application\Catalog\Handler\ArchiveAttributeHandler;
use App\Application\Catalog\Handler\ArchiveAttributeOptionHandler;
use App\Application\Catalog\Handler\DefineAttributeHandler;
use App\Application\Catalog\Handler\EditAttributeHandler;
use App\Application\Catalog\Handler\EditCategoryHandler;
use App\Application\Catalog\Handler\RestoreAttributeHandler;
use App\Application\Listing\Command\ChangeSellerContacts;
use App\Application\Listing\Command\RenewListing;
use App\Application\Listing\Handler\ChangeSellerContactsHandler;
use App\Application\Listing\Handler\RenewListingHandler;
use App\Domain\Catalog\Entity\Category;
use App\Domain\Identity\Entity\User;
use App\Domain\Listing\Entity\Listing;
use App\Tests\Factory\AttributeFactory;
use App\Tests\Factory\CategoryFactory;
use App\Tests\Factory\ListingFactory;
use App\Tests\Fixture\MovableClock;
use App\Tests\Fixture\QueryRecordingStatement;
use App\Tests\Support\BuildsTheValuesTree;
use App\Tests\Support\ClearsRateLimiters;
use App\Tests\Support\ReadsListingPages;
use App\Tests\Support\RegistersAUserWithKnownCredentials;
use App\Tests\Support\SignsInThroughTheLoginForm;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Uid\Uuid;

/**
 * listing-publish AC-21 … AC-25 (and AC-12's HTTP half): the public page `GET /listings/{id}`, the
 * first page anyone but its author can see. Ann sells, Bob is another user; the fixture tree is the
 * spec's. Published D: "Fender Precision V", 1234.50 EUR, published at the factory's default instant (now - 1 h), with
 * all five Electric details stored.
 *
 * seller-contact-handles AC-13 … AC-18: the opted-in handles on the same page, from the same statement.
 */
final class PublicListingTest extends WebTestCase
{
    use BuildsTheValuesTree;
    use ClearsRateLimiters;
    use ReadsListingPages;
    use RegistersAUserWithKnownCredentials;
    use SignsInThroughTheLoginForm;

    private const string PASSWORD = 'a-correct-password-1';

    private KernelBrowser $client;
    private MovableClock $clock;
    private Connection $db;
    private User $ann;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        // listing-expiry: a clock the test can move, installed before anything resolves `SystemClock`.
        $this->clock = MovableClock::install(self::getContainer());
        $this->clearRateLimiterPool();
        $db = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $db);
        $this->db = $db;
        $this->buildTheValuesTree();
        $this->ann = $this->registerUserWithKnownCredentials('ann@example.com', self::PASSWORD, verified: true);
    }

    // ---------------------------------------------------------------- helpers

    private function signInAs(string $email): void
    {
        $this->signInThroughTheLoginForm($this->client, $email, self::PASSWORD);
    }

    private function bob(): User
    {
        return $this->registerUserWithKnownCredentials('bob@example.com', self::PASSWORD, verified: true);
    }

    /**
     * @return array<string, string>
     */
    private function requiredDetails(): array
    {
        return [
            $this->condition->id()->toString() => $this->optionIdOf($this->condition, 'Used'),
            $this->brand->id()->toString() => $this->optionIdOf($this->brand, 'Fender'),
        ];
    }

    private function publishedD(string $description = ''): Listing
    {
        $factory = ListingFactory::new()->soldBy($this->ann)->inCategory($this->electric)->titled('Fender Precision V')->pricedAt('1234.50')
            ->withValues($this->allFiveElectricInputs())->published();
        $listing = $factory->create();

        if ('' !== $description) {
            $this->db->executeStatement('UPDATE listing_listing SET description = ? WHERE id = ?', [$description, $listing->id()->toString()]);
        }

        return $listing;
    }

    private function url(Listing|string $listing): string
    {
        return '/listings/'.($listing instanceof Listing ? $listing->id()->toString() : $listing);
    }

    /**
     * @return list<array{string, string}> each `<dt>`/`<dd>` pair of the Details list
     */
    private function details(Crawler $page): array
    {
        $labels = $page->filter('dl.listing-details dt')->each(static fn (Crawler $n): string => trim($n->text()));
        $values = $page->filter('dl.listing-details dd')->each(static fn (Crawler $n): string => trim($n->text()));
        self::assertCount(\count($labels), $values);

        return array_map(static fn (string $label, string $value): array => [$label, $value], $labels, $values);
    }

    /**
     * @return list<string> every SQL statement the GET sent
     */
    private function recordedGet(string $path): array
    {
        $pdo = $this->db->getNativeConnection();
        self::assertInstanceOf(\PDO::class, $pdo);

        QueryRecordingStatement::install($pdo);
        try {
            $this->client->request('GET', $path);
        } finally {
            $sql = QueryRecordingStatement::uninstall($pdo);
        }

        return $sql;
    }

    // ---------------------------------------------------------------- AC-21

    public function testAnAnonymousVisitorSeesTheTitlePriceCategoryPathAndPublicationDate(): void
    {
        $listing = $this->publishedD();

        $page = $this->client->request('GET', $this->url($listing));

        self::assertResponseStatusCodeSame(200);
        self::assertSame('Fender Precision V', trim($page->filter('article.listing h1')->text()));
        self::assertSame('1234.50 EUR', trim($page->filter('p.listing-price')->text()));
        self::assertSame('Instruments › Guitars › Electric', trim($page->filter('p.listing-category')->text()));
        self::assertSame('Listed on '.ListingFactory::defaultPublishedAt()->format('j M Y'), trim($page->filter('p.listing-published')->text()));
        self::assertStringStartsWith(ListingFactory::defaultPublishedAt()->format('Y-m-d\TH:i:s'), (string) $page->filter('p.listing-published time')->attr('datetime'));
    }

    public function testDetailsListEveryStoredValueInSchemaOrderWithLabelsUnitsAndYesNo(): void
    {
        $listing = $this->publishedD();

        $page = $this->client->request('GET', $this->url($listing));

        self::assertSame('Details', trim($page->filter('section.listing-details-section h2')->text()));
        self::assertSame(
            [['Condition', 'Used'], ['Brand', 'Fender'], ['Has case', 'Yes'], ['Serial', 'SN-1'], ['Strings', '6 pcs']],
            $this->details($page),
            'effectiveFor() order (root first, then label): a choice shows its option label, a number its unit, a boolean Yes/No, text as stored.',
        );
    }

    public function testAnAttributeWithNoValueIsOmittedFromDetails(): void
    {
        $listing = ListingFactory::new()->soldBy($this->ann)->inCategory($this->electric)->withValues($this->requiredDetails())->published()->create();

        $page = $this->client->request('GET', $this->url($listing));

        self::assertSame([['Condition', 'Used'], ['Brand', 'Fender']], $this->details($page));
    }

    public function testAListingWithNoStoredValuesHasNoDetailsSection(): void
    {
        $lonely = CategoryFactory::createOne();
        $listing = ListingFactory::new()->soldBy($this->ann)->inCategory($lonely)->published()->create();

        $page = $this->client->request('GET', $this->url($listing));

        self::assertResponseStatusCodeSame(200);
        self::assertCount(0, $page->filter('section.listing-details-section'));
        self::assertCount(0, $page->filter('dl.listing-details'));
    }

    public function testTheDescriptionKeepsItsLineBreaksAndEscapesHtml(): void
    {
        $listing = $this->publishedD("Line one\nLine two <script>alert(1)</script>");

        $page = $this->client->request('GET', $this->url($listing));

        $description = $page->filter('div.listing-description');
        self::assertCount(1, $description);
        $html = $description->html();
        self::assertMatchesRegularExpression('#Line one<br\s*/?>\s*Line two#', $html);
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        self::assertCount(0, $description->filter('script'));
        self::assertSame('Line one Line two <script>alert(1)</script>', preg_replace('/\s+/', ' ', $description->text()));
    }

    public function testAnEmptyDescriptionRendersNoDescriptionBlock(): void
    {
        $page = $this->client->request('GET', $this->url($this->publishedD()));

        self::assertCount(0, $page->filter('div.listing-description'));
    }

    public function testSignedInAsBobTheListingIsIdenticalToWhatAnAnonymousVisitorSees(): void
    {
        $listing = $this->publishedD("Mint\ncondition");
        $anonymous = $this->client->request('GET', $this->url($listing))->filter('article.listing')->outerHtml();
        $this->bob();
        $this->signInAs('bob@example.com');

        $asBob = $this->client->request('GET', $this->url($listing));

        self::assertResponseStatusCodeSame(200);
        self::assertSame($anonymous, $asBob->filter('article.listing')->outerHtml());
    }

    // ---------------------------------------------------------------- seller-contact-relay AC-12 (the links)

    public function testAnAnonymousVisitorSeesTheMessageLinkAsTheLoginOverlayTriggerForTheContactForm(): void
    {
        $listing = $this->publishedD();

        $page = $this->client->request('GET', $this->url($listing));

        $link = $page->filter('aside.listing-relay a[data-auth-overlay]');
        self::assertCount(1, $link);
        self::assertSame('Message the seller', trim($link->text()));
        // The spec writes the slashes percent-encoded; Symfony's generator leaves them bare in a query
        // (both decode to the same value). What matters is where the link goes and what it asks for.
        $href = $link->attr('href');
        self::assertIsString($href);
        self::assertSame('/login', parse_url($href, \PHP_URL_PATH));
        parse_str((string) parse_url($href, \PHP_URL_QUERY), $query);
        self::assertSame(['_target_path' => '/listings/'.$listing->id()->toString().'/contact'], $query);
        self::assertCount(1, $page->filter('aside.listing-relay a'));
    }

    public function testSignedInAsBobTheMessageLinkIsAPlainLinkToTheContactForm(): void
    {
        $listing = $this->publishedD();
        $this->bob();
        $this->signInAs('bob@example.com');

        $page = $this->client->request('GET', $this->url($listing));

        $link = $page->filter('aside.listing-relay a');
        self::assertCount(1, $link);
        self::assertSame('/listings/'.$listing->id()->toString().'/contact', $link->attr('href'));
        self::assertNull($link->attr('data-auth-overlay'));
        self::assertCount(0, $page->filter('aside.listing-relay a[data-auth-overlay]'));
    }

    public function testTheMessageLinkSitsAfterTheArticleNeverInsideItSoTheArticleStaysTheSameForEveryViewer(): void
    {
        $listing = $this->publishedD();

        $page = $this->client->request('GET', $this->url($listing));

        self::assertCount(0, $page->filter('article.listing aside'));
        self::assertCount(0, $page->filter('article.listing a[href*="contact"]'));
        self::assertCount(0, $page->filter('article.listing [data-auth-overlay]'));
        self::assertCount(1, $page->filter('article.listing + aside.listing-relay'), 'The aside must follow the article as its sibling.');
    }

    // ---------------------------------------------------------------- AC-22

    public function testThePageContainsNothingFromTheSellersAccount(): void
    {
        $listing = $this->publishedD();
        $account = $this->db->fetchAssociative('SELECT * FROM identity_user WHERE id = ?', [$this->ann->id()->toString()]);
        self::assertIsArray($account);
        $secrets = ['ann@example.com', $this->ann->id()->toString()];
        foreach ($account as $value) {
            if (\is_string($value) && \strlen($value) >= 4) {
                $secrets[] = $value;
            }
        }
        self::assertGreaterThan(3, \count($secrets), 'The account row gave nothing to look for: the scan below would prove nothing.');

        $this->client->request('GET', $this->url($listing));
        $html = (string) $this->client->getResponse()->getContent();

        self::assertResponseStatusCodeSame(200);
        foreach ($secrets as $secret) {
            self::assertStringNotContainsString($secret, $html);
        }
    }

    public function testThePublicReadNeverNamesSellerIdAndTheSignedInSellerSeesNothingMoreEither(): void
    {
        $listing = $this->publishedD();

        $anonymous = $this->recordedGet($this->url($listing));
        self::assertResponseStatusCodeSame(200);
        $onListings = array_values(array_filter($anonymous, static fn (string $q): bool => str_contains($q, 'listing_listing')));
        self::assertNotSame([], $onListings, 'The recorder saw no listing query, so "never seller_id" would pass vacuously.');
        // ADR-0029 amends ADR-0021 d.10: the read joins on `seller_id` in exactly one predicate and
        // still selects it nowhere — strip that one string, and nothing else may name it (AC-14).
        foreach ($anonymous as $query) {
            self::assertStringNotContainsString('seller_id', str_replace('p.seller_id = l.seller_id', '', $query));
        }
        self::assertCount(1, array_filter($anonymous, static fn (string $q): bool => str_contains($q, 'p.seller_id = l.seller_id')), 'The one permitted predicate is not in the listing statement, so the strip above proved nothing.');

        $this->signInAs('ann@example.com');
        $asSeller = $this->recordedGet($this->url($listing));
        self::assertResponseStatusCodeSame(200);
        foreach ($asSeller as $query) {
            if (str_contains($query, 'listing_')) {
                self::assertStringNotContainsString('seller_id', str_replace('p.seller_id = l.seller_id', '', $query));
            }
        }
    }

    // ---------------------------------------------------------------- listing-location AC-16

    private function locatedD(string $lat, string $lng): Listing
    {
        return ListingFactory::new()->soldBy($this->ann)->inCategory($this->electric)->withValues($this->allFiveElectricInputs())->locatedAt($lat, $lng)->published()->create();
    }

    /** Mutations (m) and (n): the line, the exact link, no marker, zoom 12, `rel`. */
    public function testALiveListingWithALocationShowsTheAreaAsAnOpenStreetMapLinkAtAreaZoomWithNoMarker(): void
    {
        $listing = $this->locatedD('59.334567', '18.071234');

        $page = $this->client->request('GET', $this->url($listing));

        self::assertResponseStatusCodeSame(200);
        self::assertCount(1, $page->filter('article.listing p.listing-location'));
        $link = $page->filter('article.listing p.listing-location a');
        self::assertCount(1, $link);
        self::assertSame('59.35, 18.05', trim($link->text()));
        self::assertSame('https://www.openstreetmap.org/#map=12/59.35/18.05', $link->attr('href'));
        self::assertSame('nofollow noopener', $link->attr('rel'));
        self::assertStringNotContainsString('mlat', (string) $this->client->getResponse()->getContent());
        self::assertStringNotContainsString('mlon', (string) $this->client->getResponse()->getContent());
        self::assertStringNotContainsString('59.334567', (string) $this->client->getResponse()->getContent());
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function areas(): iterable
    {
        yield 'whole degrees keep two decimals' => ['18.0', '59.35', '18.00, 59.35'];
        yield 'both negative' => ['-33.868', '-70.65', '-33.85, -70.65'];
        yield 'a pin just below zero prints zero, never -0' => ['-0.01', '-0.02', '0.00, 0.00'];
    }

    #[DataProvider('areas')]
    public function testTheAreaPrintsTheStoredGridValueToTwoDecimals(string $lat, string $lng, string $printed): void
    {
        $listing = $this->locatedD($lat, $lng);

        $page = $this->client->request('GET', $this->url($listing));

        self::assertSame($printed, trim($page->filter('p.listing-location a')->text()));
        self::assertSame('https://www.openstreetmap.org/#map=12/'.str_replace(', ', '/', $printed), $page->filter('p.listing-location a')->attr('href'));
    }

    public function testAListingWithoutALocationShowsNoLocationElement(): void
    {
        $listing = $this->publishedD();

        $page = $this->client->request('GET', $this->url($listing));

        self::assertResponseStatusCodeSame(200);
        self::assertCount(0, $page->filter('.listing-location'));
        self::assertStringNotContainsString('openstreetmap.org', (string) $this->client->getResponse()->getContent());
    }

    public function testTheLocationRidesTheOneListingStatementAndTheArticleIsTheSameSignedIn(): void
    {
        $listing = $this->locatedD('59.334567', '18.071234');

        $statements = $this->budgetOf($listing, 6);
        self::assertCount(1, array_filter($statements, static fn (string $q): bool => str_contains($q, 'location_latitude')), 'The columns must ride the listing statement, not a statement of their own.');
        self::assertCount(1, array_filter($statements, static fn (string $q): bool => str_contains($q, 'FROM listing_listing')), "Queries:\n".implode("\n", $statements));
        foreach ($statements as $query) {
            self::assertStringNotContainsString('seller_id', str_replace('p.seller_id = l.seller_id', '', $query));
        }

        $anonymous = $this->client->request('GET', $this->url($listing))->filter('article.listing')->outerHtml();
        $this->bob();
        $this->signInAs('bob@example.com');
        $asBob = $this->client->request('GET', $this->url($listing))->filter('article.listing')->outerHtml();
        self::assertSame($anonymous, $asBob);
        self::assertStringContainsString('listing-location', $asBob);
    }

    // ---------------------------------------------------------------- listing-expiry AC-11

    private function expiryOf(Listing $listing): \DateTimeImmutable
    {
        return $listing->expiresAt() ?? throw new \LogicException('A published fixture has an expiry.');
    }

    public function testAListingIsPublicAtItsExpirySecondAndGoneOneSecondLater(): void
    {
        $listing = $this->publishedD();
        $expiresAt = $this->expiryOf($listing);

        $this->clock->at($expiresAt->modify('-1 second'));
        $this->client->request('GET', $this->url($listing));
        self::assertResponseStatusCodeSame(200);

        $this->clock->at($expiresAt);
        $this->client->request('GET', $this->url($listing));
        self::assertResponseStatusCodeSame(200, 'Live AT the expiry second (L-30).');

        $this->clock->at($expiresAt->modify('+1 second'));
        $this->client->request('GET', $this->url($listing));
        self::assertResponseStatusCodeSame(404);
    }

    #[DataProvider('viewers')]
    public function testAnExpiredListingIsTheSame404AsAWithdrawnAnUnknownAndAMalformedId(string $viewer): void
    {
        $expired = $this->publishedD();
        $withdrawn = ListingFactory::new()->soldBy($this->ann)->inCategory($this->electric)->withValues($this->requiredDetails())->withdrawn()->create();
        $unknown = Uuid::v7()->toRfc4122();
        $this->bob();
        if ('anonymous' !== $viewer) {
            $this->signInAs($viewer);
        }
        $ids = [$expired->id()->toString(), $withdrawn->id()->toString(), $unknown, 'not-a-uuid'];
        $this->clock->at($this->expiryOf($expired)->modify('+1 second'));

        $bodies = [];
        foreach ($ids as $id) {
            $this->client->request('GET', $this->url($id));
            self::assertResponseStatusCodeSame(404, $id);
            $bodies[] = $this->normalised((string) $this->client->getResponse()->getContent(), $ids);
        }

        self::assertCount(1, array_unique($bodies), 'The expired listing\'s 404 differs from the others, so it leaks that the listing exists.');
    }

    public function testRenewingBringsAnExpiredListingBackToThePublicPage(): void
    {
        $listing = $this->publishedD();
        $this->clock->at($this->expiryOf($listing)->modify('+1 second'));
        $this->client->request('GET', $this->url($listing));
        self::assertResponseStatusCodeSame(404);

        $renew = self::getContainer()->get(RenewListingHandler::class);
        self::assertInstanceOf(RenewListingHandler::class, $renew);
        $renew(new RenewListing($listing->id()->toString(), $this->ann->id()->toString()));

        $this->client->request('GET', $this->url($listing));
        self::assertResponseStatusCodeSame(200);
    }

    public function testThePageKeepsItsStatementBudgetAtTheBoundarySecond(): void
    {
        $bare = ListingFactory::new()->soldBy($this->ann)->inCategory(CategoryFactory::createOne())->published()->create();
        $withValues = $this->publishedD();

        $this->clock->at($this->expiryOf($bare));
        $without = $this->recordedGet($this->url($bare));
        self::assertResponseStatusCodeSame(200);
        self::assertCount(3, $without, "Queries:\n".implode("\n", $without));

        $this->clock->at($this->expiryOf($withValues));
        $this->budgetOf($withValues, 6);
    }

    // ---------------------------------------------------------------- AC-23

    /**
     * @return iterable<string, array{string}>
     */
    public static function viewers(): iterable
    {
        yield 'anonymous' => ['anonymous'];
        yield 'bob' => ['bob@example.com'];
        yield 'ann, the seller' => ['ann@example.com'];
    }

    #[DataProvider('viewers')]
    public function testADraftAWithdrawnListingAnUnknownIdAndAMalformedIdAreOneIdentical404(string $viewer): void
    {
        $this->assertTheFourNotFoundsAreOne($viewer);
    }

    #[DataProvider('viewers')]
    public function testTheFourNotFoundsAreStillOneIdenticalPageWhenTheSellerHasAProfileRow(string $viewer): void
    {
        $this->storeContacts($this->ann, '+46 70 123 45 67', true, 'BassMax', true);

        $this->assertTheFourNotFoundsAreOne($viewer);
    }

    private function assertTheFourNotFoundsAreOne(string $viewer): void
    {
        $draft = ListingFactory::new()->soldBy($this->ann)->inCategory($this->electric)->create();
        $withdrawn = ListingFactory::new()->soldBy($this->ann)->inCategory($this->electric)->withValues($this->requiredDetails())->withdrawn()->create();
        $unknown = Uuid::v7()->toRfc4122();
        $this->bob();
        if ('anonymous' !== $viewer) {
            $this->signInAs($viewer);
        }
        $ids = [$draft->id()->toString(), $withdrawn->id()->toString(), $unknown, 'not-a-uuid'];

        $bodies = [];
        foreach ($ids as $id) {
            $this->client->request('GET', $this->url($id));
            self::assertResponseStatusCodeSame(404, $id);
            $bodies[] = $this->normalised((string) $this->client->getResponse()->getContent(), $ids);
        }

        self::assertCount(1, array_unique($bodies), 'The 404 bodies differ, so one of them leaks whether the listing exists.');
    }

    public function testAMalformedIdIssuesNoListingQuery(): void
    {
        $sql = $this->recordedGet($this->url('not-a-uuid'));

        self::assertResponseStatusCodeSame(404);
        self::assertSame([], array_values(array_filter($sql, static fn (string $q): bool => str_contains($q, 'listing_'))));
    }

    public function testAWithdrawnListingIsPublicAgainOnlyOncePublishedAgain(): void
    {
        $withdrawn = ListingFactory::new()->soldBy($this->ann)->inCategory($this->electric)->withValues($this->requiredDetails())->withdrawn()->create();
        $this->client->request('GET', $this->url($withdrawn));
        self::assertResponseStatusCodeSame(404);

        $this->db->executeStatement("UPDATE listing_listing SET status = 'published' WHERE id = ?", [$withdrawn->id()->toString()]);

        $this->client->request('GET', $this->url($withdrawn));
        self::assertResponseStatusCodeSame(200);
    }

    // ---------------------------------------------------------------- AC-24

    /**
     * @return list<string> the SQL of the anonymous GET: five statements or fewer, or six for a listing that shows a Brand (its articles, ADR-0045)
     */
    private function budgetOf(Listing $listing, int $budget = 5): array
    {
        $sql = $this->recordedGet($this->url($listing));
        self::assertResponseStatusCodeSame(200);
        self::assertNotSame([], $sql, 'The recorder saw nothing, so the counts prove nothing.');
        self::assertLessThanOrEqual($budget, \count($sql), "Queries:\n".implode("\n", $sql));

        return $sql;
    }

    private function inCategoryWithChoices(Category $category, int $choices): Listing
    {
        $values = [];
        for ($i = 1; $i <= $choices; ++$i) {
            $attribute = AttributeFactory::new()->inCategory($category)->coded('choice-'.$i)->labelled('Choice '.$i)->choice(['A'.$i, 'B'.$i])->create();
            $values[$attribute->id()->toString()] = $this->optionIdOf($attribute, 'B'.$i);
        }

        return ListingFactory::new()->soldBy($this->ann)->inCategory($category)->withValues($values)->published()->create();
    }

    public function testThePageIssuesTheSameFiveOrFewerQueriesWithOneChoiceAttributeAsWithFour(): void
    {
        $one = $this->budgetOf($this->inCategoryWithChoices(CategoryFactory::createOne(), 1));
        $four = $this->budgetOf($this->inCategoryWithChoices(CategoryFactory::createOne(), 4));

        self::assertSame(\count($one), \count($four), "One choice:\n".implode("\n", $one)."\nFour choices:\n".implode("\n", $four));
        self::assertCount(5, $four, 'listing, outline, effective schema, values, option labels.');
    }

    public function testTheOptionLabelQueryNamesOnlyTheStoredOptionAndNothingLoadsAWholeOptionList(): void
    {
        $category = CategoryFactory::createOne();
        $labels = array_map(static fn (int $i): string => 'Brand '.$i, range(1, 50));
        $brand = AttributeFactory::new()->inCategory($category)->coded('wide-brand')->labelled('Wide brand')->choice($labels)->create();
        self::assertSame(50, $this->db->fetchOne('SELECT count(*) FROM catalog_attribute_option WHERE attribute_id = ?', [$brand->id()->toString()]));
        $listing = ListingFactory::new()->soldBy($this->ann)->inCategory($category)->withValues([$brand->id()->toString() => $this->optionIdOf($brand, 'Brand 37')])->published()->create();

        $sql = $this->budgetOf($listing);

        $labelQueries = array_values(array_filter($sql, static fn (string $q): bool => 1 === preg_match('/FROM catalog_attribute_option\s+WHERE id IN/i', $q)));
        self::assertCount(1, $labelQueries, "Queries:\n".implode("\n", $sql));
        self::assertSame(1, substr_count($labelQueries[0], '?'), 'One stored option id, one placeholder: '.$labelQueries[0]);
        self::assertSame([], array_values(array_filter($sql, static fn (string $q): bool => 1 === preg_match('/FROM catalog_attribute_option\s+WHERE attribute_id/i', $q))), 'Something loaded an attribute\'s whole option list.');
        self::assertSame([['Wide brand', 'Brand 37']], $this->details($this->client->getCrawler()));
    }

    // ---------------------------------------------------------------- seller-contact-handles AC-13 … AC-18

    private function storeContacts(User $seller, string $phone, bool $showPhone, string $telegram, bool $showTelegram): void
    {
        $handler = self::getContainer()->get(ChangeSellerContactsHandler::class);
        self::assertInstanceOf(ChangeSellerContactsHandler::class, $handler);
        $handler(new ChangeSellerContacts($seller->id()->toString(), $phone, $showPhone, $telegram, $showTelegram));
    }

    /**
     * Ann saves her profile through the real page, signed in as her.
     *
     * @param array<string, string> $fields
     *
     * @return list<string> every SQL statement of the POST
     */
    private function saveProfileThroughThePage(array $fields): array
    {
        $page = $this->client->request('GET', '/profile');
        $token = (string) $page->filter('input[name="form[_token]"]')->attr('value');

        $pdo = $this->db->getNativeConnection();
        self::assertInstanceOf(\PDO::class, $pdo);
        QueryRecordingStatement::install($pdo);
        try {
            $this->client->request('POST', '/profile', ['form' => $fields + ['_token' => $token]]);
        } finally {
            $sql = QueryRecordingStatement::uninstall($pdo);
        }
        self::assertResponseStatusCodeSame(303);

        return $sql;
    }

    public function testAnAnonymousVisitorSeesEachShownHandleAsALinkInTheContactSection(): void
    {
        $listing = $this->publishedD();
        $this->storeContacts($this->ann, '+46 70 123 45 67', true, '@BassMax', true);

        $page = $this->client->request('GET', $this->url($listing));

        self::assertResponseStatusCodeSame(200);
        $section = $page->filter('section.listing-contact');
        self::assertCount(1, $section);
        $phone = $section->filter('a[href="tel:+46701234567"]');
        self::assertCount(1, $phone);
        self::assertSame('+46701234567', trim($phone->text()));
        $telegram = $section->filter('a[href="https://t.me/BassMax"]');
        self::assertCount(1, $telegram);
        self::assertSame('@BassMax', trim($telegram->text()));
        self::assertSame('nofollow noopener', $telegram->attr('rel'));
        self::assertSame('Contact details are provided by the seller; muzbar does not verify them.', trim($section->filter('p.listing-contact-note')->text()));
        self::assertStringNotContainsString("hasn't shared", $section->text());
    }

    public function testAStoredButUnshownPhoneIsNowhereInThePageWhileTheShownTelegramIs(): void
    {
        $listing = $this->publishedD();
        $this->storeContacts($this->ann, '+46 70 123 45 67', false, 'BassMax', true);

        $this->client->request('GET', $this->url($listing));
        $html = (string) $this->client->getResponse()->getContent();

        self::assertResponseStatusCodeSame(200);
        self::assertStringContainsString('href="https://t.me/BassMax"', $html);
        foreach (['+46701234567', '46701234567', '701234567', 'tel:'] as $phone) {
            self::assertStringNotContainsString($phone, $html);
        }
    }

    public function testAStoredButUnshownTelegramIsNowhereInThePageWhileTheShownPhoneIs(): void
    {
        $listing = $this->publishedD();
        $this->storeContacts($this->ann, '+46 70 123 45 67', true, 'BassMax', false);

        $this->client->request('GET', $this->url($listing));
        $html = (string) $this->client->getResponse()->getContent();

        self::assertStringContainsString('href="tel:+46701234567"', $html);
        self::assertStringNotContainsString('BassMax', $html);
        self::assertStringNotContainsString('t.me', $html);
    }

    /**
     * ADR-0029 amends ADR-0021 d.10: `seller_id` occurs only in `p.seller_id = l.seller_id`, and the
     * select list names the two handle columns only through their two exact CASE expressions.
     */
    public function testTheStatementsNameSellerIdOnlyInTheJoinPredicateAndTheHandlesOnlyThroughTheirCaseExpressions(): void
    {
        $listing = $this->publishedD();
        $this->storeContacts($this->ann, '+46 70 123 45 67', false, 'BassMax', true);

        $anonymous = $this->recordedGet($this->url($listing));
        self::assertResponseStatusCodeSame(200);
        $this->signInAs('ann@example.com');
        $asSeller = $this->recordedGet($this->url($listing));
        self::assertResponseStatusCodeSame(200);

        foreach ([$anonymous, $asSeller] as $statements) {
            $withPredicate = array_values(array_filter($statements, static fn (string $q): bool => str_contains($q, 'p.seller_id = l.seller_id')));
            self::assertCount(1, $withPredicate, 'Exactly one statement joins on the seller.');
            foreach ($statements as $query) {
                if (str_contains($query, 'listing_')) {
                    self::assertStringNotContainsString('seller_id', str_replace('p.seller_id = l.seller_id', '', $query));
                }
            }

            $listingStatement = preg_replace('/\s+/', ' ', $withPredicate[0]) ?? '';
            $selectList = substr($listingStatement, 7, (int) strpos($listingStatement, ' FROM listing_listing l ') - 7);
            self::assertStringStartsWith('SELECT l.id,', $listingStatement);
            self::assertStringContainsString('CASE WHEN p.phone_shown THEN p.phone END', $selectList);
            self::assertStringContainsString('CASE WHEN p.telegram_shown THEN p.telegram END', $selectList);
            $remainder = str_replace(['CASE WHEN p.phone_shown THEN p.phone END AS phone', 'CASE WHEN p.telegram_shown THEN p.telegram END AS telegram'], '', $selectList);
            self::assertStringNotContainsString('phone', $remainder, 'A handle column is selected outside its CASE: '.$selectList);
            self::assertStringNotContainsString('telegram', $remainder, 'A handle column is selected outside its CASE: '.$selectList);
            self::assertStringNotContainsString('seller_id', $selectList);
        }
    }

    public function testUntickingAChannelOrClearingItRemovesItFromTheNextViewAndTheSaveTouchesNoListing(): void
    {
        $listing = $this->publishedD();
        $this->storeContacts($this->ann, '+46 70 123 45 67', true, 'BassMax', true);
        $this->signInAs('ann@example.com');
        $this->client->request('GET', $this->url($listing));
        self::assertStringContainsString('tel:+46701234567', (string) $this->client->getResponse()->getContent());

        $untick = $this->saveProfileThroughThePage(['phone' => '+46 70 123 45 67', 'telegram' => 'BassMax', 'show_telegram' => '1']);

        $page = $this->client->request('GET', $this->url($listing));
        self::assertStringNotContainsString('46701234567', (string) $this->client->getResponse()->getContent());
        self::assertCount(1, $page->filter('a[href="https://t.me/BassMax"]'));
        self::assertNotSame([], $untick);
        self::assertSame([], array_values(array_filter($untick, static fn (string $q): bool => str_contains($q, 'listing_listing'))), "The save touched listing_listing:\n".implode("\n", $untick));

        $clear = $this->saveProfileThroughThePage(['phone' => '+46 70 123 45 67', 'telegram' => '']);

        $page = $this->client->request('GET', $this->url($listing));
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('BassMax', $html);
        self::assertStringNotContainsString('46701234567', $html);
        self::assertStringContainsString("The seller hasn't shared a way to contact them yet.", $page->filter('section.listing-contact')->text());
        self::assertCount(0, $page->filter('ul.listing-contact-channels'));
        self::assertSame([], array_values(array_filter($clear, static fn (string $q): bool => str_contains($q, 'listing_listing'))));
    }

    public function testAPublishedListingWhoseSellerHasNoProfileRowIsStillA200WithTheNothingSharedSentence(): void
    {
        $listing = $this->publishedD();
        self::assertSame(0, $this->db->fetchOne('SELECT count(*) FROM listing_seller_profile'));

        $page = $this->client->request('GET', $this->url($listing));

        self::assertResponseStatusCodeSame(200);
        self::assertSame("The seller hasn't shared a way to contact them yet.", trim($page->filter('section.listing-contact p')->first()->text()));
        self::assertCount(0, $page->filter('ul.listing-contact-channels'));
    }

    public function testAListingWithNothingShownSaysSoEvenThoughHandlesAreStored(): void
    {
        $listing = $this->publishedD();
        $this->storeContacts($this->ann, '+46 70 123 45 67', false, 'BassMax', false);

        $page = $this->client->request('GET', $this->url($listing));

        self::assertResponseStatusCodeSame(200);
        self::assertStringContainsString("The seller hasn't shared a way to contact them yet.", $page->filter('section.listing-contact')->text());
    }

    public function testTheHandlesRideTheListingStatementAndAddNoStatement(): void
    {
        $lonely = CategoryFactory::createOne();
        $bare = ListingFactory::new()->soldBy($this->ann)->inCategory($lonely)->published()->create();
        $this->storeContacts($this->ann, '+46 70 123 45 67', true, 'BassMax', true);

        $withoutValues = $this->recordedGet($this->url($bare));
        self::assertResponseStatusCodeSame(200);
        self::assertCount(3, $withoutValues, "Queries:\n".implode("\n", $withoutValues));
        self::assertStringContainsString('tel:+46701234567', (string) $this->client->getResponse()->getContent());

        $withValues = $this->budgetOf($this->publishedD(), 6);
        self::assertStringContainsString('t.me/BassMax', (string) $this->client->getResponse()->getContent());

        foreach ([$withoutValues, $withValues] as $statements) {
            $profileStatements = array_values(array_filter($statements, static fn (string $q): bool => str_contains($q, 'listing_seller_profile')));
            self::assertCount(1, $profileStatements, "Queries:\n".implode("\n", $statements));
            self::assertStringContainsString('listing_listing', $profileStatements[0], 'The handles must ride the listing statement.');
        }
    }

    // ---------------------------------------------------------------- AC-25

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private function everything(): array
    {
        $snapshot = [];
        foreach ($this->db->fetchFirstColumn("SELECT tablename FROM pg_tables WHERE schemaname = 'public' ORDER BY tablename") as $table) {
            self::assertIsString($table);
            $snapshot[$table] = $this->db->fetchAllAssociative(\sprintf('SELECT * FROM "%s" ORDER BY 1', $table));
        }
        self::assertNotSame([], $snapshot['listing_attribute_value'], 'The snapshot holds no values, so it proves little.');

        return $snapshot;
    }

    public function testThePublicPageYourListingsAndTheEditPageChangeNoTableOnGet(): void
    {
        $listing = $this->publishedD();
        $this->signInAs('ann@example.com');
        $before = $this->everything();

        foreach ([$this->url($listing), '/sell/drafts', '/sell/drafts/'.$listing->id()->toString().'/edit'] as $path) {
            $this->client->request('GET', $path);
            self::assertResponseStatusCodeSame(200, $path);
        }

        self::assertSame($before, $this->everything());
    }

    // ---------------------------------------------------------------- AC-12 (HTTP half)

    public function testAnAdminTighteningTheSchemaDoesNotUnpublishAndTheListingStillShowsItsStoredValues(): void
    {
        $listing = $this->publishedD();
        $before = $this->client->request('GET', $this->url($listing))->filter('article.listing')->outerHtml();

        ($this->service(EditAttributeHandler::class))(new EditAttribute($this->hasCase->id()->toString(), 'Has case', 'has-case', true));
        ($this->service(DefineAttributeHandler::class))(new DefineAttribute($this->instruments->id()->toString(), 'text', 'Colour', 'colour', true));
        ($this->service(EditAttributeHandler::class))(new EditAttribute($this->strings->id()->toString(), 'Strings', 'strings', false, 'pcs', 7, 12));

        $after = $this->client->request('GET', $this->url($listing));

        self::assertResponseStatusCodeSame(200);
        self::assertSame($before, $after->filter('article.listing')->outerHtml(), 'Never retroactive: the page shows what was stored, 6 pcs included.');
    }

    // ---------------------------------------------------------------- listing-schema-drift AC-21

    /**
     * @return list<string> the labels of the Details list
     */
    private function detailLabels(Listing $listing): array
    {
        $page = $this->client->request('GET', $this->url($listing));
        self::assertResponseStatusCodeSame(200);

        return array_map(static fn (array $pair): string => $pair[0], $this->details($page));
    }

    private function moveElectricUnder(Category $parent): void
    {
        ($this->service(EditCategoryHandler::class))(new EditCategory($this->electric->id()->toString(), $this->electric->name()->toString(), $this->electric->slug()->toString(), $parent->id()->toString()));
    }

    public function testWithBrandArchivedThePageHidesBrandAndRestoreBringsItBack(): void
    {
        $listing = $this->publishedD();

        ($this->service(ArchiveAttributeHandler::class))(new ArchiveAttribute($this->brand->id()->toString()));

        self::assertSame(['Condition', 'Has case', 'Serial', 'Strings'], $this->detailLabels($listing));

        ($this->service(RestoreAttributeHandler::class))(new RestoreAttribute($this->brand->id()->toString()));

        $page = $this->client->request('GET', $this->url($listing));
        self::assertContains(['Brand', 'Fender'], $this->details($page));
    }

    public function testWithOnlyFenderArchivedThePageStillShowsBrandFenderAsStored(): void
    {
        $listing = $this->publishedD();

        ($this->service(ArchiveAttributeOptionHandler::class))(new ArchiveAttributeOption($this->brand->id()->toString(), $this->optionIdOf($this->brand, 'Fender')));

        $page = $this->client->request('GET', $this->url($listing));
        self::assertResponseStatusCodeSame(200);
        self::assertSame(
            [['Condition', 'Used'], ['Brand', 'Fender'], ['Has case', 'Yes'], ['Serial', 'SN-1'], ['Strings', '6 pcs']],
            $this->details($page),
            'A stale value is shown as stored (Q5): the option was archived, not the attribute.',
        );
    }

    public function testAfterElectricMovesUnderAnotherRootConditionAndBrandAreHiddenAndMovingBackShowsThem(): void
    {
        $listing = $this->publishedD();
        $vintage = CategoryFactory::createOne();

        $this->moveElectricUnder($vintage);

        self::assertSame(['Has case', 'Serial', 'Strings'], $this->detailLabels($listing));

        $this->moveElectricUnder($this->guitars);

        self::assertSame(['Condition', 'Brand', 'Has case', 'Serial', 'Strings'], $this->detailLabels($listing));
    }

    public function testThePageKeepsItsFiveQueryBudgetWithAnArchivedAttributeAnArchivedOptionAndAMove(): void
    {
        $listing = $this->publishedD();
        ($this->service(ArchiveAttributeHandler::class))(new ArchiveAttribute($this->serial->id()->toString()));
        ($this->service(ArchiveAttributeOptionHandler::class))(new ArchiveAttributeOption($this->brand->id()->toString(), $this->optionIdOf($this->brand, 'Fender')));
        $this->moveElectricUnder(CategoryFactory::createOne());

        $sql = $this->budgetOf($listing);

        self::assertGreaterThanOrEqual(4, \count($sql), 'Control: the page really read its data.');
    }

    public function testTheThreePagesChangeNoTableOnGetOverArchivedAndMovedData(): void
    {
        $listing = $this->publishedD();
        ($this->service(ArchiveAttributeHandler::class))(new ArchiveAttribute($this->brand->id()->toString()));
        ($this->service(ArchiveAttributeOptionHandler::class))(new ArchiveAttributeOption($this->condition->id()->toString(), $this->optionIdOf($this->condition, 'New')));
        $this->moveElectricUnder(CategoryFactory::createOne());
        $this->signInAs('ann@example.com');
        $before = $this->everything();

        foreach ([$this->url($listing), '/sell/drafts', '/sell/drafts/'.$listing->id()->toString().'/edit'] as $path) {
            $this->client->request('GET', $path);
            self::assertResponseStatusCodeSame(200, $path);
        }

        self::assertSame($before, $this->everything());
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function service(string $class): object
    {
        $service = self::getContainer()->get($class);
        self::assertInstanceOf($class, $service);

        return $service;
    }
}
