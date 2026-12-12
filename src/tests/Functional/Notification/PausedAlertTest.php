<?php

declare(strict_types=1);

namespace App\Tests\Functional\Notification;

use App\Domain\Catalog\ValueObject\CategoryName;
use App\Domain\Catalog\ValueObject\CategorySlug;
use App\Domain\Notification\Entity\SearchAlert;
use App\Domain\Notification\Port\SearchAlertRepository;
use App\Domain\Notification\ValueObject\AlertCriteria;
use App\Domain\Notification\ValueObject\SearchAlertId;
use App\Domain\Notification\ValueObject\SubscriberId;
use App\Tests\Factory\AttributeFactory;
use App\Tests\Factory\CategoryFactory;
use App\Tests\Fixture\QueryRecordingStatement;
use App\Tests\Support\BuildsTheAlertFixture;
use App\Tests\Support\ClearsRateLimiters;
use App\Tests\Support\RegistersAUserWithKnownCredentials;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Uid\Uuid;

/**
 * search-alert-subscribe AC-21 (archived option -> paused, restore -> in force), AC-22 (other
 * causes, one definition) and AC-23 (derived, never stored). Every schema change goes through the
 * real Catalog handlers; the page read is Ann's `GET /alerts`.
 */
final class PausedAlertTest extends WebTestCase
{
    use BuildsTheAlertFixture;
    use ClearsRateLimiters;
    use RegistersAUserWithKnownCredentials;

    protected function setUp(): void
    {
        $this->buildTheAlertFixture();
    }

    protected function tearDown(): void
    {
        $this->clearRateLimiterPool();
        parent::tearDown();
    }

    // ---------------------------------------------------------------- helpers

    private function alertsPage(): Crawler
    {
        $this->signInAs($this->ann);
        $page = $this->client->request('GET', '/alerts');
        self::assertResponseStatusCodeSame(200);

        return $page;
    }

    /**
     * @return list<string> one entry per alert, newest first: the Paused sentence, or '' for an alert in force
     */
    private function markers(Crawler $page): array
    {
        return $page->filter('li.alert')->each(static fn (Crawler $li): string => $li->filter('p.alert-paused')->count() > 0 ? trim($li->filter('p.alert-paused')->text()) : '');
    }

    /**
     * @return array<string, mixed>
     */
    private function row(string $id): array
    {
        $row = $this->db->fetchAssociative('SELECT * FROM notification_search_alert WHERE id = ?', [$id]);
        self::assertIsArray($row);

        return $row;
    }

    /**
     * @param array<string, mixed> $query
     */
    private function holdThrough(array $query, \DateTimeImmutable $at): string
    {
        $this->clock->at($at);

        return $this->holdAlert($this->ann, $query);
    }

    // ---------------------------------------------------------------- AC-21

    public function testArchivingFendersMakesQ0PausedNamingFenderKeepsItsCancelButtonAndLeavesTheRowByteIdentical(): void
    {
        $id = $this->holdAlert($this->ann, $this->q0());
        $before = $this->row($id);
        self::assertSame([''], $this->markers($this->alertsPage()), 'In force before the archive.');

        $this->archiveOption($this->brand, 'Fender');

        $page = $this->alertsPage();
        self::assertSame(['Paused — ‘Fender’ is no longer offered'], $this->markers($page));
        self::assertCount(1, $page->filter('li.alert.alert--paused form.alert-cancel button'));
        self::assertSame($before, $this->row($id), 'An archive never rewrites an alert (criteria and criteria_key included).');
    }

    public function testAnAlertHoldingFenderAndSquierShowsTheSameReasonAndRestoringClearsBoth(): void
    {
        $q0 = $this->q0();
        $brand = $this->brand->id()->toString();
        $both = $q0;
        $both['f'] = [$brand => [$this->option($this->brand, 'Fender'), $this->option($this->brand, 'Squier')]];
        $this->holdThrough($q0, new \DateTimeImmutable('2026-12-03 10:00:00 UTC'));
        $this->holdThrough($both, new \DateTimeImmutable('2026-12-03 10:01:00 UTC'));
        $this->archiveOption($this->brand, 'Fender');

        self::assertSame(['Paused — ‘Fender’ is no longer offered', 'Paused — ‘Fender’ is no longer offered'], $this->markers($this->alertsPage()));

        $this->restoreOption($this->brand, 'Fender');

        self::assertSame(['', ''], $this->markers($this->alertsPage()));
    }

    // ---------------------------------------------------------------- AC-22

    public function testArchivingTheBrandAttributeNamesTheAttributeAndNoOption(): void
    {
        $this->holdAlert($this->ann, $this->q0());

        $this->archiveAttribute($this->brand);

        self::assertSame(['Paused — ‘Brand’ is no longer a filter here'], $this->markers($this->alertsPage()));
    }

    public function testMovingBassesUnderKeysPausesABodyWoodAlertAndMovingBackUnpausesIt(): void
    {
        $this->holdAlert($this->ann, ['category' => $this->basses->id()->toString(), 'f' => [$this->bodyWood->id()->toString() => [$this->option($this->bodyWood, 'Alder')]]]);
        self::assertSame([''], $this->markers($this->alertsPage()), 'Body wood is inherited from Guitars, so in force.');

        $this->move($this->basses, $this->keys);

        self::assertSame(['Paused — ‘Body wood’ is no longer a filter here'], $this->markers($this->alertsPage()));
        self::assertSame(0, $this->db->fetchOne('SELECT count(*) FROM catalog_attribute WHERE archived_at IS NOT NULL'), 'Nothing was archived: the lineage changed.');

        $this->move($this->basses, $this->guitars);

        self::assertSame([''], $this->markers($this->alertsPage()));
    }

    public function testDeletingAnEmptyCategoryAndItsAttributeReportsTheCategoryAlone(): void
    {
        $harps = CategoryFactory::createOne(['name' => CategoryName::fromString('Harps'), 'slug' => CategorySlug::fromString('harps')]);
        $pedals = AttributeFactory::new()->inCategory($harps)->coded('pedals')->labelled('Pedals')->choice(['Single', 'Double'])->create();
        $this->holdAlert($this->ann, ['category' => $harps->id()->toString(), 'f' => [$pedals->id()->toString() => [$this->option($pedals, 'Double')]]]);
        self::assertSame([''], $this->markers($this->alertsPage()));

        $this->deleteAttribute($pedals);
        $this->deleteCategory($harps);

        self::assertSame(['Paused — this category no longer exists'], $this->markers($this->alertsPage()));
    }

    public function testAHardDeletedUnusedOptionReadsAsAFilterThatNoLongerExistsNever500(): void
    {
        $this->holdAlert($this->ann, $this->q0());

        $this->removeOption($this->brand, 'Fender');

        $page = $this->alertsPage();
        self::assertSame(['Paused — a filter that no longer exists is no longer offered'], $this->markers($page));
        self::assertStringContainsString('Brand: a filter that no longer exists', trim($page->filter('p.alert-description')->text()));
    }

    public function testTwoDropsAreJoinedWithASemicolonInSearchOrder(): void
    {
        $repository = self::getContainer()->get(SearchAlertRepository::class);
        self::assertInstanceOf(SearchAlertRepository::class, $repository);
        $criteria = AlertCriteria::fromQuery(
            $this->basses->id()->toString(),
            [$this->brand->id()->toString() => [$this->option($this->brand, 'Fender')]],
            [],
            ['currency' => 'GBP'],
            null,
            [],
        );
        $repository->save(SearchAlert::subscribe(SearchAlertId::fromString(Uuid::v7()->toRfc4122()), SubscriberId::fromString($this->ann->id()->toString()), $criteria, 0, false, new \DateTimeImmutable('now', new \DateTimeZone('UTC'))));
        $this->archiveOption($this->brand, 'Fender');

        self::assertSame(['Paused — ‘Fender’ is no longer offered; prices in GBP are no longer searchable'], $this->markers($this->alertsPage()));
    }

    public function testAnAlertPostedInAnotherOrderAndCaseThanSearchReturnsItIsNotPaused(): void
    {
        $this->signInAs($this->ann);
        $page = $this->client->request('GET', '/browse?'.http_build_query($this->q0()));
        $token = $page->filter('form.search-alert-subscribe input[name="_token"]')->attr('value');
        self::assertNotNull($token);
        $brand = $this->brand->id()->toString();

        $this->client->request('POST', '/alerts', [
            '_token' => $token,
            'q' => 'jazz',
            'price' => ['max' => '800', 'currency' => 'EUR'],
            'r' => [strtoupper($this->strings->id()->toString()) => ['max' => '6', 'min' => '5']],
            'f' => [strtoupper($brand) => [strtoupper($this->option($this->brand, 'Squier')), strtoupper($this->option($this->brand, 'Fender'))]],
            'category' => strtoupper($this->basses->id()->toString()),
        ]);
        self::assertResponseStatusCodeSame(303);

        self::assertSame([''], $this->markers($this->alertsPage()));
    }

    // ---------------------------------------------------------------- search-near AC-21

    public function testAnAlertWithAForgedRadiusIsPausedNamingTheDistanceFilter(): void
    {
        $this->holdAlert($this->ann, ['q' => 'jazz', 'near' => ['lat' => '59.35', 'lng' => '18.05', 'km' => '7']]);
        $this->holdAlert($this->ann, ['q' => 'blues', 'near' => ['lat' => '59.35', 'lng' => '18.05', 'km' => '25']]);

        $page = $this->alertsPage();

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['', 'Paused — the distance filter can no longer be used'], $this->markers($page), 'Newest first: the honest alert is in force.');
    }

    public function testTheNoCategoryTextAlertIsInForceAndCostsNoSearchStatement(): void
    {
        $this->holdAlert($this->ann, ['q' => 'fuzz pedal']);
        $this->signInAs($this->ann);
        $pdo = $this->db->getNativeConnection();
        self::assertInstanceOf(\PDO::class, $pdo);

        QueryRecordingStatement::install($pdo);
        try {
            $page = $this->client->request('GET', '/alerts');
        } finally {
            $statements = array_values(array_filter(QueryRecordingStatement::uninstall($pdo), static fn (string $sql): bool => !str_contains($sql, 'identity_user')));
        }

        self::assertSame([''], $this->markers($page));
        foreach ($statements as $sql) {
            self::assertDoesNotMatchRegularExpression('/\b(listing_listing|listing_attribute_value|catalog_attribute|search_listing_text)\b/', $sql, 'A text-only alert needs no Search statement.');
        }
    }

    // ---------------------------------------------------------------- AC-23

    public function testAfterEveryCauseTheTableStillHasExactlyItsFiveColumnsAndTheListWritesNothing(): void
    {
        $this->holdAlert($this->ann, $this->q0());
        $this->archiveOption($this->brand, 'Fender');
        $this->archiveAttribute($this->strings);
        $this->move($this->basses, $this->keys);
        $this->alertsPage();

        $columns = $this->db->fetchFirstColumn("SELECT column_name FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'notification_search_alert' ORDER BY column_name");

        self::assertSame(['created_at', 'criteria', 'criteria_key', 'id', 'subscriber_id'], $columns);
    }

    public function testGetAlertsIssuesNoWriteStatement(): void
    {
        $this->holdAlert($this->ann, $this->q0());
        $this->archiveOption($this->brand, 'Fender');
        $this->signInAs($this->ann);
        $pdo = $this->db->getNativeConnection();
        self::assertInstanceOf(\PDO::class, $pdo);

        QueryRecordingStatement::install($pdo);
        try {
            $this->client->request('GET', '/alerts');
        } finally {
            $statements = QueryRecordingStatement::uninstall($pdo);
        }

        self::assertNotSame([], $statements, 'The recorder saw nothing, so "no write" would pass vacuously.');
        foreach ($statements as $sql) {
            self::assertDoesNotMatchRegularExpression('/^\s*(INSERT|UPDATE|DELETE|TRUNCATE)\b/i', $sql);
        }
    }

    public function testNoCatalogWriteDuringTheCausesNamesTheAlertTable(): void
    {
        $this->holdAlert($this->ann, $this->q0());
        $pdo = $this->db->getNativeConnection();
        self::assertInstanceOf(\PDO::class, $pdo);

        QueryRecordingStatement::install($pdo);
        try {
            $this->archiveOption($this->brand, 'Fender');
            $this->restoreOption($this->brand, 'Fender');
            $this->archiveAttribute($this->strings);
            $this->move($this->basses, $this->keys);
            $this->removeOption($this->brand, 'Fender');
        } finally {
            $statements = QueryRecordingStatement::uninstall($pdo);
        }

        $writes = array_values(array_filter($statements, static fn (string $sql): bool => 1 === preg_match('/^\s*(INSERT|UPDATE|DELETE)\b/i', $sql)));
        self::assertNotSame([], $writes, 'The Catalog handlers wrote nothing, so the check would be vacuous.');
        foreach ($writes as $sql) {
            self::assertStringNotContainsString('notification_search_alert', $sql);
        }
        self::assertSame(1, $this->alertCount(), 'No Catalog change deletes an alert.');
    }
}
