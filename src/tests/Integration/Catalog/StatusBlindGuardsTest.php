<?php

declare(strict_types=1);

namespace App\Tests\Integration\Catalog;

use App\Application\Catalog\Command\CreateCategory;
use App\Application\Catalog\Command\DeleteAttribute;
use App\Application\Catalog\Command\DeleteCategory;
use App\Application\Catalog\Command\EditCategory;
use App\Application\Catalog\Command\RemoveAttributeOption;
use App\Application\Catalog\Handler\CreateCategoryHandler;
use App\Application\Catalog\Handler\DeleteAttributeHandler;
use App\Application\Catalog\Handler\DeleteCategoryHandler;
use App\Application\Catalog\Handler\EditCategoryHandler;
use App\Application\Catalog\Handler\RemoveAttributeOptionHandler;
use App\Domain\Catalog\Exception\AttributeInUse;
use App\Domain\Catalog\Exception\CategoryHasListings;
use App\Tests\Factory\CategoryFactory;
use App\Tests\Factory\ListingFactory;
use App\Tests\Support\BuildsTheValuesTree;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * listing-publish AC-14 — ADR-0019's "status is not yet a filter" watch item, discharged: Catalog's
 * guards (C-23 … C-26) count listings of **every** status (C-27 was retired by listing-schema-drift;
 * its case below is inverted). Each case below has no draft anywhere,
 * only the status under test, so a guard that filtered `status = 'draft'` would let the write through.
 */
final class StatusBlindGuardsTest extends KernelTestCase
{
    use BuildsTheValuesTree;

    private Connection $db;

    protected function setUp(): void
    {
        self::bootKernel();
        $db = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $db);
        $this->db = $db;
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function service(string $class): object
    {
        $service = self::getContainer()->get($class);
        self::assertInstanceOf($class, $service);

        return $service;
    }

    private function rows(string $table, string $where = 'true'): int
    {
        $n = $this->db->fetchOne(\sprintf('SELECT count(*) FROM %s WHERE %s', $table, $where));
        self::assertIsNumeric($n);

        return (int) $n;
    }

    /** The values tree with exactly one listing on Electric — of `$status`, holding brand = Fender — and no draft anywhere. */
    private function treeWithOnlyAListingOfStatus(string $status): void
    {
        $this->buildTheValuesTree();
        $factory = ListingFactory::new()->inCategory($this->electric)->withValues([
            $this->condition->id()->toString() => $this->optionIdOf($this->condition, 'Used'),
            $this->brand->id()->toString() => $this->optionIdOf($this->brand, 'Fender'),
        ]);
        $this->inStatus($factory, $status)->create();

        self::assertSame(1, $this->rows('listing_listing'));
        self::assertSame(1, $this->rows('listing_listing', \sprintf("status = '%s'", 'expired' === $status ? 'published' : $status)));
        self::assertSame('expired' === $status ? 0 : 1, $this->rows('listing_listing', 'expires_at IS NULL OR expires_at >= now()'));
    }

    /**
     * `expired` (listing-expiry AC-21) is a published listing whose `expires_at` has passed: not a
     * status, so the guards must be blind to it too (ADR-0031).
     */
    private function inStatus(ListingFactory $factory, string $status): ListingFactory
    {
        return match ($status) {
            'published' => $factory->published(),
            'withdrawn' => $factory->withdrawn(),
            'taken_down' => $factory->takenDown(),
            'expired' => $factory->published(ListingFactory::defaultPublishedAt()->modify('-40 days')),
            default => throw new \LogicException('Unknown status '.$status),
        };
    }

    /**
     * @return array{string}[]
     */
    public static function nonDraftStatuses(): array
    {
        return [['published'], ['withdrawn'], ['expired'], ['taken_down']];
    }

    /** C-23 — deleting a category with listings filed under it. A bare leaf: no C-13 in the way. */
    #[DataProvider('nonDraftStatuses')]
    public function testDeletingACategoryWithOnlyAListingOfThatStatusIsRefused(string $status): void
    {
        $leaf = CategoryFactory::createOne();
        $this->inStatus(ListingFactory::new()->inCategory($leaf), $status)->create();

        try {
            ($this->service(DeleteCategoryHandler::class))(new DeleteCategory($leaf->id()->toString()));
            self::fail('A category with a '.$status.' listing was deleted.');
        } catch (CategoryHasListings) {
            self::assertSame(1, $this->rows('catalog_category', \sprintf("id = '%s'", $leaf->id()->toString())));
        }
    }

    /** C-24 — giving a listed-on category a child. */
    #[DataProvider('nonDraftStatuses')]
    public function testCreatingAChildUnderACategoryWithOnlyAListingOfThatStatusIsRefused(string $status): void
    {
        $leaf = CategoryFactory::createOne();
        $this->inStatus(ListingFactory::new()->inCategory($leaf), $status)->create();
        $categories = $this->rows('catalog_category');

        try {
            ($this->service(CreateCategoryHandler::class))(new CreateCategory('Solid body', 'solid-body', $leaf->id()->toString()));
            self::fail('A child was created under a category with a '.$status.' listing.');
        } catch (CategoryHasListings) {
            self::assertSame($categories, $this->rows('catalog_category'));
        }
    }

    /** C-25 — deleting an attribute some listing of that status holds a value for. */
    #[DataProvider('nonDraftStatuses')]
    public function testDeletingAnAttributeThatOnlyAListingOfThatStatusHoldsIsRefused(string $status): void
    {
        $this->treeWithOnlyAListingOfStatus($status);

        try {
            ($this->service(DeleteAttributeHandler::class))(new DeleteAttribute($this->brand->id()->toString()));
            self::fail('A brand in use by a '.$status.' listing was deleted.');
        } catch (AttributeInUse) {
            self::assertSame(1, $this->rows('catalog_attribute', \sprintf("id = '%s'", $this->brand->id()->toString())));
        }
    }

    /** C-26 — removing an option a listing of that status holds. */
    #[DataProvider('nonDraftStatuses')]
    public function testRemovingAnOptionThatOnlyAListingOfThatStatusHoldsIsRefused(string $status): void
    {
        $this->treeWithOnlyAListingOfStatus($status);
        $fender = $this->optionIdOf($this->brand, 'Fender');

        try {
            ($this->service(RemoveAttributeOptionHandler::class))(new RemoveAttributeOption($this->brand->id()->toString(), $fender));
            self::fail('An option in use by a '.$status.' listing was removed.');
        } catch (AttributeInUse) {
            self::assertSame(1, $this->rows('catalog_attribute_option', \sprintf("id = '%s'", $fender)));
        }
    }

    /**
     * C-27, retired by listing-schema-drift (ADR-0022) — inverted on purpose: a move of a subtree a
     * listing of that status holds values in now **succeeds**, and the value rows are untouched (they
     * go dormant, L-17). Status-blindness no longer has anything to guard here.
     */
    #[DataProvider('nonDraftStatuses')]
    public function testMovingACategoryWhoseSubtreeOnlyAListingOfThatStatusHoldsValuesInSucceeds(string $status): void
    {
        $this->treeWithOnlyAListingOfStatus($status);
        $values = $this->db->fetchAllAssociative('SELECT * FROM listing_attribute_value ORDER BY listing_id, attribute_id');

        ($this->service(EditCategoryHandler::class))(new EditCategory($this->electric->id()->toString(), 'Electric', 'electric', $this->instruments->id()->toString()));

        self::assertSame($this->instruments->id()->toString(), $this->db->fetchOne('SELECT parent_id FROM catalog_category WHERE id = ?', [$this->electric->id()->toString()]));
        self::assertSame($values, $this->db->fetchAllAssociative('SELECT * FROM listing_attribute_value ORDER BY listing_id, attribute_id'));
    }
}
