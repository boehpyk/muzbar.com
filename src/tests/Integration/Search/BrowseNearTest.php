<?php

declare(strict_types=1);

namespace App\Tests\Integration\Search;

use App\Application\Search\Handler\BrowseListingsHandler;
use App\Application\Search\Query\BrowseListings;
use App\Domain\Catalog\Entity\Category;
use App\Domain\Identity\Entity\User;
use App\Domain\Search\Port\SearchPort;
use App\Domain\Search\ValueObject\CategoryId;
use App\Domain\Search\ValueObject\Facet;
use App\Domain\Search\ValueObject\FacetedQuery;
use App\Domain\Search\ValueObject\FilterRequest;
use App\Domain\Search\ValueObject\ListingHit;
use App\Domain\Search\ValueObject\SearchResult;
use App\Tests\Factory\ListingFactory;
use App\Tests\Factory\UserFactory;
use App\Tests\Fixture\MovableClock;
use App\Tests\Fixture\QueryRecordingStatement;
use App\Tests\Support\BuildsTheValuesTree;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * search-near AC-5 … AC-9 (S-22) against `PostgresSearch`. Real database, DAMA. Fixture, all
 * published in Electric with Condition = Used:
 *
 * ```
 *   A  59.35, 18.05   Fender   the centre's own area
 *   B  59.50, 18.05   Gibson   ≈ 16.7 km N   (in at 25, out at 10)
 *   C  59.60, 18.05   Fender   ≈ 27.8 km N   (out at 25 — a doubled radius would take it)
 *   D  59.35, 18.45   Gibson   ≈ 22.7 km E   (in at 25 — dropping cos(lat) would push it out)
 *   E  59.35, 18.55   Fender   ≈ 28.4 km E   (out at 25)
 *   F  no location    Fender
 * ```
 */
final class BrowseNearTest extends KernelTestCase
{
    use BuildsTheValuesTree;

    private const array CENTRE_25 = ['lat' => '59.35', 'lng' => '18.05', 'km' => '25'];

    private Connection $db;
    private MovableClock $clock;

    /** @var array<string, string> label => listing id */
    private array $listing = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $this->clock = MovableClock::install(self::getContainer());
        $db = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $db);
        $this->db = $db;

        $this->buildTheValuesTree();
        $seller = UserFactory::createOne();
        $at = ['A' => [59.35, 18.05, 'Fender'], 'B' => [59.50, 18.05, 'Gibson'], 'C' => [59.60, 18.05, 'Fender'], 'D' => [59.35, 18.45, 'Gibson'], 'E' => [59.35, 18.55, 'Fender'], 'F' => [null, null, 'Fender']];
        $minute = 0;

        foreach ($at as $label => [$lat, $lng, $brand]) {
            $factory = $this->electricListing($seller, $brand)->titled("Listing {$label}")->published(ListingFactory::yesterdayAt(\sprintf('10:%02d:00', $minute++)));
            if (null !== $lat && null !== $lng) {
                $factory = $factory->locatedAt(\sprintf('%.2F', $lat), \sprintf('%.2F', $lng));
            }
            $this->listing[$label] = $factory->create()->id()->toString();
        }
    }

    private function electricListing(User $seller, string $brand): ListingFactory
    {
        return ListingFactory::new()->soldBy($seller)->inCategory($this->electric)->withValues([
            $this->condition->id()->toString() => $this->optionIdOf($this->condition, 'Used'),
            $this->brand->id()->toString() => $this->optionIdOf($this->brand, $brand),
        ])->pricedAt('100.00');
    }

    /**
     * @param array{lat?: string, lng?: string, km?: string}            $near
     * @param array<string, list<string>>                               $filters
     * @param array{currency: ?string, min: ?string, max: ?string}|null $price
     */
    private function browse(?Category $category, array $near, array $filters = [], ?array $price = null, ?string $text = null): SearchResult
    {
        $handler = self::getContainer()->get(BrowseListingsHandler::class);
        self::assertInstanceOf(BrowseListingsHandler::class, $handler);

        return $handler(new BrowseListings($category?->id()->toString(), $filters, [], $price ?? ['currency' => null, 'min' => null, 'max' => null], $text, $near, 1));
    }

    /**
     * @return list<string> the fixture labels hit, in label order
     */
    private function labels(SearchResult $result): array
    {
        $ids = array_map(static fn (ListingHit $h): string => $h->id(), $result->hits());
        $labels = array_keys(array_filter($this->listing, static fn (string $id): bool => \in_array($id, $ids, true)));
        sort($labels);

        return $labels;
    }

    /**
     * @return array<string, int>
     */
    private function buckets(SearchResult $result, string $label): array
    {
        $counts = [];
        foreach ($result->facets() as $facet) {
            if ($facet instanceof Facet && $label === $facet->attribute()->label()) {
                foreach ($facet->buckets() as $bucket) {
                    $counts[$bucket->label()] = $bucket->count();
                }
            }
        }

        return $counts;
    }

    /**
     * @param array{lat?: string, lng?: string, km?: string} $near
     */
    private function query(array $near): FacetedQuery
    {
        $search = self::getContainer()->get(SearchPort::class);
        self::assertInstanceOf(SearchPort::class, $search);
        $category = CategoryId::fromString($this->electric->id()->toString());
        $request = FilterRequest::parse([], [], ['currency' => null, 'min' => null, 'max' => null], null, $near);
        $schema = $search->facetSchemaFor($category, $request);
        self::assertNotNull($schema);

        return FacetedQuery::resolve($category, $request, $schema, 1);
    }

    // ---------------------------------------------------------------- AC-5

    public function testWithoutNearEverySixListingsMatch(): void
    {
        $result = $this->browse($this->electric, []);

        self::assertSame(['A', 'B', 'C', 'D', 'E', 'F'], $this->labels($result));
        self::assertSame(6, $result->total());
    }

    public function testWithin25KmIsTheHaversineDistanceBetweenTheAreas(): void
    {
        $result = $this->browse($this->electric, self::CENTRE_25);

        self::assertSame(['A', 'B', 'D'], $this->labels($result), 'C (27.8 km), E (28.4 km) and F (no location) are out.');
        self::assertSame(3, $result->total());
    }

    public function testWithin10KmIsOnlyTheCentresOwnArea(): void
    {
        // The bound is ≈ 6.2e-7: it reaches PostgreSQL in exponent notation, which must still parse as a double.
        self::assertSame(['A'], $this->labels($this->browse($this->electric, ['km' => '10'] + self::CENTRE_25)));
    }

    public function testThePreciseCentreIsSnappedBeforeItIsCompared(): void
    {
        self::assertSame(['A', 'B', 'D'], $this->labels($this->browse($this->electric, ['lat' => '59.334567', 'lng' => '18.071234', 'km' => '25'])));
    }

    // ---------------------------------------------------------------- AC-6, mutation (l)

    public function testTheAntimeridianNeedsNoSpecialCase(): void
    {
        $east = $this->electricListing(UserFactory::createOne(), 'Fender')->locatedAt('0.00', '-179.95')->published()->create()->id()->toString();

        $hits = array_map(static fn (ListingHit $h): string => $h->id(), $this->browse(null, ['lat' => '0.00', 'lng' => '179.95', 'km' => '25'])->hits());

        self::assertSame([$east], $hits, 'A listing ≈ 11.1 km away across the antimeridian is within 25 km.');
    }

    public function testAListingWithNoLocationIsNeverAtZeroZero(): void
    {
        self::assertSame([], $this->labels($this->browse(null, ['lat' => '0.00', 'lng' => '0.00', 'km' => '10'])));
    }

    // ---------------------------------------------------------------- AC-7

    public function testNearAppliesToTheTotalTheHitsAndEveryCount(): void
    {
        $fender = $this->optionIdOf($this->brand, 'Fender');
        $result = $this->browse($this->electric, self::CENTRE_25, [$this->brand->id()->toString() => [$fender]]);

        self::assertSame(['A'], $this->labels($result));
        self::assertSame(1, $result->total());
        self::assertSame(['Fender' => 1, 'Gibson' => 2], $this->buckets($result, 'Brand'), 'The selected facet\'s own (disjunctive) count applies near too.');
        self::assertSame(['Used' => 1], $this->buckets($result, 'Condition'), 'An unselected facet\'s count applies near.');
    }

    public function testHitAppliesNear(): void
    {
        $search = self::getContainer()->get(SearchPort::class);
        self::assertInstanceOf(SearchPort::class, $search);
        $query = $this->query(self::CENTRE_25);

        self::assertSame($this->listing['A'], $search->hit($query, $this->listing['A'])?->id());
        self::assertSame($this->listing['D'], $search->hit($query, $this->listing['D'])?->id());
        self::assertNull($search->hit($query, $this->listing['C']));
        self::assertNull($search->hit($query, $this->listing['F']));
    }

    // ---------------------------------------------------------------- AC-8

    public function testNearWorksWithNoCategoryWithTextAndPriceAndAddsNoStatement(): void
    {
        [$with, $hits] = $this->countedBrowse(self::CENTRE_25);
        [$without, $all] = $this->countedBrowse([]);

        self::assertSame(['A', 'B', 'D'], $hits);
        self::assertSame(['A', 'B', 'C', 'D', 'E', 'F'], $all);
        self::assertSame($without, $with, 'near adds a clause, never a statement');
    }

    /**
     * No category, with text and a price filter: the statement count and the labels hit.
     *
     * @param array{lat?: string, lng?: string, km?: string} $near
     *
     * @return array{int, list<string>}
     */
    private function countedBrowse(array $near): array
    {
        $pdo = $this->db->getNativeConnection();
        self::assertInstanceOf(\PDO::class, $pdo);

        QueryRecordingStatement::install($pdo);
        try {
            $result = $this->browse(null, $near, [], ['currency' => 'EUR', 'min' => '1', 'max' => '1000'], 'listing');
        } finally {
            $statements = QueryRecordingStatement::uninstall($pdo);
        }

        return [\count($statements), $this->labels($result)];
    }

    // ---------------------------------------------------------------- AC-9

    public function testAnExpiredListingInsideTheRadiusIsNotMatched(): void
    {
        $expiresAt = $this->clock->now()->modify('-1 second');
        $expired = $this->electricListing(UserFactory::createOne(), 'Fender')->locatedAt('59.35', '18.05')->published($expiresAt->modify('-30 days'))->create()->id()->toString();

        $ids = array_map(static fn (ListingHit $h): string => $h->id(), $this->browse($this->electric, self::CENTRE_25)->hits());

        self::assertNotContains($expired, $ids);
        $this->clock->at($expiresAt);
        self::assertContains($expired, array_map(static fn (ListingHit $h): string => $h->id(), $this->browse($this->electric, self::CENTRE_25)->hits()), 'Control: live at its expiry second.');
    }
}
