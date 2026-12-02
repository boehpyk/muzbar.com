<?php

declare(strict_types=1);

namespace App\Infrastructure\Listing\Http\Controller;

use App\Application\Listing\Command\AnswerEnquiry;
use App\Application\Listing\Command\ReportEnquiry;
use App\Application\Listing\Command\SendEnquiry;
use App\Application\Listing\Handler\AnswerEnquiryHandler;
use App\Application\Listing\Handler\ReportEnquiryHandler;
use App\Application\Listing\Handler\SendEnquiryHandler;
use App\Domain\Listing\Exception\CannotEnquireAboutOwnListing;
use App\Domain\Listing\Exception\EnquiryAlreadyAnswered;
use App\Domain\Listing\Exception\EnquiryNotFound;
use App\Domain\Listing\Exception\InvalidMessageText;
use App\Domain\Listing\Exception\ListingNotFound;
use App\Domain\Listing\Exception\ListingNotPublished;
use App\Domain\Listing\Exception\NotTheSeller;
use App\Domain\Listing\ValueObject\MessageText;
use App\Infrastructure\Identity\Security\SecurityUser;
use App\Infrastructure\Listing\Persistence\Doctrine\DbalSellerDrafts;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The seller-contact relay's pages (ADR-0030): a member messages a listing's seller, and the seller
 * answers once. `#[IsGranted]` is belt and braces with the anchored `access_control` lines in
 * `security.yaml` (ADR-0015).
 *
 * THE RULES THIS CLASS KEEPS:
 * - **The member is always `SecurityUser::id()`**, never anything from the request (L-23's door).
 * - **No route `requirements`** and **one 404 per page**: the contact page's is the public page's
 *   (`findPublished()` — draft, withdrawn, expired, unknown, malformed); the enquiry page's is the same for
 *   anyone but its seller, unknown and malformed ids (`enquiryFor()` filters the seller in SQL).
 * - **No GET writes** (ADR-0015): both GETs are reads; the enquiry exists only after the POST.
 * - **Limiters are consumed only by a request that would send** (plan D7, D13): after the published
 *   check, a valid form — CSRF and the text parsed by `MessageText::firstMessage()` — and L-22, in the order
 *   hourly → daily → listing, so a 404, a typo or a forged token costs no token, and an hourly refusal
 *   no daily one. Keyed by **ids, never the client IP**: the sender is signed in.
 * - **No `Length`/`NotBlank` and `trim: false`**: `MessageText` is the only bound, and the form's own
 *   trim would strip a control character before the value object could refuse it (ADR-0029's lesson).
 * - **Nothing here logs** — not on success, not on a refusal, and never the text or an address.
 */
final class EnquiryController extends AbstractController
{
    private const string SENT = 'Your message was sent to the seller.';
    private const string ANSWERED = 'Your answer was sent. The buyer can now reply to you by email.';
    private const string REPORTED = 'Thanks — your report was recorded.';
    private const string SESSION_EXPIRED = 'Your session expired. Reload the page and try again.';
    private const string TOO_MANY_THIS_HOUR = 'You have sent a lot of messages in the last hour. Please try again later.';
    private const string TOO_MANY_TODAY = 'You have sent a lot of messages today. Please try again later.';
    private const string LISTING_TOO_MANY = 'This listing has received a lot of messages today. Please try again later.';

    public function __construct(
        private readonly DbalSellerDrafts $drafts,
        // Autowired by name: `limiter.<name>` for each block in `rate_limiter.yaml`.
        private readonly RateLimiterFactoryInterface $sellerContactSenderLimiter,
        private readonly RateLimiterFactoryInterface $sellerContactSenderDailyLimiter,
        private readonly RateLimiterFactoryInterface $sellerContactListingLimiter,
    ) {
    }

    #[Route('/listings/{id}/contact', name: 'app_listing_contact', methods: ['GET', 'POST'])]
    #[IsGranted('ROLE_USER')]
    public function contact(string $id, Request $request, #[CurrentUser] SecurityUser $user, SendEnquiryHandler $sendEnquiry): Response
    {
        // Per request, GET and POST: a listing withdrawn or expired since the form loaded is this same 404.
        $listing = $this->drafts->findPublished($id) ?? throw $this->createNotFoundException();

        $form = $this->messageForm('Your message');
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $text = self::text($form);

            try {
                // Parsed here once, before the limiters, so a refused text (L-26 included) costs no
                // token; the handler parses again — parsing is pure.
                MessageText::firstMessage($text);

                // L-22 pre-checked for the same reason: a seller trying their own listing must not
                // drain its `listing` bucket and lock real buyers out for a day. `find()` filters
                // the seller in SQL, so the public read still never selects `seller_id`; the
                // handler's `enquire()` remains the rule.
                if (null !== $this->drafts->find($listing['id'], $user->id())) {
                    throw CannotEnquireAboutOwnListing::create();
                }

                foreach ([
                    [$this->sellerContactSenderLimiter, $user->id(), self::TOO_MANY_THIS_HOUR],
                    [$this->sellerContactSenderDailyLimiter, $user->id(), self::TOO_MANY_TODAY],
                    [$this->sellerContactListingLimiter, $listing['id'], self::LISTING_TOO_MANY],
                ] as [$limiter, $key, $refusal]) {
                    if (!$limiter->create($key)->consume()->isAccepted()) {
                        $form->addError(new FormError($refusal));

                        return $this->contactPage($listing, $form, Response::HTTP_TOO_MANY_REQUESTS);
                    }
                }

                $sendEnquiry(new SendEnquiry($listing['id'], $user->id(), $text));
                $this->addFlash('success', self::SENT);

                return $this->redirectToRoute('app_listing_show', ['id' => $listing['id']], Response::HTTP_SEE_OTHER);
            } catch (InvalidMessageText $e) {
                $form->get('text')->addError(new FormError($e->getMessage()));
            } catch (CannotEnquireAboutOwnListing $e) {
                $form->addError(new FormError($e->getMessage()));
            } catch (ListingNotFound|ListingNotPublished) {
                // Withdrawn or expired between the live check and the handler's `enquire()` (L-21).
                throw $this->createNotFoundException();
            }
        }

        return $this->contactPage($listing, $form, $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK);
    }

    /**
     * The seller's page for one enquiry — the link in the enquiry mail. An answered enquiry shows
     * when, and no form; a POST to it is L-24 at the door (409).
     */
    #[Route('/enquiries/{id}', name: 'app_enquiry', methods: ['GET', 'POST'])]
    #[IsGranted('ROLE_USER')]
    public function enquiry(string $id, Request $request, #[CurrentUser] SecurityUser $user, AnswerEnquiryHandler $answerEnquiry): Response
    {
        $enquiry = $this->drafts->enquiryFor($id, $user->id()) ?? throw $this->createNotFoundException();

        if (null !== $enquiry['answeredAt']) {
            return $this->enquiryPage($enquiry, null, $request->isMethod('POST') ? Response::HTTP_CONFLICT : Response::HTTP_OK);
        }

        $form = $this->answerForm($enquiry['id']);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $answerEnquiry(new AnswerEnquiry($enquiry['id'], $user->id(), self::text($form)));
                $this->addFlash('success', self::ANSWERED);

                return $this->redirectToRoute('app_enquiry', ['id' => $enquiry['id']], Response::HTTP_SEE_OTHER);
            } catch (InvalidMessageText $e) {
                $form->get('text')->addError(new FormError($e->getMessage()));
            } catch (EnquiryAlreadyAnswered) {
                // Answered between this request's read and the aggregate's check (a second tab).
                $answered = $this->drafts->enquiryFor($id, $user->id()) ?? throw $this->createNotFoundException();

                return $this->enquiryPage($answered, null, Response::HTTP_CONFLICT);
            } catch (NotTheSeller|EnquiryNotFound) {
                throw $this->createNotFoundException();
            }
        }

        return $this->enquiryPage($enquiry, $form, $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK);
    }

    /**
     * "Report as spam" (plan D15): records a fact on the enquiry and nothing else — no mail, no
     * event, no block. POST only (a GET is a 405: no GET writes). A repeat is the aggregate's no-op
     * (L-28), so a double-click lands on the same 303 and flash.
     *
     * The lookup comes BEFORE the token: anyone but the seller gets the one 404 whatever they post,
     * and only the seller can be shown their page with the session-expired error (422).
     */
    #[Route('/enquiries/{id}/report', name: 'app_enquiry_report', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function report(string $id, Request $request, #[CurrentUser] SecurityUser $user, ReportEnquiryHandler $reportEnquiry): Response
    {
        $enquiry = $this->drafts->enquiryFor($id, $user->id()) ?? throw $this->createNotFoundException();

        // The raw body, never `InputBag::getString()`: an array `_token` must be a 422, not a 400.
        $token = $request->request->all()['_token'] ?? null;
        if (!\is_string($token) || !$this->isCsrfTokenValid('enquiry-report-'.$enquiry['id'], $token)) {
            $form = null === $enquiry['answeredAt'] ? $this->answerForm($enquiry['id']) : null;

            return $this->enquiryPage($enquiry, $form, Response::HTTP_UNPROCESSABLE_ENTITY, self::SESSION_EXPIRED);
        }

        try {
            $reportEnquiry(new ReportEnquiry($enquiry['id'], $user->id()));
        } catch (NotTheSeller|EnquiryNotFound) {
            throw $this->createNotFoundException();
        }

        $this->addFlash('success', self::REPORTED);

        return $this->redirectToRoute('app_enquiry', ['id' => $enquiry['id']], Response::HTTP_SEE_OTHER);
    }

    /** @return FormInterface<mixed> */
    private function messageForm(string $label): FormInterface
    {
        return $this->createFormBuilder()
            ->add('text', TextareaType::class, ['label' => $label, 'empty_data' => '', 'trim' => false])
            ->getForm();
    }

    /**
     * Its action is named, not left to the current URL: the report route re-renders this page too.
     *
     * @return FormInterface<mixed>
     */
    private function answerForm(string $enquiryId): FormInterface
    {
        return $this->createFormBuilder(null, ['action' => $this->generateUrl('app_enquiry', ['id' => $enquiryId])])
            ->add('text', TextareaType::class, ['label' => 'Your answer', 'empty_data' => '', 'trim' => false])
            ->getForm();
    }

    /**
     * @param array{id: string, title: string} $listing
     * @param FormInterface<mixed>             $form
     */
    private function contactPage(array $listing, FormInterface $form, int $status): Response
    {
        return $this->render('listing/contact.html.twig', [
            'listing' => $listing,
            'form' => self::scrubbed($form),
        ], new Response(null, $status));
    }

    /**
     * @param array{id: string, listingId: string, title: string, sentAt: string, answeredAt: ?string, reportedAt: ?string} $enquiry
     * @param FormInterface<mixed>|null                                                                                     $form        null once answered
     * @param string|null                                                                                                   $reportError the report form's refusal, shown beside its button
     */
    private function enquiryPage(array $enquiry, ?FormInterface $form, int $status, ?string $reportError = null): Response
    {
        return $this->render('listing/enquiry.html.twig', [
            'enquiry' => $enquiry,
            'form' => null === $form ? null : self::scrubbed($form),
            'report_error' => $reportError,
        ], new Response(null, $status));
    }

    /**
     * The submitted text, `''` when absent (`empty_data`).
     *
     * @param FormInterface<mixed> $form
     */
    private static function text(FormInterface $form): string
    {
        $text = $form->get('text')->getData();

        return \is_string($text) ? $text : '';
    }

    /**
     * The submitted text re-rendered with invalid bytes replaced: a refused text is echoed back so
     * nothing typed is lost, but never as invalid UTF-8.
     *
     * @param FormInterface<mixed> $form
     */
    private static function scrubbed(FormInterface $form): FormView
    {
        $view = $form->createView();
        $value = $view['text']->vars['value'];
        $view['text']->vars['value'] = \is_string($value) ? mb_scrub($value, 'UTF-8') : '';

        return $view;
    }
}
