<?php

declare(strict_types=1);

namespace App\Application\Editorial\Handler;

use App\Application\Editorial\Command\RemoveHeaderImage;
use App\Domain\Editorial\Exception\ArticleNotFound;
use App\Domain\Editorial\Exception\InvalidArticleId;
use App\Domain\Editorial\Port\ArticleRepository;
use App\Domain\Editorial\Port\HeaderImages;
use App\Domain\Editorial\ValueObject\ArticleId;

/**
 * Removes an article's header image, in every status (E-15). Without one a no-op, so a double-submit
 * is harmless.
 */
final readonly class RemoveHeaderImageHandler
{
    public function __construct(
        private ArticleRepository $articles,
        private HeaderImages $images,
    ) {
    }

    /**
     * @throws ArticleNotFound (incl. a malformed id)
     */
    public function __invoke(RemoveHeaderImage $command): void
    {
        $article = $this->articles->find(self::articleId($command->articleId))
            ?? throw ArticleNotFound::create();
        $previous = $article->headerImage();

        if (null === $previous) {
            return;
        }

        // The row, then the files (M-4): a crash in between leaves files the sweep deletes, never a
        // page naming a missing one. The reasons are in `SetHeaderImageHandler`.
        $article->removeHeaderImage();
        $this->articles->save($article);
        $this->images->discard($previous);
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
