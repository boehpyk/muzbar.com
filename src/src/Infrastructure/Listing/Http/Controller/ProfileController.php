<?php

declare(strict_types=1);

namespace App\Infrastructure\Listing\Http\Controller;

use App\Application\Listing\Command\ChangeSellerContacts;
use App\Application\Listing\Handler\ChangeSellerContactsHandler;
use App\Domain\Listing\Exception\ContactChannelEmpty;
use App\Domain\Listing\Exception\InvalidPhoneNumber;
use App\Domain\Listing\Exception\InvalidTelegramHandle;
use App\Infrastructure\Identity\Security\SecurityUser;
use App\Infrastructure\Listing\Persistence\Doctrine\DbalSellerDrafts;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The seller's profile: their contact channels and whether buyers see each (ADR-0029). Moved here from
 * Identity when the ADR-0015 placeholder got content (plan D5) — path, route name and the anchored
 * `^/profile(/|$)` rule in `security.yaml` are unchanged, so the login overlay's intended action
 * still lands here. `#[IsGranted]` is belt and braces with that rule, as for `/account`.
 *
 * THE RULES THIS CLASS KEEPS:
 * - **The seller is always `SecurityUser::id()`**, never anything from the request (L-20). Extra
 *   fields are ignored, not refused, so a posted `seller_id` changes nothing (AC-10).
 * - **The GET writes nothing and loads no aggregate**: the prefill is one DBAL read,
 *   `DbalSellerDrafts::contactsOf()` (ADR-0015: no GET changes state).
 * - **Refusals are user errors**: 422, the message on its field, the input intact. Never logged —
 *   and nothing here ever logs a handle.
 * - **No `Length`/`Regex` constraints and `trim: false`**: the value objects are the only bound (the
 *   listing-form convention). The form's own trim strips control characters, so "bassmax\0" would
 *   reach the VO laundered as "bassmax".
 */
final class ProfileController extends AbstractController
{
    private const string SAVED = 'Profile saved.';
    private const string RACED = 'Your profile was just saved in another window. Check it and save again.';

    public function __construct(
        private readonly DbalSellerDrafts $drafts,
    ) {
    }

    #[Route('/profile', name: 'app_profile', methods: ['GET', 'POST'])]
    #[IsGranted('ROLE_USER')]
    public function __invoke(Request $request, #[CurrentUser] SecurityUser $user, ChangeSellerContactsHandler $changeContacts): Response
    {
        // Read on POST too: the per-channel status lines describe what is stored, not what was typed.
        $stored = $this->drafts->contactsOf($user->id());
        $form = $this->createFormBuilder([
            'phone' => $stored['phone'] ?? '',
            'show_phone' => $stored['showPhone'],
            'telegram' => $stored['telegram'] ?? '',
            'show_telegram' => $stored['showTelegram'],
        ], ['allow_extra_fields' => true])
            ->add('phone', TextType::class, ['label' => 'Phone', 'required' => false, 'empty_data' => '', 'trim' => false])
            ->add('show_phone', CheckboxType::class, ['label' => 'Show on my listings', 'required' => false])
            ->add('telegram', TextType::class, ['label' => 'Telegram username', 'required' => false, 'empty_data' => '', 'trim' => false])
            ->add('show_telegram', CheckboxType::class, ['label' => 'Show on my listings', 'required' => false])
            ->getForm();
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            /** @var array{phone: ?string, show_phone: bool, telegram: ?string, show_telegram: bool} $data */
            $data = $form->getData();

            try {
                $changeContacts(new ChangeSellerContacts(
                    $user->id(),
                    (string) $data['phone'],
                    $data['show_phone'],
                    (string) $data['telegram'],
                    $data['show_telegram'],
                ));
                $this->addFlash('success', self::SAVED);

                return $this->redirectToRoute('app_profile', [], Response::HTTP_SEE_OTHER);
            } catch (InvalidPhoneNumber $e) {
                $form->get('phone')->addError(new FormError($e->getMessage()));
            } catch (InvalidTelegramHandle $e) {
                $form->get('telegram')->addError(new FormError($e->getMessage()));
            } catch (ContactChannelEmpty $e) {
                $form->get($e->channel())->addError(new FormError($e->getMessage()));
            } catch (UniqueConstraintViolationException) {
                // Two first saves at once (no row yet): the loser hits the primary key (plan D9). The
                // EntityManager is closed now, so this re-render reads nothing through it: the status
                // lines are re-read through DBAL, so they describe the winner's row the message asks
                // the seller to check, not the empty profile `$stored` saw.
                // ponytail: one round trip lost on a double-click race; upgrade save() to
                // INSERT … ON CONFLICT if Sentry ever shows it matters.
                $form->addError(new FormError(self::RACED));

                return $this->page($form, $this->drafts->contactsOf($user->id()), Response::HTTP_CONFLICT);
            }
        }

        // Reaching here after a submit means it was refused, by the form (CSRF) or by the domain.
        return $this->page($form, $stored, $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK);
    }

    /**
     * @param FormInterface<mixed>                                                          $form
     * @param array{phone: ?string, showPhone: bool, telegram: ?string, showTelegram: bool} $stored
     */
    private function page(FormInterface $form, array $stored, int $status): Response
    {
        return $this->render('listing/profile.html.twig', [
            'form' => $form->createView(),
            'shows_phone' => $stored['showPhone'],
            'shows_telegram' => $stored['showTelegram'],
        ], new Response(null, $status));
    }
}
