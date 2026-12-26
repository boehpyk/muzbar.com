<?php

declare(strict_types=1);

namespace App\Infrastructure\Directory\Http\Controller;

use App\Application\Directory\Command\AddPhoto;
use App\Application\Directory\Command\MakePhotoCover;
use App\Application\Directory\Command\RemovePhoto;
use App\Application\Directory\Handler\AddPhotoHandler;
use App\Application\Directory\Handler\MakePhotoCoverHandler;
use App\Application\Directory\Handler\RemovePhotoHandler;
use App\Domain\Directory\Exception\InvalidPhoto;
use App\Domain\Directory\Exception\NotTheOwner;
use App\Domain\Directory\Exception\PhotoNotFound;
use App\Domain\Directory\Exception\ServiceProviderNotFound;
use App\Domain\Directory\Exception\TooManyPhotos;
use App\Infrastructure\Directory\Form\PlacePhotoFormType;
use App\Infrastructure\Directory\Persistence\Doctrine\DbalPlaces;
use App\Infrastructure\Identity\Security\SecurityUser;
use Doctrine\ORM\OptimisticLockException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The owner's photos: add, remove, make cover (place-photos). `MyPlacesController`'s rules hold: the
 * owner is `SecurityUser::id()`, someone else's place is the same 404 as an unknown one, refusals are
 * not logged.
 *
 * - **Every answer is a 303 to the edit page with a flash, refusals included** (plan D6). No `#photos`
 *   fragment: it would scroll past the flash at the top.
 * - **Every write catches `OptimisticLockException`** (D-13), which closes the EntityManager: nothing
 *   below a catch reads through it. The add's message says "if it is missing" because the exception
 *   does not prove that nothing was committed (plan D3).
 *
 * ponytail: no automatic retry of a conflict; retry once if the flash ever shows up in practice.
 */
#[Route('/my-places/{id}/photos')]
#[IsGranted('ROLE_USER')]
final class PlacePhotosController extends AbstractController
{
    private const string TOO_MANY_TODAY = 'You have added a lot of photos in the last 24 hours. Please try again later.';
    private const string RACED_ADD = 'This place was changed at the same moment. Check the photos below and add yours again if it is missing.';
    private const string RACED = 'This place was changed at the same moment. Check the photos below and try again.';

    public function __construct(
        private readonly DbalPlaces $places,
    ) {
    }

    /** `$photoUploadLimiter` names the bucket shared with listing photos (plan D5). */
    #[Route('', name: 'app_place_photo_add', methods: ['POST'])]
    public function add(string $id, Request $request, #[CurrentUser] SecurityUser $user, AddPhotoHandler $addPhoto, RateLimiterFactoryInterface $photoUploadLimiter): Response
    {
        // Before the form: a bad token must not tell someone else's place from an unknown one.
        $place = $this->places->findOwned($id, $user->id()) ?? throw $this->createNotFoundException();

        $form = $this->createForm(PlacePhotoFormType::class);
        $form->handleRequest($request);
        $file = $form->isSubmitted() && $form->isValid() ? $form->get('file')->getData() : null;

        // In this order, the limiter last: what is refused for nothing costs no token.
        $refusal = match (true) {
            !$file instanceof File => self::firstError($form),
            $place['photos']->isFull() => TooManyPhotos::MESSAGE,
            !$photoUploadLimiter->create($user->id())->consume()->isAccepted() => self::TOO_MANY_TODAY,
            default => null,
        };

        if (null === $refusal) {
            try {
                // The path only: the client's file name and MIME type are never read (M-1).
                $addPhoto(new AddPhoto($place['id'], $user->id(), $file->getPathname()));
            } catch (NotTheOwner|ServiceProviderNotFound) {
                // Erased while the picture was being processed.
                throw $this->createNotFoundException();
            } catch (InvalidPhoto|TooManyPhotos $e) {
                $refusal = $e->getMessage();
            } catch (OptimisticLockException) {
                $refusal = self::RACED_ADD;
            }
        }

        $this->addFlash(null === $refusal ? 'success' : 'error', $refusal ?? 'Photo added.');

        return $this->backToEdit($place['id']);
    }

    #[Route('/{key}/remove', name: 'app_place_photo_remove', methods: ['POST'])]
    public function remove(string $id, string $key, Request $request, #[CurrentUser] SecurityUser $user, RemovePhotoHandler $removePhoto): Response
    {
        $this->assertToken('remove-place-photo-'.$key, $request);
        $place = $this->places->findOwned($id, $user->id()) ?? throw $this->createNotFoundException();

        try {
            // A photo that has already gone is a no-op, so a sequential double-submit is the same success.
            $removePhoto(new RemovePhoto($place['id'], $user->id(), $key));
            $this->addFlash('success', 'Photo removed.');
        } catch (NotTheOwner|ServiceProviderNotFound) {
            throw $this->createNotFoundException();
        } catch (OptimisticLockException) {
            $this->addFlash('error', self::RACED);
        }

        return $this->backToEdit($place['id']);
    }

    #[Route('/{key}/cover', name: 'app_place_photo_cover', methods: ['POST'])]
    public function cover(string $id, string $key, Request $request, #[CurrentUser] SecurityUser $user, MakePhotoCoverHandler $makeCover): Response
    {
        $this->assertToken('cover-place-photo-'.$key, $request);
        $place = $this->places->findOwned($id, $user->id()) ?? throw $this->createNotFoundException();

        try {
            $makeCover(new MakePhotoCover($place['id'], $user->id(), $key));
            $this->addFlash('success', 'Cover changed.');
        } catch (NotTheOwner|ServiceProviderNotFound) {
            throw $this->createNotFoundException();
        } catch (PhotoNotFound $e) {
            $this->addFlash('error', $e->getMessage());
        } catch (OptimisticLockException) {
            $this->addFlash('error', self::RACED);
        }

        return $this->backToEdit($place['id']);
    }

    /** The token before the lookup (ADR-0021 d.13): a bad token is the same 403 for every id. */
    private function assertToken(string $tokenId, Request $request): void
    {
        if (!$this->isCsrfTokenValid($tokenId, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }
    }

    private function backToEdit(string $placeId): Response
    {
        return $this->redirectToRoute('app_place_edit', ['id' => $placeId], Response::HTTP_SEE_OTHER);
    }

    /**
     * The form's own errors (CSRF, a POST too large for PHP) come before the file's. A POST without the
     * form's fields at all is not "submitted" and has none.
     *
     * @param FormInterface<array<string, mixed>|null> $form
     */
    private static function firstError(FormInterface $form): string
    {
        foreach ($form->getErrors(true) as $error) {
            return $error->getMessage();
        }

        return PlacePhotoFormType::NO_FILE;
    }
}
