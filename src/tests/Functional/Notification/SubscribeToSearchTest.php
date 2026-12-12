<?php

declare(strict_types=1);

namespace App\Tests\Functional\Notification;

use App\Domain\Notification\Entity\SearchAlert;
use App\Domain\Notification\Exception\SearchAlertAlreadyExists;
use App\Domain\Notification\Port\SearchAlertRepository;
use App\Domain\Notification\ValueObject\AlertCriteria;
use App\Domain\Notification\ValueObject\SearchAlertId;
use App\Domain\Notification\ValueObject\SubscriberId;
use App\Tests\Support\BuildsTheAlertFixture;
use App\Tests\Support\ClearsRateLimiters;
use App\Tests\Support\RegistersAUserWithKnownCredentials;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Yaml\Yaml;

/**
 * search-alert-subscribe AC-10 (subscribe and the round trip), AC-12 (dedupe), AC-13 (cap), AC-14
 * (criteria refused), AC-15 (hostile shapes), AC-16 (CSRF), AC-17 (rate limit keyed by id) and AC-18
 * (anonymous) — through the real routes, the real handlers and the real database.
 */
final class SubscribeToSearchTest extends WebTestCase
{
    use BuildsTheAlertFixture;
    use ClearsRateLimiters;
    use RegistersAUserWithKnownCredentials;

    private const string SUBSCRIBED = 'We\'ll email you when a matching listing is published.';
    private const string ALREADY = 'You already have this alert.';
    private const string REFUSED = 'This search can\'t be saved as an alert.';
    private const string EXPIRED = 'Your session expired. Reload the page and try again.';
    private const string CAP = 'You have 20 search alerts. Cancel one to add another.';
    private const string TOO_MANY = 'You have created a lot of alerts in the last hour. Please try again later.';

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

    /** The subscribe form's own token, read from a signed-in 0-result page. */
    private function token(): string
    {
        $token = $this->browse($this->q0())->filter('form.search-alert-subscribe input[name="_token"]')->attr('value');
        self::assertNotNull($token);

        return $token;
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function post(array $fields, ?string $token = null): Crawler
    {
        return $this->client->request('POST', '/alerts', $fields + ['_token' => $token ?? $this->token()]);
    }

    private function error(Crawler $page): string
    {
        return trim($page->filter('p.error[role="alert"]')->text());
    }

    private function flash(Crawler $page): string
    {
        return trim($page->filter('p.flash.flash-success')->text());
    }

    private function remaining(string $userId): int
    {
        $factory = self::getContainer()->get('limiter.search_alert_subscribe');
        self::assertInstanceOf(RateLimiterFactoryInterface::class, $factory);

        return $factory->create($userId)->consume(0)->getRemainingTokens();
    }

    private function exhaust(string $userId): void
    {
        $factory = self::getContainer()->get('limiter.search_alert_subscribe');
        self::assertInstanceOf(RateLimiterFactoryInterface::class, $factory);
        $limiter = $factory->create($userId);
        $limiter->consume($limiter->consume(0)->getRemainingTokens());
        self::assertSame(0, $limiter->consume(0)->getRemainingTokens(), 'the bucket is empty');
    }

    /**
     * @return array<string, mixed>
     */
    private function onlyRow(): array
    {
        $rows = $this->db->fetchAllAssociative('SELECT * FROM notification_search_alert');
        self::assertCount(1, $rows);

        return $rows[0];
    }

    // ---------------------------------------------------------------- AC-10

    public function testAnnSubmittingTheSlotFormGets303ToAlertsWithTheSuccessFlash(): void
    {
        $this->signInAs($this->ann);
        $form = $this->browse($this->q0())->selectButton('Email me when a match is listed')->form();

        $this->client->submit($form);

        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects('/alerts');
        self::assertSame(self::SUBSCRIBED, $this->flash($this->client->followRedirect()));
    }

    public function testTheRowHoldsAnnsIdTheCanonicalQ0ItsKeyAndTheClock(): void
    {
        $this->signInAs($this->ann);
        $this->client->submit($this->browse($this->q0())->selectButton('Email me when a match is listed')->form());

        $row = $this->onlyRow();

        self::assertSame($this->ann->id()->toString(), $row['subscriber_id']);
        self::assertIsString($row['criteria']);
        self::assertEquals($this->q0(), json_decode($row['criteria'], true), 'The stored criteria are Q0, canonical (jsonb does not keep key order).');
        self::assertIsString($row['criteria_key']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/D', $row['criteria_key']);
        self::assertSame(AlertCriteria::fromQuery(...$this->q0Arguments())->key(), $row['criteria_key']);
        self::assertIsString($row['created_at']);
        self::assertEquals($this->clock->now(), new \DateTimeImmutable($row['created_at']));
    }

    public function testAlertsDescribesQ0WithNoPausedMarkerAndViewSearchReturnsToTheSamePage(): void
    {
        $this->signInAs($this->ann);
        $slotPage = $this->browse($this->q0());
        $this->client->submit($slotPage->selectButton('Email me when a match is listed')->form());

        $page = $this->client->followRedirect();

        self::assertCount(1, $page->filter('li.alert'));
        self::assertSame('Basses · Brand: Fender · Strings: 5–6 strings · Price: up to 800 EUR · “jazz”', trim($page->filter('li.alert p.alert-description')->text()));
        self::assertCount(0, $page->filter('.alert--paused'));
        self::assertCount(0, $page->filter('p.alert-paused'));
        $view = $page->filter('li.alert a.alert-view');
        self::assertSame('View search', trim($view->text()));
        self::assertSame(
            self::asSet($this->queryOf((string) $slotPage->filter('main.search-browse')->attr('data-search-url'))),
            self::asSet($this->queryOf((string) $view->attr('href'))),
        );
    }

    // ---------------------------------------------------------------- search-near AC-19

    public function testANearSearchIsSavedWithItsSnappedCentreAndDescribedInForce(): void
    {
        $this->signInAs($this->ann);
        $slotPage = $this->browse($this->q0() + ['near' => ['lat' => '59.334567', 'lng' => '18.071234', 'km' => '25']]);

        $this->client->submit($slotPage->selectButton('Email me when a match is listed')->form());

        $row = $this->onlyRow();
        self::assertIsString($row['criteria']);
        self::assertEquals($this->q0() + ['near' => ['lat' => '59.35', 'lng' => '18.05', 'km' => '25']], json_decode($row['criteria'], true));
        $page = $this->client->followRedirect();
        self::assertSame(
            'Basses · Brand: Fender · Strings: 5–6 strings · Price: up to 800 EUR · Within 25 km of 59.35, 18.05 · “jazz”',
            trim($page->filter('li.alert p.alert-description')->text()),
        );
        self::assertCount(0, $page->filter('p.alert-paused'), 'Born in force: Search keeps what the page showed.');
    }

    public function testAPostedSubscriberIdIsIgnored(): void
    {
        $this->signInAs($this->ann);

        $this->post($this->q0() + ['subscriber_id' => $this->bob->id()->toString(), 'subscriberId' => $this->bob->id()->toString()]);

        self::assertResponseStatusCodeSame(303);
        self::assertSame($this->ann->id()->toString(), $this->onlyRow()['subscriber_id']);
    }

    // ---------------------------------------------------------------- AC-12

    public function testPostingQ0AgainIs303WithTheAlreadyFlashAndStillOneRow(): void
    {
        $this->signInAs($this->ann);
        $this->post($this->q0());
        self::assertResponseStatusCodeSame(303);

        $this->post($this->q0());

        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects('/alerts');
        self::assertSame(self::ALREADY, $this->flash($this->client->followRedirect()));
        self::assertSame(1, $this->alertCount());
    }

    public function testQ0ReorderedUpperCasedAndRepeatedIsTheSameAlert(): void
    {
        $this->signInAs($this->ann);
        $this->post($this->q0());
        $brand = strtoupper($this->brand->id()->toString());
        $fender = $this->option($this->brand, 'Fender');

        $this->post([
            'q' => 'jazz',
            'price' => ['max' => '800', 'currency' => 'EUR'],
            'r' => [strtoupper($this->strings->id()->toString()) => ['max' => '6', 'min' => '5']],
            'f' => [$brand => [strtoupper($fender), $fender, $fender]],
            'category' => strtoupper($this->basses->id()->toString()),
        ]);

        self::assertResponseStatusCodeSame(303);
        self::assertSame(self::ALREADY, $this->flash($this->client->followRedirect()));
        self::assertSame(1, $this->alertCount());
    }

    public function testTwoAlertsWithEqualCriteriaSavedDirectlyThrowOnTheSecondAndTheConnectionSurvives(): void
    {
        $repository = self::getContainer()->get(SearchAlertRepository::class);
        self::assertInstanceOf(SearchAlertRepository::class, $repository);
        $ann = SubscriberId::fromString($this->ann->id()->toString());
        $criteria = AlertCriteria::fromQuery(...$this->q0Arguments());
        $make = static fn (): SearchAlert => SearchAlert::subscribe(SearchAlertId::fromString(Uuid::v7()->toRfc4122()), $ann, $criteria, 0, false, new \DateTimeImmutable('now', new \DateTimeZone('UTC')));

        $repository->save($make());
        try {
            $repository->save($make());
            self::fail('The unique index must refuse the second alert.');
        } catch (SearchAlertAlreadyExists) {
        }

        self::assertSame(1, $this->alertCount());
        self::assertSame(1, $this->db->fetchOne('SELECT 1'), 'The connection is still usable.');
    }

    public function testTheSameSearchByAnotherMemberIsNotADuplicate(): void
    {
        $this->signInAs($this->ann);
        $this->post($this->q0());
        $this->signInAs($this->bob);

        $this->post($this->q0());

        self::assertResponseStatusCodeSame(303);
        self::assertSame(self::SUBSCRIBED, $this->flash($this->client->followRedirect()));
        self::assertSame(2, $this->alertCount());
    }

    // ---------------------------------------------------------------- AC-13

    public function testAtTwentyAlertsANewSearchIs422WithTheCapMessageAndNoRow(): void
    {
        $this->signInAs($this->ann);
        $this->twentyAlerts();

        $page = $this->post($this->q0());

        self::assertResponseStatusCodeSame(422);
        self::assertSame(self::CAP, $this->error($page));
        self::assertSame(20, $this->alertCount());
    }

    public function testAtTwentyAlertsOneOfThemAgainIsTheDuplicateAnswerNotTheCapAnswer(): void
    {
        $this->signInAs($this->ann);
        $this->twentyAlerts();

        $this->post(['q' => 'jazz 1']);

        self::assertResponseStatusCodeSame(303);
        self::assertSame(self::ALREADY, $this->flash($this->client->followRedirect()));
        self::assertSame(20, $this->alertCount());
    }

    public function testAnotherMembersAlertsDoNotCountTowardsAnnsCap(): void
    {
        $this->signInAs($this->ann);
        for ($i = 1; $i <= 20; ++$i) {
            $this->holdAlert($this->bob, ['q' => 'bobs '.$i]);
        }

        $this->post($this->q0());

        self::assertResponseStatusCodeSame(303);
    }

    private function twentyAlerts(): void
    {
        for ($i = 1; $i <= 20; ++$i) {
            $this->holdAlert($this->ann, ['q' => 'jazz '.$i]);
        }
        self::assertSame(20, $this->alertCount($this->ann));
    }

    // ---------------------------------------------------------------- AC-14

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function badCriteria(): iterable
    {
        $uuid = '018f5b2a-0000-7000-8000-0000000000b1';

        yield 'a malformed attribute id' => [['f' => ['not-a-uuid' => ['x']]]];
        yield 'an inverted range' => [['r' => [$uuid => ['min' => '7', 'max' => '6']]]];
        yield 'a 101-character text' => [['q' => str_repeat('a', 101)]];
        yield 'a malformed category' => [['category' => 'nope']];
        yield 'a value that is not an option id' => [['f' => [$uuid => ['YES']]]];
        yield 'a price bound with no currency' => [['price' => ['max' => '5']]];
        yield 'only the token (empty criteria)' => [[]];
        yield 'a radius that is not digits' => [['q' => 'jazz', 'near' => ['lat' => '59.35', 'lng' => '18.05', 'km' => 'x']]];
        yield 'a near filter without a longitude' => [['q' => 'jazz', 'near' => ['lat' => '59.35', 'km' => '25']]];
    }

    /**
     * @param array<string, mixed> $fields
     */
    #[DataProvider('badCriteria')]
    public function testRefusedCriteriaAre422WithTheRefusalNoRowAndNoLimiterToken(array $fields): void
    {
        $this->signInAs($this->ann);
        $token = $this->token();
        self::assertSame(10, $this->remaining($this->ann->id()->toString()));

        $page = $this->post($fields, $token);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(self::REFUSED, $this->error($page));
        self::assertSame(0, $this->alertCount());
        self::assertSame(10, $this->remaining($this->ann->id()->toString()), 'A refused search costs no limiter token.');
    }

    // ---------------------------------------------------------------- AC-15

    /**
     * @return iterable<string, array{string, mixed}>
     */
    public static function hostileShapes(): iterable
    {
        yield 'f is a string' => ['f', 'x'];
        yield 'r is a string' => ['r', 'x'];
        yield 'price currency is an array' => ['price', ['currency' => ['EUR'], 'max' => '800']];
        yield 'q is an array' => ['q', ['x']];
        yield 'category is an array' => ['category', ['x']];
        yield 'near is a string' => ['near', 'x'];
        yield 'near lat is an array' => ['near', ['lat' => ['1'], 'lng' => '18.05', 'km' => '25']];
    }

    #[DataProvider('hostileShapes')]
    public function testAHostileShapeIs422LikeAnyRefusalNever400Or500(string $key, mixed $value): void
    {
        $this->signInAs($this->ann);
        $token = $this->token();

        $page = $this->post([$key => $value] + $this->q0(), $token);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(self::REFUSED, $this->error($page));
        self::assertSame(0, $this->alertCount());
        self::assertSame(10, $this->remaining($this->ann->id()->toString()));
    }

    // ---------------------------------------------------------------- AC-16

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function badTokens(): iterable
    {
        yield 'missing' => [[]];
        yield 'wrong' => [['_token' => 'not-the-token']];
        yield 'an array' => [['_token' => ['x']]];
        yield 'the cancel form\'s id for another alert' => [['_token' => 'search-alert-cancel-1']];
    }

    /**
     * @param array<string, mixed> $token
     */
    #[DataProvider('badTokens')]
    public function testAMissingOrWrongTokenIs422WithTheSessionExpiredSentenceNoRowAndNoLimiterToken(array $token): void
    {
        $this->signInAs($this->ann);
        $this->browse($this->q0()); // a session with a real token in it: only the posted value is wrong

        $page = $this->client->request('POST', '/alerts', $this->q0() + $token);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(self::EXPIRED, $this->error($page));
        self::assertSame(0, $this->alertCount());
        self::assertSame(10, $this->remaining($this->ann->id()->toString()));
    }

    public function testACancelTokenDoesNotSubscribe(): void
    {
        $this->signInAs($this->ann);
        $id = $this->holdAlert($this->ann, ['q' => 'other']);
        $alerts = $this->client->request('GET', '/alerts');
        $cancelToken = $alerts->filter('form.alert-cancel input[name="_token"]')->attr('value');
        self::assertNotNull($cancelToken);

        $page = $this->post($this->q0(), $cancelToken);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(self::EXPIRED, $this->error($page));
        self::assertSame(1, $this->alertCount(), 'Only the alert held before ('.$id.').');
    }

    // ---------------------------------------------------------------- AC-17

    public function testAnExhaustedBucketIs429WithTheMessageAndNoRow(): void
    {
        $this->signInAs($this->ann);
        $token = $this->token();
        $this->exhaust($this->ann->id()->toString());

        $page = $this->post($this->q0(), $token);

        self::assertResponseStatusCodeSame(429);
        self::assertSame(self::TOO_MANY, $this->error($page));
        self::assertSame(0, $this->alertCount());
    }

    public function testBobFromTheSameClientAddressIsNotAffectedByAnnsExhaustedBucket(): void
    {
        $this->exhaust($this->ann->id()->toString());
        $this->signInAs($this->bob);

        $this->post($this->q0());

        self::assertResponseStatusCodeSame(303);
        self::assertSame(1, $this->alertCount($this->bob));
    }

    public function testTenSubscribesFitAnHourAndTheEleventhDoesNot(): void
    {
        $this->signInAs($this->ann);
        $token = $this->token();

        for ($i = 1; $i <= 10; ++$i) {
            $this->post(['q' => 'search '.$i], $token);
            self::assertResponseStatusCodeSame(303, 'subscribe #'.$i);
        }
        $this->post(['q' => 'search 11'], $token);

        self::assertResponseStatusCodeSame(429);
        self::assertSame(10, $this->alertCount());
    }

    public function testTheLimiterIsTenPerHourOnASlidingWindowOnTheDefaultPool(): void
    {
        $config = Yaml::parseFile(\dirname(__DIR__, 3).'/config/packages/rate_limiter.yaml');
        self::assertIsArray($config);
        $framework = $config['framework'] ?? null;
        self::assertIsArray($framework);
        $limiters = $framework['rate_limiter'] ?? null;
        self::assertIsArray($limiters);
        $limiter = $limiters['search_alert_subscribe'] ?? null;

        self::assertIsArray($limiter);
        self::assertSame('sliding_window', $limiter['policy']);
        self::assertSame(10, $limiter['limit']);
        self::assertSame('1 hour', $limiter['interval']);
        self::assertArrayNotHasKey('cache_pool', $limiter);
    }

    // ---------------------------------------------------------------- AC-18

    public function testAnonymousGetsAreSentToLoginAndPostsToo(): void
    {
        $id = Uuid::v7()->toRfc4122();

        $this->client->request('GET', '/alerts');
        self::assertResponseRedirects('/login');

        $this->client->request('POST', '/alerts', $this->q0() + ['_token' => 'x']);
        self::assertResponseRedirects('/login');

        $this->client->request('POST', '/alerts/'.$id.'/cancel', ['_token' => 'x']);
        self::assertResponseRedirects('/login');

        self::assertSame(0, $this->alertCount());
    }

    public function testAnAnonymousCancelOfARealAlertDeletesNothing(): void
    {
        $id = $this->holdAlert($this->ann, ['q' => 'keep me']);

        $this->client->request('POST', '/alerts/'.$id.'/cancel', ['_token' => 'x']);

        self::assertResponseRedirects('/login');
        self::assertSame(1, $this->alertCount());
    }

    /**
     * @param array<int|string, mixed> $value
     *
     * @return array<int|string, mixed>
     */
    private static function asSet(array $value): array
    {
        foreach ($value as $key => $item) {
            if (\is_array($item)) {
                $value[$key] = self::asSet($item);
            }
        }
        array_is_list($value) ? sort($value) : ksort($value);

        return $value;
    }

    /**
     * @return array{string, array<mixed>, array<mixed>, array<mixed>, string, array<mixed>}
     */
    private function q0Arguments(): array
    {
        $q0 = $this->q0();
        self::assertIsString($q0['category']);
        self::assertIsArray($q0['f']);
        self::assertIsArray($q0['r']);
        self::assertIsArray($q0['price']);
        self::assertIsString($q0['q']);

        return [$q0['category'], $q0['f'], $q0['r'], $q0['price'], $q0['q'], []];
    }
}
