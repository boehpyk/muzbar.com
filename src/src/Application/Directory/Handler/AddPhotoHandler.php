<?php

declare(strict_types=1);

namespace App\Application\Directory\Handler;

use App\Application\Directory\Command\AddPhoto;
use App\Domain\Directory\Exception\InvalidServiceProviderId;
use App\Domain\Directory\Exception\ServiceProviderNotFound;
use App\Domain\Directory\Port\PhotoFiles;
use App\Domain\Directory\Port\ServiceProviderRepository;
use App\Domain\Directory\ValueObject\OwnerId;
use App\Domain\Directory\ValueObject\ServiceProviderId;

/**
 * Adds a photo in the last place, in every status (D-27). Order: the ids → the files → the place → the
 * save. Not idempotent: a double-submit adds the picture twice, and the owner removes one.
 */
final readonly class AddPhotoHandler
{
    public function __construct(
        private ServiceProviderRepository $providers,
        private PhotoFiles $files,
    ) {
    }

    /**
     * The save may also throw Doctrine's optimistic-lock exception when another save overtook this
     * load (D-13) — the controller's to map (a 303 and a flash); the Application layer does not name it.
     *
     * @throws ServiceProviderNotFound                        (incl. a malformed id, and a place erased while the picture was processed)
     * @throws \App\Domain\Directory\Exception\InvalidOwnerId
     * @throws \App\Domain\Directory\Exception\InvalidPhoto   a refused file
     * @throws \App\Domain\Directory\Exception\NotTheOwner    D-2
     * @throws \App\Domain\Directory\Exception\TooManyPhotos  D-26
     */
    public function __invoke(AddPhoto $command): void
    {
        $id = self::serviceProviderId($command->serviceProviderId);
        $owner = OwnerId::fromString($command->ownerId);

        // THE FILES, THEN THE ROW (M-4, ADR-0046 decision 7): a crash in between leaves two files no row
        // names, which the sweep deletes. And the place is loaded only AFTER this: decoding takes over a
        // second, and any save of the place between our load and our save is a conflict (D-13). Loading
        // first would refuse somebody for every edit made during an upload.
        $photo = $this->files->keep($command->uploadedFile);

        try {
            $provider = $this->providers->find($id) ?? throw ServiceProviderNotFound::create();
            $provider->addPhoto($owner, $photo);
            $this->providers->save($provider);
        } catch (\DomainException $e) {
            // A refusal (the place filled up or was erased meanwhile) proves that nothing was committed,
            // so the new files can go now. A conflict is NOT caught here, although it looks like the same
            // proof: Doctrine throws the same exception when the COMMIT itself fails, and then the row may
            // name the files. Those, like the files of any other failure, are left to the sweep.
            $this->files->discard($photo);

            throw $e;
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
