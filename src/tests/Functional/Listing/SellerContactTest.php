<?php

declare(strict_types=1);

namespace App\Tests\Functional\Listing;

use App\Tests\Support\BuildsTheRelayFixture;
use App\Tests\Support\ClearsRateLimiters;
use App\Tests\Support\ReadsListingPages;
use App\Tests\Support\RegistersAUserWithKnownCredentials;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\MailerAssertionsTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Yaml\Yaml;

/**
 * seller-contact-relay, the sending half: AC-6 … AC-11, AC-13 … AC-15, AC-22 and AC-24's send half.
 * (AC-12's links and redirects live in `PublicListingTest` and `IntendedActionRedirectTest`.).
 */
final class SellerContactTest extends WebTestCase
{
    use BuildsTheRelayFixture;
    use ClearsRateLimiters;
    use MailerAssertionsTrait;
    use ReadsListingPages;
    use RegistersAUserWithKnownCredentials;

    private const string SENT = 'Your message was sent to the seller.';

    protected function setUp(): void
    {
        $this->buildTheRelayFixture();
    }

    private function pageText(Crawler $page): string
    {
        return trim(preg_replace('/\s+/', ' ', $page->filter('section.listing-relay-form')->text()) ?? '');
    }

    /** The error rendered with the textarea's own row, i.e. a field error rather than a root one. */
    private function textareaRowText(Crawler $page): string
    {
        return trim(preg_replace('/\s+/', ' ', $page->filter('section.listing-relay-form textarea')->ancestors()->first()->text()) ?? '');
    }

    private function assertNothingWasSent(int $enquiries, int $mails): void
    {
        self::assertSame($enquiries, $this->enquiryCount(), 'An enquiry row was written.');
        self::assertSame($mails, $this->mailCount(), 'A mail was sent.');
    }

    // ---------------------------------------------------------------- AC-6

    public function testBobSendingAnEnquiryRedirectsWithAFlashAndWritesOneRow(): void
    {
        $this->signInAs($this->bob);

        $this->postContact($this->published, 'Is it still available?');

        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects('/listings/'.$this->published->id()->toString());
        $page = $this->client->followRedirect();
        self::assertStringContainsString(self::SENT, $page->filter('.flash-success')->text());

        $row = $this->onlyEnquiryRow();
        self::assertNotNull($row);
        self::assertSame($this->published->id()->toString(), $row['listing_id']);
        self::assertSame($this->ann->id()->toString(), $row['seller_id']);
        self::assertSame($this->bob->id()->toString(), $row['buyer_id']);
        self::assertNotNull($row['sent_at']);
        self::assertNull($row['answered_at']);
    }

    public function testTheEnquiryMailGoesToAnnAloneWithNoReplyToAndNamesNoBuyer(): void
    {
        $this->signInAs($this->bob);

        $this->postContact($this->published, 'Is it still available?');

        self::assertEmailCount(1);
        $mail = $this->lastMail();
        self::assertSame([self::ANN_EMAIL], array_map(static fn ($a): string => $a->getAddress(), $mail->getTo()));
        $mailerFrom = $_SERVER['MAILER_FROM'] ?? $_ENV['MAILER_FROM'] ?? null;
        self::assertIsString($mailerFrom);
        self::assertSame([$mailerFrom], array_map(static fn ($a): string => $a->getAddress(), $mail->getFrom()));
        foreach (['Reply-To', 'Cc', 'Bcc'] as $header) {
            self::assertFalse($mail->getHeaders()->has($header), "The enquiry mail carries a $header header.");
        }
        self::assertSame('A muzbar member asked about “Fender Precision V”', $mail->getSubject());

        $url = 'http://localhost/enquiries/'.$this->onlyEnquiryId();
        foreach ([$mail->getTextBody(), $mail->getHtmlBody()] as $part) {
            self::assertIsString($part);
            self::assertStringContainsString('Is it still available?', $part);
            self::assertStringContainsString($url, $part);
        }

        $everything = $this->everythingIn($mail);
        self::assertStringNotContainsString(self::BOB_EMAIL, $everything);
        self::assertStringNotContainsString($this->bob->id()->toString(), $everything);
    }

    public function testTheEnvelopeNamesAnnAloneAsWell(): void
    {
        $this->signInAs($this->bob);

        $this->postContact($this->published, 'Is it still available?');

        $event = self::getMailerEvent(0);
        self::assertNotNull($event);
        self::assertSame([self::ANN_EMAIL], array_map(static fn ($a): string => $a->getAddress(), $event->getEnvelope()->getRecipients()));
    }

    public function testASuccessfulSendDrawsOneTokenFromEachOfTheThreeBuckets(): void
    {
        $this->signInAs($this->bob);
        $before = $this->remainingTokens($this->bob, $this->published);
        self::assertSame(['hourly' => 10, 'daily' => 20, 'listing' => 20], $before);

        $this->postContact($this->published, 'Is it still available?');

        self::assertSame(['hourly' => 9, 'daily' => 19, 'listing' => 19], $this->remainingTokens($this->bob, $this->published));
    }

    // ---------------------------------------------------------------- AC-7

    public function testTheContactPageIsAFormAndWritesNothing(): void
    {
        $this->signInAs($this->bob);

        $statements = $this->recordedRequest('GET', $this->contactPath($this->published));

        self::assertResponseStatusCodeSame(200);
        self::assertSelectorExists('section.listing-relay-form textarea[name="form[text]"]');
        self::assertSelectorExists('input[name="form[_token]"]');
        self::assertSelectorTextContains('h1', 'Message the seller');
        self::assertSelectorTextContains('section.listing-relay-form a', 'Fender Precision V');
        self::assertSelectorTextContains('button', 'Send');
        self::assertSelectorTextContains('.listing-relay-note', 'They do not see your email address');
        $this->assertNoWrite($statements);
        $this->assertNothingWasSent(0, 0);
        self::assertSame(['hourly' => 10, 'daily' => 20, 'listing' => 20], $this->remainingTokens($this->bob, $this->published));
    }

    // ---------------------------------------------------------------- listing-expiry AC-12

    public function testTheContactFormIsOpenAtTheExpirySecond(): void
    {
        $this->signInAs($this->bob);
        $this->clock->at($this->expiresAtOfPublished());

        $this->client->request('GET', $this->contactPath($this->published));

        self::assertResponseStatusCodeSame(200);
    }

    public function testAnExpiredListingIsThePublic404ForGetAndPostAndCostsNoTokenAndWritesNothing(): void
    {
        $this->signInAs($this->bob);
        $token = $this->contactToken($this->published);
        $before = $this->remainingTokens($this->bob, $this->published);
        $this->clock->at($this->expiresAtOfPublished()->modify('+1 second'));

        $this->client->request('GET', '/listings/'.$this->published->id()->toString());
        self::assertResponseStatusCodeSame(404);
        $public = $this->saidBy404();

        $this->client->request('GET', $this->contactPath($this->published));
        self::assertResponseStatusCodeSame(404);
        self::assertSame($public, $this->saidBy404(), 'GET says something other than the public 404.');

        $this->postContact($this->published, 'Still there?', $token);
        self::assertResponseStatusCodeSame(404);
        self::assertSame($public, $this->saidBy404(), 'POST says something other than the public 404.');

        $this->assertNothingWasSent(0, 0);
        self::assertSame($before, $this->remainingTokens($this->bob, $this->published), 'A 404 consumed a limiter token.');
    }

    private function expiresAtOfPublished(): \DateTimeImmutable
    {
        return $this->published->expiresAt() ?? throw new \LogicException('A published fixture has an expiry.');
    }

    // ---------------------------------------------------------------- AC-8

    /**
     * @return iterable<string, array{string}>
     */
    public static function notPublic(): iterable
    {
        yield 'a draft' => ['draft'];
        yield 'a withdrawn listing' => ['withdrawn'];
        yield 'an unknown id' => ['unknown'];
        yield 'a malformed id' => ['malformed'];
    }

    private function idFor(string $which): string
    {
        return match ($which) {
            'draft' => $this->draft->id()->toString(),
            'withdrawn' => $this->withdrawn->id()->toString(),
            'unknown' => '018f5b2a-0000-7000-8000-00000000dead',
            default => 'not-a-uuid',
        };
    }

    /**
     * What the 404 page says, without the test env's debug trace (which names the controller that threw,
     * so the contact page's can never be byte-equal to the public page's): the title and the message.
     */
    private function saidBy404(): string
    {
        $page = new Crawler((string) $this->client->getResponse()->getContent());

        return trim($page->filter('title')->text()).' | '.trim($page->filter('h1')->text());
    }

    #[DataProvider('notPublic')]
    public function testAListingThatIsNotPublicIsTheSame404ForGetAndPostAsThePublicPageAndCostsNoToken(string $which): void
    {
        $id = $this->idFor($which);
        $this->signInAs($this->bob);
        $before = $this->remainingTokens($this->bob, $id);

        $this->client->request('GET', '/listings/'.$id);
        self::assertResponseStatusCodeSame(404);
        $public = $this->saidBy404();

        $this->client->request('GET', $this->contactPath($id));
        self::assertResponseStatusCodeSame(404);
        self::assertSame($public, $this->saidBy404(), 'GET says something other than the public 404.');

        $this->client->request('POST', $this->contactPath($id), ['form' => ['text' => 'Hello', '_token' => $this->anyValidToken()]]);
        self::assertResponseStatusCodeSame(404);
        self::assertSame($public, $this->saidBy404(), 'POST says something other than the public 404.');

        $this->assertNothingWasSent(0, 0);
        self::assertSame($before, $this->remainingTokens($this->bob, $id), 'A 404 consumed a limiter token.');
    }

    public function testTheFourNotPublicListingsGiveOneIdenticalContactPage(): void
    {
        $ids = [$this->idFor('draft'), $this->idFor('withdrawn'), $this->idFor('unknown'), $this->idFor('malformed')];
        $this->signInAs($this->bob);

        $bodies = [];
        foreach ($ids as $id) {
            $this->client->request('GET', $this->contactPath($id));
            self::assertResponseStatusCodeSame(404, $id);
            $bodies[] = $this->normalised((string) $this->client->getResponse()->getContent(), $ids);
        }

        self::assertCount(1, array_unique($bodies), 'The contact 404s differ, so one of them leaks whether the listing exists.');
    }

    public function testAListingWithdrawnBetweenTheFormAndThePostIsTheSame404(): void
    {
        $this->signInAs($this->bob);
        $token = $this->contactToken($this->published);
        $this->db->executeStatement("UPDATE listing_listing SET status = 'withdrawn' WHERE id = ?", [$this->published->id()->toString()]);

        $this->postContact($this->published, 'Still there?', $token);

        self::assertResponseStatusCodeSame(404);
        $this->assertNothingWasSent(0, 0);
    }

    /** A real token for this session on the contact form's id, so a 404 can only come from the listing. */
    private function anyValidToken(): string
    {
        return $this->mintToken($this->client, 'form');
    }

    // ---------------------------------------------------------------- AC-9

    public function testTheSellerMessagingTheirOwnListingIs422WithTheirTextKeptAndNothingSent(): void
    {
        $this->signInAs($this->ann);
        $before = $this->remainingTokens($this->ann, $this->published);

        $page = $this->postContact($this->published, 'Talking to myself');

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('This is your own listing.', $this->pageText($page));
        self::assertSame('Talking to myself', $page->filter('textarea')->text());
        $this->assertNothingWasSent(0, 0);
        // Else a seller retrying their own listing drains its bucket and locks buyers out (verify MINOR).
        self::assertSame($before, $this->remainingTokens($this->ann, $this->published), 'An own-listing refusal consumed a limiter token.');
    }

    // ---------------------------------------------------------------- AC-10

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function refusedTexts(): iterable
    {
        yield 'blank' => ['  ', 'Write a message.'];
        yield '2001 characters' => [str_repeat('a', 2001), 'Keep your message under 2000 characters.'];
        yield 'an inner NUL' => ["Hi\0there", "Your message contains characters we can't send. Remove them and try again."];
        yield 'invalid UTF-8' => ["ab\xC3", "Your message contains characters we can't send. Remove them and try again."];
    }

    #[DataProvider('refusedTexts')]
    public function testARefusedTextIs422OnTheTextareaAndCostsNoToken(string $text, string $error): void
    {
        $this->signInAs($this->bob);
        $before = $this->remainingTokens($this->bob, $this->published);

        $page = $this->postContact($this->published, $text);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString($error, $this->textareaRowText($page), 'The error is not on the textarea.');
        $this->assertNothingWasSent(0, 0);
        self::assertSame($before, $this->remainingTokens($this->bob, $this->published));
    }

    public function testTheRefusedTextIsRenderedBackAndInvalidBytesAreScrubbed(): void
    {
        $this->signInAs($this->bob);

        $page = $this->postContact($this->published, "ab\xC3");

        self::assertResponseStatusCodeSame(422);
        self::assertTrue(mb_check_encoding((string) $this->client->getResponse()->getContent(), 'UTF-8'), 'The page contains invalid UTF-8.');
        self::assertStringStartsWith('ab', $page->filter('textarea')->text());

        $page = $this->postContact($this->published, str_repeat('é', 2001));
        self::assertSame(str_repeat('é', 2001), $page->filter('textarea')->text());
    }

    // ---------------------------------------------------------------- AC-11

    /**
     * @return iterable<string, array{?string}>
     */
    public static function badTokens(): iterable
    {
        yield 'a wrong token' => ['not-the-token'];
        yield 'no token' => [null];
    }

    #[DataProvider('badTokens')]
    public function testAMissingOrWrongTokenIs422WithTheCsrfErrorAndCostsNothing(?string $token): void
    {
        $this->signInAs($this->bob);
        $before = $this->remainingTokens($this->bob, $this->published);
        $fields = ['text' => 'Is it still available?'];
        if (null !== $token) {
            $fields['_token'] = $token;
        }

        $page = $this->client->request('POST', $this->contactPath($this->published), ['form' => $fields]);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('The CSRF token is invalid', $this->pageText($page));
        $this->assertNothingWasSent(0, 0);
        self::assertSame($before, $this->remainingTokens($this->bob, $this->published));
    }

    // ---------------------------------------------------------------- AC-13

    public function testAnExhaustedHourlyBucketIs429WithItsSentenceAndCarolFromTheSameIpStillSends(): void
    {
        $this->signInAs($this->bob);
        $this->exhaust('seller_contact_sender', $this->bob->id()->toString());
        $daily = $this->remaining('seller_contact_sender_daily', $this->bob->id()->toString());

        $page = $this->postContact($this->published, 'Is it still available?');

        self::assertResponseStatusCodeSame(429);
        self::assertStringContainsString('You have sent a lot of messages in the last hour. Please try again later.', $this->pageText($page));
        $this->assertNothingWasSent(0, 0);
        self::assertSame($daily, $this->remaining('seller_contact_sender_daily', $this->bob->id()->toString()), 'An hourly refusal consumed a daily token.');
        self::assertSame(20, $this->remaining('seller_contact_listing', $this->published->id()->toString()), 'An hourly refusal consumed a listing token.');

        $this->signInAs($this->carol);
        $this->postContact($this->published, 'Hello from Carol');
        self::assertResponseStatusCodeSame(303);
        $this->assertNothingWasSent(1, 1);
    }

    public function testAnExhaustedListingBucketIs429ForAnySenderButAnotherListingStillWorks(): void
    {
        $this->exhaust('seller_contact_listing', $this->published->id()->toString());

        $this->signInAs($this->bob);
        $page = $this->postContact($this->published, 'Is it still available?');
        self::assertResponseStatusCodeSame(429);
        self::assertStringContainsString('This listing has received a lot of messages today. Please try again later.', $this->pageText($page));

        $this->signInAs($this->carol);
        $this->postContact($this->published, 'And me?');
        self::assertResponseStatusCodeSame(429);
        $this->assertNothingWasSent(0, 0);

        $this->postContact($this->otherPublished, 'What about this one?');
        self::assertResponseStatusCodeSame(303);
        $this->assertNothingWasSent(1, 1);
    }

    public function testTheLimitersAreConfiguredAsTheSpecSays(): void
    {
        /** @var array{framework: array{rate_limiter: array<string, array<string, mixed>>}} $config */
        $config = Yaml::parseFile(\dirname(__DIR__, 3).'/config/packages/rate_limiter.yaml');
        $limiters = $config['framework']['rate_limiter'];

        self::assertSame(['policy' => 'sliding_window', 'limit' => 10, 'interval' => '1 hour'], $limiters['seller_contact_sender']);
        self::assertSame(['policy' => 'sliding_window', 'limit' => 20, 'interval' => '24 hours'], $limiters['seller_contact_sender_daily']);
        self::assertSame(['policy' => 'sliding_window', 'limit' => 20, 'interval' => '24 hours'], $limiters['seller_contact_listing']);
    }

    // ---------------------------------------------------------------- AC-22

    public function testAnExhaustedDailyBucketIs429WithItsSentenceAndCarolFromTheSameIpStillSends(): void
    {
        $this->signInAs($this->bob);
        $this->exhaust('seller_contact_sender_daily', $this->bob->id()->toString());
        self::assertSame(10, $this->remaining('seller_contact_sender', $this->bob->id()->toString()), 'The hourly bucket must be full for this case.');

        $page = $this->postContact($this->published, 'Is it still available?');

        self::assertResponseStatusCodeSame(429);
        self::assertStringContainsString('You have sent a lot of messages today. Please try again later.', $this->pageText($page));
        $this->assertNothingWasSent(0, 0);
        self::assertSame(20, $this->remaining('seller_contact_listing', $this->published->id()->toString()), 'A daily refusal consumed a listing token.');

        $this->signInAs($this->carol);
        $this->postContact($this->published, 'Hello from Carol');
        self::assertResponseStatusCodeSame(303);
        $this->assertNothingWasSent(1, 1);
    }

    public function testTheLimitersAreConsultedHourlyThenDailyThenListing(): void
    {
        $this->signInAs($this->bob);
        $this->exhaust('seller_contact_sender', $this->bob->id()->toString());
        $this->exhaust('seller_contact_sender_daily', $this->bob->id()->toString());
        $this->exhaust('seller_contact_listing', $this->published->id()->toString());

        $page = $this->postContact($this->published, 'Hi');

        self::assertStringContainsString('in the last hour', $this->pageText($page), 'With everything exhausted the hourly sentence comes first.');
    }

    // ---------------------------------------------------------------- AC-14

    public function testACrlfInTheTextStaysInTheBodyAndInjectsNoHeader(): void
    {
        $this->signInAs($this->bob);

        $this->postContact($this->published, "Hi\r\nBcc: eve@example.test\r\nSubject: x");

        self::assertResponseStatusCodeSame(303);
        self::assertEmailCount(1);
        $mail = $this->lastMail();
        self::assertSame([self::ANN_EMAIL], array_map(static fn ($a): string => $a->getAddress(), $mail->getTo()));
        self::assertFalse($mail->getHeaders()->has('Bcc'));
        self::assertSame('A muzbar member asked about “Fender Precision V”', $mail->getSubject());
        self::assertStringContainsString('Bcc: eve@example.test', (string) $mail->getTextBody());
        $event = self::getMailerEvent(0);
        self::assertNotNull($event);
        self::assertSame([self::ANN_EMAIL], array_map(static fn ($a): string => $a->getAddress(), $event->getEnvelope()->getRecipients()));
    }

    // ---------------------------------------------------------------- AC-15

    public function testMarkupInTheTextIsEscapedInTheHtmlPart(): void
    {
        $this->signInAs($this->bob);

        // AC-15's literal text carries an `https://` link, which L-26 now refuses in a first message
        // (see AnswerEnquiry's twin of this test, where links are allowed); the markup is the point.
        $this->postContact($this->published, '<script>alert(1)</script><b onclick="x()">x</b>');

        self::assertResponseStatusCodeSame(303);
        $html = $this->lastMail()->getHtmlBody();
        self::assertIsString($html);
        self::assertStringContainsString('&lt;script&gt;', $html);
        self::assertStringNotContainsString('<script', $html);
        self::assertStringNotContainsString('<b onclick', $html);
    }

    public function testLineBreaksRenderAsBrAfterEscaping(): void
    {
        $this->signInAs($this->bob);

        $this->postContact($this->published, "first <line>\nsecond line");

        $html = $this->lastMail()->getHtmlBody();
        self::assertIsString($html);
        self::assertMatchesRegularExpression('#first &lt;line&gt;<br\s*/?>\s*second line#', $html);
    }

    // ---------------------------------------------------------------- AC-24 (send half)

    public function testALinkInAFirstMessageIs422OnTheTextareaTextKeptNothingSentNoTokenSpent(): void
    {
        $this->signInAs($this->bob);
        $before = $this->remainingTokens($this->bob, $this->published);

        $page = $this->postContact($this->published, 'Photos at example.com?');

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString("Links aren't allowed in a first message.", $this->textareaRowText($page));
        self::assertSame('Photos at example.com?', $page->filter('textarea')->text());
        $this->assertNothingWasSent(0, 0);
        self::assertSame($before, $this->remainingTokens($this->bob, $this->published));
    }

    public function testAnEmailAddressInAFirstMessageIsALinkToo(): void
    {
        $this->signInAs($this->bob);

        $this->postContact($this->published, 'Write me at bob@gmail.com');

        self::assertResponseStatusCodeSame(422);
        $this->assertNothingWasSent(0, 0);
    }

    // ---------------------------------------------------------------- the one-session guards

    public function testTheSenderIsAlwaysTheSignedInMemberWhateverTheBodySays(): void
    {
        $this->signInAs($this->bob);
        $token = $this->contactToken($this->published);

        $this->client->request('POST', $this->contactPath($this->published), [
            'form' => ['text' => 'Hello', '_token' => $token],
            'buyer_id' => $this->carol->id()->toString(),
            'buyerId' => $this->carol->id()->toString(),
        ]);

        self::assertResponseStatusCodeSame(303);
        $row = $this->onlyEnquiryRow();
        self::assertNotNull($row);
        self::assertSame($this->bob->id()->toString(), $row['buyer_id']);
    }

    public function testTheListingIdIsCanonicalisedSoUpperCaseDoesNotEscapeTheListingBucket(): void
    {
        $this->signInAs($this->bob);
        $upper = strtoupper($this->published->id()->toString());

        $this->postContact($upper, 'Hello');

        self::assertResponseStatusCodeSame(303);
        self::assertSame(19, $this->remaining('seller_contact_listing', $this->published->id()->toString()), 'The listing bucket is keyed by the canonical id, not the spelling in the URL.');
    }
}
