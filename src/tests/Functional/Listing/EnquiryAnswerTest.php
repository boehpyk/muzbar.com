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

/**
 * seller-contact-relay, the answering half: AC-16 … AC-21 and AC-24's answer half, plus the failure
 * contract's "relay fails while sending" (plan D6, the other order).
 */
final class EnquiryAnswerTest extends WebTestCase
{
    use BuildsTheRelayFixture;
    use ClearsRateLimiters;
    use MailerAssertionsTrait;
    use ReadsListingPages;
    use RegistersAUserWithKnownCredentials;

    private const string ANSWERED = 'Your answer was sent. The buyer can now reply to you by email.';
    private const string REPLY_NOTE = 'Reply to this email to answer the seller — your reply will show them your email address.';

    protected function setUp(): void
    {
        $this->buildTheRelayFixture();
    }

    // ---------------------------------------------------------------- helpers

    private function answerToken(string $id): string
    {
        $crawler = $this->client->request('GET', $this->enquiryPath($id));
        self::assertResponseStatusCodeSame(200);
        $token = $crawler->filter('input[name="form[_token]"]')->attr('value');
        self::assertNotNull($token);

        return $token;
    }

    private function postAnswer(string $id, string $text, ?string $token = null): Crawler
    {
        $token ??= $this->answerToken($id);

        return $this->client->request('POST', $this->enquiryPath($id), ['form' => ['text' => $text, '_token' => $token]]);
    }

    private function pageText(Crawler $page): string
    {
        return trim(preg_replace('/\s+/', ' ', $page->filter('section.listing-relay-form')->text()) ?? '');
    }

    private function textareaRowText(Crawler $page): string
    {
        return trim(preg_replace('/\s+/', ' ', $page->filter('section.listing-relay-form textarea')->ancestors()->first()->text()) ?? '');
    }

    private function answeredAt(string $id): ?string
    {
        $value = $this->db->fetchOne('SELECT answered_at FROM listing_enquiry WHERE id = ?', [$id]);

        return \is_string($value) ? $value : null;
    }

    private function saidBy404(): string
    {
        $page = new Crawler((string) $this->client->getResponse()->getContent());

        return trim($page->filter('title')->text()).' | '.trim($page->filter('h1')->text());
    }

    // ---------------------------------------------------------------- AC-16

    public function testTheSellersPageNamesTheListingTheSentDateAndOffersTheAnswerForm(): void
    {
        $id = $this->bobEnquires();
        $this->db->executeStatement("UPDATE listing_enquiry SET sent_at = '2026-11-30 10:00:00+00' WHERE id = ?", [$id]);
        $this->signInAs($this->ann);

        $statements = $this->recordedRequest('GET', $this->enquiryPath($id));

        self::assertResponseStatusCodeSame(200);
        self::assertSelectorTextContains('h1', 'A buyer asked about "Fender Precision V"');
        self::assertSelectorTextContains('section.listing-relay-form', 'Sent on 30 Nov 2026');
        self::assertSelectorExists('textarea[name="form[text]"]');
        self::assertSelectorExists('input[name="form[_token]"]');
        self::assertSelectorTextContains('button[type="submit"]', 'Send answer');
        self::assertSelectorTextContains('.listing-relay-note', 'The buyer will get your answer by email with your email address as the reply address, so they can answer you directly.');
        $this->assertNoWrite($statements);
        self::assertSame(1, $this->enquiryCount());
        self::assertSame(0, $this->mailCount(), 'A GET sent a mail.');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function outsiders(): iterable
    {
        yield 'bob, the buyer' => ['bob'];
        yield 'carol' => ['carol'];
    }

    #[DataProvider('outsiders')]
    public function testAnyoneButTheSellerGetsTheOne404ForTheEnquiryAnUnknownIdAndAMalformedId(string $who): void
    {
        $id = $this->bobEnquires();
        $ids = [$id, '018f5b2a-0000-7000-8000-00000000dead', 'not-a-uuid'];
        $this->signInAs('bob' === $who ? $this->bob : $this->carol);

        $bodies = [];
        foreach ($ids as $candidate) {
            $this->client->request('GET', $this->enquiryPath($candidate));
            self::assertResponseStatusCodeSame(404, $candidate);
            $bodies[] = $this->normalised((string) $this->client->getResponse()->getContent(), $ids);
        }

        self::assertCount(1, array_unique($bodies), 'The 404s differ, so one of them leaks whether the enquiry exists.');
    }

    public function testTheNotFoundSaysTheSameThingToEveryOutsiderAndForAMalformedId(): void
    {
        $id = $this->bobEnquires();
        $this->signInAs($this->carol);
        $this->client->request('GET', $this->enquiryPath($id));
        $outsider = $this->saidBy404();

        $this->signInAs($this->bob);
        $this->client->request('GET', $this->enquiryPath('not-a-uuid'));

        self::assertSame($outsider, $this->saidBy404());
    }

    // ---------------------------------------------------------------- AC-17

    public function testAnnAnsweringRedirectsWithAFlashSetsAnsweredAtAndSendsOneMailToBobWithHerAddressAsReplyTo(): void
    {
        $id = $this->bobEnquires();
        $this->signInAs($this->ann);

        $this->postAnswer($id, 'Yes, still here.');

        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects($this->enquiryPath($id));
        self::assertNotNull($this->answeredAt($id));
        self::assertSame(1, $this->mailCount());
        $mail = $this->lastMail();
        $page = $this->client->followRedirect();
        self::assertStringContainsString(self::ANSWERED, $page->filter('.flash-success')->text());
        self::assertSame([self::BOB_EMAIL], array_map(static fn ($a): string => $a->getAddress(), $mail->getTo()));
        self::assertSame([self::ANN_EMAIL], array_map(static fn ($a): string => $a->getAddress(), $mail->getReplyTo()));
        $mailerFrom = $_SERVER['MAILER_FROM'] ?? $_ENV['MAILER_FROM'] ?? null;
        self::assertIsString($mailerFrom);
        self::assertSame([$mailerFrom], array_map(static fn ($a): string => $a->getAddress(), $mail->getFrom()));
        self::assertFalse($mail->getHeaders()->has('Cc'));
        self::assertFalse($mail->getHeaders()->has('Bcc'));
        self::assertSame('The seller of “Fender Precision V” answered', $mail->getSubject());
        foreach ([$mail->getTextBody(), $mail->getHtmlBody()] as $part) {
            self::assertIsString($part);
            self::assertStringContainsString('Yes, still here.', $part);
            self::assertStringContainsString(self::REPLY_NOTE, $part);
        }
    }

    public function testTheAnswerMailsEnvelopeNamesBobAlone(): void
    {
        $id = $this->bobEnquires();
        $this->signInAs($this->ann);

        $this->postAnswer($id, 'Yes, still here.');

        $events = self::getMailerEvents();
        $event = $events[\count($events) - 1];
        self::assertSame([self::BOB_EMAIL], array_map(static fn ($a): string => $a->getAddress(), $event->getEnvelope()->getRecipients()));
    }

    // ---------------------------------------------------------------- AC-18

    public function testASecondAnswerIs409ShowsTheDateAndNoFormSendsNothingAndKeepsAnsweredAt(): void
    {
        $id = $this->bobEnquires();
        $this->signInAs($this->ann);
        $this->postAnswer($id, 'Yes, still here.');
        $first = $this->answeredAt($id);
        $this->db->executeStatement("UPDATE listing_enquiry SET answered_at = '2026-12-01 09:00:00+00' WHERE id = ?", [$id]);
        $fixed = $this->answeredAt($id);
        self::assertNotNull($first);

        $page = $this->client->request('POST', $this->enquiryPath($id), ['form' => ['text' => 'Again', '_token' => $this->mintToken($this->client, 'form')]]);

        self::assertResponseStatusCodeSame(409);
        self::assertStringContainsString('You answered on 1 Dec 2026.', $this->pageText($page));
        self::assertCount(0, $page->filter('form textarea'));
        self::assertCount(0, $page->filter('button:contains("Send answer")'));
        self::assertSame(0, $this->mailCount());
        self::assertSame($fixed, $this->answeredAt($id), 'answered_at moved.');
    }

    public function testTheGetAfterTheAnswerShowsTheDateWithoutAForm(): void
    {
        $id = $this->bobEnquires();
        $this->signInAs($this->ann);
        $this->postAnswer($id, 'Yes, still here.');
        $this->db->executeStatement("UPDATE listing_enquiry SET answered_at = '2026-12-01 09:00:00+00' WHERE id = ?", [$id]);

        $page = $this->client->request('GET', $this->enquiryPath($id));

        self::assertResponseStatusCodeSame(200);
        self::assertSelectorTextContains('p.enquiry-answered', 'You answered on 1 Dec 2026.');
        self::assertCount(0, $page->filter('textarea'));
    }

    // ---------------------------------------------------------------- AC-19

    #[DataProvider('outsiders')]
    public function testAnOutsidersPostWithAValidTokenIsThe404SendsNothingAndLeavesTheEnquiryUnanswered(string $who): void
    {
        $id = $this->bobEnquires();
        $this->signInAs('bob' === $who ? $this->bob : $this->carol);

        $this->client->request('POST', $this->enquiryPath($id), [
            'form' => ['text' => 'I am not the seller', '_token' => $this->mintToken($this->client, 'form')],
            'seller_id' => $this->ann->id()->toString(),
            'sellerId' => $this->ann->id()->toString(),
        ]);

        self::assertResponseStatusCodeSame(404);
        self::assertSame(0, $this->mailCount());
        self::assertNull($this->answeredAt($id));
    }

    public function testThePostedSellerIdIsIgnoredTheSellerIsTheSession(): void
    {
        $id = $this->bobEnquires();
        $this->signInAs($this->ann);
        $token = $this->answerToken($id);

        $this->client->request('POST', $this->enquiryPath($id), [
            'form' => ['text' => 'Yes, still here.', '_token' => $token],
            'seller_id' => $this->carol->id()->toString(),
            'sellerId' => $this->carol->id()->toString(),
        ]);

        self::assertResponseStatusCodeSame(303);
        self::assertNotNull($this->answeredAt($id));
    }

    // ---------------------------------------------------------------- listing-expiry AC-13

    /** Bob enquires while P is live; the clock then passes P's expiry, and Ann (signed in) is on her enquiry page. */
    private function afterPExpires(): string
    {
        $id = $this->bobEnquires();
        $expiresAt = $this->published->expiresAt();
        self::assertNotNull($expiresAt);
        $this->clock->at($expiresAt->modify('+1 day'));
        $this->client->request('GET', '/listings/'.$this->published->id()->toString());
        self::assertResponseStatusCodeSame(404, 'The listing is not expired yet, so this test would prove nothing.');
        $this->signInAs($this->ann);

        return $id;
    }

    public function testAnnCanStillOpenAndAnswerAnEnquiryAfterTheListingExpired(): void
    {
        $id = $this->afterPExpires();

        $this->client->request('GET', $this->enquiryPath($id));
        self::assertResponseStatusCodeSame(200);

        $this->postAnswer($id, 'Yes, still here.');

        self::assertResponseStatusCodeSame(303);
        self::assertSame(1, $this->mailCount());
        self::assertNotNull($this->answeredAt($id));
    }

    public function testAnnCanStillReportAnEnquiryAfterTheListingExpired(): void
    {
        $id = $this->afterPExpires();
        $token = (string) $this->client->request('GET', $this->enquiryPath($id))->filter('form.enquiry-report input[name="_token"]')->attr('value');

        $this->client->request('POST', '/enquiries/'.$id.'/report', ['_token' => $token]);

        self::assertResponseStatusCodeSame(303);
        self::assertNotNull($this->db->fetchOne('SELECT reported_at FROM listing_enquiry WHERE id = ?', [$id]));
    }

    // ---------------------------------------------------------------- AC-20

    public function testAnnCanAnswerAfterWithdrawingTheListing(): void
    {
        $id = $this->bobEnquires();
        $this->db->executeStatement("UPDATE listing_listing SET status = 'withdrawn' WHERE id = ?", [$this->published->id()->toString()]);
        $this->signInAs($this->ann);

        $this->postAnswer($id, 'Sorry, sold.');

        self::assertResponseStatusCodeSame(303);
        self::assertSame(1, $this->mailCount());
        self::assertNotNull($this->answeredAt($id));
    }

    // ---------------------------------------------------------------- AC-21

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function refusedAnswers(): iterable
    {
        yield 'blank' => ["\n ", 'Write a message.'];
        yield '2001 characters' => [str_repeat('a', 2001), 'Keep your message under 2000 characters.'];
        yield 'an inner NUL' => ["Hi\0there", "Your message contains characters we can't send. Remove them and try again."];
        yield 'invalid UTF-8' => ["ab\xC3", "Your message contains characters we can't send. Remove them and try again."];
    }

    #[DataProvider('refusedAnswers')]
    public function testARefusedAnswerIs422OnTheTextareaAndWritesAndSendsNothing(string $text, string $error): void
    {
        $id = $this->bobEnquires();
        $this->signInAs($this->ann);

        $page = $this->postAnswer($id, $text);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString($error, $this->textareaRowText($page));
        self::assertTrue(mb_check_encoding((string) $this->client->getResponse()->getContent(), 'UTF-8'));
        self::assertNull($this->answeredAt($id));
        self::assertSame(0, $this->mailCount());
    }

    public function testAWrongCsrfTokenIs422WithTheFormsErrorAndWritesAndSendsNothing(): void
    {
        $id = $this->bobEnquires();
        $this->signInAs($this->ann);

        $page = $this->postAnswer($id, 'Yes, still here.', 'not-the-token');

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('The CSRF token is invalid', $this->pageText($page));
        self::assertNull($this->answeredAt($id));
        self::assertSame(0, $this->mailCount());
    }

    public function testWhenTheRelayFailsTheAnswerIsNotSavedAndARetryAfterTheRelayIsBackSucceeds(): void
    {
        $flaky = $this->installFlakyRelay();
        $id = $this->bobEnquires();
        $this->signInAs($this->ann);
        $flaky->fail();

        $this->client->request('POST', $this->enquiryPath($id), ['form' => ['text' => 'Yes, still here.', '_token' => $this->mintToken($this->client, 'form')]]);

        self::assertResponseStatusCodeSame(500);
        self::assertNull($this->answeredAt($id), 'answered_at was saved before the relay succeeded (plan D6: relay first, then save).');
        self::assertSame(0, $this->mailCount());

        $flaky->recover();
        $this->postAnswer($id, 'Yes, still here.');

        self::assertResponseStatusCodeSame(303);
        self::assertNotNull($this->answeredAt($id));
        self::assertSame(1, $this->mailCount());
    }

    /** The send half of plan D6: save first, so a failed relay leaves an inert row that no mail points at. */
    public function testWhenTheRelayFailsWhileSendingTheRowExistsButNoMailWasSent(): void
    {
        $flaky = $this->installFlakyRelay();
        $this->signInAs($this->bob);
        $token = $this->contactToken($this->published);
        $flaky->fail();

        $this->postContact($this->published, 'Is it still available?', $token);

        self::assertResponseStatusCodeSame(500);
        self::assertSame(1, $this->enquiryCount(), 'The enquiry is saved before the relay (plan D6: save first, then relay).');
        self::assertSame(0, $this->mailCount());
        $row = $this->onlyEnquiryRow();
        self::assertNotNull($row);
        self::assertNull($row['answered_at']);
    }

    // ---------------------------------------------------------------- AC-24 (answer half) and AC-15's twin

    public function testAnAnswerMayCarryALinkAndTheMailHasIt(): void
    {
        $id = $this->bobEnquires();
        $this->signInAs($this->ann);

        $this->postAnswer($id, 'More photos: https://ann-guitars.example/p');

        self::assertResponseStatusCodeSame(303);
        $mail = $this->lastMail();
        foreach ([$mail->getTextBody(), $mail->getHtmlBody()] as $part) {
            self::assertIsString($part);
            self::assertStringContainsString('https://ann-guitars.example/p', $part);
        }
    }

    public function testTheAnswersHtmlIsEscapedSoMarkupAndALinkInTheTextCannotInjectAnything(): void
    {
        $id = $this->bobEnquires();
        $this->signInAs($this->ann);

        $this->postAnswer($id, '<script>alert(1)</script><a href="https://evil.example">x</a> a&b');

        self::assertResponseStatusCodeSame(303);
        $html = $this->lastMail()->getHtmlBody();
        self::assertIsString($html);
        self::assertStringContainsString('&lt;script&gt;', $html);
        self::assertStringNotContainsString('<script', $html);
        self::assertStringNotContainsString('href="https://evil.example"', $html);
        self::assertStringContainsString('a&amp;b', $html);
    }

    public function testLineBreaksInTheAnswerRenderAsBr(): void
    {
        $id = $this->bobEnquires();
        $this->signInAs($this->ann);

        $this->postAnswer($id, "first\nsecond");

        $html = $this->lastMail()->getHtmlBody();
        self::assertIsString($html);
        self::assertMatchesRegularExpression('#first<br\s*/?>\s*second#', $html);
    }
}
