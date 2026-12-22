<?php

declare(strict_types=1);

namespace App\Infrastructure\Identity\Http\Controller;

use App\Application\Identity\Command\CreateUserAccount;
use App\Application\Identity\Command\EraseUser;
use App\Application\Identity\Command\RequestPasswordReset;
use App\Application\Identity\Command\VerifyUserEmail;
use App\Application\Identity\Handler\CreateUserAccountHandler;
use App\Application\Identity\Handler\EraseUserHandler;
use App\Application\Identity\Handler\RequestPasswordResetHandler;
use App\Application\Identity\Handler\VerifyUserEmailHandler;
use App\Domain\Identity\Exception\AdminAccountNotErasable;
use App\Domain\Identity\Exception\EmailAlreadyRegistered;
use App\Domain\Identity\Exception\ErasureNotConfirmed;
use App\Domain\Identity\Exception\InvalidEmail;
use App\Domain\Identity\Exception\TooManyPasswordResetRequests;
use App\Domain\Identity\Exception\UserNotFound;
use App\Domain\Identity\ValueObject\Email;
use App\Infrastructure\Identity\Form\CreateUserFormData;
use App\Infrastructure\Identity\Form\CreateUserFormType;
use App\Infrastructure\Identity\Persistence\Doctrine\DbalUsers;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The admin's accounts (ADR-0043): browse, search, inspect, create, two helping actions, and erase
 * (ADR-0044).
 * `#[IsGranted]` is belt and braces with `security.yaml`'s anchored `^/admin(/|$)` (ADR-0005's two locks).
 *
 * - **No role changes here** (ADR-0043 D3): roles are shown, `grant-role` stays on the console.
 * - **Reads are `DbalUsers`** (DBAL, one statement each). The create page renders only the submitted
 *   form, so a lost race at `uniq_identity_user_email` (which closes the EM) re-renders without it (D5).
 * - **POST: CSRF before the lookup** (a bad token is the same 403 for every id); the handlers are keyed
 *   by email, so the controller passes the stored one — never echoed in a flash or a log (AC-11).
 */
#[Route('/admin/users')]
#[IsGranted('ROLE_ADMIN')]
final class UserAdminController extends AbstractController
{
    public function __construct(
        private readonly DbalUsers $users,
    ) {
    }

    #[Route('', name: 'admin_user_index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $query = $request->query->all();
        $q = self::q($query['q'] ?? null);
        $page = self::page($query['page'] ?? null);

        return $this->render('identity/admin/index.html.twig', $this->users->page($q, $page) + [
            'q' => $q,
            'page' => $page,
            'perPage' => DbalUsers::PER_PAGE,
            'qMaxLength' => Email::MAX_LENGTH,
        ]);
    }

    /** Declared before `/{id}`; `new` is not a UUID anyway. Bypasses `REGISTRATION_OPEN` on purpose (D2). */
    #[Route('/new', name: 'admin_user_new', methods: ['GET', 'POST'])]
    public function new(Request $request, CreateUserAccountHandler $create): Response
    {
        $data = new CreateUserFormData();
        $form = $this->createForm(CreateUserFormType::class, $data);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $id = $create(new CreateUserAccount((string) $data->email));
                $this->addFlash('success', 'Account created. A verification mail was sent.');

                return $this->redirectToRoute('admin_user_show', ['id' => $id->toString()], Response::HTTP_SEE_OTHER);
            } catch (EmailAlreadyRegistered) {
                // Pre-check and lost race alike (AC-5). The exception's message carries the email; never echoed.
                $form->get('email')->addError(new FormError('An account with this email already exists.'));
            } catch (InvalidEmail $e) {
                $form->get('email')->addError(new FormError($e->getMessage()));
            }
        }

        return $this->render('identity/admin/new.html.twig', ['form' => $form], new Response(null, $form->isSubmitted() && !$form->isValid()
            ? Response::HTTP_UNPROCESSABLE_ENTITY
            : Response::HTTP_OK));
    }

    #[Route('/{id}', name: 'admin_user_show', requirements: ['id' => Requirement::UUID], methods: ['GET'])]
    public function show(string $id): Response
    {
        return $this->render('identity/admin/show.html.twig', [
            'user' => $this->users->find($id) ?? throw $this->createNotFoundException(),
        ]);
    }

    /** The console's break-glass `verify-email`, from the web (D4). POST only: no GET may change state (ADR-0015). */
    #[Route('/{id}/verify-email', name: 'admin_user_verify_email', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
    public function verifyEmail(string $id, Request $request, VerifyUserEmailHandler $verify): Response
    {
        $this->assertToken('verify-email-'.$id, $request);
        $user = $this->users->find($id) ?? throw $this->createNotFoundException();

        if ($user['verified']) {
            // Decided from the read, not the handler (it returns void): nothing written, no event (AC-8).
            $this->addFlash('success', 'Already verified.');
        } else {
            try {
                $verify(new VerifyUserEmail($user['email']));
                $this->addFlash('success', 'Email marked as verified.');
            } catch (UserNotFound) {
                throw $this->createNotFoundException();
            }
        }

        return $this->redirectToRoute('admin_user_show', ['id' => $id], Response::HTTP_SEE_OTHER);
    }

    /**
     * The ordinary reset mail at the admin's request (D4). The handler is called directly, so the
     * public per-IP `password_reset_request` limiter is not consumed — the admin is not an anonymous
     * visitor. I-21 still holds: the cap protects the mailbox, not the form (AC-9).
     */
    #[Route('/{id}/send-password-link', name: 'admin_user_send_password_link', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
    public function sendPasswordLink(string $id, Request $request, RequestPasswordResetHandler $requestReset): Response
    {
        $this->assertToken('send-password-link-'.$id, $request);
        $user = $this->users->find($id) ?? throw $this->createNotFoundException();

        try {
            $requestReset(new RequestPasswordReset($user['email']));
            $this->addFlash('success', 'Password link sent.');
        } catch (UserNotFound) {
            throw $this->createNotFoundException();
        } catch (TooManyPasswordResetRequests) {
            $this->addFlash('error', 'Three password links were sent in the last hour. Try again later.');
        }

        return $this->redirectToRoute('admin_user_show', ['id' => $id], Response::HTTP_SEE_OTHER);
    }

    /**
     * Everything the person owns or wrote, then the account (ADR-0044). Irreversible, so the account's
     * email is typed as confirmation; the handler checks it, after I-31. The flash names nobody.
     */
    #[Route('/{id}/erase', name: 'admin_user_erase', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
    public function erase(string $id, Request $request, EraseUserHandler $erase): Response
    {
        $this->assertToken('erase-'.$id, $request);
        $user = $this->users->find($id) ?? throw $this->createNotFoundException();
        $confirmation = $request->request->all()['confirmation'] ?? '';

        try {
            $erase(new EraseUser($id, \is_string($confirmation) ? $confirmation : ''));
        } catch (UserNotFound) {
            throw $this->createNotFoundException();
        } catch (AdminAccountNotErasable|ErasureNotConfirmed $e) {
            return $this->render('identity/admin/show.html.twig', ['user' => $user, 'eraseError' => $e->getMessage()], new Response(null, Response::HTTP_UNPROCESSABLE_ENTITY));
        }

        $this->addFlash('success', 'Account deleted.');

        return $this->redirectToRoute('admin_user_index', [], Response::HTTP_SEE_OTHER);
    }

    /** The token before the lookup (ADR-0021 d.13): a bad token is the same 403 for every id. */
    private function assertToken(string $tokenId, Request $request): void
    {
        if (!$this->isCsrfTokenValid($tokenId, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }
    }

    /**
     * A string of valid UTF-8 with no control character, trimmed, 1…180 chars — else dropped (D6).
     * pdo_pgsql truncates at NUL and invalid UTF-8 is SQLSTATE 22021, so both are refused before SQL.
     */
    private static function q(mixed $value): ?string
    {
        if (!\is_string($value) || !mb_check_encoding($value, 'UTF-8') || 1 === preg_match('/\p{Cc}/u', $value)) {
            return null;
        }

        $q = trim($value);

        return '' !== $q && mb_strlen($q) <= Email::MAX_LENGTH ? $q : null;
    }

    /** 1…10 000, else 1 (copied from `PlaceAdminController::page()`, ADR-0042 D9). */
    private static function page(mixed $value): int
    {
        $page = \is_string($value) && 1 === preg_match('/^[1-9]\d{0,4}$/D', $value) ? (int) $value : 1;

        return $page <= 10_000 ? $page : 1;
    }
}
