<?php

declare(strict_types=1);

namespace App\Infrastructure\Editorial\Http;

use App\Domain\Editorial\Exception\InvalidArticleSlug;
use App\Domain\Editorial\ValueObject\ArticleSlug;
use App\Infrastructure\Editorial\Persistence\Doctrine\DbalArticles;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The public sections (ADR-0041 decision 7): `/{news|articles|brands|models}` and
 * `/{section}/{slug}`. One statement per page (an article with subjects: at most four, for the
 * listings of its gear, ADR-0045), no limiter, no `#[IsGranted]`.
 *
 * **One 404** for a draft, an unpublished, an unknown, a wrong-kind and a non-canonical slug — for
 * everyone, admins included (the preview is the edit page). A slug that is malformed or not in its
 * canonical form (upper-case, padded) is answered **before any statement**, so each article has
 * exactly one URL and the canonical link agrees with the address bar. No route `requirements` on
 * `{slug}`: a route-level 404 would differ from this one.
 */
final class ArticlesController extends AbstractController
{
    public function __construct(
        private readonly DbalArticles $articles,
    ) {
    }

    #[Route('/{section}', name: 'app_articles', requirements: ['section' => ArticleSection::PATTERN], methods: ['GET'])]
    public function index(string $section, Request $request): Response
    {
        // Read once, shape checked here: never `InputBag`'s typed getters on a public query string.
        $page = $request->query->all()['page'] ?? null;
        $page = \is_string($page) && 1 === preg_match('/^[1-9][0-9]?$/D', $page) && (int) $page <= DbalArticles::MAX_PAGE ? (int) $page : 1;

        $result = $this->articles->published(ArticleSection::kindOf($section), $page);

        // A well-formed page past the last article: no indexable empty pages. Page 1 empty is the
        // section's "Nothing here yet."
        if ($page > 1 && [] === $result['articles']) {
            throw $this->createNotFoundException();
        }

        return $this->render('editorial/index.html.twig', [
            'section' => $section,
            'kind' => ArticleSection::kindOf($section),
            'articles' => $result['articles'],
            'page' => $page,
            'hasNext' => $page < DbalArticles::MAX_PAGE && $page * DbalArticles::PER_PAGE < $result['total'],
        ]);
    }

    #[Route('/{section}/{slug}', name: 'app_article', requirements: ['section' => ArticleSection::PATTERN], methods: ['GET'])]
    public function show(string $section, string $slug, ListingsForArticle $listings): Response
    {
        try {
            $parsed = ArticleSlug::fromString($slug);
        } catch (InvalidArticleSlug) {
            throw $this->createNotFoundException();
        }

        // The parser lower-cases and trims; the URL must already be what it would produce.
        if ($parsed->toString() !== $slug) {
            throw $this->createNotFoundException();
        }

        $article = $this->articles->findPublished(ArticleSection::kindOf($section), $parsed)
            ?? throw $this->createNotFoundException();

        return $this->render('editorial/show.html.twig', [
            'article' => $article,
            'section' => $section,
            'listings' => $listings($article['subjects']),
        ]);
    }
}
