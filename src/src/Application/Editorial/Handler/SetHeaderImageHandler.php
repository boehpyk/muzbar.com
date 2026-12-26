<?php

declare(strict_types=1);

namespace App\Application\Editorial\Handler;

use App\Application\Editorial\Command\SetHeaderImage;
use App\Domain\Editorial\Exception\ArticleNotFound;
use App\Domain\Editorial\Exception\InvalidArticleId;
use App\Domain\Editorial\Exception\InvalidHeaderImage;
use App\Domain\Editorial\Port\ArticleRepository;
use App\Domain\Editorial\Port\HeaderImages;
use App\Domain\Editorial\ValueObject\AltText;
use App\Domain\Editorial\ValueObject\ArticleId;

/**
 * Sets, replaces or — without a file — re-describes an article's header image, in every status
 * (E-15). Order: the article → the alt text, before the slow work → the files → save → the old files.
 * Without a file nothing is stored or discarded, and the row changes only if it still names the same key.
 * A double-submitted upload replaces itself.
 */
final readonly class SetHeaderImageHandler
{
    public function __construct(
        private ArticleRepository $articles,
        private HeaderImages $images,
    ) {
    }

    /**
     * @throws ArticleNotFound                                (incl. a malformed id)
     * @throws \App\Domain\Editorial\Exception\InvalidAltText E-16
     * @throws InvalidHeaderImage                             a refused file, no file and no current picture, or a
     *                                                        picture changed by another request meanwhile
     */
    public function __invoke(SetHeaderImage $command): void
    {
        $article = $this->articles->find(self::articleId($command->articleId))
            ?? throw ArticleNotFound::create();
        $alt = AltText::fromString($command->altText);
        $previous = $article->headerImage();

        if (null === $command->uploadedFile) {
            $image = $previous?->describedAs($alt) ?? throw InvalidHeaderImage::missing();

            // Not `save()`: if another request replaced or removed the picture since the `find()`, its
            // files are gone, and a save would name them again (M-4).
            if (!$this->articles->redescribeHeaderImage($article->id(), $image)) {
                throw InvalidHeaderImage::changedMeanwhile();
            }

            return;
        }

        // NEW FILES, THEN THE ROW, THEN THE OLD FILES (M-4, ADR-0046 decision 7). ADR-0009's rule —
        // the order whose crash window is benign — across two stores: verification saves user-first,
        // reset request-first, and here a crash or a failed save leaves files no row names, which the
        // sweep deletes. The reverse would leave a public page with a broken picture and no original
        // to repair it from. A failed save therefore cleans up nothing here.
        $article->illustrate($this->images->keep($command->uploadedFile, $alt));
        $this->articles->save($article);

        if (null !== $previous) {
            $this->images->discard($previous);
        }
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
