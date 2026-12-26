<?php

declare(strict_types=1);

namespace App\Tests\Functional\Notification;

use App\Application\Notification\Command\MatchSearchAlerts;
use App\Application\Notification\Handler\MatchSearchAlertsHandler;
use App\Infrastructure\Notification\Http\UnsubscribeLinks;
use App\Tests\Factory\ListingFactory;
use App\Tests\Support\BuildsTheAlertFixture;
use App\Tests\Support\ClearsRateLimiters;
use App\Tests\Support\RegistersAUserWithKnownCredentials;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Mime\Email;

/**
 * search-alert-match AC-17 (content and privacy) and AC-18 (the one-click headers): the one mail a
 * match produces, through the real handler and the real adapter. Ann holds Q0-like criteria
 * (Basses, Brand Fender, EUR ≤ 800); Bob sells a matching listing and has a phone and a Telegram
 * handle he shows on it.
 */
final class AlertMailTest extends WebTestCase
{
    use BuildsTheAlertFixture;
    use ClearsRateLimiters;
    use RegistersAUserWithKnownCredentials;

    private const string TITLE = 'Fender Jazz “Bass” & Co';
    private const string PHONE = '+4915112345678';
    private const string TELEGRAM = 'bobsbasses';

    private string $listing;
    private string $alertId;

    protected function setUp(): void
    {
        $this->buildTheAlertFixture();
        $this->alertId = $this->holdAlert($this->ann, [
            'category' => $this->basses->id()->toString(),
            'f' => [$this->brand->id()->toString() => [$this->option($this->brand, 'Fender')]],
            'price' => ['currency' => 'EUR', 'max' => '800'],
        ]);
        $this->listing = ListingFactory::new()->inCategory($this->basses)->soldBy($this->bob)->titled(self::TITLE)
            ->withValues([$this->brand->id()->toString() => $this->option($this->brand, 'Fender')])->pricedAt('500.00')->published()->create()->id()->toString();
        $this->db->executeStatement('INSERT INTO listing_seller_profile (seller_id, phone, phone_shown, telegram, telegram_shown) VALUES (?, ?, true, ?, true)', [$this->bob->id()->toString(), self::PHONE, self::TELEGRAM]);
    }

    protected function tearDown(): void
    {
        $this->clearRateLimiterPool();
        parent::tearDown();
    }

    private function mail(): Email
    {
        $handler = self::getContainer()->get(MatchSearchAlertsHandler::class);
        self::assertInstanceOf(MatchSearchAlertsHandler::class, $handler);
        $handler(new MatchSearchAlerts($this->listing, $this->bob->id()->toString()));

        self::assertEmailCount(1);
        $mail = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $mail);

        return $mail;
    }

    private function everythingIn(Email $mail): string
    {
        return $mail->getHeaders()->toString().(string) $mail->getTextBody().(string) $mail->getHtmlBody();
    }

    private function unsubscribeUrl(): string
    {
        $links = self::getContainer()->get(UnsubscribeLinks::class);
        self::assertInstanceOf(UnsubscribeLinks::class, $links);

        return 'http://localhost/unsubscribe/alert/'.$this->alertId.'/'.$links->tokenFor($this->alertId);
    }

    // ---------------------------------------------------------------- AC-17

    public function testTheMailGoesToTheSubscriberAloneWithNoReplyToCcOrBcc(): void
    {
        $mail = $this->mail();

        self::assertSame([$this->ann->email()->toString()], array_map(static fn ($a): string => $a->getAddress(), $mail->getTo()));
        self::assertSame([], $mail->getReplyTo());
        self::assertSame([], $mail->getCc());
        self::assertSame([], $mail->getBcc());
        self::assertFalse($mail->getHeaders()->has('Reply-To'));
    }

    /** listing-photos AC-29: a listing with a cover is mailed without a picture. */
    public function testAListingsPhotoIsNotInTheMail(): void
    {
        $key = str_repeat('a', 32);
        $this->db->executeStatement('UPDATE listing_listing SET photos = ? WHERE id = ?', ['[{"key": "'.$key.'", "width": 10, "height": 10}]', $this->listing]);

        $everything = $this->everythingIn($this->mail());

        self::assertStringNotContainsString($key, $everything);
        self::assertStringNotContainsStringIgnoringCase('<img', $everything);
    }

    public function testTheSubjectNamesTheListingTitle(): void
    {
        self::assertSame('New on muzbar: “'.self::TITLE.'”', $this->mail()->getSubject());
    }

    public function testBothPartsCarryTitlePriceAndEveryAbsoluteLink(): void
    {
        $mail = $this->mail();
        $search = 'http://localhost/browse?'.http_build_query(['category' => $this->basses->id()->toString(), 'f' => [$this->brand->id()->toString() => [$this->option($this->brand, 'Fender')]], 'price' => ['currency' => 'EUR', 'max' => '800']]);

        foreach (['text' => (string) $mail->getTextBody(), 'html' => html_entity_decode((string) $mail->getHtmlBody())] as $part => $body) {
            self::assertStringContainsString('Fender Jazz', $body, $part.': title');
            self::assertStringContainsString('500.00 EUR', $body, $part.': price with currency');
            self::assertStringContainsString('http://localhost/listings/'.$this->listing, $body, $part.': listing link');
            self::assertStringContainsString('http://localhost/alerts', $body, $part.': manage link');
            self::assertStringContainsString($this->unsubscribeUrl(), $body, $part.': unsubscribe link');
            self::assertStringContainsString('http://localhost/browse?', $body, $part.': search link');
            self::assertSame(
                $this->normalisedQuery($search),
                $this->normalisedQuery($this->searchLinkIn($body)),
                $part.': the search link must carry the alert\'s criteria',
            );
        }
    }

    /**
     * @return array<int|string, mixed>
     */
    private function normalisedQuery(string $url): array
    {
        parse_str((string) parse_url($url, \PHP_URL_QUERY), $query);

        return $query;
    }

    private function searchLinkIn(string $body): string
    {
        self::assertSame(1, preg_match('#http://localhost/browse\?[^\s"<>]+#', $body, $m));

        return $m[0] ?? '';
    }

    public function testNothingAboutTheSellerIsInAnyHeaderOrPart(): void
    {
        $everything = $this->everythingIn($this->mail());

        foreach ([$this->bob->email()->toString(), self::PHONE, self::TELEGRAM, $this->bob->id()->toString()] as $secret) {
            self::assertStringNotContainsString($secret, $everything);
        }
    }

    // ---------------------------------------------------------------- AC-18

    public function testTheOneClickHeadersCarryTheSameAbsoluteLinkAsTheBody(): void
    {
        $mail = $this->mail();

        self::assertSame('<'.$this->unsubscribeUrl().'>', $mail->getHeaders()->get('List-Unsubscribe')?->getBodyAsString());
        self::assertSame('List-Unsubscribe=One-Click', $mail->getHeaders()->get('List-Unsubscribe-Post')?->getBodyAsString());
        self::assertStringContainsString($this->unsubscribeUrl(), (string) $mail->getTextBody());
    }

    public function testTheHeadersAppearExactlyOnceEachInTheRawMessage(): void
    {
        $raw = $this->mail()->getHeaders()->toString();

        self::assertSame(1, preg_match_all('/^List-Unsubscribe: <http:\/\/localhost\/unsubscribe\/alert\/[0-9a-f-]{36}\/[A-Za-z0-9_-]{43}>\r?$/m', $raw));
        self::assertSame(1, preg_match_all('/^List-Unsubscribe-Post: List-Unsubscribe=One-Click\r?$/m', $raw));
    }
}
