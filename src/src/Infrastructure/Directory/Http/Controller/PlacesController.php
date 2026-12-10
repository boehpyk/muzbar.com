<?php

declare(strict_types=1);

namespace App\Infrastructure\Directory\Http\Controller;

use App\Domain\Directory\ValueObject\BoundingBox;
use App\Domain\Directory\ValueObject\ProviderKind;
use App\Infrastructure\Directory\Persistence\Doctrine\DbalPlaces;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The places page (directory-map D5, ADR-0038): published places, newest first, optionally of one
 * kind and inside one map viewport. Public — no `#[IsGranted]`, no `access_control` line.
 *
 * THE RULES THIS CLASS KEEPS:
 * - **`/places` is the component** (ADR-0028 d.6): one route, one response, one statement, one
 *   limiter token. The `places-map` controller re-requests this same URL and swaps `<main>`; there
 *   is no fragment, no JSON and no header-dependent branch, so a `fetch` and a navigation get the
 *   same bytes (AC-19).
 * - **Rate-limited per client IP, before any statement** (D10, ADR-0026 Q7): a refused request
 *   reaches no read.
 * - **Every bad parameter is dropped, never refused** (D-19/D-20, Search's S-5 shape): the query is
 *   read once with `->all()` and each value's shape checked here. Never `InputBag`'s typed getters
 *   (`get()`, `getInt()`, `all('bbox')`): each throws `BadRequestException` — a 400 — on the wrong
 *   shape. Meaning is the Domain's (`ProviderKind::tryFrom`, `BoundingBox::fromQuery`).
 * - **Links carry what survived** (AC-12): `kind`, the canonical `bbox`, `page` > 1, in that order —
 *   never echoed from the request.
 * - **No route `requirements`** and no GET writes (ADR-0015); the limiter's counter is throttling
 *   state, not the visitor's data.
 */
final class PlacesController extends AbstractController
{
    public function __construct(
        private readonly DbalPlaces $places,
        private readonly RateLimiterFactoryInterface $placesLimiter,
    ) {
    }

    #[Route('/places', name: 'app_places', methods: ['GET'])]
    public function __invoke(Request $request): Response
    {
        $limit = $this->placesLimiter->create($request->getClientIp() ?? 'unknown-client')->consume();
        if (!$limit->isAccepted()) {
            // Thrown, not `new Response(…, 429)`: the framework then sets `Retry-After` (BrowseController's shape).
            throw new TooManyRequestsHttpException($limit->getRetryAfter()->getTimestamp() - time(), 'Too many requests from this address. Please try again in a minute.');
        }

        $query = $request->query->all();

        $kind = \is_string($query['kind'] ?? null) ? ProviderKind::tryFrom($query['kind']) : null;
        $view = \is_string($query['bbox'] ?? null) ? BoundingBox::fromQuery($query['bbox']) : null;
        $page = $query['page'] ?? null;
        $page = \is_string($page) && ctype_digit($page) && \strlen($page) <= 2 && (int) $page >= 1 && (int) $page <= DbalPlaces::MAX_PAGE ? (int) $page : 1;

        $result = $this->places->published($kind, $view, $page);

        // The surviving query, in its one order (AC-12): what `data-places-url` and every link keep.
        $surviving = array_filter([
            'kind' => $kind?->value,
            'bbox' => $view?->toQuery(),
        ], static fn (?string $value): bool => null !== $value);

        return $this->render('directory/places.html.twig', [
            'places' => $result['places'],
            'total' => $result['total'],
            'page' => $page,
            'hasNext' => $page < DbalPlaces::MAX_PAGE && $page * DbalPlaces::PER_PAGE < $result['total'],
            'kind' => $kind,
            'kinds' => ProviderKind::cases(),
            'bbox' => $surviving['bbox'] ?? null,
            'surviving' => $surviving,
            // `http_build_query`, not the router's query string: it encodes the bbox commas (`%2C`)
            // exactly as the controller's `URLSearchParams` does, so both spell one URL one way (AC-12).
            'placesUrl' => $this->generateUrl('app_places').('' === ($q = http_build_query($surviving + ($page > 1 ? ['page' => $page] : []))) ? '' : '?'.$q),
        ]);
    }
}
