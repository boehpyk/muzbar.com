<?php

declare(strict_types=1);

namespace App\Tests\Integration\Search;

use App\Domain\Catalog\Entity\Category;
use App\Domain\Listing\ValueObject\Currency;
use App\Domain\Search\Port\SearchPort;
use App\Domain\Search\ValueObject\CategoryId;
use App\Domain\Search\ValueObject\FacetedQuery;
use App\Domain\Search\ValueObject\FilterRequest;
use App\Domain\Search\ValueObject\ListingHit;
use App\Domain\Search\ValueObject\TextMatch;
use App\Tests\Factory\ListingFactory;
use App\Tests\Factory\UserFactory;
use App\Tests\Fixture\MovableClock;
use App\Tests\Fixture\QueryRecordingStatement;
use App\Tests\Support\BuildsTheTextFixture;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * search-alert-match AC-1 and AC-2 (S-20): one listing against one query, through `SearchPort::hit()`.
 * Real database, DAMA. Over the text fixture (T1 … Tw — see `BuildsTheTextFixture`) plus **X**: a
 * published Electric listing, Fender, Strings 6, Has case = yes, EUR 300.00, titled "Zeta Telecaster",
 * so every selection has a row that satisfies it and one that does not.
 */
final class SearchHitTest extends KernelTestCase
{
    use BuildsTheTextFixture;

    private Connection $db;
    private MovableClock $clock;
    private SearchPort $search;
    private string $listingX;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->clock = MovableClock::install(self::getContainer());
        $db = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $db);
        $this->db = $db;
        $search = self::getContainer()->get(SearchPort::class);
        self::assertInstanceOf(SearchPort::class, $search);
        $this->search = $search;

        $this->buildTheTextFixture();
        $this->listingX = $this->textListing(
            UserFactory::createOne(),
            $this->electric,
            $this->electricTextValues('Fender') + [$this->strings->id()->toString() => '6', $this->hasCase->id()->toString() => 'yes'],
            'Zeta Telecaster',
            '',
            Currency::EUR,
        )->pricedAt('300.00')->published(ListingFactory::yesterdayAt('11:00:00'))->create()->id()->toString();
    }

    // ---------------------------------------------------------------- helpers

    /**
     * @param array<string, list<string>>                          $filters
     * @param array<string, array{min: string, max: string}>       $ranges
     * @param array{currency: ?string, min: ?string, max: ?string} $price
     * @param array{lat?: string, lng?: string, km?: string}       $near
     */
    private function query(?Category $category = null, array $filters = [], array $ranges = [], ?array $price = null, ?string $text = null, array $near = []): FacetedQuery
    {
        $categoryId = null === $category ? null : CategoryId::fromString($category->id()->toString());
        $request = FilterRequest::parse($filters, $ranges, $price ?? ['currency' => null, 'min' => null, 'max' => null], $text, $near);
        $schema = $this->search->facetSchemaFor($categoryId, $request);
        self::assertNotNull($schema, 'The fixture category must resolve.');

        return FacetedQuery::resolve($categoryId, $request, $schema, 1);
    }

    private function isHit(FacetedQuery $query, string $listingId): bool
    {
        return null !== $this->search->hit($query, $listingId);
    }

    private function expiresAt(string $listingId): \DateTimeImmutable
    {
        $at = $this->db->fetchOne('SELECT expires_at FROM listing_listing WHERE id = ?', [$listingId]);
        self::assertIsString($at);

        return new \DateTimeImmutable($at);
    }

    // ---------------------------------------------------------------- AC-1: the hit

    public function testAMatchingPublishedListingIsAHitCarryingWhatAResultsPageShowsForIt(): void
    {
        $query = $this->query($this->electric);

        $hit = $this->search->hit($query, $this->listingX);

        self::assertInstanceOf(ListingHit::class, $hit);
        self::assertSame('Zeta Telecaster', $hit->title());
        self::assertSame('300.00', $hit->price());
        self::assertSame('EUR', $hit->currency());
        $onThePage = array_values(array_filter($this->search->search($query)->hits(), fn (ListingHit $h): bool => $h->id() === $this->listingX));
        self::assertCount(1, $onThePage);
        self::assertEquals($onThePage[0], $hit, 'hit() must show exactly what search() shows for the listing.');
    }

    public function testAListingOfAnotherIdIsNotThatListingsHit(): void
    {
        self::assertSame($this->listing['T1'], $this->search->hit($this->query($this->electric), $this->listing['T1'])?->id());
        self::assertNull($this->search->hit($this->query($this->electric), '018f5b2a-0000-7000-8000-00000000dead'));
    }

    public function testADraftIsNotAHit(): void
    {
        self::assertFalse($this->isHit($this->query($this->electric), $this->listing['Td']));
    }

    public function testAWithdrawnListingIsNotAHit(): void
    {
        self::assertFalse($this->isHit($this->query($this->electric), $this->listing['Tw']));
    }

    /** admin-moderation AC-20: a taken-down listing matches neither an alert nor a results page. */
    public function testATakenDownListingIsNotAHitNorAResult(): void
    {
        self::assertTrue($this->isHit($this->query($this->electric), $this->listingX), 'Control: a hit while published.');
        $this->db->executeStatement("UPDATE listing_listing SET status = 'taken_down' WHERE id = ?", [$this->listingX]);

        self::assertFalse($this->isHit($this->query($this->electric), $this->listingX));
        self::assertSame([], array_values(array_filter($this->search->search($this->query($this->electric))->hits(), fn (ListingHit $h): bool => $h->id() === $this->listingX)));
    }

    public function testAListingIsAHitAtItsExpirySecondAndNotOneSecondAfter(): void
    {
        $query = $this->query($this->electric);
        $expiresAt = $this->expiresAt($this->listingX);

        $this->clock->at($expiresAt);
        self::assertTrue($this->isHit($query, $this->listingX), 'Live AT the expiry second (S-19).');

        $this->clock->at($expiresAt->modify('+1 second'));
        self::assertFalse($this->isHit($query, $this->listingX), 'One second past expiry it is not live.');
    }

    public function testAListingWhoseExpiryIsOneSecondBeforeNowIsNotAHit(): void
    {
        $now = $this->clock->now();
        $this->db->executeStatement('UPDATE listing_listing SET expires_at = ? WHERE id = ?', [$now->modify('-1 second')->format('Y-m-d H:i:sP'), $this->listingX]);
        $this->clock->at($now);

        self::assertFalse($this->isHit($this->query($this->electric), $this->listingX));
    }

    public function testAListingOutsideTheCategorySubtreeIsNotAHit(): void
    {
        self::assertFalse($this->isHit($this->query($this->electric), $this->listing['T3']), 'T3 is on Bass.');
    }

    public function testAListingInADescendantOfTheCategoryIsAHit(): void
    {
        self::assertTrue($this->isHit($this->query($this->guitars), $this->listingX), 'X is on Electric, under Guitars.');
        self::assertTrue($this->isHit($this->query($this->instruments), $this->listing['T3']));
    }

    public function testAChoiceSelectionDecidesByTheListingsOption(): void
    {
        $brand = $this->brand->id()->toString();

        self::assertTrue($this->isHit($this->query($this->electric, [$brand => [$this->optionIdOf($this->brand, 'Fender')]]), $this->listingX));
        self::assertFalse($this->isHit($this->query($this->electric, [$brand => [$this->optionIdOf($this->brand, 'Gibson')]]), $this->listingX));
    }

    public function testABooleanSelectionDecidesByTheListingsValue(): void
    {
        $hasCase = $this->hasCase->id()->toString();

        self::assertTrue($this->isHit($this->query($this->electric, [$hasCase => ['yes']]), $this->listingX));
        self::assertFalse($this->isHit($this->query($this->electric, [$hasCase => ['no']]), $this->listingX));
    }

    public function testARangeBoundDecidesByTheListingsNumber(): void
    {
        $strings = $this->strings->id()->toString();

        self::assertTrue($this->isHit($this->query($this->electric, [], [$strings => ['min' => '5', 'max' => '7']]), $this->listingX));
        self::assertFalse($this->isHit($this->query($this->electric, [], [$strings => ['min' => '7', 'max' => '9']]), $this->listingX));
        self::assertFalse($this->isHit($this->query($this->electric, [], [$strings => ['min' => '4', 'max' => '5']]), $this->listingX));
    }

    public function testThePriceCurrencyAndBoundsDecideByTheListingsPrice(): void
    {
        $in = static fn (string $currency, ?string $min, ?string $max): array => ['currency' => $currency, 'min' => $min, 'max' => $max];

        self::assertTrue($this->isHit($this->query($this->electric, price: $in('EUR', '200', '400')), $this->listingX));
        self::assertFalse($this->isHit($this->query($this->electric, price: $in('USD', null, null)), $this->listingX), 'Another currency.');
        self::assertFalse($this->isHit($this->query($this->electric, price: $in('EUR', null, '299')), $this->listingX), 'Above the max.');
        self::assertFalse($this->isHit($this->query($this->electric, price: $in('EUR', '301', null)), $this->listingX), 'Below the min.');
    }

    public function testTheNearFilterDecidesByTheListingsStoredArea(): void
    {
        $located = $this->textListing(UserFactory::createOne(), $this->electric, $this->electricTextValues('Fender'), 'Located Telecaster', '', Currency::EUR)
            ->locatedAt('59.35', '18.05')->published(ListingFactory::yesterdayAt('11:30:00'))->create()->id()->toString();

        self::assertTrue($this->isHit($this->query($this->electric, near: ['lat' => '59.50', 'lng' => '18.05', 'km' => '25']), $located), '≈ 16.7 km');
        self::assertFalse($this->isHit($this->query($this->electric, near: ['lat' => '59.60', 'lng' => '18.05', 'km' => '25']), $located), '≈ 27.8 km');
        self::assertFalse($this->isHit($this->query($this->electric, near: ['lat' => '0', 'lng' => '0', 'km' => '250']), $this->listingX), 'No location is never near.');
    }

    public function testAnExactTextMatchIsAHit(): void
    {
        self::assertTrue($this->isHit($this->query($this->electric, text: 'zeta telecaster'), $this->listingX));
        self::assertTrue($this->isHit($this->query($this->electric, text: 'zeta tele'), $this->listingX), 'The last term is a prefix.');
    }

    public function testATextThatMatchesOnlyByTrigramIsNotAHitEvenThoughSearchWouldAnswerItBySimilarity(): void
    {
        $query = $this->query($this->electric, text: 'Telecastr Zeta');

        $page = $this->search->search($query);
        self::assertSame(TextMatch::Similar, $page->textMatch(), 'Precondition: the page falls back to the similar match for this typo.');
        self::assertContains($this->listingX, array_map(static fn (ListingHit $h): string => $h->id(), $page->hits()), 'Precondition: the page shows X by similarity.');

        self::assertNull($this->search->hit($query, $this->listingX), 'S-20: for one listing there is no fuzzy fallback.');
    }

    public function testEveryPredicateTogetherStillHits(): void
    {
        $query = $this->query(
            $this->guitars,
            [$this->brand->id()->toString() => [$this->optionIdOf($this->brand, 'Fender')], $this->hasCase->id()->toString() => ['yes']],
            [$this->strings->id()->toString() => ['min' => '6', 'max' => '6']],
            ['currency' => 'EUR', 'min' => '300', 'max' => '300'],
            'telecaster',
        );

        self::assertTrue($this->isHit($query, $this->listingX));
    }

    public function testHitIsOneStatementAndReadsTheClockOnce(): void
    {
        $query = $this->query($this->electric, [$this->brand->id()->toString() => [$this->optionIdOf($this->brand, 'Fender')]], [], ['currency' => 'EUR', 'min' => null, 'max' => '999'], 'zeta');
        $pdo = $this->db->getNativeConnection();
        self::assertInstanceOf(\PDO::class, $pdo);
        $this->clock->resetReads();

        QueryRecordingStatement::install($pdo);
        try {
            $hit = $this->search->hit($query, $this->listingX);
        } finally {
            $statements = QueryRecordingStatement::uninstall($pdo);
        }

        self::assertNotNull($hit);
        self::assertCount(1, $statements);
        self::assertSame(1, $this->clock->reads());
    }

    // ---------------------------------------------------------------- AC-2: no second WHERE

    private static function postgresSearchWithoutComments(): string
    {
        $source = (string) file_get_contents(\dirname(__DIR__, 3).'/src/Infrastructure/Search/Persistence/Doctrine/PostgresSearch.php');
        $code = '';
        foreach (token_get_all($source) as $token) {
            $code .= \is_array($token) ? (\in_array($token[0], [\T_COMMENT, \T_DOC_COMMENT], true) ? '' : $token[1]) : $token;
        }

        return $code;
    }

    public function testTheLivePredicateAndTheStatusPredicateEachAppearExactlyOnceInPostgresSearch(): void
    {
        $code = self::postgresSearchWithoutComments();

        self::assertSame(1, substr_count($code, 'expires_at >= :now'), 'ADR-0031: the count of "live" does not grow.');
        self::assertSame(1, substr_count($code, "l.status = 'published'"));
    }

    public function testHitBuildsItsSqlFromMatchingPlusOneListingPredicate(): void
    {
        $code = self::postgresSearchWithoutComments();
        self::assertSame(1, preg_match('/public function hit\(.*?\n    \}\n/s', $code, $m));
        $hit = $m[0] ?? '';

        self::assertStringContainsString('$this->matching(', $hit);
        self::assertStringContainsString('TextMatch::Exact', $hit);
        self::assertStringNotContainsString('TextMatch::Similar', $hit);
        self::assertStringContainsString("' AND l.id = :listing'", $hit);
        self::assertSame(0, preg_match('/\b(WHERE|OR|status|expires_at|published)\b/i', $hit), 'hit() adds nothing but the id predicate to the fragment.');
        self::assertStringNotContainsString('seller_id', $hit);
    }
}
