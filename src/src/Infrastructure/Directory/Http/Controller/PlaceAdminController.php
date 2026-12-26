<?php

declare(strict_types=1);

namespace App\Infrastructure\Directory\Http\Controller;

use App\Application\Directory\Command\ReinstateServiceProvider;
use App\Application\Directory\Command\RemovePhotoAsModerator;
use App\Application\Directory\Command\TakeDownServiceProvider;
use App\Application\Directory\Handler\ReinstateServiceProviderHandler;
use App\Application\Directory\Handler\RemovePhotoAsModeratorHandler;
use App\Application\Directory\Handler\TakeDownServiceProviderHandler;
use App\Domain\Directory\Exception\InvalidOwnerId;
use App\Domain\Directory\Exception\ServiceProviderNotFound;
use App\Domain\Directory\Exception\ServiceProviderNotPublished;
use App\Domain\Directory\ValueObject\OwnerId;
use App\Domain\Directory\ValueObject\ProviderKind;
use App\Domain\Directory\ValueObject\ProviderStatus;
use App\Infrastructure\Directory\Persistence\Doctrine\DbalPlaces;
use Doctrine\ORM\OptimisticLockException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The moderator's places (ADR-0042): browse every place, inspect one, take it down, reinstate it,
 * remove one photo.
 * `#[IsGranted]` is belt and braces with `security.yaml`'s anchored `^/admin(/|$)` (ADR-0005's two locks).
 *
 * - **Reads are `DbalPlaces`' admin methods** (DBAL, one statement each) — no GET loads an aggregate.
 * - **Filters are dropped, never refused**: the query is read once with `all()` (never `InputBag`'s
 *   typed getters — `?kind[]=x` would be a 400), and a bad value renders the page without it.
 * - **POST: CSRF before the lookup** (a bad token is the same 403 for every id), then the handler.
 *   `OptimisticLockException` is this write path's answer to D-13 (the ADR-0036 footgun): a flash,
 *   not a 500 — and not logged, it is a race, not a fault.
 */
#[Route('/admin/places')]
#[IsGranted('ROLE_ADMIN')]
final class PlaceAdminController extends AbstractController
{
    private const string RACED = 'This place was changed at the same moment. Check it and try again.';

    public function __construct(
        private readonly DbalPlaces $places,
    ) {
    }

    #[Route('', name: 'admin_place_index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $query = $request->query->all();
        $kind = \is_string($query['kind'] ?? null) ? ProviderKind::tryFrom($query['kind']) : null;
        $status = \is_string($query['status'] ?? null) ? ProviderStatus::tryFrom($query['status']) : null;
        $owner = self::ownerId($query['owner'] ?? null);
        $page = self::page($query['page'] ?? null);

        return $this->render('directory/admin/index.html.twig', $this->places->forAdmin($kind, $status, $owner, $page) + [
            // Not `kind`: the admin layout sets its own `kind` (the raw query value) in the shared context.
            'placeKind' => $kind,
            'status' => $status,
            'owner' => $owner?->toString(),
            'page' => $page,
            'perPage' => DbalPlaces::PER_PAGE,
            'kinds' => ProviderKind::cases(),
            'statuses' => ProviderStatus::cases(),
        ]);
    }

    #[Route('/{id}', name: 'admin_place_show', requirements: ['id' => Requirement::UUID], methods: ['GET'])]
    public function show(string $id): Response
    {
        return $this->render('directory/admin/show.html.twig', [
            'place' => $this->places->findForAdmin($id) ?? throw $this->createNotFoundException(),
        ]);
    }

    /** POST only: no GET may change state (ADR-0015). */
    #[Route('/{id}/take-down', name: 'admin_place_take_down', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
    public function takeDown(string $id, Request $request, TakeDownServiceProviderHandler $takeDown): Response
    {
        $this->assertToken('take-down-place-'.$id, $request);

        try {
            // A repeat is the aggregate's no-op: a double-submit lands on the same success (AC-9).
            $takeDown(new TakeDownServiceProvider($id));
            $this->addFlash('success', 'Taken down.');
        } catch (ServiceProviderNotFound) {
            throw $this->createNotFoundException();
        } catch (ServiceProviderNotPublished $e) {
            $this->addFlash('error', $e->getMessage());
        } catch (OptimisticLockException) {
            $this->addFlash('error', self::RACED);
        }

        return $this->redirectToRoute('admin_place_show', ['id' => $id], Response::HTTP_SEE_OTHER);
    }

    #[Route('/{id}/reinstate', name: 'admin_place_reinstate', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
    public function reinstate(string $id, Request $request, ReinstateServiceProviderHandler $reinstate): Response
    {
        $this->assertToken('reinstate-place-'.$id, $request);

        try {
            $reinstate(new ReinstateServiceProvider($id));
            $this->addFlash('success', 'Reinstated. The owner can publish it again.');
        } catch (ServiceProviderNotFound) {
            throw $this->createNotFoundException();
        } catch (OptimisticLockException) {
            $this->addFlash('error', self::RACED);
        }

        return $this->redirectToRoute('admin_place_show', ['id' => $id], Response::HTTP_SEE_OTHER);
    }

    /** Every status (D-28); not recorded, nobody is told. A photo already gone is the same success. */
    #[Route('/{id}/photos/{key}/remove', name: 'admin_place_photo_remove', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
    public function removePhoto(string $id, string $key, Request $request, RemovePhotoAsModeratorHandler $removePhoto): Response
    {
        $this->assertToken('remove-place-photo-'.$key, $request);

        try {
            $removePhoto(new RemovePhotoAsModerator($id, $key));
            $this->addFlash('success', 'Photo removed.');
        } catch (ServiceProviderNotFound) {
            throw $this->createNotFoundException();
        } catch (OptimisticLockException) {
            $this->addFlash('error', self::RACED);
        }

        return $this->redirectToRoute('admin_place_show', ['id' => $id], Response::HTTP_SEE_OTHER);
    }

    /** The token before the lookup (ADR-0021 d.13): a bad token is the same 403 for every id. */
    private function assertToken(string $tokenId, Request $request): void
    {
        if (!$this->isCsrfTokenValid($tokenId, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }
    }

    private static function ownerId(mixed $value): ?OwnerId
    {
        if (!\is_string($value)) {
            return null;
        }

        try {
            return OwnerId::fromString($value);
        } catch (InvalidOwnerId) {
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
