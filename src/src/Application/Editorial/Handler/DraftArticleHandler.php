<?php

declare(strict_types=1);

namespace App\Application\Editorial\Handler;

use App\Application\Editorial\Command\DraftArticle;
use App\Domain\Editorial\Entity\Article;
use App\Domain\Editorial\Exception\ArticleSlugTaken;
use App\Domain\Editorial\Exception\InvalidArticleKind;
use App\Domain\Editorial\Port\ArticleRepository;
use App\Domain\Editorial\ValueObject\ArticleKind;
use App\Domain\Editorial\ValueObject\ArticleLede;
use App\Domain\Editorial\ValueObject\ArticleSlug;
use App\Domain\Editorial\ValueObject\ArticleText;
use App\Domain\Editorial\ValueObject\ArticleTitle;

/**
 * Saves a new article as a draft. Refusals come in form order (kind, title, slug, lede, text, then
 * E-6); the first one wins. A double-submitted create meets E-6 on the second POST — the slug is
 * taken — so no duplicate article. No event (ADR-0041 decision 8).
 */
final readonly class DraftArticleHandler
{
    public function __construct(
        private ArticleRepository $articles,
    ) {
    }

    /**
     * @return string the new article's id
     *
     * @throws InvalidArticleKind
     * @throws \App\Domain\Editorial\Exception\InvalidArticleTitle
     * @throws \App\Domain\Editorial\Exception\InvalidArticleSlug
     * @throws \App\Domain\Editorial\Exception\InvalidArticleLede
     * @throws \App\Domain\Editorial\Exception\InvalidArticleText
     * @throws ArticleSlugTaken                                    E-6, by the pre-check or the index
     */
    public function __invoke(DraftArticle $command): string
    {
        $kind = ArticleKind::tryFrom($command->kind) ?? throw InvalidArticleKind::create();
        $title = ArticleTitle::fromString($command->title);
        $slug = ArticleSlug::fromString($command->slug);
        $lede = ArticleLede::fromString($command->lede);
        $text = ArticleText::fromString($command->text);

        // No lock — Editorial reads no other context's fact (ADR-0041 decision 8). E-6 is kept by
        // the unique index; this pre-check only makes the common refusal a clean one, with the
        // EntityManager still open. A lost race surfaces from `save()` as the same exception.
        if ($this->articles->isSlugTaken($kind, $slug, null)) {
            throw ArticleSlugTaken::in($kind, $slug);
        }

        $article = Article::draft($this->articles->nextIdentity(), $kind, $title, $slug, $lede, $text);
        $this->articles->save($article);

        return $article->id()->toString();
    }
}
