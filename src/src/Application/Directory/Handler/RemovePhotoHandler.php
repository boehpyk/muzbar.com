<?php

declare(strict_types=1);

namespace App\Application\Directory\Handler;

use App\Application\Directory\Command\RemovePhoto;
use App\Domain\Directory\Exception\InvalidServiceProviderId;
use App\Domain\Directory\Exception\ServiceProviderNotFound;
use App\Domain\Directory\Port\PhotoFiles;
use App\Domain\Directory\Port\ServiceProviderRepository;
use App\Domain\Directory\ValueObject\OwnerId;
use App\Domain\Directory\ValueObject\ServiceProviderId;

/**
 * The owner removes a photo, in every status (D-27). One that has already gone is a no-op that saves
 * nothing, so a repeated remove is harmless.
 */
final readonly class RemovePhotoHandler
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
     * @throws ServiceProviderNotFound                        (incl. a malformed id)
     * @throws \App\Domain\Directory\Exception\InvalidOwnerId
     * @throws \App\Domain\Directory\Exception\NotTheOwner    D-2
     */
    public function __invoke(RemovePhoto $command): void
    {
        $provider = $this->providers->find(self::serviceProviderId($command->serviceProviderId))
            ?? throw ServiceProviderNotFound::create();
        $removed = $provider->removePhoto(OwnerId::fromString($command->ownerId), $command->key);

        if (null !== $removed) {
            // The row, then the files (M-4, D-29): a save that fails must leave a photo whose files are
            // still there. `save()` is the commit, so once it returns the files can go.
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
