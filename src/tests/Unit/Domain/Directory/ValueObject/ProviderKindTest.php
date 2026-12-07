<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Directory\ValueObject;

use App\Domain\Directory\ValueObject\ProviderKind;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/** directory-provider-profile AC-5 (the enum half; the handler's mapping is MyPlacesTest's). */
final class ProviderKindTest extends TestCase
{
    public function testHasExactlyThreeKindsWithTheirStoredValues(): void
    {
        $values = [];
        foreach (ProviderKind::cases() as $case) {
            $values[$case->name] = $case->value;
        }

        self::assertSame(['Studio' => 'studio', 'RehearsalSpace' => 'rehearsal_space', 'Shop' => 'shop'], $values);
    }

    public function testLabelsAreTheWordsTheUiShows(): void
    {
        self::assertSame('Studio', ProviderKind::Studio->label());
        self::assertSame('Rehearsal space', ProviderKind::RehearsalSpace->label());
        self::assertSame('Shop', ProviderKind::Shop->label());
    }

    #[TestWith(['rehearsal space'])]
    #[TestWith([''])]
    #[TestWith(['Studio'])]
    public function testAnUnknownStringIsNotAKind(string $input): void
    {
        self::assertNull(ProviderKind::tryFrom($input));
    }
}
