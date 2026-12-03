<?php

declare(strict_types=1);

namespace App\Tests\Functional\Notification;

use App\Domain\Identity\Entity\User;
use App\Tests\Fixture\QueryRecordingStatement;
use App\Tests\Support\BuildsTheAlertFixture;
use App\Tests\Support\ClearsRateLimiters;
use App\Tests\Support\ReadsListingPages;
use App\Tests\Support\RegistersAUserWithKnownCredentials;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Uid\Uuid;

/**
 * search-alert-subscribe AC-19 (the list, and its statement budget) and AC-20 (cancel). Statement
 * counts exclude the one `identity_user` SELECT, which is Symfony refreshing the signed-in user.
 */
final class SearchAlertListTest extends WebTestCase
{
    use BuildsTheAlertFixture;
    use ClearsRateLimiters;
    use ReadsListingPages;
    use RegistersAUserWithKnownCredentials;

    private const string CANCELLED = 'Alert cancelled.';
    private const string EXPIRED = 'Your session expired. Reload the page and try again.';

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

    /**
     * Subscribes, then moves the clock on, so "newest first" has an order to prove.
     *
     * @param array<string, mixed> $query
     */
    private function holdLater(User $who, array $query, int $minutes): string
    {
        $this->clock->at(new \DateTimeImmutable('2026-12-03 10:00:00 UTC +'.$minutes.' minutes'));

        return $this->holdAlert($who, $query);
    }

    /**
     * @return list<string> the statements `$act` ran, the signed-in user refresh excluded
     */
    private function statementsOf(callable $act): array
    {
        $pdo = $this->db->getNativeConnection();
        self::assertInstanceOf(\PDO::class, $pdo);

        QueryRecordingStatement::install($pdo);
        try {
            $act();
        } finally {
            $statements = QueryRecordingStatement::uninstall($pdo);
        }

        return array_values(array_filter($statements, static fn (string $sql): bool => !str_contains($sql, 'identity_user')));
    }

    /**
     * @return list<string>
     */
    private function descriptions(Crawler $page): array
    {
        return $page->filter('li.alert p.alert-description')->each(static fn (Crawler $p): string => trim($p->text()));
    }

    /**
     * What a 404 says. The test-env debug page embeds the calling test's own source and ids, so two
     * 404s from different call sites never match byte for byte: compare the part that is the answer.
     */
    private function saidBy404(): string
    {
        $page = new Crawler((string) $this->client->getResponse()->getContent());
        self::assertCount(0, $page->filter('li.alert'), 'A 404 must not render the alert list.');

        return trim($page->filter('title')->text()).' | '.trim($page->filter('h1')->text());
    }

    private function cancelToken(string $alertId): string
    {
        $page = $this->client->request('GET', '/alerts');
        $token = $page->filter('form[action="/alerts/'.$alertId.'/cancel"] input[name="_token"]')->attr('value');
        self::assertNotNull($token);

        return $token;
    }

    // ---------------------------------------------------------------- AC-19

    public function testAnnSeesExactlyHerThreeAlertsNewestFirstEachDescribed(): void
    {
        $this->holdLater($this->ann, $this->q0(), 0);
        $this->holdLater($this->ann, ['category' => $this->basses->id()->toString(), 'f' => [$this->leftHanded->id()->toString() => ['yes']]], 1);
        $this->holdLater($this->ann, ['q' => 'fuzz pedal'], 2);
        $this->holdLater($this->bob, ['q' => 'bobs private search'], 3);
        $this->signInAs($this->ann);

        $page = $this->client->request('GET', '/alerts');

        self::assertResponseStatusCodeSame(200);
        self::assertSame([
            '“fuzz pedal”',
            'Basses · Left-handed: Yes',
            'Basses · Brand: Fender · Strings: 5–6 strings · Price: up to 800 EUR · “jazz”',
        ], $this->descriptions($page));
        self::assertStringNotContainsString('bobs private search', (string) $this->client->getResponse()->getContent());
    }

    public function testEachEntryHasAViewSearchLinkAndACancelButton(): void
    {
        $this->holdAlert($this->ann, $this->q0());
        $this->signInAs($this->ann);

        $page = $this->client->request('GET', '/alerts');

        $entry = $page->filter('li.alert');
        self::assertCount(1, $entry);
        self::assertSame('View search', trim($entry->filter('a.alert-view')->text()));
        self::assertSame('Cancel', trim($entry->filter('form.alert-cancel button')->text()));
        self::assertSame('post', strtolower((string) $entry->filter('form.alert-cancel')->attr('method')));
        self::assertCount(1, $entry->filter('time'));
    }

    public function testAMemberWithNoAlertsSeesTheEmptyStateWithALinkToBrowse(): void
    {
        $this->holdAlert($this->bob, ['q' => 'not annas']);
        $this->signInAs($this->ann);

        $page = $this->client->request('GET', '/alerts');

        self::assertResponseStatusCodeSame(200);
        self::assertCount(0, $page->filter('li.alert'));
        self::assertCount(1, $page->filter('p.alert-list-empty a[href="/browse"]'));
    }

    public function testAnnsPageOfThreeAlertsStaysWithinTheStatementBudgetAndWritesNothing(): void
    {
        $this->holdLater($this->ann, $this->q0(), 0);
        $this->holdLater($this->ann, ['category' => $this->basses->id()->toString(), 'f' => [$this->leftHanded->id()->toString() => ['yes']]], 1);
        $this->holdLater($this->ann, ['q' => 'fuzz pedal'], 2);
        $this->holdLater($this->bob, $this->q0(), 3);
        $this->signInAs($this->ann);

        $statements = $this->statementsOf(fn () => $this->client->request('GET', '/alerts'));

        self::assertResponseStatusCodeSame(200);
        // 1 (her alerts, one query) + <= 2 per alert with a category (two have one) + 3 (outline, attribute labels, option labels).
        self::assertNotSame([], $statements);
        self::assertLessThanOrEqual(1 + 2 * 2 + 3, \count($statements), implode("\n", $statements));
        $this->assertNoWrite($statements);
    }

    public function testTheCapOfTwentyAlertsStaysWithinFortyFourStatementsAndLabelsAreReadOncePerPage(): void
    {
        $brand = $this->brand->id()->toString();
        $fender = $this->option($this->brand, 'Fender');
        for ($i = 1; $i <= 20; ++$i) {
            $this->holdLater($this->ann, ['category' => $this->basses->id()->toString(), 'f' => [$brand => [$fender]], 'q' => 'number '.$i], $i);
        }
        $this->signInAs($this->ann);

        $statements = $this->statementsOf(fn () => $this->client->request('GET', '/alerts'));

        self::assertResponseStatusCodeSame(200);
        self::assertCount(20, $this->client->getCrawler()->filter('li.alert'));
        self::assertLessThanOrEqual(1 + 2 * 20 + 3, \count($statements), implode("\n", $statements));
        $labelReads = array_filter($statements, static fn (string $sql): bool => str_contains($sql, "number_rules->>'unit' AS unit FROM catalog_attribute") || str_contains($sql, 'SELECT id, label FROM catalog_attribute_option'));
        self::assertCount(2, $labelReads, 'Attribute and option labels are read once each for the whole page, never per alert.');
        $this->assertNoWrite($statements);
    }

    /**
     * @param list<string> $statements
     */
    private function assertNoWrite(array $statements): void
    {
        foreach ($statements as $sql) {
            self::assertDoesNotMatchRegularExpression('/^\s*(INSERT|UPDATE|DELETE)\b/i', $sql);
        }
    }

    // ---------------------------------------------------------------- AC-20

    public function testAnnCancellingGets303WithTheFlashAndTheRowIsGone(): void
    {
        $id = $this->holdAlert($this->ann, $this->q0());
        $this->holdAlert($this->ann, ['q' => 'stays']);
        $this->signInAs($this->ann);

        $this->client->request('POST', '/alerts/'.$id.'/cancel', ['_token' => $this->cancelToken($id)]);

        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects('/alerts');
        $page = $this->client->followRedirect();
        self::assertSame(self::CANCELLED, trim($page->filter('p.flash.flash-success')->text()));
        self::assertFalse($this->db->fetchOne('SELECT 1 FROM notification_search_alert WHERE id = ?', [$id]));
        self::assertSame(1, $this->alertCount($this->ann), 'Only the one alert is cancelled.');
    }

    public function testAPausedAlertCancelsTheSameWay(): void
    {
        $id = $this->holdAlert($this->ann, $this->q0());
        $this->archiveOption($this->brand, 'Fender');
        $this->signInAs($this->ann);
        self::assertCount(1, $this->client->request('GET', '/alerts')->filter('.alert--paused'));

        $this->client->request('POST', '/alerts/'.$id.'/cancel', ['_token' => $this->cancelToken($id)]);

        self::assertResponseStatusCodeSame(303);
        self::assertSame(0, $this->alertCount());
    }

    public function testBobAnUnknownIdAMalformedIdAndASecondCancelAreOneIdentical404(): void
    {
        $annsAlert = $this->holdAlert($this->ann, $this->q0());
        $unknown = Uuid::v7()->toRfc4122();
        $bodies = [];

        $this->signInAs($this->bob);
        $this->client->request('GET', '/alerts');
        $this->client->request('POST', '/alerts/'.$annsAlert.'/cancel', ['_token' => $this->mintToken($this->client, 'search-alert-cancel-'.$annsAlert)]);
        self::assertResponseStatusCodeSame(404, 'Bob on Ann\'s alert');
        $bodies['bob'] = $this->saidBy404();
        self::assertSame(1, $this->alertCount($this->ann), 'Ann\'s row is intact.');

        foreach (['unknown' => $unknown, 'malformed' => 'not-a-uuid'] as $label => $id) {
            $this->client->request('POST', '/alerts/'.$id.'/cancel', ['_token' => $this->mintToken($this->client, 'search-alert-cancel-'.$id)]);
            self::assertResponseStatusCodeSame(404, $label);
            $bodies[$label] = $this->saidBy404();
        }

        $this->signInAs($this->ann);
        $this->client->request('GET', '/alerts');
        $this->client->request('POST', '/alerts/'.$annsAlert.'/cancel', ['_token' => $this->mintToken($this->client, 'search-alert-cancel-'.$annsAlert)]);
        self::assertResponseStatusCodeSame(303, 'Ann\'s own cancel');
        $this->client->request('POST', '/alerts/'.$annsAlert.'/cancel', ['_token' => $this->mintToken($this->client, 'search-alert-cancel-'.$annsAlert)]);
        self::assertResponseStatusCodeSame(404, 'Ann\'s second cancel');
        $bodies['second'] = $this->saidBy404();

        self::assertSame($bodies['bob'], $bodies['unknown']);
        self::assertSame($bodies['bob'], $bodies['malformed']);
        self::assertSame($bodies['bob'], $bodies['second']);
    }

    public function testAMissingOrWrongTokenIs422WithTheSessionExpiredSentenceAndNothingIsDeleted(): void
    {
        $id = $this->holdAlert($this->ann, $this->q0());
        $this->signInAs($this->ann);
        $this->client->request('GET', '/alerts');

        $page = $this->client->request('POST', '/alerts/'.$id.'/cancel');
        self::assertResponseStatusCodeSame(422);
        self::assertSame(self::EXPIRED, trim($page->filter('p.error[role="alert"]')->text()));

        $page = $this->client->request('POST', '/alerts/'.$id.'/cancel', ['_token' => 'wrong']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(self::EXPIRED, trim($page->filter('p.error[role="alert"]')->text()));

        $this->client->request('POST', '/alerts/'.$id.'/cancel', ['_token' => ['x']]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(1, $this->alertCount(), 'Nothing was deleted.');
    }

    public function testATokenForAnotherAlertDoesNotCancelThisOne(): void
    {
        $mine = $this->holdAlert($this->ann, $this->q0());
        $other = $this->holdAlert($this->ann, ['q' => 'other']);
        $this->signInAs($this->ann);

        $this->client->request('POST', '/alerts/'.$mine.'/cancel', ['_token' => $this->cancelToken($other)]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(2, $this->alertCount());
    }

    public function testAGetOfTheCancelUrlIs405(): void
    {
        $id = $this->holdAlert($this->ann, $this->q0());
        $this->signInAs($this->ann);

        $this->client->request('GET', '/alerts/'.$id.'/cancel');

        self::assertResponseStatusCodeSame(405);
        self::assertSame(1, $this->alertCount());
    }
}
