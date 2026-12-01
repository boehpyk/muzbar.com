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
 * seller-contact-relay AC-26: "Report as spam" at the door — and AC-25's two independence claims (a
 * report neither blocks an answer nor is blocked by one) through the real routes.
 */
final class EnquiryReportTest extends WebTestCase
{
    use BuildsTheRelayFixture;
    use ClearsRateLimiters;
    use MailerAssertionsTrait;
    use ReadsListingPages;
    use RegistersAUserWithKnownCredentials;

    private const string THANKS = 'Thanks — your report was recorded.';
    private const string EXPIRED = 'Your session expired. Reload the page and try again.';

    protected function setUp(): void
    {
        $this->buildTheRelayFixture();
    }

    private function reportPath(string $id): string
    {
        return '/enquiries/'.$id.'/report';
    }

    private function reportedAt(string $id): ?string
    {
        $value = $this->db->fetchOne('SELECT reported_at FROM listing_enquiry WHERE id = ?', [$id]);

        return \is_string($value) ? $value : null;
    }

    private function answeredAt(string $id): ?string
    {
        $value = $this->db->fetchOne('SELECT answered_at FROM listing_enquiry WHERE id = ?', [$id]);

        return \is_string($value) ? $value : null;
    }

    /** The report form's own token, read from the seller's page. */
    private function reportToken(string $id): string
    {
        $crawler = $this->client->request('GET', $this->enquiryPath($id));
        self::assertResponseStatusCodeSame(200);
        $token = $crawler->filter('form.enquiry-report input[name="_token"]')->attr('value');
        self::assertNotNull($token);

        return $token;
    }

    private function postReport(string $id, ?string $token): Crawler
    {
        return $this->client->request('POST', $this->reportPath($id), null === $token ? [] : ['_token' => $token]);
    }

    private function saidBy404(): string
    {
        $page = new Crawler((string) $this->client->getResponse()->getContent());

        return trim($page->filter('title')->text()).' | '.trim($page->filter('h1')->text());
    }

    // ---------------------------------------------------------------- AC-26

    public function testTheSellersPageOffersTheReportButtonBeforeAnyReport(): void
    {
        $id = $this->bobEnquires();
        $this->signInAs($this->ann);

        $page = $this->client->request('GET', $this->enquiryPath($id));

        self::assertCount(1, $page->filter('form.enquiry-report[method="post"]'));
        self::assertSame($this->reportPath($id), $page->filter('form.enquiry-report')->attr('action'));
        self::assertSelectorTextContains('form.enquiry-report button', 'Report as spam');
        self::assertCount(0, $page->filter('p.enquiry-reported'));
    }

    public function testAnnReportingRedirectsWithAFlashRecordsTheInstantAndSendsNoMail(): void
    {
        $id = $this->bobEnquires();
        $this->signInAs($this->ann);

        $this->postReport($id, $this->reportToken($id));

        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects($this->enquiryPath($id));
        self::assertNotNull($this->reportedAt($id));
        self::assertSame(0, $this->mailCount(), 'A report sent a mail.');
        $page = $this->client->followRedirect();
        self::assertStringContainsString(self::THANKS, $page->filter('.flash-success')->text());
    }

    public function testAfterTheReportThePageSaysSoWithTheDateShowsNoButtonAndStillOffersTheAnswerForm(): void
    {
        $id = $this->bobEnquires();
        $this->signInAs($this->ann);
        $this->postReport($id, $this->reportToken($id));
        $this->db->executeStatement("UPDATE listing_enquiry SET reported_at = '2026-12-01 09:00:00+00' WHERE id = ?", [$id]);

        $page = $this->client->request('GET', $this->enquiryPath($id));

        self::assertSelectorTextContains('p.enquiry-reported', 'You reported this message as spam on 1 Dec 2026.');
        self::assertCount(0, $page->filter('form.enquiry-report'));
        self::assertCount(0, $page->filter('button:contains("Report as spam")'));
        self::assertCount(1, $page->filter('textarea[name="form[text]"]'), 'A report must not take the answer form away.');
    }

    public function testASecondReportIsTheSame303AndFlashAndKeepsTheFirstInstant(): void
    {
        $id = $this->bobEnquires();
        $this->signInAs($this->ann);
        $this->postReport($id, $this->reportToken($id));
        $this->db->executeStatement("UPDATE listing_enquiry SET reported_at = '2026-12-01 09:00:00+00' WHERE id = ?", [$id]);
        $first = $this->reportedAt($id);

        $this->postReport($id, $this->mintToken($this->client, 'enquiry-report-'.$id));

        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects($this->enquiryPath($id));
        self::assertSame($first, $this->reportedAt($id), 'The second report moved reported_at.');
        $page = $this->client->followRedirect();
        self::assertStringContainsString(self::THANKS, $page->filter('.flash-success')->text());
    }

    public function testReportingDrawsNothingFromAnyLimiter(): void
    {
        $id = $this->bobEnquires();
        $this->signInAs($this->ann);
        $before = $this->remainingTokens($this->ann, $this->published);

        $this->postReport($id, $this->reportToken($id));

        self::assertSame($before, $this->remainingTokens($this->ann, $this->published));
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
    public function testAnOutsidersReportWithAValidTokenIsThe404AndWritesNothing(string $who): void
    {
        $id = $this->bobEnquires();
        $ids = [$id, '018f5b2a-0000-7000-8000-00000000dead', 'not-a-uuid'];
        $this->signInAs('bob' === $who ? $this->bob : $this->carol);

        $bodies = [];
        $tokens = [];
        foreach ($ids as $candidate) {
            // The test env's debug 404 embeds the posted parameters, so the tokens are normalised away too.
            $tokens[] = $this->mintToken($this->client, 'enquiry-report-'.$candidate);
            $this->client->request('POST', $this->reportPath($candidate), ['_token' => end($tokens)]);
            self::assertResponseStatusCodeSame(404, $candidate);
            $bodies[] = $this->normalised((string) $this->client->getResponse()->getContent(), [...$tokens, ...$ids]);
        }

        self::assertCount(1, array_unique($bodies), 'The report 404s differ, so one of them leaks whether the enquiry exists.');
        self::assertNull($this->reportedAt($id));
        self::assertSame(0, $this->mailCount());
    }

    public function testTheReport404SaysWhatTheEnquiryPages404Says(): void
    {
        $id = $this->bobEnquires();
        $this->signInAs($this->carol);
        $this->client->request('GET', $this->enquiryPath($id));
        $page = $this->saidBy404();

        $this->client->request('POST', $this->reportPath($id), ['_token' => $this->mintToken($this->client, 'enquiry-report-'.$id)]);

        self::assertResponseStatusCodeSame(404);
        self::assertSame($page, $this->saidBy404());
    }

    public function testAnOutsiderWithAGarbageTokenStillGetsThe404NotAnEnquiryPage(): void
    {
        $id = $this->bobEnquires();
        $this->signInAs($this->carol);

        $this->postReport($id, 'garbage');

        self::assertResponseStatusCodeSame(404);
    }

    /**
     * @return iterable<string, array{?string}>
     */
    public static function badTokens(): iterable
    {
        yield 'a wrong token' => ['not-the-token'];
        yield 'no token' => [null];
    }

    #[DataProvider('badTokens')]
    public function testAMissingOrWrongTokenIs422OnTheEnquiryPageWithTheSessionExpiredLine(?string $token): void
    {
        $id = $this->bobEnquires();
        $this->signInAs($this->ann);

        $page = $this->postReport($id, $token);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString(self::EXPIRED, $page->filter('form.enquiry-report')->text());
        self::assertSelectorExists('h1');
        self::assertSelectorTextContains('h1', 'A buyer asked about "Fender Precision V"');
        self::assertNull($this->reportedAt($id));
        self::assertSame(0, $this->mailCount());
    }

    public function testATokenSentAsAnArrayIs422NotA400(): void
    {
        $id = $this->bobEnquires();
        $this->signInAs($this->ann);

        $this->client->request('POST', $this->reportPath($id), ['_token' => ['x']]);

        self::assertResponseStatusCodeSame(422);
        self::assertNull($this->reportedAt($id));
    }

    public function testAnotherEnquirysTokenDoesNotReportThisOne(): void
    {
        $id = $this->bobEnquires();
        $this->signInAs($this->ann);

        $this->postReport($id, $this->mintToken($this->client, 'enquiry-report-018f5b2a-0000-7000-8000-00000000dead'));

        self::assertResponseStatusCodeSame(422);
        self::assertNull($this->reportedAt($id));
    }

    public function testTheRefusedReportKeepsTheAnswerFormOnAnUnansweredEnquiry(): void
    {
        $id = $this->bobEnquires();
        $this->signInAs($this->ann);

        $page = $this->postReport($id, 'nope');

        self::assertCount(1, $page->filter('textarea[name="form[text]"]'));
    }

    public function testAnonymousIsSentToLoginAndNothingIsWritten(): void
    {
        $id = $this->bobEnquires();
        $this->client->getCookieJar()->clear();

        $this->client->request('POST', $this->reportPath($id), ['_token' => 'x']);

        self::assertResponseRedirects('/login');
        self::assertNull($this->reportedAt($id));
    }

    public function testAGetOfTheReportRouteIsA405ForTheSellerToo(): void
    {
        $id = $this->bobEnquires();
        $this->signInAs($this->ann);

        $this->client->request('GET', $this->reportPath($id));

        self::assertResponseStatusCodeSame(405);
        self::assertNull($this->reportedAt($id));
    }

    // ---------------------------------------------------------------- AC-25 through the doors

    public function testAReportedEnquiryCanStillBeAnswered(): void
    {
        $id = $this->bobEnquires();
        $this->signInAs($this->ann);
        $this->postReport($id, $this->reportToken($id));
        $reported = $this->reportedAt($id);

        $this->client->request('POST', $this->enquiryPath($id), ['form' => ['text' => 'Sorry, no thanks.', '_token' => $this->mintToken($this->client, 'form')]]);

        self::assertResponseStatusCodeSame(303);
        self::assertSame(1, $this->mailCount());
        self::assertNotNull($this->answeredAt($id));
        self::assertSame($reported, $this->reportedAt($id));
    }

    public function testAnAnsweredEnquiryCanStillBeReported(): void
    {
        $id = $this->bobEnquires();
        $this->signInAs($this->ann);
        $this->client->request('POST', $this->enquiryPath($id), ['form' => ['text' => 'Yes.', '_token' => $this->mintToken($this->client, 'form')]]);
        self::assertResponseStatusCodeSame(303);
        $answered = $this->answeredAt($id);

        $page = $this->client->request('GET', $this->enquiryPath($id));
        self::assertCount(1, $page->filter('form.enquiry-report'), 'An answered enquiry offers the report button too.');
        $this->postReport($id, $this->reportToken($id));

        self::assertResponseStatusCodeSame(303);
        self::assertNotNull($this->reportedAt($id));
        self::assertSame($answered, $this->answeredAt($id));
        self::assertSame(0, $this->mailCount());
    }
}
