<?php

declare(strict_types=1);

namespace App\Infrastructure\Editorial\Form;

use App\Domain\Editorial\ValueObject\ArticleSlug;
use Symfony\Component\String\Slugger\SluggerInterface;

/**
 * Turns an article title into a slug candidate when the admin left the slug blank (ADR-0041
 * decision 4). **A copy of Catalog's `CategorySlugDeriver`**, never an import: the two bind two
 * contexts' max lengths, and a shared one would be a cross-context dependency for one line.
 *
 * The injected slugger is a dedicated `AsciiSlugger('en', [])` (see `services.yaml`), not the
 * framework's `slugger` service: that one maps `&` to `and` and follows the request locale.
 */
final readonly class ArticleSlugDeriver
{
    public function __construct(
        private SluggerInterface $slugger,
    ) {
    }

    /** `"Bass & Guitars"` → `bass-guitars`; `"!!!"` → `''`. */
    public function derive(string $title): string
    {
        return $this->slugger->slug($title)->lower()->truncate(ArticleSlug::MAX_LENGTH)->trimEnd('-')->toString();
    }
}
