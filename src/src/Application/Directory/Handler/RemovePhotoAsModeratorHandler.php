<?php

declare(strict_types=1);

namespace App\Application\Directory\Handler;

use App\Application\Directory\Command\RemovePhotoAsModerator;
use App\Domain\Directory\Exception\InvalidServiceProviderId;
use App\Domain\Directory\Exception\ServiceProviderNotFound;
use App\Domain\Directory\Port\PhotoFiles;
use App\Domain\Directory\Port\ServiceProviderRepository;
use App\Domain\Directory\ValueObject\ServiceProviderId;

/**
 * A moderator removes a photo, in every status (D-28). `RemovePhotoHandler` without an owner: the role is
 * checked at the door (ADR-0042 D1). A photo that has already gone is a no-op. Not recorded, and nobody
 * is told.
 */
final readonly class RemovePhotoAsModeratorHandler
{
    public function __construct(
        private ServiceProviderRepository $providers,
        private PhotoFiles $files,
    ) {
    }

    /**
     * The save may also throw Doctrine's optimistic-lock exception (D-13) — the controller's to map (a
     * 303 and a flash). No file has been touched then.
     *
     * @throws ServiceProviderNotFound (incl. a malformed id)
     */
    public function __invoke(RemovePhotoAsModerator $command): void
    {
        $provider = $this->providers->find(self::serviceProviderId($command->serviceProviderId))
            ?? throw ServiceProviderNotFound::create();
        $removed = $provider->removePhotoAsModerator($command->key);

        if (null !== $removed) {
            // The row, then the files; the reasons are in `RemovePhotoHandler`.
            $this->providers->save($provider);
            $this->files->discard($removed);
        }
    }

    /** A malformed id is a place that does not exist (a tampered URL). */
    private static function serviceProviderId(string $value): ServiceProviderId
    {
        try {
            return ServiceProviderId::fromString($value);
        } catch (InvalidServiceProviderId $e) {
            throw ServiceProviderNotFound::create($e);
        }
    }
}
