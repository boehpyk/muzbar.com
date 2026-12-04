<?php

declare(strict_types=1);

namespace App\Infrastructure\Notification\Http\Controller;

use App\Application\Notification\Command\UnsubscribeFromSearchAlert;
use App\Application\Notification\Handler\UnsubscribeFromSearchAlertHandler;
use App\Domain\Notification\Exception\InvalidSearchAlertId;
use App\Infrastructure\Notification\Http\UnsubscribeLinks;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * One-click unsubscribe from one alert (ADR-0034 d.11, RFC 8058).
 *
 * THE RULES THIS CLASS KEEPS:
 * - **The link is the proof.** No login, no `access_control` line (outside `^/alerts(/|$)`), **no
 *   CSRF**: a mailbox provider POSTs with no cookie. A wrong link is **one 404**, GET and POST alike,
 *   before any statement.
 * - **GET changes nothing and reads nothing** — mail scanners prefetch every link (ADR-0011/0015). It
 *   does not even check the alert exists, so "already gone" and "here" look the same.
 * - **POST deletes, idempotently, and answers 200** — a provider wants a 2xx, and a redirect would
 *   bounce it to a page it cannot use. The body (`List-Unsubscribe=One-Click`) is ignored.
 * - **No route `requirements`** (a route-level 404 would differ from this one).
 */
final class UnsubscribeController extends AbstractController
{
    public function __construct(
        private readonly UnsubscribeLinks $links,
        private readonly UnsubscribeFromSearchAlertHandler $unsubscribe,
    ) {
    }

    #[Route('/unsubscribe/alert/{id}/{token}', name: 'app_alert_unsubscribe', methods: ['GET', 'POST'])]
    public function __invoke(Request $request, string $id, string $token): Response
    {
        if (!$this->links->isValid($id, $token)) {
            throw $this->createNotFoundException();
        }

        if ($request->isMethod('POST')) {
            try {
                ($this->unsubscribe)(new UnsubscribeFromSearchAlert($id));
            } catch (InvalidSearchAlertId $e) {
                throw $this->createNotFoundException(previous: $e);
            }
        }

        return $this->render('notification/unsubscribe.html.twig', ['done' => $request->isMethod('POST')]);
    }
}
