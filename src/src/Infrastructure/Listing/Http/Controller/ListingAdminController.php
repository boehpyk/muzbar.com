<?php

declare(strict_types=1);

namespace App\Infrastructure\Listing\Http\Controller;

use App\Application\Listing\Command\DeleteListing;
use App\Application\Listing\Command\ReinstateListing;
use App\Application\Listing\Command\RemoveListingPhotoAsModerator;
use App\Application\Listing\Command\TakeDownListing;
use App\Application\Listing\Handler\DeleteListingHandler;
use App\Application\Listing\Handler\ReinstateListingHandler;
use App\Application\Listing\Handler\RemoveListingPhotoAsModeratorHandler;
use App\Application\Listing\Handler\TakeDownListingHandler;
use App\Domain\Listing\Exception\InvalidSellerId;
use App\Domain\Listing\Exception\ListingDeletionNotConfirmed;
use App\Domain\Listing\Exception\ListingNotFound;
use App\Domain\Listing\Exception\ListingNotPublished;
use App\Domain\Listing\ValueObject\ListingStatus;
use App\Domain\Listing\ValueObject\SellerId;
use App\Infrastructure\Catalog\Persistence\Doctrine\DbalCategoryOutline;
use App\Infrastructure\Listing\Form\LeafCategoryChoices;
use App\Infrastructure\Listing\Persistence\Doctrine\DbalAdminListings;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The moderator's listings (ADR-0042): browse every listing, inspect one, take it down, reinstate it,
 * remove one photo, delete it for good.
 * `PlaceAdminController`'s shape — two locks, filters dropped never refused, CSRF before the lookup.
 * The listing write is a **claim** (D6): `false` from the handler means the status moved between the
 * load and the write, and nothing was written — the moderator is told, the seller's edit is intact.
 * The detail page's category path is Catalog's read model (`DbalCategoryOutline`, the existing UI crossing).
 */
#[Route('/admin/listings')]
#[IsGranted('ROLE_ADMIN')]
final class ListingAdminController extends AbstractController
{
    private const string RACED = 'This listing was changed at the same moment. Check it and try again.';

    public function __construct(
        private readonly DbalAdminListings $listings,
        private readonly DbalCategoryOutline $outline,
    ) {
    }

    #[Route('', name: 'admin_listing_index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $query = $request->query->all();
        $status = \is_string($query['status'] ?? null) ? ListingStatus::tryFrom($query['status']) : null;
        $seller = self::sellerId($query['seller'] ?? null);
        $page = self::page($query['page'] ?? null);

        return $this->render('listing/admin/index.html.twig', $this->listings->page($status, $seller, $page) + [
            'status' => $status,
            'seller' => $seller?->toString(),
            'page' => $page,
            'perPage' => DbalAdminListings::PER_PAGE,
            'statuses' => ListingStatus::cases(),
        ]);
    }

    #[Route('/{id}', name: 'admin_listing_show', requirements: ['id' => Requirement::UUID], methods: ['GET'])]
    public function show(string $id): Response
    {
        return $this->showPage($id);
    }

    /** POST only: no GET may change state (ADR-0015). */
    #[Route('/{id}/take-down', name: 'admin_listing_take_down', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
    public function takeDown(string $id, Request $request, TakeDownListingHandler $takeDown): Response
    {
        $this->assertToken('take-down-listing-'.$id, $request);

        try {
            // A repeat is the aggregate's no-op: a double-submit lands on the same success (AC-9).
            $written = $takeDown(new TakeDownListing($id));
            $this->addFlash($written ? 'success' : 'error', $written ? 'Taken down.' : self::RACED);
        } catch (ListingNotFound) {
            throw $this->createNotFoundException();
        } catch (ListingNotPublished) {
            $this->addFlash('error', 'Only a listing that was published can be taken down.');
        }

        return $this->redirectToRoute('admin_listing_show', ['id' => $id], Response::HTTP_SEE_OTHER);
    }

    #[Route('/{id}/reinstate', name: 'admin_listing_reinstate', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
    public function reinstate(string $id, Request $request, ReinstateListingHandler $reinstate): Response
    {
        $this->assertToken('reinstate-listing-'.$id, $request);

        try {
            $written = $reinstate(new ReinstateListing($id));
            $this->addFlash($written ? 'success' : 'error', $written ? 'Reinstated. The owner can publish it again.' : self::RACED);
        } catch (ListingNotFound) {
            throw $this->createNotFoundException();
        }

        return $this->redirectToRoute('admin_listing_show', ['id' => $id], Response::HTTP_SEE_OTHER);
    }

    /** Every status (L-41); not recorded, nobody is told (ADR-0047 decision 5). A photo already gone is the same success. */
    #[Route('/{id}/photos/{key}/remove', name: 'admin_listing_photo_remove', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
    public function removePhoto(string $id, string $key, Request $request, RemoveListingPhotoAsModeratorHandler $removePhoto): Response
    {
        $this->assertToken('remove-listing-photo-'.$key, $request);

        try {
            $removePhoto(new RemoveListingPhotoAsModerator($id, $key));
        } catch (ListingNotFound) {
            throw $this->createNotFoundException();
        }

        $this->addFlash('success', 'Photo removed.');

        return $this->redirectToRoute('admin_listing_show', ['id' => $id], Response::HTTP_SEE_OTHER);
    }

    /** Every status, for good. The title is typed as confirmation; the handler checks it. The flash names nothing. */
    #[Route('/{id}/delete', name: 'admin_listing_delete', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
    public function delete(string $id, Request $request, DeleteListingHandler $delete): Response
    {
        $this->assertToken('delete-listing-'.$id, $request);
        $confirmation = $request->request->all()['confirmation'] ?? '';

        try {
            $delete(new DeleteListing($id, \is_string($confirmation) ? $confirmation : ''));
        } catch (ListingNotFound) {
            throw $this->createNotFoundException();
        } catch (ListingDeletionNotConfirmed $e) {
            return $this->showPage($id, $e->getMessage());
        }

        $this->addFlash('success', 'Listing deleted.');

        return $this->redirectToRoute('admin_listing_index', [], Response::HTTP_SEE_OTHER);
    }

    private function showPage(string $id, ?string $deleteError = null): Response
    {
        $listing = $this->listings->find($id) ?? throw $this->createNotFoundException();

        return $this->render('listing/admin/show.html.twig', [
            'listing' => $listing,
            'path' => LeafCategoryChoices::paths($this->outline->rows())[$listing['categoryId']] ?? null,
            'deleteError' => $deleteError,
        ], new Response(null, null === $deleteError ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    /** The token before the lookup (ADR-0021 d.13): a bad token is the same 403 for every id. */
    private function assertToken(string $tokenId, Request $request): void
    {
        if (!$this->isCsrfTokenValid($tokenId, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }
    }

    private static function sellerId(mixed $value): ?SellerId
    {
        if (!\is_string($value)) {
            return null;
        }

        try {
            return SellerId::fromString($value);
        } catch (InvalidSellerId) {
            return null;
        }
    }

    /** 1…10 000, else 1 (ADR-0042 D9). */
    private static function page(mixed $value): int
    {
        $page = \is_string($value) && 1 === preg_match('/^[1-9]\d{0,4}$/D', $value) ? (int) $value : 1;

        return $page <= 10_000 ? $page : 1;
    }
}
