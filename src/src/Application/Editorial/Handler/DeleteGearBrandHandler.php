<?php

declare(strict_types=1);

namespace App\Application\Editorial\Handler;

use App\Application\Editorial\Command\DeleteGearBrand;
use App\Domain\Editorial\Exception\GearNotFound;
use App\Domain\Editorial\Exception\InvalidGearBrandId;
use App\Domain\Editorial\Port\ArticleRepository;
use App\Domain\Editorial\Port\GearBrandRepository;
use App\Domain\Editorial\ValueObject\GearBrandId;

/** Deletes a brand without models (G-6) that no article is about (G-7). */
final readonly class DeleteGearBrandHandler
{
    public function __construct(
        private GearBrandRepository $brands,
        private ArticleRepository $articles,
    ) {
    }

    /**
     * @throws GearNotFound
     * @throws \App\Domain\Editorial\Exception\GearNotDeletable G-6, G-7
     */
    public function __invoke(DeleteGearBrand $command): void
    {
        $brand = $this->brands->find(self::brandId($command->brandId)) ?? throw GearNotFound::create();
        $brand->assertDeletable($this->brands->hasModels($brand->id()), $this->articles->anyAboutBrand($brand->id()));
        $this->brands->remove($brand);
    }

    /** A malformed id is a row that does not exist (a tampered URL). */
    private static function brandId(string $value): GearBrandId
    {
        try {
            return GearBrandId::fromString($value);
        } catch (InvalidGearBrandId $e) {
            throw GearNotFound::create($e);
        }
    }
}
