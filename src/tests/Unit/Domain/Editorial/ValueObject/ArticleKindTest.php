<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Editorial\ValueObject;

use App\Domain\Editorial\ValueObject\ArticleKind;
use App\Domain\Editorial\ValueObject\ArticleStatus;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/** editorial-articles AC-5 (kind, status). */
final class ArticleKindTest extends TestCase
{
    public function testKindHasExactlyTheFourCasesWithTheirStoredValues(): void
    {
        $cases = [];
        foreach (ArticleKind::cases() as $case) {
            $cases[$case->name] = $case->value;
        }

        self::assertSame(['News' => 'news', 'General' => 'general', 'Brand' => 'brand', 'Model' => 'model'], $cases);
    }

    public function testLabelsAreTheUiWords(): void
    {
        self::assertSame('News', ArticleKind::News->label());
        self::assertSame('Article', ArticleKind::General->label());
        self::assertSame('Brand', ArticleKind::Brand->label());
        self::assertSame('Model', ArticleKind::Model->label());
    }

    #[TestWith(['review'])]
    #[TestWith(['News'])]
    #[TestWith([''])]
    public function testAnUnknownKindStringIsNotACase(string $input): void
    {
        self::assertFalse(ArticleKind::tryFrom($input) instanceof ArticleKind);
    }

    public function testStatusHasExactlyTheThreeCasesWithTheirStoredValues(): void
    {
        $cases = [];
        foreach (ArticleStatus::cases() as $case) {
            $cases[$case->name] = $case->value;
        }

        self::assertSame(['Draft' => 'draft', 'Published' => 'published', 'Unpublished' => 'unpublished'], $cases);
    }
}
