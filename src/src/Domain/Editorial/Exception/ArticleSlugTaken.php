<?php

declare(strict_types=1);

namespace App\Domain\Editorial\Exception;

use App\Domain\Editorial\ValueObject\ArticleKind;
use App\Domain\Editorial\ValueObject\ArticleSlug;

/**
 * E-6: another article of the same kind already uses this slug — refused, never suffixed.
 *
 * Raised on both paths, as `CategorySlugAlreadyTaken` is: the handler's pre-check and the adapter's
 * translation of the unique-index violation. One exception for both, so the admin who loses a race
 * sees exactly what the admin who does not sees.
 *
 * The kind and slug are carried for the message — not as a `$code` property, which would clash with
 * `\Exception::$code`. The slug is echoed: it has passed `ArticleSlug`, so it is a validated value,
 * not raw input.
 */
final class ArticleSlugTaken extends \DomainException
{
    private ArticleKind $articleKind;

    private ArticleSlug $articleSlug;

    /**
     * `$previous` is for the adapter: when translating a unique-constraint violation, the operator
     * still wants the SQLSTATE in the log.
     */
    public static function in(ArticleKind $kind, ArticleSlug $slug, ?\Throwable $previous = null): self
    {
        // General's label is "Article": "another Article article" would read wrong.
        $what = ArticleKind::General === $kind ? 'article' : strtolower($kind->label()).' article';
        $exception = new self(
            \sprintf('“%s” is already used by another %s.', $slug->toString(), $what),
            0,
            $previous,
        );
        $exception->articleKind = $kind;
        $exception->articleSlug = $slug;

        return $exception;
    }

    public function kind(): ArticleKind
    {
        return $this->articleKind;
    }

    public function slug(): ArticleSlug
    {
        return $this->articleSlug;
    }
}
