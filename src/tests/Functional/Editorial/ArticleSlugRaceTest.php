<?php

declare(strict_types=1);

namespace App\Tests\Functional\Editorial;

use App\Infrastructure\Editorial\Persistence\Doctrine\DoctrineArticleRepository;
use App\Tests\Factory\ArticleFactory;
use App\Tests\Fixture\RacingArticleRepository;
use App\Tests\Support\ClearsRateLimiters;
use App\Tests\Support\ReadsSentryEvents;
use App\Tests\Support\RegistersAUserWithKnownCredentials;
use App\Tests\Support\SignsInThroughTheLoginForm;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Uid\Uuid;

/**
 * editorial-articles AC-15: the pre-check answers "free" while a conflicting row is inserted first,
 * so `uniq_editorial_article_kind_slug` is what refuses. The refusal is the **same 422** as the
 * pre-check's, re-rendered through `DbalArticles` — the EntityManager is closed by then (mutations
 * (p) and (q)). The swap targets the concrete repository id, after `disableReboot()`.
 */
final class ArticleSlugRaceTest extends WebTestCase
{
    use ClearsRateLimiters;
    use ReadsSentryEvents;
    use RegistersAUserWithKnownCredentials;
    use SignsInThroughTheLoginForm;

    private const string PASSWORD = 'a-correct-password-1';
    private const string TAKEN = '“store” is already used by another news article.';

    private KernelBrowser $client;
    private Connection $db;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->clearRateLimiterPool();
        $db = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $db);
        $this->db = $db;
        $this->registerUserWithKnownCredentials('ada@example.com', self::PASSWORD, verified: true, admin: true);
        $this->signInThroughTheLoginForm($this->client, 'ada@example.com', self::PASSWORD);
    }

    private function raceOnTheSlug(string $slug): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        self::getContainer()->set(
            DoctrineArticleRepository::class,
            new RacingArticleRepository(new DoctrineArticleRepository($em), function () use ($slug): void {
                $this->db->executeStatement(
                    "INSERT INTO editorial_article (id, kind, title, slug, lede, text, subjects, status, published_at) VALUES (?, 'news', ?, ?, 'The other admin''s lede.', 'Text', '{\"brands\": [], \"models\": []}', 'draft', NULL)",
                    [Uuid::v7()->toRfc4122(), 'The other admin\'s article', $slug],
                );
            }),
        );
    }

    /**
     * @param array<string, string> $fields
     */
    private function submit(string $path, array $fields): Crawler
    {
        $csrf = (string) $this->client->request('GET', $path)->filter('input[name="article_form[_token]"]')->attr('value');

        return $this->client->request('POST', $path, ['article_form' => $fields + ['save' => '', '_token' => $csrf]]);
    }

    private function rowText(Crawler $page, string $field): string
    {
        $widget = $page->filter('[id="article_form_'.$field.'"]');
        self::assertCount(1, $widget);

        return (string) preg_replace('/\s+/', ' ', $widget->ancestors()->first()->text());
    }

    public function testASlugTakenBetweenThePreCheckAndTheSaveRendersTheSame422NotAClosedEntityManager(): void
    {
        $this->raceOnTheSlug('store');

        $page = $this->submit('/admin/articles/new', ['kind' => 'news', 'title' => 'Fender opens', 'slug' => 'store', 'lede' => 'A lede.', 'text' => 'Some text']);

        self::assertResponseStatusCodeSame(422);
        self::assertStringNotContainsString('EntityManager is closed', (string) $this->client->getResponse()->getContent());
        self::assertStringContainsString(self::TAKEN, $this->rowText($page, 'slug'));
        self::assertSame('Fender opens', $page->filter('#article_form_title')->attr('value'));
        self::assertSame(0, $this->db->fetchOne("SELECT count(*) FROM editorial_article WHERE title = 'Fender opens'"), 'Our article was not written.');
        self::assertSame([], $this->sentryEvents());
    }

    public function testTheSameRaceOnAnEditRendersTheSame422WithTheArticleStillPresent(): void
    {
        $id = ArticleFactory::new()->slugged('old-slug')->titled('Stored title')->create()->id()->toString();
        $this->raceOnTheSlug('store');

        $page = $this->submit('/admin/articles/'.$id.'/edit', ['title' => 'Edited title', 'slug' => 'store', 'lede' => 'A lede.', 'text' => 'Some text']);

        self::assertResponseStatusCodeSame(422);
        self::assertStringNotContainsString('EntityManager is closed', (string) $this->client->getResponse()->getContent());
        self::assertStringContainsString(self::TAKEN, $this->rowText($page, 'slug'));
        self::assertSame('Edited title', $page->filter('#article_form_title')->attr('value'));
        $row = $this->db->fetchAssociative('SELECT title, slug FROM editorial_article WHERE id = ?', [$id]);
        self::assertSame(['title' => 'Stored title', 'slug' => 'old-slug'], $row, 'The stored article is unchanged.');
        self::assertSame('Stored title', $page->filter('section.article-preview h1')->text(), 'The preview is the stored version.');
        self::assertSame([], $this->sentryEvents());
    }
}
