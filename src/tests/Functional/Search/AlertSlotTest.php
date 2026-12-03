<?php

declare(strict_types=1);

namespace App\Tests\Functional\Search;

use App\Tests\Support\BuildsTheAlertFixture;
use App\Tests\Support\ClearsRateLimiters;
use App\Tests\Support\RegistersAUserWithKnownCredentials;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * search-alert-subscribe AC-8 (the slot, anonymous) and AC-9 (the slot, signed in): the content of
 * `[data-search-alert-slot]` on a 0-result `/browse` page. Replaces `BrowseUiTest`'s deleted
 * "Nothing fills the slot yet" assertion.
 */
final class AlertSlotTest extends WebTestCase
{
    use BuildsTheAlertFixture;
    use ClearsRateLimiters;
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

    /**
     * @return array<int|string, mixed> the query `main.search-browse` says is this search
     */
    private function searchUrlOf(Crawler $page): array
    {
        return $this->queryOf((string) $page->filter('main.search-browse')->attr('data-search-url'));
    }

    /**
     * @param array<int|string, mixed> $value
     *
     * @return array<int|string, mixed> keys sorted and lists sorted, so two queries compare as sets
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
     * @return array<int|string, mixed> the hidden inputs of the slot's form (token excluded), read back as a query
     */
    private function hiddenInputsAsQuery(Crawler $form): array
    {
        $pairs = $form->filter('input[type="hidden"]')->each(static fn (Crawler $input): ?string => '_token' === $input->attr('name') ? null : rawurlencode((string) $input->attr('name')).'='.rawurlencode((string) $input->attr('value')));
        parse_str(implode('&', array_filter($pairs)), $query);

        return $query;
    }

    // ---------------------------------------------------------------- AC-8

    public function testAnAnonymousVisitorOnAZeroResultSearchGetsOneOverlayLinkBackToThisSearch(): void
    {
        $page = $this->browse($this->q0());

        self::assertResponseStatusCodeSame(200);
        $slot = $page->filter('[data-search-alert-slot]');
        self::assertCount(1, $slot);
        $links = $slot->filter('a[data-auth-overlay]');
        self::assertCount(1, $links);
        self::assertSame('Sign in to get an email when a match is listed', trim($links->text()));
        $href = html_entity_decode((string) $links->attr('href'));
        self::assertSame('/login', parse_url($href, \PHP_URL_PATH));
        $target = $this->queryOf($href)['_target_path'] ?? null;
        self::assertIsString($target);
        self::assertSame($page->filter('main.search-browse')->attr('data-search-url'), $target, 'The overlay must return to the whole search, not to /browse.');
    }

    public function testTheAnonymousSlotHasNoFormAndNoCsrfToken(): void
    {
        $slot = $this->browse($this->q0())->filter('[data-search-alert-slot]');

        self::assertCount(0, $slot->filter('form'));
        self::assertCount(0, $slot->filter('input'));
    }

    public function testTheAnonymousSlotStartsNoSession(): void
    {
        $this->browse($this->q0());

        self::assertSame([], $this->client->getResponse()->headers->getCookies());
    }

    // ---------------------------------------------------------------- AC-9

    public function testASignedInMemberGetsOneSubscribeFormPostingToAlerts(): void
    {
        $this->signInAs($this->ann);

        $page = $this->browse($this->q0());

        $form = $page->filter('[data-search-alert-slot] form.search-alert-subscribe');
        self::assertCount(1, $form);
        self::assertSame('post', strtolower((string) $form->attr('method')));
        self::assertSame('/alerts', $form->attr('action'));
        self::assertSame('Email me when a match is listed', trim($form->filter('button')->text()));
        self::assertCount(0, $page->filter('[data-search-alert-slot] a[data-auth-overlay]'));
    }

    public function testTheFormsHiddenInputsAreTheSurvivingQueryAndCarryExactlyOneToken(): void
    {
        $this->signInAs($this->ann);

        $page = $this->browse($this->q0());
        $form = $page->filter('form.search-alert-subscribe');

        self::assertSame(self::asSet($this->searchUrlOf($page)), self::asSet($this->hiddenInputsAsQuery($form)));
        self::assertSame(self::asSet($this->q0()), self::asSet($this->hiddenInputsAsQuery($form)), 'Q0 survives whole, so the form carries all of it.');
        self::assertCount(1, $form->filter('input[name="_token"]'));
        self::assertNotSame('', (string) $form->filter('input[name="_token"]')->attr('value'));
    }

    public function testTheFormNeverCarriesAPageEvenOnPageThree(): void
    {
        $this->signInAs($this->ann);

        $page = $this->browse($this->q0() + ['page' => '3']);

        $form = $page->filter('form.search-alert-subscribe');
        self::assertCount(1, $form);
        self::assertCount(0, $form->filter('input[name="page"]'));
        self::assertArrayNotHasKey('page', $this->hiddenInputsAsQuery($form));
    }

    public function testASearchWithNoCriteriaAtAllHasAnEmptySlotForAnonymousAndSignedIn(): void
    {
        $this->db->executeStatement('DELETE FROM listing_attribute_value');
        $this->db->executeStatement('DELETE FROM listing_listing');

        $anonymous = $this->client->request('GET', '/browse');
        self::assertCount(1, $anonymous->filter('[data-search-alert-slot]'), 'No published listing at all makes /browse a 0-result page.');
        self::assertSame('', trim($anonymous->filter('[data-search-alert-slot]')->html()));

        $this->signInAs($this->ann);
        $member = $this->client->request('GET', '/browse');
        self::assertCount(1, $member->filter('[data-search-alert-slot]'));
        self::assertSame('', trim($member->filter('[data-search-alert-slot]')->html()));
    }

    public function testAHostileParameterDoesNotReachTheSlotsForm(): void
    {
        $this->signInAs($this->ann);

        $page = $this->browse($this->q0() + ['junk' => 'x', 'f' => [$this->brand->id()->toString() => [$this->option($this->brand, 'Fender')], 'not-a-uuid' => ['x']]]);

        $query = $this->hiddenInputsAsQuery($page->filter('form.search-alert-subscribe'));
        self::assertArrayNotHasKey('junk', $query);
        self::assertSame(self::asSet($this->searchUrlOf($page)), self::asSet($query));
        self::assertStringNotContainsString('not-a-uuid', (string) $page->filter('form.search-alert-subscribe')->outerHtml());
    }
}
