<?php

declare(strict_types=1);

namespace App\Infrastructure\Editorial\Http;

use App\Application\Editorial\Command\DeleteArticle;
use App\Application\Editorial\Command\DraftArticle;
use App\Application\Editorial\Command\RemoveHeaderImage;
use App\Application\Editorial\Command\ReviseArticle;
use App\Application\Editorial\Command\SetHeaderImage;
use App\Application\Editorial\Command\UnpublishArticle;
use App\Application\Editorial\Handler\DeleteArticleHandler;
use App\Application\Editorial\Handler\DraftArticleHandler;
use App\Application\Editorial\Handler\RemoveHeaderImageHandler;
use App\Application\Editorial\Handler\ReviseArticleHandler;
use App\Application\Editorial\Handler\SetHeaderImageHandler;
use App\Application\Editorial\Handler\UnpublishArticleHandler;
use App\Domain\Editorial\Exception\ArticleNotDeletable;
use App\Domain\Editorial\Exception\ArticleNotFound;
use App\Domain\Editorial\Exception\ArticleNotPublished;
use App\Domain\Editorial\Exception\ArticleSlugFrozen;
use App\Domain\Editorial\Exception\ArticleSlugTaken;
use App\Domain\Editorial\Exception\InvalidAltText;
use App\Domain\Editorial\Exception\InvalidArticleKind;
use App\Domain\Editorial\Exception\InvalidArticleLede;
use App\Domain\Editorial\Exception\InvalidArticleSlug;
use App\Domain\Editorial\Exception\InvalidArticleText;
use App\Domain\Editorial\Exception\InvalidArticleTitle;
use App\Domain\Editorial\Exception\InvalidHeaderImage;
use App\Domain\Editorial\Exception\TooManySubjects;
use App\Domain\Editorial\Exception\UnknownGear;
use App\Domain\Editorial\ValueObject\AltText;
use App\Domain\Editorial\ValueObject\ArticleKind;
use App\Domain\Editorial\ValueObject\ArticleStatus;
use App\Domain\Editorial\ValueObject\ArticleTitle;
use App\Domain\Editorial\ValueObject\HeaderImage;
use App\Domain\Editorial\ValueObject\Subjects;
use App\Infrastructure\Editorial\Form\AboutLines;
use App\Infrastructure\Editorial\Form\ArticleBodyPictureFormType;
use App\Infrastructure\Editorial\Form\ArticleFormType;
use App\Infrastructure\Editorial\Form\ArticleImageFormType;
use App\Infrastructure\Editorial\Form\ArticleSlugDeriver;
use App\Infrastructure\Editorial\Media\BodyPictures;
use App\Infrastructure\Editorial\Persistence\Doctrine\DbalArticles;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\ClickableInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The admin screens for articles (ADR-0041 decision 9). Unstyled, on `admin/layout.html.twig`.
 *
 * `#[IsGranted]` is belt and braces with `security.yaml`'s anchored `^/admin(/|$)` rule (ADR-0005's
 * two locks).
 *
 * TWO RULES THIS CLASS KEEPS:
 * - **Every read goes through `DbalArticles`, never the EntityManager.** A slug race lost at the
 *   unique index closes the EM inside `flush()`, and the 422 re-render must still work (decision 4,
 *   AC-15). The edit page's row is read once, before the handler, and serves the form, the kind
 *   label and the preview.
 * - **Domain refusals are not logged.** They are user errors, shown on their field in the failure
 *   contract's words (the Domain messages are those words).
 *
 * @phpstan-type EditableArticle array{id: string, kind: ArticleKind, title: string, slug: string, lede: string, text: string, subjects: Subjects, image: ?HeaderImage, status: ArticleStatus, publishedAt: ?\DateTimeImmutable}
 */
#[Route('/admin/articles')]
#[IsGranted('ROLE_ADMIN')]
final class ArticleAdminController extends AbstractController
{
    private const string UNDERIVABLE_SLUG = 'Enter a slug: one could not be derived from this title.';

    public function __construct(
        private readonly DbalArticles $articles,
        private readonly ArticleSlugDeriver $slugDeriver,
        private readonly AboutLines $about,
    ) {
    }

    #[Route('', name: 'admin_article_index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        // Never `InputBag`'s typed getters on a query string: a bad shape is dropped, not a 400.
        $query = $request->query->all();
        $kind = \is_string($query['kind'] ?? null) ? ArticleKind::tryFrom($query['kind']) : null;
        $status = \is_string($query['status'] ?? null) ? ArticleStatus::tryFrom($query['status']) : null;

        return $this->render('editorial/admin/index.html.twig', [
            'articles' => $this->articles->forAdmin($kind, $status),
            'kind' => $kind,
            'status' => $status,
            'kinds' => ArticleKind::cases(),
            'statuses' => ArticleStatus::cases(),
        ]);
    }

    #[Route('/new', name: 'admin_article_new', methods: ['GET', 'POST'])]
    public function new(Request $request, DraftArticleHandler $draft): Response
    {
        $form = $this->createForm(ArticleFormType::class, [], ['with_kind' => true, 'save_label' => 'Save draft']);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $data = self::submitted($form);

            if (null !== ($about = $this->aboutFrom($form, $data['about'])) && null !== ($slug = $this->slugFor($form, $data))) {
                try {
                    $id = $draft(new DraftArticle($data['kind'], $data['title'], $slug, $data['lede'], $data['text'], $about['brandIds'], $about['modelIds']));
                    $this->addFlash('success', 'Article saved as a draft.');

                    return $this->redirectToRoute('admin_article_edit', ['id' => $id], Response::HTTP_SEE_OTHER);
                } catch (InvalidArticleKind|InvalidArticleTitle|InvalidArticleSlug|InvalidArticleLede|InvalidArticleText|TooManySubjects|UnknownGear|ArticleSlugTaken $e) {
                    self::mapRefusal($form, $e);
                }
            }
        }

        return $this->render('editorial/admin/new.html.twig', ['form' => $form, 'bodyPictureForm' => $this->bodyPictureForm()], self::statusFor($form));
    }

    #[Route('/{id}/edit', name: 'admin_article_edit', requirements: ['id' => Requirement::UUID], methods: ['GET', 'POST'])]
    public function edit(string $id, Request $request, ReviseArticleHandler $revise): Response
    {
        $article = $this->articles->findForAdmin($id) ?? throw $this->createNotFoundException();

        $form = $this->articleForm($article);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $data = self::submitted($form);

            if (null !== ($about = $this->aboutFrom($form, $data['about'])) && null !== ($slug = $this->slugFor($form, $data))) {
                $publish = self::publishClicked($form);

                try {
                    $revise(new ReviseArticle($article['id'], $data['title'], $slug, $data['lede'], $data['text'], $about['brandIds'], $about['modelIds'], $publish));
                    $this->addFlash('success', $publish ? 'Article published.' : 'Article saved.');

                    return $this->redirectToRoute('admin_article_edit', ['id' => $article['id']], Response::HTTP_SEE_OTHER);
                } catch (ArticleNotFound) {
                    // Deleted in another tab since this page read it.
                    throw $this->createNotFoundException();
                } catch (InvalidArticleTitle|InvalidArticleSlug|InvalidArticleLede|InvalidArticleText|TooManySubjects|UnknownGear|ArticleSlugTaken|ArticleSlugFrozen $e) {
                    self::mapRefusal($form, $e);
                }
            }
        }

        return $this->editPage($article, $form, $this->imageForm($article));
    }

    /**
     * Stores a picture for an article's text and answers with the Markdown that shows it, or with one
     * sentence of refusal. No article id: a new article can use it too, and no row changes. A 200, not
     * a redirect, because there is no stored thing to redirect to.
     */
    #[Route('/pictures', name: 'admin_article_picture', methods: ['POST'])]
    public function picture(Request $request, BodyPictures $pictures): Response
    {
        $form = $this->bodyPictureForm();
        $form->handleRequest($request);

        try {
            foreach ($form->getErrors(true) as $error) {
                return $this->pictureRefused($error->getMessage());
            }

            // Also a POST without the form's fields at all, which is not "submitted".
            $file = $form->get('file')->getData();
            if (!$file instanceof File) {
                throw InvalidHeaderImage::missing();
            }

            /** @var string $description */
            $description = $form->get('alt')->getData();
            // Before the picture is decoded, which is the slow step.
            $alt = AltText::fromString($description);
            $path = $pictures->keep($file->getPathname());
        } catch (InvalidAltText|InvalidHeaderImage $e) {
            return $this->pictureRefused($e->getMessage());
        }

        return $this->render('editorial/admin/picture.html.twig', [
            'refusal' => null,
            'snippet' => BodyPictures::markdown($path, $alt),
            'path' => $path,
            'alt' => $alt->toString(),
        ]);
    }

    /**
     * Sets or replaces the picture, or — without a file — its alt text. Its own route: a POST over
     * `post_max_size` counts as a submit of every form its page handles (plan D3).
     */
    #[Route('/{id}/image', name: 'admin_article_image', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
    public function image(string $id, Request $request, SetHeaderImageHandler $set): Response
    {
        $article = $this->articles->findForAdmin($id) ?? throw $this->createNotFoundException();

        $form = $this->imageForm($article);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            /** @var array{file: ?File, alt: string} $data */
            $data = $form->getData();

            try {
                // The path only: the client's file name and MIME type are never read (M-1).
                $set(new SetHeaderImage($article['id'], $data['file']?->getPathname(), $data['alt']));
                $this->addFlash('success', 'Picture saved.');

                return $this->redirectToRoute('admin_article_edit', ['id' => $article['id']], Response::HTTP_SEE_OTHER);
            } catch (ArticleNotFound) {
                // Deleted in another tab since this page read it.
                throw $this->createNotFoundException();
            } catch (InvalidAltText $e) {
                $form->get('alt')->addError(new FormError($e->getMessage()));
            } catch (InvalidHeaderImage $e) {
                $form->get('file')->addError(new FormError($e->getMessage()));
                // Another request may have changed the picture: show the stored one, not the one read above.
                $article = $this->articles->findForAdmin($id) ?? throw $this->createNotFoundException();
            }
        }

        // A POST without the form's fields at all is not "submitted", but it is refused all the same.
        return $this->editPage($article, $this->articleForm($article), $form, Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    #[Route('/{id}/image/remove', name: 'admin_article_image_remove', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
    public function removeImage(string $id, Request $request, RemoveHeaderImageHandler $remove): Response
    {
        if (!$this->isCsrfTokenValid('remove-article-image-'.$id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        try {
            $remove(new RemoveHeaderImage($id));
        } catch (ArticleNotFound) {
            throw $this->createNotFoundException();
        }

        $this->addFlash('success', 'Picture removed.');

        return $this->redirectToRoute('admin_article_edit', ['id' => $id], Response::HTTP_SEE_OTHER);
    }

    /** POST only: no GET may change state (ADR-0015's accepted risk). */
    #[Route('/{id}/unpublish', name: 'admin_article_unpublish', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
    public function unpublish(string $id, Request $request, UnpublishArticleHandler $unpublish): Response
    {
        // The token before the lookup (ADR-0021 d.13): a bad token is the same 403 for every id.
        if (!$this->isCsrfTokenValid('unpublish-article-'.$id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        try {
            // An unpublished article is a no-op, so a double-submit lands on the same success (E-8).
            $unpublish(new UnpublishArticle($id));
            $this->addFlash('success', 'Article unpublished.');
        } catch (ArticleNotFound) {
            throw $this->createNotFoundException();
        } catch (ArticleNotPublished $e) {
            $this->addFlash('error', $e->getMessage());
        }

        return $this->redirectToRoute('admin_article_edit', ['id' => $id], Response::HTTP_SEE_OTHER);
    }

    #[Route('/{id}/delete', name: 'admin_article_delete', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
    public function delete(string $id, Request $request, DeleteArticleHandler $delete): Response
    {
        if (!$this->isCsrfTokenValid('delete-article-'.$id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        try {
            $delete(new DeleteArticle($id));
        } catch (ArticleNotFound) {
            throw $this->createNotFoundException();
        } catch (ArticleNotDeletable $e) {
            // E-11: a published URL is unpublished, never 404'd by deletion.
            $this->addFlash('error', $e->getMessage());

            return $this->redirectToRoute('admin_article_edit', ['id' => $id], Response::HTTP_SEE_OTHER);
        }

        $this->addFlash('success', 'Article deleted.');

        return $this->redirectToRoute('admin_article_index', [], Response::HTTP_SEE_OTHER);
    }

    /**
     * @param EditableArticle $article
     *
     * @return FormInterface<array<string, mixed>>
     */
    private function articleForm(array $article): FormInterface
    {
        return $this->createForm(ArticleFormType::class, [
            'title' => $article['title'],
            'slug' => $article['slug'],
            'lede' => $article['lede'],
            'text' => $article['text'],
            'about' => $this->about->textOf($article['subjects']),
        ], [
            // Explicit: the picture's 422 renders this form under another URL.
            'action' => $this->generateUrl('admin_article_edit', ['id' => $article['id']]),
            'slug_frozen' => null !== $article['publishedAt'],
            'with_publish' => ArticleStatus::Published !== $article['status'],
        ]);
    }

    /**
     * @param EditableArticle $article
     *
     * @return FormInterface<array<string, mixed>>
     */
    private function imageForm(array $article): FormInterface
    {
        return $this->createForm(ArticleImageFormType::class, ['alt' => $article['image']?->alt()->toString() ?? ''], [
            'action' => $this->generateUrl('admin_article_image', ['id' => $article['id']]),
        ]);
    }

    /** @return FormInterface<array<string, mixed>> */
    private function bodyPictureForm(): FormInterface
    {
        return $this->createForm(ArticleBodyPictureFormType::class, [], ['action' => $this->generateUrl('admin_article_picture')]);
    }

    private function pictureRefused(string $sentence): Response
    {
        return $this->render('editorial/admin/picture.html.twig', ['refusal' => $sentence], new Response(null, Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    /**
     * The edit page, for `edit()` and the picture's 422. The preview and the current picture are the
     * row as read — the stored version, never the refused input.
     *
     * @param EditableArticle                     $article
     * @param FormInterface<array<string, mixed>> $form
     * @param FormInterface<array<string, mixed>> $imageForm
     */
    private function editPage(array $article, FormInterface $form, FormInterface $imageForm, ?int $status = null): Response
    {
        return $this->render('editorial/admin/edit.html.twig', [
            'form' => $form,
            'imageForm' => $imageForm,
            'bodyPictureForm' => $this->bodyPictureForm(),
            'article' => $article,
            'section' => ArticleSection::segmentOf($article['kind']),
        ], null !== $status ? new Response(null, $status) : self::statusFor($form));
    }

    /**
     * The ids the "About" lines name, or null, with an error per line that names nothing — then no
     * command is sent at all. An unknown line is never dropped: the save would silently lose it.
     *
     * @param FormInterface<array<string, mixed>> $form
     *
     * @return array{brandIds: list<string>, modelIds: list<string>, unknown: list<int>}|null
     */
    private function aboutFrom(FormInterface $form, string $text): ?array
    {
        $about = $this->about->resolve($text);

        foreach ($about['unknown'] as $line) {
            $form->get('about')->addError(new FormError(\sprintf('Line %d: no such brand or model in the gear list.', $line)));
        }

        return [] === $about['unknown'] ? $about : null;
    }

    /**
     * The slug to send: the submitted one, or one derived from the title. Null, with a field error,
     * when neither exists — then no command is sent at all (`CategoryAdminController`'s shape).
     *
     * @param FormInterface<array<string, mixed>>                                                         $form
     * @param array{kind: string, title: string, slug: string, lede: string, text: string, about: string} $data
     */
    private function slugFor(FormInterface $form, array $data): ?string
    {
        // A space-only trim, like the VO's: a blank field means "derive", anything else is judged.
        if ('' !== trim($data['slug'], ' ')) {
            return $data['slug'];
        }

        $slug = $this->slugDeriver->derive($data['title']);

        if ('' !== $slug) {
            return $slug;
        }

        $form->get('slug')->addError(new FormError(self::UNDERIVABLE_SLUG));

        // No command is sent, so the title would otherwise go unjudged; ask its value object.
        try {
            ArticleTitle::fromString($data['title']);
        } catch (InvalidArticleTitle $e) {
            self::mapRefusal($form, $e);
        }

        return null;
    }

    /**
     * The failure contract's field mapping, in one place for create and edit.
     *
     * @param FormInterface<array<string, mixed>> $form
     */
    private static function mapRefusal(FormInterface $form, \DomainException $e): void
    {
        [$field, $message] = match (true) {
            $e instanceof InvalidArticleKind => ['kind', $e->getMessage()],
            $e instanceof InvalidArticleTitle => ['title', $e->getMessage()],
            $e instanceof InvalidArticleSlug, $e instanceof ArticleSlugFrozen => ['slug', $e->getMessage()],
            $e instanceof ArticleSlugTaken => ['slug', $e->getMessage()],
            $e instanceof InvalidArticleLede => ['lede', $e->getMessage()],
            $e instanceof InvalidArticleText => ['text', $e->getMessage()],
            $e instanceof TooManySubjects, $e instanceof UnknownGear => ['about', $e->getMessage()],
            default => throw $e,
        };

        $form->get($field)->addError(new FormError($message));
    }

    /** @param FormInterface<array<string, mixed>> $form */
    private static function publishClicked(FormInterface $form): bool
    {
        if (!$form->has('publish')) {
            return false;
        }

        $button = $form->get('publish');

        return $button instanceof ClickableInterface && $button->isClicked();
    }

    /**
     * @param FormInterface<array<string, mixed>> $form
     *
     * @return array{kind: string, title: string, slug: string, lede: string, text: string, about: string}
     */
    private static function submitted(FormInterface $form): array
    {
        /** @var array{kind?: ?string, title: string, slug: ?string, lede: string, text: string, about: string} $data */
        $data = $form->getData();

        // An unchosen radio is null; the handler answers '' with InvalidArticleKind (the contract's text).
        return [
            'kind' => $data['kind'] ?? '',
            'title' => $data['title'],
            'slug' => $data['slug'] ?? '',
            'lede' => $data['lede'],
            'text' => $data['text'],
            'about' => $data['about'],
        ];
    }

    /** @param FormInterface<array<string, mixed>> $form */
    private static function statusFor(FormInterface $form): Response
    {
        // Reaching the render after a submit means it was refused, by the form or by the Domain.
        return new Response(null, $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK);
    }
}
