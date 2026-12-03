<?php

declare(strict_types=1);

namespace App\Tests\Functional\Notification;

use App\Tests\Support\BuildsTheAlertFixture;
use App\Tests\Support\ClearsRateLimiters;
use App\Tests\Support\ReadsListingPages;
use App\Tests\Support\ReadsSentryEvents;
use App\Tests\Support\RegistersAUserWithKnownCredentials;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Uid\Uuid;

/**
 * search-alert-subscribe AC-24: no page of the flow carries either member's address or Bob's id on
 * Ann's pages, and no refusal logs at `error` or reaches Sentry (the framework's own 404 record
 * excepted, ADR-0013 decision 3).
 */
final class SearchAlertPrivacyTest extends WebTestCase
{
    use BuildsTheAlertFixture;
    use ClearsRateLimiters;
    use ReadsListingPages;
    use ReadsSentryEvents;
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

    private function logHandler(): TestHandler
    {
        // Registered by config/packages/test/ only; PHPStan's container is the dev one.
        // @phpstan-ignore symfonyContainer.serviceNotFound
        $handler = self::getContainer()->get(TestHandler::class);
        self::assertInstanceOf(TestHandler::class, $handler);

        return $handler;
    }

    private function bodyOfLastResponse(): string
    {
        return (string) $this->client->getResponse()->getContent();
    }

    private function slotToken(): string
    {
        $token = $this->browse($this->q0())->filter('form.search-alert-subscribe input[name="_token"]')->attr('value');
        self::assertNotNull($token);

        return $token;
    }

    // ---------------------------------------------------------------- pages

    public function testNoPageOfAnnsFlowNamesAnAddressOrBobsId(): void
    {
        $this->holdAlert($this->bob, ['q' => 'bobs search']);
        $this->signInAs($this->ann);
        $pages = [];

        $this->browse($this->q0());
        $pages['browse'] = $this->bodyOfLastResponse();
        $this->client->request('POST', '/alerts', $this->q0() + ['_token' => $this->slotToken()]);
        self::assertResponseStatusCodeSame(303);
        $this->client->followRedirect();
        $pages['subscribed'] = $this->bodyOfLastResponse();
        $this->client->request('POST', '/alerts', $this->q0() + ['_token' => $this->slotToken()]);
        $this->client->followRedirect();
        $pages['duplicate'] = $this->bodyOfLastResponse();
        $this->archiveOption($this->brand, 'Fender');
        $this->client->request('GET', '/alerts');
        $pages['paused'] = $this->bodyOfLastResponse();
        $this->client->request('POST', '/alerts', ['_token' => 'wrong'] + $this->q0());
        $pages['expired'] = $this->bodyOfLastResponse();
        $this->client->request('POST', '/alerts', ['_token' => $this->slotToken(), 'f' => 'x']);
        $pages['refused'] = $this->bodyOfLastResponse();
        $crawler = $this->client->request('GET', '/alerts');
        $cancel = $crawler->filter('form.alert-cancel');
        $this->client->submit($cancel->form());
        $this->client->followRedirect();
        $pages['cancelled'] = $this->bodyOfLastResponse();

        self::assertCount(7, array_filter($pages, static fn (string $body): bool => '' !== $body));
        foreach ($pages as $name => $body) {
            foreach (['ann@example.test', 'bob@example.test', $this->bob->id()->toString()] as $secret) {
                self::assertStringNotContainsString($secret, $body, \sprintf('The "%s" page leaked %s.', $name, $secret));
            }
        }
    }

    // ---------------------------------------------------------------- logs and Sentry

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function refusals(): iterable
    {
        yield 'the cap (AC-13)' => ['cap', 422];
        yield 'refused criteria (AC-14)' => ['criteria', 422];
        yield 'a hostile shape (AC-15)' => ['shape', 422];
        yield 'a bad CSRF token (AC-16)' => ['csrf', 422];
        yield 'the rate limit (AC-17)' => ['limit', 429];
        yield 'an anonymous POST (AC-18)' => ['anonymous', 302];
        yield 'cancelling someone else\'s alert (AC-20)' => ['outsider cancel', 404];
        yield 'cancelling an unknown alert (AC-20)' => ['unknown cancel', 404];
        yield 'a cancel with a bad token (AC-20)' => ['cancel csrf', 422];
    }

    #[DataProvider('refusals')]
    public function testARefusalLogsNothingAtErrorAndSendsNothingToSentry(string $scenario, int $status): void
    {
        $this->performRefusal($scenario);

        self::assertResponseStatusCodeSame($status, 'The scenario did not end in the refusal it names, so the scan below would prove nothing.');
        $records = $this->logHandler()->getRecords();
        self::assertNotSame([], $records, 'The recording handler captured nothing, so it is not wired and a scan would prove nothing.');
        // Symfony logs every uncaught 4xx HttpException at `error` on the `request` channel and ADR-0013
        // decision 3 has the scrubber drop it before Sentry: a 404 may carry that one record and nothing else.
        $errors = array_map(
            static fn (LogRecord $r): string => $r->level->getName().' '.$r->channel.': '.$r->message,
            array_values(array_filter($records, static fn (LogRecord $r): bool => $r->level->value >= Level::Error->value
                && !(404 === $status && 'request' === $r->channel && str_starts_with($r->message, 'Uncaught PHP Exception Symfony\\Component\\HttpKernel\\Exception\\NotFoundHttpException')))),
        );
        self::assertSame([], $errors, 'A refusal logged at error, which Sentry would turn into an event.');
        self::assertSame([], $this->sentryEvents());
    }

    private function performRefusal(string $scenario): void
    {
        $this->signInAs($this->ann);
        $token = $this->slotToken();
        $mine = $this->holdAlert($this->ann, ['q' => 'mine']);
        $bobs = $this->holdAlert($this->bob, ['q' => 'bobs']);

        switch ($scenario) {
            case 'cap':
                for ($i = 1; $i < 20; ++$i) {
                    $this->holdAlert($this->ann, ['q' => 'filler '.$i]);
                }
                $this->logHandler()->clear();
                $this->client->request('POST', '/alerts', $this->q0() + ['_token' => $token]);
                break;
            case 'criteria':
                $this->logHandler()->clear();
                $this->client->request('POST', '/alerts', ['_token' => $token]);
                break;
            case 'shape':
                $this->logHandler()->clear();
                $this->client->request('POST', '/alerts', ['f' => 'x'] + $this->q0() + ['_token' => $token]);
                break;
            case 'csrf':
                $this->logHandler()->clear();
                $this->client->request('POST', '/alerts', $this->q0() + ['_token' => 'wrong']);
                break;
            case 'limit':
                $factory = self::getContainer()->get('limiter.search_alert_subscribe');
                self::assertInstanceOf(RateLimiterFactoryInterface::class, $factory);
                $limiter = $factory->create($this->ann->id()->toString());
                $limiter->consume($limiter->consume(0)->getRemainingTokens());
                $this->logHandler()->clear();
                $this->client->request('POST', '/alerts', $this->q0() + ['_token' => $token]);
                break;
            case 'anonymous':
                $this->client->getCookieJar()->clear();
                $this->logHandler()->clear();
                $this->client->request('POST', '/alerts', $this->q0() + ['_token' => $token]);
                break;
            case 'outsider cancel':
                $this->logHandler()->clear();
                $this->client->request('POST', '/alerts/'.$bobs.'/cancel', ['_token' => $this->mintToken($this->client, 'search-alert-cancel-'.$bobs)]);
                break;
            case 'unknown cancel':
                $unknown = Uuid::v7()->toRfc4122();
                $this->logHandler()->clear();
                $this->client->request('POST', '/alerts/'.$unknown.'/cancel', ['_token' => $this->mintToken($this->client, 'search-alert-cancel-'.$unknown)]);
                break;
            case 'cancel csrf':
                $this->logHandler()->clear();
                $this->client->request('POST', '/alerts/'.$mine.'/cancel', ['_token' => 'wrong']);
                break;
            default:
                self::fail('Unknown scenario '.$scenario);
        }
    }
}
