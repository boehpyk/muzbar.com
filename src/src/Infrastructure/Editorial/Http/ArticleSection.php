<?php

declare(strict_types=1);

namespace App\Infrastructure\Editorial\Http;

use App\Domain\Editorial\ValueObject\ArticleKind;

/**
 * The one map between a URL's section word and an article kind (ADR-0041 decision 2). Routing,
 * not language: the Domain's `ArticleKind` knows nothing of `/articles` for General.
 */
final class ArticleSection
{
    public const string PATTERN = 'news|articles|brands|models';

    public static function kindOf(string $section): ArticleKind
    {
        return match ($section) {
            'news' => ArticleKind::News,
            'articles' => ArticleKind::General,
            'brands' => ArticleKind::Brand,
            'models' => ArticleKind::Model,
            default => throw new \InvalidArgumentException('Not a section.'),
        };
    }

    public static function segmentOf(ArticleKind $kind): string
    {
        return match ($kind) {
            ArticleKind::News => 'news',
            ArticleKind::General => 'articles',
            ArticleKind::Brand => 'brands',
            ArticleKind::Model => 'models',
        };
    }
}
