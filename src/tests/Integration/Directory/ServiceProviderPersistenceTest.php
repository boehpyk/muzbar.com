<?php

declare(strict_types=1);

namespace App\Tests\Integration\Directory;

use App\Domain\Directory\Entity\ServiceProvider;
use App\Domain\Directory\Port\ServiceProviderRepository;
use App\Domain\Directory\ValueObject\GeoPoint;
use App\Domain\Directory\ValueObject\OwnerId;
use App\Domain\Directory\ValueObject\PhoneNumber;
use App\Domain\Directory\ValueObject\ProviderAddress;
use App\Domain\Directory\ValueObject\ProviderDescription;
use App\Domain\Directory\ValueObject\ProviderKind;
use App\Domain\Directory\ValueObject\ProviderName;
use App\Domain\Directory\ValueObject\ProviderStatus;
use App\Domain\Directory\ValueObject\TelegramHandle;
use App\Domain\Directory\ValueObject\WebsiteUrl;
use App\Infrastructure\Directory\Persistence\Doctrine\DoctrineServiceProviderRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The mapping round trip (ADR-0036 T8): save → an empty identity map → load gives back the same
 * place. Proves the readonly `GeoPoint` embeddable hydrates by reflection (ADR-0007 amendment), the
 * 6-decimal rounding and `-0` → `0` survive a `double precision` column, every tick persists, and
 * the `version` column is Doctrine's (1 on insert, bumped by an update).
 */
final class ServiceProviderPersistenceTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private ServiceProviderRepository $repository;

    protected function setUp(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $this->em = $em;
        // Built by hand: until T11's controllers use it, the container inlines the adapter away.
        $this->repository = new DoctrineServiceProviderRepository($em);
    }

    public function testAPlaceReloadsFromAnEmptyIdentityMapWithEveryValue(): void
    {
        $owner = OwnerId::fromString('0193a1b2-0000-7000-8000-000000000001');
        $place = ServiceProvider::register(
            $this->repository->nextIdentity(),
            $owner,
            0,
            ProviderKind::RehearsalSpace,
            ProviderName::fromString('Sound Garage'),
            ProviderDescription::fromString("Two rooms.\nBacklined."),
            ProviderAddress::fromString('Första Långgatan 12, Göteborg'),
            GeoPoint::fromInput('57.69912449', '-0.0000001'),
            PhoneNumber::fromInput('+46 31 123 45 67'),
            false,
            TelegramHandle::fromInput('@soundgarage'),
            true,
            WebsiteUrl::fromInput('soundgarage.se/book'),
            true,
        );
        $place->publish($owner, new \DateTimeImmutable('2026-12-07 10:00:00+00:00'));
        $this->repository->save($place);
        $id = $place->id();

        $this->em->clear();
        $loaded = $this->repository->find($id);

        self::assertNotNull($loaded);
        self::assertNotSame($place, $loaded);
        self::assertTrue($loaded->id()->equals($id));
        self::assertTrue($loaded->isOwnedBy($owner));
        self::assertSame(ProviderKind::RehearsalSpace, $loaded->kind());
        self::assertSame('Sound Garage', $loaded->name()->toString());
        self::assertSame("Two rooms.\nBacklined.", $loaded->description()->toString());
        self::assertSame('Första Långgatan 12, Göteborg', $loaded->address()->toString());
        self::assertSame(57.699124, $loaded->point()->latitude());
        self::assertSame('0', (string) $loaded->point()->longitude());
        self::assertTrue($loaded->point()->equals($place->point()));
        self::assertSame('+46311234567', $loaded->phone()?->toString());
        self::assertFalse($loaded->showsPhone());
        self::assertSame('soundgarage', $loaded->telegram()?->toString());
        self::assertTrue($loaded->showsTelegram());
        self::assertSame('https://soundgarage.se/book', $loaded->website()?->toString());
        self::assertTrue($loaded->showsWebsite());
        self::assertSame(ProviderStatus::Published, $loaded->status());
        self::assertEquals(new \DateTimeImmutable('2026-12-07 10:00:00+00:00'), $loaded->publishedAt());
        self::assertSame(1, $loaded->version());
    }

    public function testAnUpdateBumpsTheVersionAndANullChannelPersistsAsNull(): void
    {
        $owner = OwnerId::fromString('0193a1b2-0000-7000-8000-000000000002');
        $place = ServiceProvider::register(
            $this->repository->nextIdentity(),
            $owner,
            0,
            ProviderKind::Studio,
            ProviderName::fromString('Sound Garage'),
            ProviderDescription::fromString(''),
            ProviderAddress::fromString('Första Långgatan 12'),
            GeoPoint::fromInput('57.7', '11.9'),
            PhoneNumber::fromInput('+46 31 123 45 67'),
            true,
            null,
            false,
            null,
            false,
        );
        $this->repository->save($place);

        $place->revise(
            $owner,
            ProviderKind::Shop,
            $place->name(),
            $place->description(),
            $place->address(),
            $place->point(),
            null,
            false,
            null,
            false,
            null,
            false,
        );
        $this->repository->save($place);
        $this->em->clear();
        $loaded = $this->repository->find($place->id());

        self::assertNotNull($loaded);
        self::assertSame(2, $loaded->version());
        self::assertSame(ProviderKind::Shop, $loaded->kind());
        self::assertNull($loaded->phone());
        self::assertFalse($loaded->showsPhone());
        self::assertSame(ProviderStatus::Draft, $loaded->status());
        self::assertNull($loaded->publishedAt());
        self::assertSame(1, $this->repository->countOwnedBy($owner));
    }
}
