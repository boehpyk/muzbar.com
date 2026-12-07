<?php

declare(strict_types=1);

namespace App\Infrastructure\Directory\Http\Controller;

use App\Infrastructure\Directory\Persistence\Doctrine\DbalPlaces;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A place's public page (ADR-0036 decision 11). Public: no `#[IsGranted]`, no `access_control`, and
 * **no route `requirements`** — a draft, a withdrawn place, an unknown and a malformed id are one
 * 404 for everyone, the owner included (no preview, Q7). One statement (`findPublished()`); a
 * malformed id issues none.
 */
final class PlaceController extends AbstractController
{
    public function __construct(
        private readonly DbalPlaces $places,
    ) {
    }

    #[Route('/places/{id}', name: 'app_place_show', methods: ['GET'])]
    public function __invoke(string $id): Response
    {
        $place = $this->places->findPublished($id) ?? throw $this->createNotFoundException();

        return $this->render('directory/show.html.twig', ['place' => $place]);
    }
}
