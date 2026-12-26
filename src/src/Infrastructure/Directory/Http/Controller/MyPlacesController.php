<?php

declare(strict_types=1);

namespace App\Infrastructure\Directory\Http\Controller;

use App\Application\Directory\Command\RegisterServiceProvider;
use App\Application\Directory\Command\ReviseServiceProvider;
use App\Application\Directory\Command\WithdrawServiceProvider;
use App\Application\Directory\Handler\RegisterServiceProviderHandler;
use App\Application\Directory\Handler\ReviseServiceProviderHandler;
use App\Application\Directory\Handler\WithdrawServiceProviderHandler;
use App\Domain\Directory\Exception\ContactChannelEmpty;
use App\Domain\Directory\Exception\InvalidGeoPoint;
use App\Domain\Directory\Exception\InvalidPhoneNumber;
use App\Domain\Directory\Exception\InvalidProviderAddress;
use App\Domain\Directory\Exception\InvalidProviderDescription;
use App\Domain\Directory\Exception\InvalidProviderKind;
use App\Domain\Directory\Exception\InvalidProviderName;
use App\Domain\Directory\Exception\InvalidTelegramHandle;
use App\Domain\Directory\Exception\InvalidWebsiteUrl;
use App\Domain\Directory\Exception\NotTheOwner;
use App\Domain\Directory\Exception\ServiceProviderNotFound;
use App\Domain\Directory\Exception\ServiceProviderNotPublished;
use App\Domain\Directory\Exception\ServiceProviderTakenDown;
use App\Domain\Directory\Exception\TooManyServiceProviders;
use App\Domain\Directory\ValueObject\ProviderStatus;
use App\Infrastructure\Directory\Form\PlacePhotoFormType;
use App\Infrastructure\Directory\Form\ServiceProviderFormType;
use App\Infrastructure\Directory\Persistence\Doctrine\DbalPlaces;
use App\Infrastructure\Identity\Security\SecurityUser;
use Doctrine\ORM\OptimisticLockException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\ClickableInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * An owner's places: "Your places", create, edit, withdraw (ADR-0036). `#[IsGranted]` is belt and
 * braces with the anchored `^/my-places(/|$)` rule in `security.yaml`.
 *
 * THE RULES THIS CLASS KEEPS:
 * - **The owner is always `SecurityUser::id()`**, never anything from the request (extra fields are
 *   ignored, so a posted `owner_id` changes nothing).
 * - **Someone else's, an unknown and a malformed id are one 404 — never 403.** `AccessDenied` would
 *   run the entry point and overwrite the stashed target path (the listing-wizard footgun). The edit
 *   POST asks `DbalPlaces::findOwned()` **before** the handler, so Bob's invalid input on Ann's place
 *   is a 404, not a 422 that proves the id exists.
 * - **GETs write nothing and load no aggregate** — every read is `DbalPlaces` (DBAL).
 * - **Refusals are user errors**: 422, the first refusal on its field (form order), the input
 *   intact, nothing logged — and nothing here ever logs a handle.
 * - **A stale second save is a 409** (D-13): Doctrine's version check refuses it and closes the
 *   EntityManager, so the re-render uses only the submitted form and the row read before the save.
 *
 * ponytail: no rate limiter (plan D8) — the cap and email verification bound creation; add a
 * `directory_place_write` limiter if Sentry or the table ever shows abuse.
 */
#[Route('/my-places')]
#[IsGranted('ROLE_USER')]
final class MyPlacesController extends AbstractController
{
    private const string SAVED_DRAFT = 'Place saved as a draft.';
    private const string SAVED = 'Place saved.';
    private const string LIVE = 'Your place is live.';
    private const string WITHDRAWN = 'Your place is no longer public.';
    private const string RACED = 'This place was changed in another window. Reload the page and save again.';
    private const string RACED_WITHDRAW = 'This place was changed at the same moment. Check it below and withdraw again if you still want to.';

    public function __construct(
        private readonly DbalPlaces $places,
    ) {
    }

    #[Route('', name: 'app_places_mine', methods: ['GET'])]
    public function mine(#[CurrentUser] SecurityUser $user): Response
    {
        return $this->render('directory/mine.html.twig', ['places' => $this->places->ownedBy($user->id())]);
    }

    #[Route('/new', name: 'app_place_new', methods: ['GET', 'POST'])]
    public function new(Request $request, #[CurrentUser] SecurityUser $user, RegisterServiceProviderHandler $register): Response
    {
        $form = $this->createForm(ServiceProviderFormType::class, self::blank());
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $data = self::submitted($form);
            $publish = $this->publishClicked($form);

            try {
                $id = $register(new RegisterServiceProvider(
                    $user->id(),
                    $data['kind'],
                    $data['name'],
                    $data['description'],
                    $data['address'],
                    $data['latitude'],
                    $data['longitude'],
                    $data['phone'],
                    $data['show_phone'],
                    $data['telegram'],
                    $data['show_telegram'],
                    $data['website'],
                    $data['show_website'],
                    $publish,
                ));

                if ($publish) {
                    $this->addFlash('success', self::LIVE);

                    return $this->redirectToRoute('app_place_show', ['id' => $id], Response::HTTP_SEE_OTHER);
                }

                $this->addFlash('success', self::SAVED_DRAFT);

                return $this->redirectToRoute('app_places_mine', [], Response::HTTP_SEE_OTHER);
            } catch (TooManyServiceProviders $e) {
                $form->addError(new FormError($e->getMessage()));
            } catch (InvalidProviderKind|InvalidProviderName|InvalidProviderDescription|InvalidProviderAddress|InvalidGeoPoint|InvalidPhoneNumber|InvalidTelegramHandle|InvalidWebsiteUrl|ContactChannelEmpty $e) {
                self::mapRefusal($form, $e);
            }
        }

        return $this->page($form, null, $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK);
    }

    #[Route('/{id}/edit', name: 'app_place_edit', methods: ['GET', 'POST'])]
    public function edit(string $id, Request $request, #[CurrentUser] SecurityUser $user, ReviseServiceProviderHandler $revise): Response
    {
        // Before the form, before the handler: not yours is the same 404 as not there (AC-15).
        $place = $this->places->findOwned($id, $user->id()) ?? throw $this->createNotFoundException();
        // No "Save and publish" where it cannot work: published is already public, and a taken-down
        // place is the moderator's to reinstate first (D-24, AC-16).
        $published = \in_array($place['status'], [ProviderStatus::Published, ProviderStatus::TakenDown], true);

        $form = $this->createForm(ServiceProviderFormType::class, [
            'kind' => $place['kind']->value,
            'name' => $place['name'],
            'description' => $place['description'],
            'address' => $place['address'],
            'latitude' => $place['latitude'],
            'longitude' => $place['longitude'],
            'phone' => $place['phone'] ?? '',
            'show_phone' => $place['showPhone'],
            'telegram' => $place['telegram'] ?? '',
            'show_telegram' => $place['showTelegram'],
            'website' => $place['website'] ?? '',
            'show_website' => $place['showWebsite'],
        ], ['save_label' => 'Save', 'published' => $published]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $data = self::submitted($form);
            $publish = $this->publishClicked($form);

            try {
                $revise(new ReviseServiceProvider(
                    $place['id'],
                    $user->id(),
                    $data['kind'],
                    $data['name'],
                    $data['description'],
                    $data['address'],
                    $data['latitude'],
                    $data['longitude'],
                    $data['phone'],
                    $data['show_phone'],
                    $data['telegram'],
                    $data['show_telegram'],
                    $data['website'],
                    $data['show_website'],
                    $publish,
                ));

                if ($publish) {
                    $this->addFlash('success', self::LIVE);

                    return $this->redirectToRoute('app_place_show', ['id' => $place['id']], Response::HTTP_SEE_OTHER);
                }

                $this->addFlash('success', self::SAVED);

                return $this->redirectToRoute('app_places_mine', [], Response::HTTP_SEE_OTHER);
            } catch (NotTheOwner|ServiceProviderNotFound) {
                throw $this->createNotFoundException();
            } catch (OptimisticLockException) {
                // D-13: another save overtook this one's load. The EntityManager is closed now, so
                // nothing below reads through it — the submitted form and `$place` (DBAL, read before).
                $form->addError(new FormError(self::RACED));

                return $this->page($form, $place, Response::HTTP_CONFLICT);
            } catch (ServiceProviderTakenDown $e) {
                // D-24: a forged "Save and publish". The revise in the same request is not saved either.
                $form->addError(new FormError($e->getMessage()));
            } catch (InvalidProviderKind|InvalidProviderName|InvalidProviderDescription|InvalidProviderAddress|InvalidGeoPoint|InvalidPhoneNumber|InvalidTelegramHandle|InvalidWebsiteUrl|ContactChannelEmpty $e) {
                self::mapRefusal($form, $e);
            }
        }

        return $this->page($form, $place, $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK);
    }

    #[Route('/{id}/withdraw', name: 'app_place_withdraw', methods: ['POST'])]
    public function withdraw(string $id, Request $request, #[CurrentUser] SecurityUser $user, WithdrawServiceProviderHandler $withdraw): Response
    {
        // The token before the lookup (ADR-0021 d.13): a bad token is the same 403 for every id, so
        // it reveals nothing about which ids exist.
        if (!$this->isCsrfTokenValid('withdraw-place-'.$id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $place = $this->places->findOwned($id, $user->id()) ?? throw $this->createNotFoundException();

        try {
            // A withdrawn place is a no-op, so a *sequential* double-submit lands on the same success (D-9).
            $withdraw(new WithdrawServiceProvider($place['id'], $user->id()));
            $this->addFlash('success', self::WITHDRAWN);
        } catch (NotTheOwner|ServiceProviderNotFound) {
            throw $this->createNotFoundException();
        } catch (OptimisticLockException) {
            // D-13 on this path too: a concurrent double-click, or an edit save that overtook this
            // load. `version` makes every flush of the aggregate refusable, so every write path
            // answers it — a user error, never a 500 (AC-27). Nothing was written; the list shows
            // the state that won.
            $this->addFlash('error', self::RACED_WITHDRAW);
        } catch (ServiceProviderNotPublished $e) {
            // A draft: a stale tab or a tampered POST. A user error, not logged.
            $this->addFlash('error', $e->getMessage());
        }

        return $this->redirectToRoute('app_places_mine', [], Response::HTTP_SEE_OTHER);
    }

    /**
     * The failure contract's field mapping, in one place for create and edit.
     *
     * @param FormInterface<array<string, mixed>> $form
     */
    private static function mapRefusal(FormInterface $form, \DomainException $e): void
    {
        $field = match (true) {
            $e instanceof InvalidProviderKind => 'kind',
            $e instanceof InvalidProviderName => 'name',
            $e instanceof InvalidProviderDescription => 'description',
            $e instanceof InvalidProviderAddress => 'address',
            $e instanceof InvalidGeoPoint => $e->coordinate(),
            $e instanceof InvalidPhoneNumber => 'phone',
            $e instanceof InvalidTelegramHandle => 'telegram',
            $e instanceof InvalidWebsiteUrl => 'website',
            $e instanceof ContactChannelEmpty => $e->channel(),
            default => throw $e,
        };

        $form->get($field)->addError(new FormError($e->getMessage()));
    }

    /** @param FormInterface<array<string, mixed>> $form */
    private function publishClicked(FormInterface $form): bool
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
     * @return array{kind: string, name: string, description: string, address: string, latitude: string, longitude: string, phone: string, show_phone: bool, telegram: string, show_telegram: bool, website: string, show_website: bool}
     */
    private static function submitted(FormInterface $form): array
    {
        /** @var array{kind: ?string, name: string, description: string, address: string, latitude: string, longitude: string, phone: string, show_phone: bool, telegram: string, show_telegram: bool, website: string, show_website: bool} $data */
        $data = $form->getData();

        // An unchosen radio is null; the handler answers '' with InvalidProviderKind (the contract's text).
        return ['kind' => $data['kind'] ?? ''] + $data;
    }

    /** @return array<string, string|bool> */
    private static function blank(): array
    {
        return ['show_phone' => false, 'show_telegram' => false, 'show_website' => false];
    }

    /**
     * @param FormInterface<array<string, mixed>>                                                                    $form
     * @param array{id: string, status: ProviderStatus, showPhone: bool, showTelegram: bool, showWebsite: bool}|null $place
     */
    private function page(FormInterface $form, ?array $place, int $status): Response
    {
        return $this->render('directory/form.html.twig', [
            'form' => $form->createView(),
            'place' => $place,
            // Its own form and route (`PlacePhotosController`); this page only shows it. A new place has no id yet.
            'photoForm' => null === $place ? null : $this->createForm(PlacePhotoFormType::class, options: ['action' => $this->generateUrl('app_place_photo_add', ['id' => $place['id']])])->createView(),
        ], new Response(null, $status));
    }
}
