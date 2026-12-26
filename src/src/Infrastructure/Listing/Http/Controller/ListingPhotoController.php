<?php

declare(strict_types=1);

namespace App\Infrastructure\Listing\Http\Controller;

use App\Application\Listing\Command\AddListingPhoto;
use App\Application\Listing\Command\MakeListingPhotoCover;
use App\Application\Listing\Command\RemoveListingPhoto;
use App\Application\Listing\Handler\AddListingPhotoHandler;
use App\Application\Listing\Handler\MakeListingPhotoCoverHandler;
use App\Application\Listing\Handler\RemoveListingPhotoHandler;
use App\Domain\Listing\Exception\InvalidPhoto;
use App\Domain\Listing\Exception\ListingNotFound;
use App\Domain\Listing\Exception\NotTheSeller;
use App\Domain\Listing\Exception\PhotoNotFound;
use App\Domain\Listing\Exception\TooManyPhotos;
use App\Infrastructure\Identity\Security\SecurityUser;
use App\Infrastructure\Listing\Form\ListingPhotoFormType;
use App\Infrastructure\Listing\Persistence\Doctrine\DbalSellerDrafts;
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
 * The seller's photos: add, remove, make cover (listing-photos). `SellController`'s rules hold: the
 * seller is `SecurityUser::id()`, someone else's listing is the same 404 as an unknown one, refusals
 * are not logged.
 *
 * **Every answer is a 303 to the edit page with a flash, refusals included** (plan D8), never a 422:
 * the form holds nothing a browser would refill, and the edit page rendered under this URL would make
 * the listing form, which has no `action` on purpose, post its next "Save" here.
 */
#[Route('/sell/drafts/{id}/photos')]
#[IsGranted('ROLE_USER')]
final class ListingPhotoController extends AbstractController
{
    private const string TOO_MANY_TODAY = 'You have added a lot of photos in the last 24 hours. Please try again later.';

    public function __construct(
        private readonly DbalSellerDrafts $drafts,
    ) {
    }

    #[Route('', name: 'app_sell_photo_add', methods: ['POST'])]
    public function add(string $id, Request $request, #[CurrentUser] SecurityUser $user, AddListingPhotoHandler $addPhoto, RateLimiterFactoryInterface $listingPhotoUploadLimiter): Response
    {
        // Before the form: a bad token must not tell someone else's listing from an unknown one.
        $listing = $this->drafts->find($id, $user->id()) ?? throw $this->createNotFoundException();

        $form = $this->createForm(ListingPhotoFormType::class);
        $form->handleRequest($request);
        $file = $form->isSubmitted() && $form->isValid() ? $form->get('file')->getData() : null;

        // In this order, the limiter last: what is refused for nothing costs no token (plan D7).
        $refusal = match (true) {
            !$file instanceof File => self::firstError($form),
            $listing['photos']->isFull() => TooManyPhotos::MESSAGE,
            !$listingPhotoUploadLimiter->create($user->id())->consume()->isAccepted() => self::TOO_MANY_TODAY,
            default => null,
        };

        if (null === $refusal) {
            try {
                // The path only: the client's file name and MIME type are never read (M-1).
                $addPhoto(new AddListingPhoto($listing['id'], $user->id(), $file->getPathname()));
            } catch (NotTheSeller|ListingNotFound) {
                // Deleted while the picture was being processed.
                throw $this->createNotFoundException();
            } catch (InvalidPhoto|TooManyPhotos $e) {
                $refusal = $e->getMessage();
            }
        }

        $this->addFlash(null === $refusal ? 'success' : 'error', $refusal ?? 'Photo added.');

        return $this->backToEdit($listing['id']);
    }

    #[Route('/{key}/remove', name: 'app_sell_photo_remove', methods: ['POST'])]
    public function remove(string $id, string $key, Request $request, #[CurrentUser] SecurityUser $user, RemoveListingPhotoHandler $removePhoto): Response
    {
        $this->assertToken('remove-listing-photo-'.$key, $request);
        $listing = $this->drafts->find($id, $user->id()) ?? throw $this->createNotFoundException();

        try {
            // A photo that has already gone is a no-op, so a double-submit lands on the same success.
            $removePhoto(new RemoveListingPhoto($listing['id'], $user->id(), $key));
        } catch (NotTheSeller|ListingNotFound) {
            throw $this->createNotFoundException();
        }

        $this->addFlash('success', 'Photo removed.');

        return $this->backToEdit($listing['id']);
    }

    #[Route('/{key}/cover', name: 'app_sell_photo_cover', methods: ['POST'])]
    public function cover(string $id, string $key, Request $request, #[CurrentUser] SecurityUser $user, MakeListingPhotoCoverHandler $makeCover): Response
    {
        $this->assertToken('cover-listing-photo-'.$key, $request);
        $listing = $this->drafts->find($id, $user->id()) ?? throw $this->createNotFoundException();

        try {
            $makeCover(new MakeListingPhotoCover($listing['id'], $user->id(), $key));
            $this->addFlash('success', 'Cover changed.');
        } catch (NotTheSeller|ListingNotFound) {
            throw $this->createNotFoundException();
        } catch (PhotoNotFound $e) {
            $this->addFlash('error', $e->getMessage());
        }

        return $this->backToEdit($listing['id']);
    }

    /** The token before the lookup (ADR-0021 d.13): a bad token is the same 403 for every id. */
    private function assertToken(string $tokenId, Request $request): void
    {
        if (!$this->isCsrfTokenValid($tokenId, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }
    }

    private function backToEdit(string $listingId): Response
    {
        return $this->redirectToRoute('app_sell_draft_edit', ['id' => $listingId], Response::HTTP_SEE_OTHER);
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

        return ListingPhotoFormType::NO_FILE;
    }
}
