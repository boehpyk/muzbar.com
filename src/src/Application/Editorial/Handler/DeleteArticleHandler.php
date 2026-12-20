<?php

declare(strict_types=1);

namespace App\Application\Editorial\Handler;

use App\Application\Editorial\Command\DeleteArticle;
use App\Domain\Editorial\Exception\ArticleNotFound;
use App\Domain\Editorial\Exception\InvalidArticleId;
use App\Domain\Editorial\Port\ArticleRepository;
use App\Domain\Editorial\ValueObject\ArticleId;

/**
 * Deletes a draft (E-11). The aggregate says whether it may go; the repository removes one row.
 */
final readonly class DeleteArticleHandler
{
    public function __construct(
        private ArticleRepository $articles,
    ) {
    }

    /**
     * @throws ArticleNotFound                                     (incl. a malformed id)
     * @throws \App\Domain\Editorial\Exception\ArticleNotDeletable E-11
     */
    public function __invoke(DeleteArticle $command): void
    {
        $article = $this->articles->find(self::articleId($command->articleId))
            ?? throw ArticleNotFound::create();

        // No lock — Editorial reads no other context's fact (ADR-0041 decision 8).
        $article->assertDeletable();
        // ponytail: decided on the row as loaded, so a publish committed in another tab between this
        // `find()` and the delete still removes a just-published article (one admin, no `version` —
        // ADR-0041 decision 5). If it ever matters: `DELETE … WHERE id = :id AND status = 'draft'`
        // behind the port, refusing when `rowCount() === 0`.
        $this->articles->remove($article);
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
