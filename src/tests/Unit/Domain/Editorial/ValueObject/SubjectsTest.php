<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Editorial\ValueObject;

use App\Domain\Editorial\Exception\TooManySubjects;
use App\Domain\Editorial\ValueObject\GearBrandId;
use App\Domain\Editorial\ValueObject\GearModelId;
use App\Domain\Editorial\ValueObject\Subjects;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/** gear-reference G-8: at most 20 of each, without repeats. */
final class SubjectsTest extends TestCase
{
    /** @return list<GearBrandId> */
    private function brands(int $count): array
    {
        return array_map(static fn (int $n): GearBrandId => GearBrandId::fromString(\sprintf('0193a000-0000-7000-8000-%012d', $n)), range(1, $count));
    }

    /** @return list<GearModelId> */
    private function models(int $count): array
    {
        return array_map(static fn (int $n): GearModelId => GearModelId::fromString(\sprintf('0193a000-0000-7000-8000-%012d', $n)), range(1, $count));
    }

    public function testRepeatsCollapseBeforeTheCountAndTheOrderIsKept(): void
    {
        $brands = array_reverse($this->brands(20));
        $models = $this->models(20);

        $subjects = Subjects::of([...$brands, ...$brands], [...$models, $models[0]]);

        self::assertEquals($brands, $subjects->brands());
        self::assertEquals($models, $subjects->models());
        self::assertFalse($subjects->isEmpty());
    }

    #[TestWith([21, 1])]
    #[TestWith([1, 21])]
    public function testTwentyOneOfEitherIsRefused(int $brands, int $models): void
    {
        $this->expectExceptionObject(TooManySubjects::create());

        Subjects::of($this->brands($brands), $this->models($models));
    }

    public function testNoneIsEmptyAndOneModelIsNot(): void
    {
        self::assertTrue(Subjects::none()->isEmpty());
        self::assertFalse(Subjects::of([], $this->models(1))->isEmpty());
        self::assertSame('An article can be about at most 20 brands and 20 models.', TooManySubjects::create()->getMessage());
    }
}
