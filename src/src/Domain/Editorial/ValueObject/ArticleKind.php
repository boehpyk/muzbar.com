<?php

declare(strict_types=1);

namespace App\Domain\Editorial\ValueObject;

/**
 * Which section an article is filed in (E-1): exactly one of four, fixed at birth — it is half of
 * the public URL and half of the slug's uniqueness key (E-6). The backing string is what the
 * `varchar(16)` `kind` column stores; `label()` is the UI's word for it (General is *Article*).
 *
 * The URL word (`news|articles|brands|models`) is routing, not a domain fact: it lives in
 * Infrastructure (`ArticleSection`), never here.
 */
enum ArticleKind: string
{
    case News = 'news';
    case General = 'general';
    case Brand = 'brand';
    case Model = 'model';

    public function label(): string
    {
        return match ($this) {
            self::News => 'News',
            self::General => 'Article',
            self::Brand => 'Brand',
            self::Model => 'Model',
        };
    }
}
