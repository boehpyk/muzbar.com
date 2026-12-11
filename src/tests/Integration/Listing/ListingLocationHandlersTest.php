<?php

declare(strict_types=1);

namespace App\Tests\Integration\Listing;

use App\Application\Listing\Command\DraftListing;
use App\Application\Listing\Command\RenewListing;
use App\Application\Listing\Command\ReviseListing;
use App\Application\Listing\Handler\DraftListingHandler;
use App\Application\Listing\Handler\RenewListingHandler;
use App\Application\Listing\Handler\ReviseListingHandler;
use App\Domain\Listing\Exception\InvalidLocation;
use App\Domain\Listing\Port\Categories;
use App\Domain\Listing\Port\ListingRepository;
use App\Domain\Listing\ValueObject\ListingId;
use App\Domain\Listing\ValueObject\SellerId;
use App\Domain\Shared\Port\Clock;
use App\Domain\Shared\Port\DomainEventDispatcher;
use App\Tests\Factory\ListingFactory;
use App\Tests\Fixture\FrozenClock;
use App\Tests\Support\BuildsTheValuesTree;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * listing-location AC-9 (the handlers' committed row values, and the commands' parameters have no
 * default), AC-7/AC-8 at the handler level (a refusal writes nothing; publish and renew need no
 * location). The real `muzbar_test` database, DAMA rollback; every read is a raw SELECT of the row.
 */
final class ListingLocationHandlersTest extends KernelTestCase
{
    use BuildsTheValuesTree;

    private DraftListingHandler $draft;
    private ReviseListingHandler $revise;
    private Connection $db;
    private string $ann;

    protected function setUp(): void
    {
        self::bootKernel();
        $listings = $this->service(ListingRepository::class);
        $categories = $this->service(Categories::class);
        $clock = $this->service(Clock::class);
        $events = $this->service(DomainEventDispatcher::class);

        $this->draft = new DraftListingHandler($listings, $categories, $clock, $events);
        $this->revise = new ReviseListingHandler($listings, $categories, $clock, $events);
        $this->db = $this->service(Connection::class);

        $this->buildTheValuesTree();
        $this->ann = Uuid::v7()->toRfc4122();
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

    private function drafted(string $lat, string $lng): ListingId
    {
        return ($this->draft)(new DraftListing($this->ann, $this->electric->id()->toString(), 'Fender Precision V', '', '10', 'EUR', [], false, $lat, $lng));
    }

    private function revised(ListingId $id, string $lat, string $lng, ?string $by = null): void
    {
        ($this->revise)(new ReviseListing($id->toString(), $by ?? $this->ann, $this->electric->id()->toString(), 'Changed', '', '10', 'EUR', [], false, $lat, $lng));
    }

    /**
     * @return array{float|null, float|null}
     */
    private function stored(ListingId $id): array
    {
        $row = $this->db->fetchAssociative('SELECT location_latitude, location_longitude FROM listing_listing WHERE id = ?', [$id->toString()]);
        self::assertIsArray($row);

        foreach ($row as $value) {
            if (null !== $value && !\is_float($value)) {
                self::fail('A coordinate column must hydrate as float or null.');
            }
        }

        return [$row['location_latitude'], $row['location_longitude']];
    }

    public function testDraftingStoresTheSnappedAreaNeverThePin(): void
    {
        $id = $this->drafted('59.334567', '18.071234');

        self::assertSame([59.35, 18.05], $this->stored($id));
    }

    public function testDraftingWithBlankCoordinatesStoresBothNull(): void
    {
        self::assertSame([null, null], $this->stored($this->drafted('', '')));
    }

    public function testRevisingReplacesTheAreaWithTheSnappedNewPin(): void
    {
        $id = $this->drafted('59.334567', '18.071234');

        $this->revised($id, '57.699124', '11.947380');

        self::assertSame([57.7, 11.95], $this->stored($id));
    }

    public function testRevisingWithBlankCoordinatesClearsBothColumns(): void
    {
        $id = $this->drafted('59.334567', '18.071234');

        $this->revised($id, '', '');

        self::assertSame([null, null], $this->stored($id));
    }

    public function testASavedWholeDegreeAreaIsKeptWhenResavedUnchanged(): void
    {
        $id = $this->drafted('18.0', '59.35');
        self::assertSame([18.0, 59.35], $this->stored($id));

        $this->revised($id, '18', '59.35');

        self::assertSame([18.0, 59.35], $this->stored($id));
    }

    public function testAHalfPairOnDraftIsRefusedAndWritesNoRow(): void
    {
        try {
            $this->drafted('59.33', '');
            self::fail('Expected InvalidLocation.');
        } catch (InvalidLocation $e) {
            self::assertSame('longitude', $e->coordinate());
        }

        self::assertSame(0, $this->db->fetchOne('SELECT COUNT(*) FROM listing_listing'));
    }

    public function testAnInvalidLocationOnReviseLeavesTheWholeRowUnchanged(): void
    {
        $id = $this->drafted('59.334567', '18.071234');
        $before = $this->db->fetchAssociative('SELECT * FROM listing_listing WHERE id = ?', [$id->toString()]);

        foreach ([['59.33', ''], ['', '18.07'], ['91', '18.07'], ['1e1', '18.07']] as [$lat, $lng]) {
            try {
                $this->revised($id, $lat, $lng);
                self::fail(\sprintf('"%s", "%s" was not refused.', $lat, $lng));
            } catch (InvalidLocation) {
                self::assertSame($before, $this->db->fetchAssociative('SELECT * FROM listing_listing WHERE id = ?', [$id->toString()]));
            }
        }
    }

    /** AC-8, mutation (j): publishing through the handler needs no location. */
    public function testPublishingWithoutALocationSucceeds(): void
    {
        $id = $this->drafted('', '');

        ($this->revise)(new ReviseListing($id->toString(), $this->ann, $this->electric->id()->toString(), 'Fender', 'Desc', '10', 'EUR', [
            $this->condition->id()->toString() => $this->optionIdOf($this->condition, 'Used'),
            $this->brand->id()->toString() => $this->optionIdOf($this->brand, 'Fender'),
        ], true, '', ''));

        self::assertSame('published', $this->db->fetchOne('SELECT status FROM listing_listing WHERE id = ?', [$id->toString()]));
        self::assertSame([null, null], $this->stored($id));
    }

    /** AC-8, mutation (j): renewing needs no location and moves none. */
    public function testRenewingNeitherRequiresNorChangesTheLocation(): void
    {
        $now = ListingFactory::yesterdayAt('10:00:00');
        $details = [
            $this->condition->id()->toString() => $this->optionIdOf($this->condition, 'Used'),
            $this->brand->id()->toString() => $this->optionIdOf($this->brand, 'Fender'),
        ];
        $without = ListingFactory::new()->inCategory($this->electric)->soldBy(SellerId::fromString($this->ann))->withValues($details)->published($now)->create()->id();
        $with = ListingFactory::new()->inCategory($this->electric)->soldBy(SellerId::fromString($this->ann))->withValues($details)->locatedAt('59.334567', '18.071234')->published($now)->create()->id();

        $renew = new RenewListingHandler($this->service(ListingRepository::class), $this->service(Categories::class), new FrozenClock($now));
        $renew(new RenewListing($without->toString(), $this->ann));
        $renew(new RenewListing($with->toString(), $this->ann));

        self::assertSame([null, null], $this->stored($without));
        self::assertSame([59.35, 18.05], $this->stored($with));
    }

    /** AC-9, mutation (k): a forgotten coordinate must be a compile error, never a silent clear. */
    public function testTheCommandsCoordinateParametersHaveNoDefault(): void
    {
        foreach ([DraftListing::class, ReviseListing::class] as $command) {
            $constructor = (new \ReflectionClass($command))->getConstructor();
            self::assertNotNull($constructor);

            $names = [];
            foreach ($constructor->getParameters() as $parameter) {
                if (\in_array($parameter->getName(), ['latitude', 'longitude'], true)) {
                    $names[] = $parameter->getName();
                    self::assertFalse($parameter->isOptional(), $command.'::$'.$parameter->getName().' must have no default.');
                    self::assertSame('string', (string) $parameter->getType());
                }
            }
            self::assertSame(['latitude', 'longitude'], $names, $command);
        }
    }
}
