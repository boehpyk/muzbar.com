<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Editorial\Entity;

use App\Domain\Editorial\Entity\GearBrand;
use App\Domain\Editorial\Exception\GearNotDeletable;
use App\Domain\Editorial\ValueObject\GearBrandId;
use App\Domain\Editorial\ValueObject\GearModelId;
use App\Domain\Editorial\ValueObject\GearName;
use PHPUnit\Framework\TestCase;

/** gear-reference G-5 and G-6, and the key that follows the name. Uniqueness (G-3, G-4) is the index's. */
final class GearTest extends TestCase
{
    private function roland(): GearBrand
    {
        return GearBrand::add(GearBrandId::fromString('0193a000-0000-7000-8000-000000000001'), GearName::fromString('Roland'));
    }

    public function testRenamingABrandOrAModelMovesItsKeyWithItsName(): void
    {
        $brand = $this->roland();
        $model = $brand->newModel(GearModelId::fromString('0193a000-0000-7000-8000-000000000002'), GearName::fromString('SH-200'));
        self::assertSame(['roland', 'sh200'], [$brand->matchKey(), $model->matchKey()]);

        $brand->rename(GearName::fromString('Roland Corp'));
        $model->rename(GearName::fromString('SH-201'));

        self::assertSame(['Roland Corp', 'rolandcorp'], [$brand->name()->toString(), $brand->matchKey()]);
        self::assertSame(['SH-201', 'sh201'], [$model->name()->toString(), $model->matchKey()]);
        self::assertTrue($model->brandId()->equals($brand->id()));
    }

    public function testOnlyABrandWithoutModelsMayBeDeleted(): void
    {
        $this->roland()->assertDeletable(false);

        $this->expectException(GearNotDeletable::class);
        $this->roland()->assertDeletable(true);
    }
}
