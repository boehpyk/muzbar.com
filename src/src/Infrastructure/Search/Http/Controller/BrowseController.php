<?php

declare(strict_types=1);

namespace App\Infrastructure\Search\Http\Controller;

use App\Application\Search\Handler\BrowseListingsHandler;
use App\Application\Search\Query\BrowseListings;
use App\Domain\Search\Exception\UnknownCategory;
use App\Domain\Search\ValueObject\Currency;
use App\Domain\Search\ValueObject\FacetedQuery;
use App\Domain\Search\ValueObject\Near;
use App\Infrastructure\Catalog\Persistence\Doctrine\DbalCategoryOutline;
use App\Infrastructure\Search\Http\BrowseParameters;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The browse page (search-browse): published listings at or below one category, newest first,
 * narrowed by facets. No `#[IsGranted]` and no `access_control` line: guests browse (PRD §6).
 *
 * THE RULES THIS CLASS KEEPS:
 * - **Shapes only, from `$request->query->all()` read once, through `BrowseParameters::fromArray()`**
 *   (plan D8, search-range-facets D9, ADR-0033 d.8). Never `all('f')`, `all('r')`, `all('price')`,
 *   `get()` or `getInt()`: each throws `BadRequestException` — a 400 — on a hostile shape (`?f=x`,
 *   `?r=x`, `?price[currency][]=EUR`, `?page[]=1`, `?q[]=x`), and S-5/S-10/S-13/S-15 say a hostile
 *   filter is a 200 with fewer filters. Every *meaning* (formats, caps, schema, currency, whole
 *   units) is the Domain's.
 * - **Links carry what survived** (AC-24): `BrowseParameters::survivingOf()` rebuilds `f`, `r`,
 *   `price` and `q` from the resolved query, never echoed from the request — the same builder
 *   Notification's `SearchCriteria` adapter uses.
 * - **One 404** for a category that is unknown, malformed or not a string — one `throw`, so the
 *   bodies cannot drift (AC-21). The route has **no `requirements`**: a route-level 404 would differ.
 * - **Bounded statements** (AC-23): the handler's, plus one outline read — read **after** the
 *   handler, so a malformed category issues no statement at all.
 * - **No GET writes** (ADR-0015); nothing here writes anything — the limiter's Redis counter is
 *   throttling state, not the visitor's data.
 * - **Rate-limited per client IP, before any statement** (ADR-0026 Q7): one 20-selection URL costs
 *   ~1.5 s of PostgreSQL planning, so a refused request reaches neither the handler nor the outline.
 */
final class BrowseController extends AbstractController
{
    public function __construct(
        private readonly BrowseListingsHandler $browse,
        private readonly DbalCategoryOutline $outline,
        private readonly RateLimiterFactoryInterface $browseLimiter,
    ) {
    }

    #[Route('/browse', name: 'app_browse', methods: ['GET'])]
    public function browse(Request $request): Response
    {
        $limit = $this->browseLimiter->create($request->getClientIp() ?? 'unknown-client')->consume();
        if (!$limit->isAccepted()) {
            // Thrown, not `new Response(…, 429)`: the framework then sets `Retry-After` from the
            // limiter's own reset instant (the EmailVerificationController pattern).
            throw new TooManyRequestsHttpException($limit->getRetryAfter()->getTimestamp() - time(), 'Too many searches from this address. Please try again in a minute.');
        }

        $params = BrowseParameters::fromArray($request->query->all());

        try {
            $result = ($this->browse)(new BrowseListings(
                $params->category,
                $params->filters,
                $params->ranges,
                $params->price,
                $params->text,
                $params->near,
                $params->page,
            ));
        } catch (UnknownCategory) {
            throw $this->createNotFoundException();
        }

        // The surviving query — what every link keeps (AC-24).
        $surviving = BrowseParameters::survivingOf($result->query());
        $categoryId = $surviving['category'];

        // Tolerant lookup: a category deleted since the handler's read renders without a breadcrumb.
        $rows = [];
        foreach ($this->outline->rows() as $row) {
            $rows[$row['id']] = $row;
        }

        $breadcrumb = [];
        for ($id = $categoryId; null !== $id && isset($rows[$id]); $id = $rows[$id]['parentId']) {
            array_unshift($breadcrumb, $rows[$id]);
        }

        return $this->render('search/browse.html.twig', [
            'result' => $result,
            'category' => null === $categoryId ? null : ($rows[$categoryId] ?? null),
            'categoryId' => $categoryId,
            'breadcrumb' => $breadcrumb,
            'children' => array_values(array_filter($rows, static fn (array $row): bool => $row['parentId'] === $categoryId)),
            'f' => $surviving['f'],
            'r' => $surviving['r'],
            'price' => $surviving['price'],
            'q' => $surviving['q'],
            'near' => $surviving['near'],
            'radii' => Near::RADII_KM,
            'currencies' => Currency::cases(),
            'perPage' => FacetedQuery::PER_PAGE,
            'maxPage' => FacetedQuery::MAX_PAGE,
        ]);
    }
}
