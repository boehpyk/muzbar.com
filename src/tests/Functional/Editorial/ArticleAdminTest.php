<?php

declare(strict_types=1);

namespace App\Tests\Functional\Editorial;

use App\Domain\Editorial\ValueObject\ArticleKind;
use App\Tests\Factory\ArticleFactory;
use App\Tests\Fixture\MovableClock;
use App\Tests\Fixture\QueryRecordingStatement;
use App\Tests\Support\ClearsRateLimiters;
use App\Tests\Support\MintsCsrfTokens;
use App\Tests\Support\ReadsSentryEvents;
use App\Tests\Support\RegistersAUserWithKnownCredentials;
use App\Tests\Support\SignsInThroughTheLoginForm;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * editorial-articles AC-12 … AC-21 and AC-32 over HTTP, against the real database (DAMA). Ada is a
 * verified member with `ROLE_ADMIN` (granted before sign-in), Bob a verified member without it. One
 * `KernelBrowser` per test; rows are read back through DBAL, never an identity map.
 */
final class ArticleAdminTest extends WebTestCase
{
    use ClearsRateLimiters;
    use MintsCsrfTokens;
    use ReadsSentryEvents;
    use RegistersAUserWithKnownCredentials;
    use SignsInThroughTheLoginForm;

    private const string PASSWORD = 'a-correct-password-1';
    private const string UNKNOWN_ID = '0193a000-0000-7000-8000-00000000dead';
    private const string TITLE = 'Fender opens a Gothenburg store';

    private KernelBrowser $client;
    private Connection $db;
    private MovableClock $clock;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->clock = MovableClock::install(self::getContainer());
        $this->clearRateLimiterPool();
        $db = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $db);
        $this->db = $db;
    }

    // ---------------------------------------------------------------- helpers

    private function signInAsAda(): void
    {
        $this->registerUserWithKnownCredentials('ada@example.com', self::PASSWORD, verified: true, admin: true);
        $this->signInThroughTheLoginForm($this->client, 'ada@example.com', self::PASSWORD);
    }

    private function signInAsBob(): void
    {
        $this->registerUserWithKnownCredentials('bob@example.com', self::PASSWORD, verified: true);
        $this->signInThroughTheLoginForm($this->client, 'bob@example.com', self::PASSWORD);
    }

    /** @return array<string, string> the spec's valid input */
    private function valid(): array
    {
        return [
            'kind' => 'news',
            'title' => self::TITLE,
            'slug' => '',
            'lede' => 'The first Fender-run shop in Scandinavia opens on Saturday.',
            'text' => "## Opening day\n\nDoors open at **10:00**. See [the map](https://www.openstreetmap.org/).\n",
        ];
    }

    /**
     * GETs `$path` for the form's CSRF token, then POSTs `$fields` plus the clicked `$button`.
     *
     * @param array<string, string> $fields
     */
    private function submit(string $path, array $fields, string $button = 'save', ?string $token = null): Crawler
    {
        $page = $this->client->request('GET', $path);
        $csrf = $page->filter('input[name="article_form[_token]"]')->attr('value');
        self::assertNotNull($csrf, 'The form renders no CSRF token.');

        return $this->client->request('POST', $path, ['article_form' => $fields + [$button => '', '_token' => $token ?? $csrf]]);
    }

    /** @param array<string, string> $fields */
    private function create(array $fields, string $button = 'save'): Crawler
    {
        return $this->submit('/admin/articles/new', $fields, $button);
    }

    /** @param array<string, string> $fields */
    private function edit(string $id, array $fields, string $button = 'save'): Crawler
    {
        return $this->submit('/admin/articles/'.$id.'/edit', $fields, $button);
    }

    /**
     * @param array<string, string> $changes
     *
     * @return array<string, string> an edit payload for the stored article, with `$changes` on top
     */
    private function editPayload(array $changes = []): array
    {
        return $changes + [
            'title' => 'A revised title',
            'slug' => '',
            'lede' => 'A revised lede.',
            'text' => 'A revised text.',
        ];
    }

    private function newsDraft(string $slug = 'store'): string
    {
        return ArticleFactory::new()->slugged($slug)->create()->id()->toString();
    }

    private function published(string $slug = 'store', ArticleKind $kind = ArticleKind::News): string
    {
        return ArticleFactory::new()->ofKind($kind)->slugged($slug)->published()->create()->id()->toString();
    }

    private function unpublished(string $slug = 'store'): string
    {
        return ArticleFactory::new()->slugged($slug)->unpublished()->create()->id()->toString();
    }

    /** @return array<string, mixed>|null */
    private function row(string $id): ?array
    {
        $row = $this->db->fetchAssociative('SELECT * FROM editorial_article WHERE id = ?', [$id]);

        return false === $row ? null : $row;
    }

    private function rows(): int
    {
        $count = $this->db->fetchOne('SELECT count(*) FROM editorial_article');
        self::assertIsInt($count);

        return $count;
    }

    /** @return array<string, mixed> */
    private function onlyRow(): array
    {
        $rows = $this->db->fetchAllAssociative('SELECT * FROM editorial_article');
        self::assertCount(1, $rows);

        return $rows[0];
    }

    /** @return list<array<string, mixed>> every row, to prove a refusal left the table as it was */
    private function table(): array
    {
        return $this->db->fetchAllAssociative('SELECT * FROM editorial_article ORDER BY id');
    }

    /** The text of the form row that holds `$field` (label, errors, widget and help). */
    private function rowText(Crawler $page, string $field): string
    {
        $widget = $page->filter('[id="article_form_'.$field.'"]');
        self::assertCount(1, $widget, 'No widget for '.$field);

        return (string) preg_replace('/\s+/', ' ', $widget->ancestors()->first()->text());
    }

    private function valueOf(Crawler $page, string $field): string
    {
        $widget = $page->filter('[id="article_form_'.$field.'"]');
        self::assertCount(1, $widget, 'No widget for '.$field);
        $node = $widget->getNode(0);
        self::assertNotNull($node);

        return 'textarea' === $node->nodeName ? trim($node->textContent, "\n") : (string) $widget->attr('value');
    }

    /**
     * @return list<string> every SQL statement the request sent, without the per-request user refresh
     */
    private function recorded(string $method, string $path): array
    {
        $pdo = $this->db->getNativeConnection();
        self::assertInstanceOf(\PDO::class, $pdo);

        QueryRecordingStatement::install($pdo);
        try {
            $this->client->request($method, $path);
        } finally {
            $sql = QueryRecordingStatement::uninstall($pdo);
        }

        return array_values(array_filter($sql, static fn (string $s): bool => !str_contains($s, 'identity_user')));
    }

    private function logFile(): string
    {
        return self::getContainer()->getParameter('kernel.logs_dir').'/test.log';
    }

    private function logSize(): int
    {
        clearstatcache(true, $this->logFile());

        return is_file($this->logFile()) ? (int) filesize($this->logFile()) : 0;
    }

    private function logSince(int $offset): string
    {
        return is_file($this->logFile()) ? (string) file_get_contents($this->logFile(), false, null, $offset) : '';
    }

    private function flashes(): string
    {
        return (string) preg_replace('/\s+/', ' ', $this->client->followRedirect()->filter('.flash')->text());
    }

    // ---------------------------------------------------------------- AC-12

    public function testCreatingADraftStoresTheRowRedirectsToItsEditPageAndFlashes(): void
    {
        $this->signInAsAda();

        $this->create($this->valid());

        self::assertResponseStatusCodeSame(303);
        $row = $this->onlyRow();
        self::assertIsString($row['id']);
        self::assertResponseRedirects('/admin/articles/'.$row['id'].'/edit');
        self::assertSame('news', $row['kind']);
        self::assertSame('fender-opens-a-gothenburg-store', $row['slug']);
        self::assertSame('draft', $row['status']);
        self::assertNull($row['published_at']);
        self::assertSame(self::TITLE, $row['title']);
        self::assertSame("## Opening day\n\nDoors open at **10:00**. See [the map](https://www.openstreetmap.org/).", $row['text']);
        self::assertSame('7', $row['id'][14], 'The id is a UUIDv7.');
        self::assertSame('Article saved as a draft.', $this->flashes());
    }

    public function testAnAmpersandInTheTitleDerivesAndNotAnd(): void
    {
        $this->signInAsAda();

        $this->create(['title' => 'Bass & Guitars'] + $this->valid());

        self::assertResponseStatusCodeSame(303);
        self::assertSame('bass-guitars', $this->onlyRow()['slug']);
    }

    public function testATypedSlugIsStoredLowerCased(): void
    {
        $this->signInAsAda();

        $this->create(['slug' => 'Fender-Store'] + $this->valid());

        self::assertResponseStatusCodeSame(303);
        self::assertSame('fender-store', $this->onlyRow()['slug']);
    }

    public function testATitleDerivingNoSlugWithABlankSlugIsA422OnTheSlugAndWritesNothing(): void
    {
        $this->signInAsAda();

        $page = $this->create(['title' => '!!!'] + $this->valid());

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Enter a slug: one could not be derived from this title.', $this->rowText($page, 'slug'));
        self::assertSame(0, $this->rows());
    }

    // ---------------------------------------------------------------- AC-13

    /**
     * @return iterable<string, array{array<string, string>, string, string}>
     */
    public static function refusals(): iterable
    {
        yield 'blank title' => [['title' => ''], 'title', 'Enter a title of 1–150 characters, on one line.'];
        yield 'title with a trailing NUL (the form must not trim it away)' => [['title' => "Title\0"], 'title', 'Enter a title of 1–150 characters, on one line.'];
        yield 'title over 150' => [['title' => str_repeat('a', 151)], 'title', 'Enter a title of 1–150 characters, on one line.'];
        yield 'blank lede' => [['lede' => ''], 'lede', 'Enter a lede of 1–300 characters, as one paragraph without line breaks.'];
        yield 'lede over 300' => [['lede' => str_repeat('a', 301)], 'lede', 'Enter a lede of 1–300 characters, as one paragraph without line breaks.'];
        yield 'lede with a line break' => [['lede' => "One\nTwo"], 'lede', 'Enter a lede of 1–300 characters, as one paragraph without line breaks.'];
        yield 'blank text' => [['text' => " \n\t "], 'text', 'Write the article text.'];
        yield 'text with a control character' => [['text' => "# Hi\x07"], 'text', 'The text contains characters that aren\'t allowed.'];
        yield 'malformed slug' => [['slug' => 'a--b'], 'slug', 'Use lower-case letters, digits and single hyphens (max 100).'];
        yield 'slug over 100' => [['slug' => str_repeat('a', 101)], 'slug', 'Use lower-case letters, digits and single hyphens (max 100).'];
        yield 'slug with a trailing NUL' => [['slug' => "abc\0"], 'slug', 'Use lower-case letters, digits and single hyphens (max 100).'];
        yield 'a tampered kind' => [['kind' => 'review'], 'kind', 'Choose news, article, brand or model.'];
    }

    /**
     * @param array<string, string> $override
     */
    #[DataProvider('refusals')]
    public function testARefusedCreateIs422WithTheMessageOnItsFieldAndWritesNothing(array $override, string $field, string $message): void
    {
        $this->signInAsAda();

        $page = $this->create($override + $this->valid());

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString($message, $this->rowText($page, $field));
        self::assertSame(0, $this->rows());
        // Ada's input for every other field is intact.
        foreach (['title', 'lede', 'text'] as $other) {
            if ($other !== $field) {
                self::assertSame(trim($this->valid()[$other]), $this->valueOf($page, $other));
            }
        }
    }

    public function testAnUnchosenKindIsA422OnTheKind(): void
    {
        $this->signInAsAda();
        $fields = $this->valid();
        unset($fields['kind']);

        $page = $this->create($fields);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Choose news, article, brand or model.', $this->rowText($page, 'kind'));
        self::assertSame(0, $this->rows());
    }

    public function testABadFormTokenIsA422WithTheCsrfErrorAndWritesNothing(): void
    {
        $this->signInAsAda();

        $page = $this->submit('/admin/articles/new', $this->valid(), 'save', 'wrong');

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('CSRF token is invalid', $page->filter('body')->text());
        self::assertSame(0, $this->rows());
    }

    public function testARefusedEditIs422KeepsTheInputAndChangesNothing(): void
    {
        $this->signInAsAda();
        $id = $this->newsDraft();
        $before = $this->table();

        $page = $this->edit($id, $this->editPayload(['lede' => "One\nTwo"]));

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Enter a lede of 1–300 characters', $this->rowText($page, 'lede'));
        self::assertSame('A revised title', $this->valueOf($page, 'title'));
        self::assertSame($before, $this->table());
    }

    // ---------------------------------------------------------------- AC-14

    /**
     * @return iterable<string, array{ArticleKind, string}>
     */
    public static function takenWording(): iterable
    {
        yield 'news' => [ArticleKind::News, '“store” is already used by another news article.'];
        yield 'general' => [ArticleKind::General, '“store” is already used by another article.'];
        yield 'brand' => [ArticleKind::Brand, '“store” is already used by another brand article.'];
        yield 'model' => [ArticleKind::Model, '“store” is already used by another model article.'];
    }

    #[DataProvider('takenWording')]
    public function testASlugTakenWithinTheKindIsA422OnTheSlugAndNoInsertIsIssued(ArticleKind $kind, string $message): void
    {
        $this->signInAsAda();
        ArticleFactory::new()->ofKind($kind)->slugged('store')->create();
        $page = $this->client->request('GET', '/admin/articles/new');
        $csrf = (string) $page->filter('input[name="article_form[_token]"]')->attr('value');

        $pdo = $this->db->getNativeConnection();
        self::assertInstanceOf(\PDO::class, $pdo);
        QueryRecordingStatement::install($pdo);
        try {
            $page = $this->client->request('POST', '/admin/articles/new', ['article_form' => ['kind' => $kind->value, 'slug' => 'store', 'save' => '', '_token' => $csrf] + $this->valid()]);
        } finally {
            $sql = QueryRecordingStatement::uninstall($pdo);
        }

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString($message, $this->rowText($page, 'slug'));
        self::assertSame(1, $this->rows());
        foreach ($sql as $statement) {
            self::assertStringNotContainsString('INSERT', $statement, 'The pre-check answered; the INSERT must never have been tried.');
        }
    }

    public function testTheSameSlugInAnotherKindIsAccepted(): void
    {
        $this->signInAsAda();
        ArticleFactory::new()->slugged('store')->create();

        $this->create(['kind' => 'brand', 'slug' => 'store'] + $this->valid());

        self::assertResponseStatusCodeSame(303);
        self::assertSame(2, $this->rows());
    }

    public function testASlugHeldByAnUnpublishedOrDraftArticleIsStillTaken(): void
    {
        $this->signInAsAda();
        $this->unpublished('store');

        $page = $this->create(['slug' => 'store'] + $this->valid());

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('already used by another news article', $this->rowText($page, 'slug'));
    }

    public function testRevisingADraftsSlugToATakenOneIsTheSame422AndChangesNothing(): void
    {
        $this->signInAsAda();
        $this->newsDraft('store');
        $mine = $this->newsDraft('mine');
        $before = $this->table();

        $page = $this->edit($mine, $this->editPayload(['slug' => 'store']));

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('“store” is already used by another news article.', $this->rowText($page, 'slug'));
        self::assertSame($before, $this->table());
    }

    public function testRevisingADraftKeepingItsOwnSlugIsNotATakenSlug(): void
    {
        $this->signInAsAda();
        $id = $this->newsDraft('store');

        $this->edit($id, $this->editPayload(['slug' => 'store']));

        self::assertResponseStatusCodeSame(303);
        self::assertSame('A revised title', $this->row($id)['title'] ?? null);
    }

    // ---------------------------------------------------------------- AC-16

    public function testSaveAndPublishPublishesAtTheClocksNowAndTheEditsGoLiveOnTheNextGet(): void
    {
        $this->signInAsAda();
        $id = $this->newsDraft('store');
        $this->clock->at(new \DateTimeImmutable('2030-03-04 09:30:00'));

        $this->edit($id, $this->editPayload(['slug' => 'store']), 'publish');

        self::assertResponseRedirects('/admin/articles/'.$id.'/edit', 303);
        self::assertSame('Article published.', $this->flashes());
        $row = $this->row($id);
        self::assertSame('published', $row['status'] ?? null);
        self::assertIsString($row['published_at'] ?? null);
        self::assertEquals(new \DateTimeImmutable('2030-03-04 09:30:00+00:00'), new \DateTimeImmutable($row['published_at']));

        $this->client->request('GET', '/news/store');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('h1', 'A revised title');

        $this->edit($id, $this->editPayload(['title' => 'Edited while live', 'slug' => 'store']));
        self::assertResponseRedirects('/admin/articles/'.$id.'/edit', 303);
        self::assertSame('Article saved.', $this->flashes());
        $this->client->request('GET', '/news/store');
        self::assertSelectorTextSame('h1', 'Edited while live');
    }

    public function testUnpublishTakesThePageDownAndRepublishingKeepsTheFirstPublishedInstant(): void
    {
        $this->signInAsAda();
        $id = $this->newsDraft('store');
        $this->clock->at(new \DateTimeImmutable('2030-03-04 09:30:00'));
        $this->edit($id, $this->editPayload(['slug' => 'store']), 'publish');
        $first = $this->row($id)['published_at'] ?? null;

        $page = $this->client->request('GET', '/admin/articles/'.$id.'/edit');
        $token = (string) $page->filter('form[action$="/unpublish"] input[name="_token"]')->attr('value');
        $this->client->request('POST', '/admin/articles/'.$id.'/unpublish', ['_token' => $token]);

        self::assertResponseRedirects('/admin/articles/'.$id.'/edit', 303);
        self::assertSame('Article unpublished.', $this->flashes());
        self::assertSame('unpublished', $this->row($id)['status'] ?? null);
        $this->client->request('GET', '/news/store');
        self::assertResponseStatusCodeSame(404);

        $this->clock->at(new \DateTimeImmutable('2030-03-09 12:00:00'));
        $this->edit($id, $this->editPayload(['slug' => 'store']), 'publish');

        self::assertSame('published', $this->row($id)['status'] ?? null);
        self::assertSame($first, $this->row($id)['published_at'] ?? null, 'Republishing keeps the first published instant.');
        $this->client->request('GET', '/news/store');
        self::assertResponseIsSuccessful();
    }

    public function testUnpublishingAnUnpublishedArticleIsTheSameSuccess(): void
    {
        $this->signInAsAda();
        $id = $this->unpublished();

        $this->client->request('POST', '/admin/articles/'.$id.'/unpublish', ['_token' => $this->mintCsrfToken($this->client, 'unpublish-article-'.$id)]);

        self::assertResponseRedirects('/admin/articles/'.$id.'/edit', 303);
        self::assertSame('Article unpublished.', $this->flashes());
        self::assertSame('unpublished', $this->row($id)['status'] ?? null);
    }

    public function testUnpublishingADraftIsRefusedWithAFlashAndChangesNothing(): void
    {
        $this->signInAsAda();
        $id = $this->newsDraft();

        $this->client->request('POST', '/admin/articles/'.$id.'/unpublish', ['_token' => $this->mintCsrfToken($this->client, 'unpublish-article-'.$id)]);

        self::assertResponseRedirects('/admin/articles/'.$id.'/edit', 303);
        self::assertSame('This article is not published.', $this->flashes());
        self::assertSame('draft', $this->row($id)['status'] ?? null);
    }

    public function testThePublishButtonIsOnlyOfferedWhenTheArticleIsNotPublished(): void
    {
        $this->signInAsAda();
        $draft = $this->newsDraft('one');
        $live = $this->published('two');
        $down = $this->unpublished('three');

        self::assertCount(1, $this->client->request('GET', '/admin/articles/'.$draft.'/edit')->filter('button#article_form_publish'));
        self::assertCount(0, $this->client->request('GET', '/admin/articles/'.$live.'/edit')->filter('button#article_form_publish'));
        self::assertCount(1, $this->client->request('GET', '/admin/articles/'.$down.'/edit')->filter('button#article_form_publish'));
        self::assertCount(0, $this->client->request('GET', '/admin/articles/new')->filter('button#article_form_publish'), 'Create has Save draft only.');
    }

    // ---------------------------------------------------------------- AC-17

    public function testTheSlugIsDisabledWithItsHelpOnAPublishedAndAnUnpublishedArticle(): void
    {
        $this->signInAsAda();
        $live = $this->published('one');
        $down = $this->unpublished('two');

        foreach ([$live, $down] as $id) {
            $page = $this->client->request('GET', '/admin/articles/'.$id.'/edit');
            self::assertCount(1, $page->filter('input#article_form_slug[disabled]'), $id);
            self::assertStringContainsString('The address is fixed once an article has been published.', $this->rowText($page, 'slug'));
        }
    }

    public function testATamperedSlugPostedForAPublishedArticleIsIgnored(): void
    {
        $this->signInAsAda();
        $id = $this->published('store');

        $this->edit($id, $this->editPayload(['slug' => 'another-address']));

        self::assertResponseRedirects('/admin/articles/'.$id.'/edit', 303);
        $row = $this->row($id);
        self::assertSame('store', $row['slug'] ?? null);
        self::assertSame('A revised title', $row['title'] ?? null);
    }

    public function testADraftsSlugFieldIsEditableAndAChangeIsSaved(): void
    {
        $this->signInAsAda();
        $id = $this->newsDraft('store');

        $page = $this->client->request('GET', '/admin/articles/'.$id.'/edit');
        self::assertCount(1, $page->filter('input#article_form_slug'));
        self::assertCount(0, $page->filter('input#article_form_slug[disabled]'));

        $this->edit($id, $this->editPayload(['slug' => 'a-better-address']));

        self::assertSame('a-better-address', $this->row($id)['slug'] ?? null);
    }

    // ---------------------------------------------------------------- AC-18

    public function testTheEditFormHasNoKindFieldAndAPostedKindIsIgnored(): void
    {
        $this->signInAsAda();
        $id = $this->newsDraft('store');

        $page = $this->client->request('GET', '/admin/articles/'.$id.'/edit');
        self::assertCount(0, $page->filter('[id^="article_form_kind"]'));

        $this->edit($id, $this->editPayload(['slug' => 'store', 'kind' => 'brand']));

        self::assertResponseRedirects('/admin/articles/'.$id.'/edit', 303);
        self::assertSame('news', $this->row($id)['kind'] ?? null);
    }

    // ---------------------------------------------------------------- AC-19

    public function testDeletingADraftRemovesTheRowAndFlashes(): void
    {
        $this->signInAsAda();
        $id = $this->newsDraft();
        $page = $this->client->request('GET', '/admin/articles/'.$id.'/edit');
        $token = (string) $page->filter('form[action$="/delete"] input[name="_token"]')->attr('value');

        $this->client->request('POST', '/admin/articles/'.$id.'/delete', ['_token' => $token]);

        self::assertResponseRedirects('/admin/articles', 303);
        self::assertSame('Article deleted.', $this->flashes());
        self::assertNull($this->row($id));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function undeletable(): iterable
    {
        yield 'published' => ['published'];
        yield 'unpublished' => ['unpublished'];
    }

    #[DataProvider('undeletable')]
    public function testAPublishedOrUnpublishedArticleCannotBeDeleted(string $state): void
    {
        $this->signInAsAda();
        $id = 'published' === $state ? $this->published() : $this->unpublished();
        $before = $this->table();

        $this->client->request('POST', '/admin/articles/'.$id.'/delete', ['_token' => $this->mintCsrfToken($this->client, 'delete-article-'.$id)]);

        self::assertResponseRedirects('/admin/articles/'.$id.'/edit', 303);
        self::assertSame('Only drafts can be deleted. Unpublish it instead.', $this->flashes());
        self::assertSame($before, $this->table());
    }

    public function testTheDeleteButtonRendersOnlyOnDraftsAndUnpublishOnlyOnPublishedArticles(): void
    {
        $this->signInAsAda();
        $draft = $this->newsDraft('one');
        $live = $this->published('two');
        $down = $this->unpublished('three');

        $expected = [
            $draft => ['delete' => 1, 'unpublish' => 0],
            $live => ['delete' => 0, 'unpublish' => 1],
            $down => ['delete' => 0, 'unpublish' => 0],
        ];
        foreach ($expected as $id => $counts) {
            $page = $this->client->request('GET', '/admin/articles/'.$id.'/edit');
            self::assertCount($counts['delete'], $page->filter('form[action$="/delete"]'), 'delete on '.$id);
            self::assertCount($counts['unpublish'], $page->filter('form[action$="/unpublish"]'), 'unpublish on '.$id);
        }
    }

    // ---------------------------------------------------------------- AC-20

    /**
     * @return list<array{string, string}> method and path, with `{id}` for a real article
     */
    private static function adminRoutes(): array
    {
        return [
            ['GET', '/admin/articles'],
            ['GET', '/admin/articles/new'],
            ['POST', '/admin/articles/new'],
            ['GET', '/admin/articles/{id}/edit'],
            ['POST', '/admin/articles/{id}/edit'],
            ['POST', '/admin/articles/{id}/unpublish'],
            ['POST', '/admin/articles/{id}/delete'],
        ];
    }

    public function testAnonymousVisitorsAreSentToLoginOnEveryAdminRouteAndNothingIsWritten(): void
    {
        $id = $this->newsDraft();
        $before = $this->table();

        foreach (self::adminRoutes() as [$method, $path]) {
            $this->client->request($method, str_replace('{id}', $id, $path), 'POST' === $method ? ['article_form' => $this->valid()] : []);

            self::assertResponseRedirects('http://localhost/login', 302, $method.' '.$path);
        }
        self::assertSame($before, $this->table());
    }

    public function testASignedInNonAdminGetsA403OnEveryAdminRouteAndNothingIsWritten(): void
    {
        $id = $this->newsDraft();
        $this->signInAsBob();
        $before = $this->table();

        foreach (self::adminRoutes() as [$method, $path]) {
            $this->client->request($method, str_replace('{id}', $id, $path), 'POST' === $method ? ['article_form' => $this->valid()] : []);

            self::assertResponseStatusCodeSame(403, $method.' '.$path);
        }
        self::assertSame($before, $this->table());
    }

    public function testAnUnknownOrMalformedIdIsA404OnEveryRouteThatNamesOne(): void
    {
        $this->signInAsAda();

        foreach ([self::UNKNOWN_ID, 'not-a-uuid'] as $id) {
            $this->client->request('GET', '/admin/articles/'.$id.'/edit');
            self::assertResponseStatusCodeSame(404, 'GET edit '.$id);
            $this->client->request('POST', '/admin/articles/'.$id.'/edit', ['article_form' => $this->valid()]);
            self::assertResponseStatusCodeSame(404, 'POST edit '.$id);
        }
        foreach (['unpublish', 'delete'] as $action) {
            $this->client->request('POST', '/admin/articles/'.self::UNKNOWN_ID.'/'.$action, ['_token' => $this->mintCsrfToken($this->client, $action.'-article-'.self::UNKNOWN_ID)]);
            self::assertResponseStatusCodeSame(404, $action.' unknown');
            $this->client->request('POST', '/admin/articles/not-a-uuid/'.$action, ['_token' => 'x']);
            self::assertResponseStatusCodeSame(404, $action.' malformed');
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function csrfProtectedActions(): iterable
    {
        yield 'unpublish' => ['unpublish'];
        yield 'delete' => ['delete'];
    }

    #[DataProvider('csrfProtectedActions')]
    public function testABadTokenIsA403AndNothingChangesForAKnownArticle(string $action): void
    {
        $this->signInAsAda();
        $id = $this->published();
        $before = $this->table();

        $this->client->request('POST', '/admin/articles/'.$id.'/'.$action, ['_token' => 'wrong']);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/admin/articles/'.$id.'/'.$action);
        self::assertResponseStatusCodeSame(403);

        self::assertSame($before, $this->table());
    }

    #[DataProvider('csrfProtectedActions')]
    public function testABadTokenIsAlsoA403ForAnUnknownIdBecauseTheTokenIsCheckedBeforeTheLookup(string $action): void
    {
        $this->signInAsAda();

        $this->client->request('POST', '/admin/articles/'.self::UNKNOWN_ID.'/'.$action, ['_token' => 'wrong']);

        self::assertResponseStatusCodeSame(403);
    }

    public function testATokenMintedForAnotherArticleDoesNotUnpublishThisOne(): void
    {
        $this->signInAsAda();
        $mine = $this->published('one');
        $other = $this->published('two');

        $this->client->request('POST', '/admin/articles/'.$mine.'/unpublish', ['_token' => $this->mintCsrfToken($this->client, 'unpublish-article-'.$other)]);

        self::assertResponseStatusCodeSame(403);
        self::assertSame('published', $this->row($mine)['status'] ?? null);
    }

    public function testUnpublishAndDeleteAcceptPostOnly(): void
    {
        $this->signInAsAda();
        $id = $this->published();

        foreach (['unpublish', 'delete'] as $action) {
            $this->client->request('GET', '/admin/articles/'.$id.'/'.$action);
            self::assertResponseStatusCodeSame(405, $action);
        }
        self::assertSame('published', $this->row($id)['status'] ?? null);
    }

    // ---------------------------------------------------------------- AC-21

    /** @return list<string> the titles in the admin table, in order */
    private function titlesIn(Crawler $page): array
    {
        return $page->filter('tbody tr td:first-child')->each(static fn (Crawler $cell): string => $cell->text());
    }

    public function testTheAdminTableListsEveryArticleNewestFirstWithKindStatusAndDate(): void
    {
        $this->signInAsAda();
        ArticleFactory::new()->titled('First draft')->slugged('a')->create();
        ArticleFactory::new()->titled('Second live')->slugged('b')->ofKind(ArticleKind::Brand)->published(new \DateTimeImmutable('2030-05-06 10:00:00'))->create();
        ArticleFactory::new()->titled('Third down')->slugged('c')->ofKind(ArticleKind::General)->unpublished()->create();

        $page = $this->client->request('GET', '/admin/articles');

        self::assertResponseIsSuccessful();
        self::assertSame(['Third down', 'Second live', 'First draft'], $this->titlesIn($page));
        $rows = $page->filter('tbody tr')->each(static fn (Crawler $row): string => (string) preg_replace('/\s+/', ' ', $row->text()));
        self::assertStringContainsString('Article Unpublished', $rows[0]);
        self::assertStringContainsString('Brand Published 2030-05-06', $rows[1]);
        self::assertStringContainsString('News Draft', $rows[2]);
    }

    public function testTheKindAndStatusFiltersApplyAndCombine(): void
    {
        $this->signInAsAda();
        ArticleFactory::new()->titled('News draft')->slugged('a')->create();
        ArticleFactory::new()->titled('Brand draft')->slugged('b')->ofKind(ArticleKind::Brand)->create();
        ArticleFactory::new()->titled('Brand live')->slugged('c')->ofKind(ArticleKind::Brand)->published()->create();

        self::assertSame(['Brand live', 'Brand draft'], $this->titlesIn($this->client->request('GET', '/admin/articles?kind=brand')));
        self::assertSame(['Brand draft', 'News draft'], $this->titlesIn($this->client->request('GET', '/admin/articles?status=draft')));
        self::assertSame(['Brand draft'], $this->titlesIn($this->client->request('GET', '/admin/articles?kind=brand&status=draft')));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function badFilters(): iterable
    {
        yield 'unknown kind' => ['?kind=x'];
        yield 'unknown status' => ['?status=x'];
        yield 'array status' => ['?status[]=y'];
        yield 'array kind' => ['?kind[]=brand'];
    }

    #[DataProvider('badFilters')]
    public function testABadFilterIsDroppedAndTheTableIsUnfiltered(string $query): void
    {
        $this->signInAsAda();
        ArticleFactory::new()->titled('One')->slugged('a')->create();
        ArticleFactory::new()->titled('Two')->slugged('b')->ofKind(ArticleKind::Brand)->published()->create();

        $page = $this->client->request('GET', '/admin/articles'.$query);

        self::assertResponseStatusCodeSame(200);
        self::assertCount(2, $this->titlesIn($page));
    }

    public function testAdminGetsStayWithinTheirStatementBudgetsAndWriteNothing(): void
    {
        $this->signInAsAda();
        $id = $this->published();
        $this->client->request('GET', '/admin/articles');

        foreach (['/admin/articles' => 1, '/admin/articles/'.$id.'/edit' => 1, '/admin/articles/new' => 0] as $path => $budget) {
            $sql = $this->recorded('GET', $path);

            self::assertCount($budget, $sql, $path.' sent: '.implode(' | ', $sql));
            foreach ($sql as $statement) {
                self::assertDoesNotMatchRegularExpression('/\b(INSERT|UPDATE|DELETE)\b/i', $statement, $path);
            }
        }
    }

    public function testTheEditPageShowsTheKindLabelAndTheSavedPreviewNotTheRefusedInput(): void
    {
        $this->signInAsAda();
        $id = ArticleFactory::new()->ofKind(ArticleKind::General)->titled('Stored title')->withText('Stored **body**')->create()->id()->toString();

        $page = $this->edit($id, $this->editPayload(['title' => 'Refused', 'lede' => "bad\nlede"]));

        self::assertResponseStatusCodeSame(422);
        self::assertSame('Stored title', $page->filter('section.article-preview h1')->text());
        self::assertStringContainsString('<strong>body</strong>', $page->filter('section.article-preview .article-body')->html());
        self::assertStringContainsString('Article', $page->filter('main p')->first()->text());
    }

    // ---------------------------------------------------------------- AC-32

    public function testEveryRefusalLogsNothingAtErrorAndReachesNeitherSentryNorTheLog(): void
    {
        $this->signInAsAda();
        $draft = $this->newsDraft('store');
        $live = $this->published('live');
        $this->client->request('GET', '/admin/articles/new');
        $offset = $this->logSize();

        $this->create(['title' => "SECRET-TITLE\0"] + $this->valid());
        self::assertResponseStatusCodeSame(422);
        $this->create(['slug' => 'store'] + $this->valid());
        self::assertResponseStatusCodeSame(422);
        $this->create(['title' => '!!!'] + $this->valid());
        self::assertResponseStatusCodeSame(422);
        $this->edit($draft, $this->editPayload(['text' => '']));
        self::assertResponseStatusCodeSame(422);
        $this->client->request('POST', '/admin/articles/'.$draft.'/unpublish', ['_token' => $this->mintCsrfToken($this->client, 'unpublish-article-'.$draft)]);
        self::assertResponseRedirects('/admin/articles/'.$draft.'/edit', 303);
        $this->client->request('POST', '/admin/articles/'.$live.'/delete', ['_token' => $this->mintCsrfToken($this->client, 'delete-article-'.$live)]);
        self::assertResponseRedirects('/admin/articles/'.$live.'/edit', 303);
        $this->client->request('GET', '/admin/articles/'.self::UNKNOWN_ID.'/edit');
        self::assertResponseStatusCodeSame(404);

        self::assertSame([], $this->sentryEvents());
        self::assertSame('', $this->logSince($offset), 'A refusal is a user error: nothing is logged at error.');
    }

    public function testABadCsrfTokenOnUnpublishReachesNeitherSentryNorTheLogWithArticleText(): void
    {
        $this->signInAsAda();
        $id = ArticleFactory::new()->withText('PRIVATE-DRAFT-TEXT')->published()->create()->id()->toString();
        $this->client->request('GET', '/admin/articles');
        $offset = $this->logSize();

        $this->client->request('POST', '/admin/articles/'.$id.'/unpublish', ['_token' => 'wrong']);

        self::assertResponseStatusCodeSame(403);
        self::assertSame([], $this->sentryEvents());
        self::assertStringNotContainsString('PRIVATE-DRAFT-TEXT', $this->logSince($offset));
    }

    public function testBobsForbiddenVisitReachesNeitherSentryNorTheLog(): void
    {
        $this->signInAsBob();
        $this->client->request('GET', '/login');
        $offset = $this->logSize();

        $this->client->request('GET', '/admin/articles');

        self::assertResponseStatusCodeSame(403);
        self::assertSame([], $this->sentryEvents());
        self::assertStringNotContainsString('CRITICAL', $this->logSince($offset));
    }
}
