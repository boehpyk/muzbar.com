<?php

declare(strict_types=1);

namespace App\Tests\Functional\Notification;

use App\Application\Notification\Command\MatchSearchAlerts;
use App\Application\Notification\Handler\MatchSearchAlertsHandler;
use App\Infrastructure\Notification\Http\UnsubscribeLinks;
use App\Tests\Factory\ListingFactory;
use App\Tests\Fixture\QueryRecordingStatement;
use App\Tests\Support\BuildsTheAlertFixture;
use App\Tests\Support\ClearsRateLimiters;
use App\Tests\Support\ReadsListingPages;
use App\Tests\Support\RegistersAUserWithKnownCredentials;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Routing\RouterInterface;

/**
 * search-alert-match AC-20 … AC-23: the one-click unsubscribe link. The GET shows one button and
 * changes nothing; the POST — from a client with no cookie and no CSRF token — deletes the alert;
 * everything wrong is one 404. Ann holds two alerts (`$this->alert`, `$this->other`), Carol one.
 */
final class UnsubscribeTest extends WebTestCase
{
    use BuildsTheAlertFixture;
    use ClearsRateLimiters;
    use ReadsListingPages;
    use RegistersAUserWithKnownCredentials;

    private string $alert;
    private string $other;
    private string $carolsAlert;
    private UnsubscribeLinks $links;

    /** @var array<string, array{bool, mixed, bool, mixed}> */
    private array $savedEnv = [];

    protected function setUp(): void
    {
        // Both Umami vars set, so "no snippet on this page" can only be this page's own doing.
        foreach (['UMAMI_SCRIPT_URL' => 'https://umami.example.test/script.js', 'UMAMI_WEBSITE_ID' => '7b6c2f0e-0000-4000-8000-000000000001'] as $name => $value) {
            $this->savedEnv[$name] = [\array_key_exists($name, $_ENV), $_ENV[$name] ?? null, \array_key_exists($name, $_SERVER), $_SERVER[$name] ?? null];
            $_ENV[$name] = $_SERVER[$name] = $value;
        }
        $this->buildTheAlertFixture();
        $links = self::getContainer()->get(UnsubscribeLinks::class);
        self::assertInstanceOf(UnsubscribeLinks::class, $links);
        $this->links = $links;
        $this->alert = $this->holdAlert($this->ann, ['category' => $this->basses->id()->toString()]);
        $this->other = $this->holdAlert($this->ann, ['q' => 'jazz']);
        $carol = $this->registerUserWithKnownCredentials('carol@example.test', self::PASSWORD, verified: true);
        $this->carolsAlert = $this->holdAlert($carol, ['category' => $this->basses->id()->toString()]);
        $this->client->getCookieJar()->clear();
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

    // ---------------------------------------------------------------- helpers

    private function path(string $id, ?string $token = null): string
    {
        return '/unsubscribe/alert/'.$id.'/'.($token ?? $this->links->tokenFor($id));
    }

    /**
     * The test-env debug 404 prints this test's own call (method and URL included): strip ids, tokens,
     * the method and the requested path, so what is left is what the page says.
     *
     * @param list<string> $ids
     */
    private function normalisedBody(string $body, array $ids): string
    {
        $body = (string) preg_replace('#unsubscribe/alert/[^/\'"<>\s]*/[^/\'"<>\s]*#', 'unsubscribe/alert/ID/TOKEN', $body);
        $body = str_replace(["'GET'", "'POST'"], "'METHOD'", $body);

        return $this->normalised($body, $ids);
    }

    /**
     * @return list<string>
     */
    private function statementsOf(callable $request): array
    {
        $pdo = $this->db->getNativeConnection();
        self::assertInstanceOf(\PDO::class, $pdo);
        QueryRecordingStatement::install($pdo);
        try {
            $request();
        } finally {
            $statements = QueryRecordingStatement::uninstall($pdo);
        }

        return $statements;
    }

    /**
     * @return array<string, mixed>|false
     */
    private function row(string $id): array|false
    {
        return $this->db->fetchAssociative('SELECT * FROM notification_search_alert WHERE id = ?', [$id]);
    }

    // ---------------------------------------------------------------- AC-20: GET changes nothing

    public function testAGetOfAValidLinkShowsOneButtonChangesNothingAndIssuesNoStatement(): void
    {
        $before = $this->row($this->alert);
        $page = null;

        $statements = $this->statementsOf(function () use (&$page): void {
            $page = $this->client->request('GET', $this->path($this->alert));
        });

        self::assertResponseStatusCodeSame(200);
        self::assertInstanceOf(Crawler::class, $page);
        self::assertSame([], $statements, 'The GET reads nothing — it does not even look the alert up.');
        self::assertSame($before, $this->row($this->alert));
        $forms = $page->filter('main form');
        self::assertCount(1, $forms);
        self::assertSame('post', strtolower((string) $forms->attr('method')));
        self::assertSame('http://localhost'.$this->path($this->alert), $forms->form()->getUri(), 'The form posts to the very same URL.');
        self::assertCount(0, $forms->filter('input[name="_token"]'));
        self::assertCount(1, $forms->filter('button[type="submit"]'));
    }

    public function testTheButtonPageCarriesNoAnalyticsAndAsksNotToBeIndexedOrReferred(): void
    {
        $this->client->request('GET', '/login');
        self::assertCount(1, $this->client->getCrawler()->filter('script[data-website-id]'), 'Control: an ordinary public page carries the snippet in this test.');

        $page = $this->client->request('GET', $this->path($this->alert));

        self::assertCount(0, $page->filter('script[data-website-id]'));
        self::assertCount(1, $page->filter('meta[name="robots"][content="noindex"]'));
        self::assertCount(1, $page->filter('meta[name="referrer"][content="no-referrer"]'));
    }

    public function testAGetWorksSignedInAsAnyoneToo(): void
    {
        $this->signInAs($this->bob);

        $this->client->request('GET', $this->path($this->alert));

        self::assertResponseStatusCodeSame(200);
        self::assertNotFalse($this->row($this->alert));
    }

    // ---------------------------------------------------------------- AC-21: POST unsubscribes

    public function testAPostWithNoCookieAndNoTokenDeletesTheAlertWithExactlyOneDeleteAndAnswers200(): void
    {
        $this->client->getCookieJar()->clear();

        $statements = $this->statementsOf(fn () => $this->client->request('POST', $this->path($this->alert)));

        self::assertResponseStatusCodeSame(200);
        self::assertFalse($this->row($this->alert));
        self::assertCount(1, array_filter($statements, static fn (string $s): bool => str_starts_with(ltrim($s), 'DELETE')), implode("\n", $statements));
        self::assertNotFalse($this->row($this->other), 'The member\'s other alert is untouched.');
        self::assertNotFalse($this->row($this->carolsAlert));
        self::assertSelectorTextContains('main', 'Done');
    }

    public function testASecondPostAnswers200AndChangesNothingElse(): void
    {
        $this->client->request('POST', $this->path($this->alert));
        $after = [$this->row($this->other), $this->row($this->carolsAlert), $this->alertCount()];

        $this->client->request('POST', $this->path($this->alert));

        self::assertResponseStatusCodeSame(200);
        self::assertSame($after, [$this->row($this->other), $this->row($this->carolsAlert), $this->alertCount()]);
    }

    public function testAPostSignedInAsAnotherMemberStillDeletesBecauseTheLinkIsTheProof(): void
    {
        $this->signInAs($this->bob);

        $this->client->request('POST', $this->path($this->alert));

        self::assertResponseStatusCodeSame(200);
        self::assertFalse($this->row($this->alert));
    }

    public function testAfterUnsubscribingAMatchingPublishMailsNothingForThatAlertButStillForTheOthers(): void
    {
        $this->client->request('POST', $this->path($this->carolsAlert));
        $listing = ListingFactory::new()->inCategory($this->basses)->soldBy($this->bob)->titled('Jazz Bass')->published()->create()->id()->toString();
        // Ann keeps `$this->alert` (Basses) and `$this->other` (jazz): one mail; Carol has none left.

        $handler = self::getContainer()->get(MatchSearchAlertsHandler::class);
        self::assertInstanceOf(MatchSearchAlertsHandler::class, $handler);
        $handler(new MatchSearchAlerts($listing, $this->bob->id()->toString()));

        $recipients = array_map(static fn ($m): string => $m instanceof \Symfony\Component\Mime\Email ? $m->getTo()[0]->getAddress() : '', self::getMailerMessages());
        self::assertSame([$this->ann->email()->toString()], $recipients);
    }

    private function alertCount(): int
    {
        $count = $this->db->fetchOne('SELECT count(*) FROM notification_search_alert');
        self::assertIsInt($count);

        return $count;
    }

    // ---------------------------------------------------------------- AC-22: one 404

    /**
     * @return iterable<string, array{string}> a case name `forgedPaths()` resolves
     */
    public static function forgeries(): iterable
    {
        yield 'a wrong token' => ['wrong-token'];
        yield 'another alert\'s token' => ['other-alerts-token'];
        yield 'a truncated token' => ['truncated'];
        yield 'an empty-ish token' => ['one-char'];
        yield 'a malformed id' => ['malformed-id'];
        yield 'an upper-cased id with the lower-case token' => ['upper-id'];
    }

    private function forgedPath(string $case): string
    {
        $token = $this->links->tokenFor($this->alert);

        return match ($case) {
            'wrong-token' => $this->path($this->alert, str_repeat('A', 43)),
            'other-alerts-token' => $this->path($this->alert, $this->links->tokenFor($this->other)),
            'truncated' => $this->path($this->alert, substr($token, 0, 42)),
            'one-char' => $this->path($this->alert, 'short-token'),
            'malformed-id' => $this->path('not-a-uuid', $token),
            'upper-id' => $this->path(strtoupper($this->alert), $token),
            default => self::fail('Unknown case '.$case),
        };
    }

    #[DataProvider('forgeries')]
    public function testAForgedLinkIs404ForGetAndPostIssuesNoStatementAndDeletesNothing(string $case): void
    {
        $path = $this->forgedPath($case);
        $before = $this->alertCount();
        $ids = [$this->alert, $this->other, $this->carolsAlert, strtoupper($this->alert), $this->links->tokenFor($this->alert), $this->links->tokenFor($this->other), 'short-token', 'not-a-uuid'];
        $bodies = [];

        foreach (['GET', 'POST'] as $method) {
            $statements = $this->statementsOf(fn () => $this->client->request($method, $path));
            self::assertResponseStatusCodeSame(404, $method.' '.$path);
            self::assertSame([], $statements, $method.': a forged link must not reach the database.');
            $bodies[$method] = $this->normalisedBody((string) $this->client->getResponse()->getContent(), $ids);
        }

        self::assertSame($bodies['GET'], $bodies['POST'], 'GET and POST 404s must be indistinguishable.');
        self::assertSame($before, $this->alertCount());
    }

    public function testEveryForgeryAnswersTheSame404Body(): void
    {
        $ids = [$this->alert, $this->other, $this->carolsAlert, strtoupper($this->alert), $this->links->tokenFor($this->alert), $this->links->tokenFor($this->other), str_repeat('A', 43), substr($this->links->tokenFor($this->alert), 0, 42), 'not-a-uuid', 'short-token'];
        $bodies = [];
        foreach (self::forgeries() as $name => [$case]) {
            $this->client->request('GET', $this->forgedPath($case));
            $bodies[$name] = $this->normalisedBody((string) $this->client->getResponse()->getContent(), $ids);
        }

        self::assertCount(1, array_unique($bodies), 'The 404s differ, so one of them says more than the others.');
    }

    // ---------------------------------------------------------------- AC-23: routing

    public function testTheRouteIsOutsideAlertsHasNoRequirementsAndOnlyGetAndPost(): void
    {
        $router = self::getContainer()->get('router');
        self::assertInstanceOf(RouterInterface::class, $router);
        $route = $router->getRouteCollection()->get('app_alert_unsubscribe');
        self::assertNotNull($route);

        self::assertSame('/unsubscribe/alert/{id}/{token}', $route->getPath());
        self::assertSame([], $route->getRequirements());
        self::assertEqualsCanonicalizing(['GET', 'POST'], $route->getMethods());
        self::assertSame(0, preg_match('#^/alerts(/|$)#', $route->getPath()));
    }

    public function testAnAnonymousVisitorIsNotSentToLogin(): void
    {
        $this->client->request('GET', $this->path($this->alert));

        self::assertResponseStatusCodeSame(200);
    }

    #[DataProvider('otherMethods')]
    public function testAnyOtherMethodIs405(string $method): void
    {
        $this->client->request($method, $this->path($this->alert));

        self::assertResponseStatusCodeSame(405);
        self::assertNotFalse($this->row($this->alert));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function otherMethods(): iterable
    {
        foreach (['PUT', 'PATCH', 'DELETE'] as $method) {
            yield $method => [$method];
        }
    }
}
