<?php

declare(strict_types=1);

namespace App\Application\Editorial\Handler;

use App\Application\Editorial\Command\ReviseArticle;
use App\Domain\Editorial\Exception\ArticleNotFound;
use App\Domain\Editorial\Exception\ArticleSlugTaken;
use App\Domain\Editorial\Exception\InvalidArticleId;
use App\Domain\Editorial\Port\ArticleRepository;
use App\Domain\Editorial\ValueObject\ArticleId;
use App\Domain\Editorial\ValueObject\ArticleLede;
use App\Domain\Editorial\ValueObject\ArticleSlug;
use App\Domain\Editorial\ValueObject\ArticleText;
use App\Domain\Editorial\ValueObject\ArticleTitle;
use App\Domain\Shared\Port\Clock;

/**
 * Revises an article and, when asked, publishes it in the same save — one flush. Order: the
 * article (unknown or malformed id → `ArticleNotFound`) → fields in form order (title, slug, lede,
 * text, subjects) → E-10 (inside `revise()`) → E-6, **only for a changed slug** → publish → save.
 *
 * E-10 before E-6 on purpose: a frozen slug is refused as frozen, whether or not the new one is
 * also taken. No event (ADR-0041 decision 8).
 */
final readonly class ReviseArticleHandler
{
    public function __construct(
        private ArticleRepository $articles,
        private ExistingSubjects $existing,
        private Clock $clock,
    ) {
    }

    /**
     * @throws ArticleNotFound                                     (incl. a malformed id)
     * @throws \App\Domain\Editorial\Exception\InvalidArticleTitle
     * @throws \App\Domain\Editorial\Exception\InvalidArticleSlug
     * @throws \App\Domain\Editorial\Exception\InvalidArticleLede
     * @throws \App\Domain\Editorial\Exception\InvalidArticleText
     * @throws \App\Domain\Editorial\Exception\TooManySubjects     G-8
     * @throws \App\Domain\Editorial\Exception\UnknownGear         G-8
     * @throws \App\Domain\Editorial\Exception\ArticleSlugFrozen   E-10
     * @throws ArticleSlugTaken                                    E-6, by the pre-check or the index
     */
    public function __invoke(ReviseArticle $command): void
    {
        $article = $this->articles->find(self::articleId($command->articleId))
            ?? throw ArticleNotFound::create();
        $title = ArticleTitle::fromString($command->title);
        $slug = ArticleSlug::fromString($command->slug);
        $lede = ArticleLede::fromString($command->lede);
        $text = ArticleText::fromString($command->text);
        $subjects = $this->existing->of($command->brandIds, $command->modelIds);
        $slugChanged = !$article->slug()->equals($slug);

        // No lock — Editorial reads no other context's fact, and one admin writes: last write wins
        // (ADR-0041 decision 8). revise() runs before the E-6 pre-check on purpose: E-10 (frozen slug)
        // must answer first. A refusal below leaves the managed Article dirty for this request only —
        // nothing flushes after a refusal, and the unique index would refuse a stray flush anyway.
        $article->revise($title, $slug, $lede, $text, $subjects);

        // An unchanged slug is the article's own, so asking would only cost a statement.
        if ($slugChanged && $this->articles->isSlugTaken($article->kind(), $slug, $article->id())) {
            throw ArticleSlugTaken::in($article->kind(), $slug);
        }

        if ($command->publish) {
            $article->publish($this->clock->now());
        }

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
