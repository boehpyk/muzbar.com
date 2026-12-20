<?php

declare(strict_types=1);

namespace App\Application\Editorial\Handler;

use App\Application\Editorial\Command\UnpublishArticle;
use App\Domain\Editorial\Exception\ArticleNotFound;
use App\Domain\Editorial\Exception\InvalidArticleId;
use App\Domain\Editorial\Port\ArticleRepository;
use App\Domain\Editorial\ValueObject\ArticleId;

/**
 * Takes a published article down (E-8). Unpublishing an already-unpublished article is the
 * aggregate's no-op, so a double-submit needs no branch here.
 */
final readonly class UnpublishArticleHandler
{
    public function __construct(
        private ArticleRepository $articles,
    ) {
    }

    /**
     * @throws ArticleNotFound                                     (incl. a malformed id)
     * @throws \App\Domain\Editorial\Exception\ArticleNotPublished E-8
     */
    public function __invoke(UnpublishArticle $command): void
    {
        $article = $this->articles->find(self::articleId($command->articleId))
            ?? throw ArticleNotFound::create();

        // No lock — Editorial reads no other context's fact (ADR-0041 decision 8).
        $article->unpublish();
        $this->articles->save($article);
    }

    /** A malformed id is an article that does not exist (a tampered URL). */
    private static function articleId(string $value): ArticleId
    {
        try {
            return ArticleId::fromString($value);
        } catch (InvalidArticleId $e) {
            throw ArticleNotFound::create($e);
        }
    }
}
