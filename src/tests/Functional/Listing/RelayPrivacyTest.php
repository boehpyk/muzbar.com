<?php

declare(strict_types=1);

namespace App\Tests\Functional\Listing;

use App\Tests\Support\BuildsTheRelayFixture;
use App\Tests\Support\ClearsRateLimiters;
use App\Tests\Support\ReadsListingPages;
use App\Tests\Support\ReadsSentryEvents;
use App\Tests\Support\RegistersAUserWithKnownCredentials;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\MailerAssertionsTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Header\HeaderInterface;

/**
 * seller-contact-relay AC-28 (privacy across the flow) and AC-29 (nothing stored, nothing logged).
 *
 * Every secret is a canary, so a hit can only be a real leak. The flow is the spec's: Bob enquires
 * (AC-6), Ann answers (AC-17); the pages in between are the ones a member sees.
 */
final class RelayPrivacyTest extends WebTestCase
{
    use BuildsTheRelayFixture;
    use ClearsRateLimiters;
    use MailerAssertionsTrait;
    use ReadsListingPages;
    use ReadsSentryEvents;
    use RegistersAUserWithKnownCredentials;

    private const string QUESTION = 'QUESTION-CANARY-4417 is it still available?';
    private const string ANSWER = 'ANSWER-CANARY-9082 yes, still here.';

    /** @var list<string> every page body of the flow */
    private array $pages = [];
    private Email $enquiryMail;
    private Email $answerMail;
    /** @var list<LogRecord> */
    private array $records = [];
    private string $enquiryId;

    protected function setUp(): void
    {
        $this->buildTheRelayFixture();
    }

    private function remember(): void
    {
        $this->pages[] = (string) $this->client->getResponse()->getContent();
    }

    private function logHandler(): TestHandler
    {
        // Registered by config/packages/test/ only; PHPStan's container is the dev one.
        // @phpstan-ignore symfonyContainer.serviceNotFound
        $handler = self::getContainer()->get(TestHandler::class);
        self::assertInstanceOf(TestHandler::class, $handler);

        return $handler;
    }

    /** Everything a record could carry, flattened — message, context (objects included) and extra. */
    private function flatten(LogRecord $record): string
    {
        return $record->message.' '.print_r($record->context, true).' '.print_r($record->extra, true);
    }

    /** Runs AC-6 then AC-17 through the real pages; leaves the evidence in the properties. */
    private function runTheFlow(): void
    {
        $this->signInAs($this->bob);
        $this->logHandler()->clear();
        $this->client->request('GET', '/listings/'.$this->published->id()->toString());
        $this->remember();
        $this->contactToken($this->published);
        $this->remember();
        $this->postContact($this->published, self::QUESTION);
        self::assertResponseStatusCodeSame(303);
        $this->enquiryMail = $this->lastMail();
        $this->client->followRedirect();
        $this->remember();
        $this->records = [...$this->records, ...array_values($this->logHandler()->getRecords())];

        $this->enquiryId = $this->onlyEnquiryId();
        $this->signInAs($this->ann);
        $this->logHandler()->clear();
        $this->client->request('GET', $this->enquiryPath($this->enquiryId));
        $this->remember();
        $token = (string) $this->client->getCrawler()->filter('input[name="form[_token]"]')->attr('value');
        $this->client->request('POST', $this->enquiryPath($this->enquiryId), ['form' => ['text' => self::ANSWER, '_token' => $token]]);
        self::assertResponseStatusCodeSame(303);
        $this->answerMail = $this->lastMail();
        $this->client->followRedirect();
        $this->remember();
        $this->records = [...$this->records, ...array_values($this->logHandler()->getRecords())];
    }

    // ---------------------------------------------------------------- AC-28

    public function testNoHeaderOrPartOfTheEnquiryMailNamesBobByAddressOrId(): void
    {
        $this->runTheFlow();

        $everything = $this->everythingIn($this->enquiryMail);

        self::assertStringContainsString(self::QUESTION, $everything, 'The scan below proves nothing if the mail is not the enquiry mail.');
        self::assertStringNotContainsString(self::BOB_EMAIL, $everything);
        self::assertStringNotContainsString($this->bob->id()->toString(), $everything);
        self::assertStringNotContainsString('bob', strtolower($everything), 'Not even the local part of his address.');
    }

    public function testAnnsAddressAppearsInTheAnswerMailOnlyAsReplyTo(): void
    {
        $this->runTheFlow();
        $mail = $this->answerMail;

        self::assertStringContainsString(self::ANSWER, $this->everythingIn($mail), 'The scan below proves nothing if the mail is not the answer mail.');
        self::assertSame([self::ANN_EMAIL], array_map(static fn ($a): string => $a->getAddress(), $mail->getReplyTo()));
        foreach ($mail->getHeaders()->all() as $header) {
            self::assertInstanceOf(HeaderInterface::class, $header);
            if ('reply-to' === strtolower($header->getName())) {
                continue;
            }
            self::assertStringNotContainsString(self::ANN_EMAIL, $header->toString(), $header->getName().' names the seller.');
        }
        self::assertStringNotContainsString(self::ANN_EMAIL, (string) $mail->getTextBody());
        self::assertStringNotContainsString(self::ANN_EMAIL, (string) $mail->getHtmlBody());
        foreach ([$mail->getTo(), $mail->getCc(), $mail->getBcc()] as $addresses) {
            foreach ($addresses as $address) {
                self::assertNotSame(self::ANN_EMAIL, $address->getAddress());
            }
        }
    }

    public function testNoRenderedPageOfTheFlowContainsEitherAddressOrEitherUserId(): void
    {
        $this->runTheFlow();

        self::assertGreaterThanOrEqual(5, \count($this->pages));
        foreach ($this->pages as $i => $html) {
            foreach ([self::ANN_EMAIL, self::BOB_EMAIL, $this->ann->id()->toString(), $this->bob->id()->toString()] as $secret) {
                self::assertStringNotContainsString($secret, $html, 'Page #'.$i.' of the flow contains '.$secret);
            }
        }
    }

    // ---------------------------------------------------------------- AC-29

    public function testTheEnquiryTableHasNoTextColumn(): void
    {
        $columns = $this->db->fetchAllAssociative(
            "SELECT column_name, data_type, is_nullable FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = 'listing_enquiry' ORDER BY column_name",
        );

        self::assertSame(
            ['answered_at', 'buyer_id', 'id', 'listing_id', 'reported_at', 'seller_id', 'sent_at'],
            array_column($columns, 'column_name'),
        );
        /** @var array<string, array{column_name: string, data_type: string, is_nullable: string}> $byName */
        $byName = array_column($columns, null, 'column_name');
        self::assertSame('YES', $byName['reported_at']['is_nullable']);
        self::assertSame('YES', $byName['answered_at']['is_nullable']);
        foreach (['id', 'listing_id', 'seller_id', 'buyer_id', 'sent_at'] as $required) {
            self::assertSame('NO', $byName[$required]['is_nullable'], $required.' must be NOT NULL.');
        }
        foreach ($byName as $name => $column) {
            self::assertContains($column['data_type'], ['uuid', 'timestamp with time zone'], $name.' is a text-carrying type.');
        }
    }

    /**
     * The texts are scanned in EVERY record on every channel and level: no layer of ours or the
     * framework's may ever see them logged. The addresses are scanned in what can leave the box — the
     * `app` channel and anything at warning or above — because the framework's own debug records name
     * the signed-in member on every authenticated request (the `security` channel's "User was reloaded
     * from a user provider" carries the username, which is the email address). `fingers_crossed`
     * discards those unless the same request also errors; they are not ours to change (the same line
     * `GoogleSignInPrivacyTest::emittedLogRecords()` draws).
     */
    public function testNoLogRecordOfTheFlowContainsEitherTextAndNothingThatCanLeaveTheBoxContainsEitherAddress(): void
    {
        $this->runTheFlow();

        self::assertNotSame([], $this->records, 'The recording handler captured nothing, so it is not wired and a scan would prove nothing.');
        foreach ($this->records as $record) {
            $haystack = $this->flatten($record);
            foreach (['QUESTION-CANARY', 'ANSWER-CANARY'] as $secret) {
                self::assertStringNotContainsString($secret, $haystack, "A '{$record->channel}' record at {$record->level->getName()} leaked $secret: {$record->message}");
            }
        }

        $emitted = array_values(array_filter($this->records, static fn (LogRecord $r): bool => 'app' === $r->channel || $r->level->value >= Level::Warning->value));
        foreach ($emitted as $record) {
            foreach ([self::ANN_EMAIL, self::BOB_EMAIL] as $address) {
                self::assertStringNotContainsString($address, $this->flatten($record), "A '{$record->channel}' record at {$record->level->getName()} leaked $address: {$record->message}");
            }
        }
    }

    public function testTheFlowLogsNothingAtErrorAndSendsNothingToSentry(): void
    {
        $this->runTheFlow();

        self::assertSame([], array_values(array_filter($this->records, static fn (LogRecord $r): bool => $r->level->value >= Level::Error->value)));
        self::assertSame([], $this->sentryEvents());
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function refusals(): iterable
    {
        yield 'not a public listing (AC-8)' => ['not public', 404];
        yield 'a refused text (AC-10)' => ['bad text', 422];
        yield 'a bad CSRF token (AC-11)' => ['bad csrf', 422];
        yield 'the seller\'s own listing (AC-9)' => ['own listing', 422];
        yield 'the hourly limit (AC-13)' => ['hourly', 429];
        yield 'the listing limit (AC-13)' => ['listing', 429];
        yield 'the daily limit (AC-22)' => ['daily', 429];
        yield 'a link in a first message (AC-24)' => ['link', 422];
        yield 'a second answer (AC-18)' => ['second answer', 409];
        yield 'an outsider answering (AC-19)' => ['outsider answer', 404];
        yield 'an outsider reporting (AC-26)' => ['outsider report', 404];
        yield 'a report with a bad token (AC-26)' => ['report bad token', 422];
    }

    #[DataProvider('refusals')]
    public function testARefusalLogsNothingAtErrorAndSendsNothingToSentry(string $scenario, int $status): void
    {
        $this->performRefusal($scenario);

        self::assertResponseStatusCodeSame($status, 'The scenario did not end in the refusal it names, so the scan below would prove nothing.');
        $records = $this->logHandler()->getRecords();
        self::assertNotSame([], $records, 'The recording handler captured nothing, so it is not wired and a scan would prove nothing.');
        // Symfony logs every uncaught 4xx HttpException at `error` on the `request` channel and ADR-0013
        // decision 3 has the scrubber drop it before Sentry; so a 404 may carry that one framework
        // record and nothing else. No other refusal may log at error at all.
        $errors = array_map(
            static fn (LogRecord $r): string => $r->level->getName().' '.$r->channel.': '.$r->message,
            array_values(array_filter($records, static fn (LogRecord $r): bool => $r->level->value >= Level::Error->value
                && !(404 === $status && 'request' === $r->channel && str_starts_with($r->message, 'Uncaught PHP Exception Symfony\\Component\\HttpKernel\\Exception\\NotFoundHttpException')))),
        );
        self::assertSame([], $errors, 'A refusal logged at error, which Sentry would turn into an event.');
        self::assertSame([], $this->sentryEvents());
        self::assertSame(0, $this->enquiryCountAfter($scenario), 'The refusal wrote an enquiry row.');
    }

    private function enquiryCountAfter(string $scenario): int
    {
        // The answer/report scenarios start from one real enquiry; every other one from none.
        return \in_array($scenario, ['second answer', 'outsider answer', 'outsider report', 'report bad token'], true) ? $this->enquiryCount() - 1 : $this->enquiryCount();
    }

    private function performRefusal(string $scenario): void
    {
        $listing = $this->published;
        $id = null;
        if (\in_array($scenario, ['second answer', 'outsider answer', 'outsider report', 'report bad token'], true)) {
            $id = $this->bobEnquires();
        }

        switch ($scenario) {
            case 'not public':
                $this->signInAs($this->bob);
                $this->logHandler()->clear();
                $this->postContact($this->draft, 'Hello', $this->mintToken($this->client, 'form'));
                break;
            case 'bad text':
                $this->signInAs($this->bob);
                $token = $this->contactToken($listing);
                $this->logHandler()->clear();
                $this->postContact($listing, "Hi\0there", $token);
                break;
            case 'bad csrf':
                $this->signInAs($this->bob);
                $this->logHandler()->clear();
                $this->postContact($listing, 'Hello', 'not-the-token');
                break;
            case 'own listing':
                $this->signInAs($this->ann);
                $token = $this->contactToken($listing);
                $this->logHandler()->clear();
                $this->postContact($listing, 'Hello', $token);
                break;
            case 'hourly':
                $this->signInAs($this->bob);
                $this->exhaust('seller_contact_sender', $this->bob->id()->toString());
                $token = $this->contactToken($listing);
                $this->logHandler()->clear();
                $this->postContact($listing, 'Hello', $token);
                break;
            case 'listing':
                $this->signInAs($this->bob);
                $this->exhaust('seller_contact_listing', $listing->id()->toString());
                $token = $this->contactToken($listing);
                $this->logHandler()->clear();
                $this->postContact($listing, 'Hello', $token);
                break;
            case 'daily':
                $this->signInAs($this->bob);
                $this->exhaust('seller_contact_sender_daily', $this->bob->id()->toString());
                $token = $this->contactToken($listing);
                $this->logHandler()->clear();
                $this->postContact($listing, 'Hello', $token);
                break;
            case 'link':
                $this->signInAs($this->bob);
                $token = $this->contactToken($listing);
                $this->logHandler()->clear();
                $this->postContact($listing, 'Photos at example.com?', $token);
                break;
            case 'second answer':
                $this->signInAs($this->ann);
                $token = $this->enquiryToken((string) $id);
                $this->client->request('POST', $this->enquiryPath((string) $id), ['form' => ['text' => 'Yes.', '_token' => $token]]);
                self::assertResponseStatusCodeSame(303);
                $this->logHandler()->clear();
                $this->client->request('POST', $this->enquiryPath((string) $id), ['form' => ['text' => 'Again', '_token' => $this->mintToken($this->client, 'form')]]);
                break;
            case 'outsider answer':
                $this->signInAs($this->carol);
                $this->logHandler()->clear();
                $this->client->request('POST', $this->enquiryPath((string) $id), ['form' => ['text' => 'Hi', '_token' => $this->mintToken($this->client, 'form')]]);
                break;
            case 'outsider report':
                $this->signInAs($this->carol);
                $this->logHandler()->clear();
                $this->client->request('POST', '/enquiries/'.$id.'/report', ['_token' => $this->mintToken($this->client, 'enquiry-report-'.$id)]);
                break;
            case 'report bad token':
                $this->signInAs($this->ann);
                $this->logHandler()->clear();
                $this->client->request('POST', '/enquiries/'.$id.'/report', ['_token' => 'nope']);
                break;
            default:
                self::fail('Unknown scenario '.$scenario);
        }
    }

    private function enquiryToken(string $id): string
    {
        $crawler = $this->client->request('GET', $this->enquiryPath($id));
        $token = $crawler->filter('input[name="form[_token]"]')->attr('value');
        self::assertNotNull($token);

        return $token;
    }
}
