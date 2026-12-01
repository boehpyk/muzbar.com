# Technical Plan: seller-contact-relay

> The *how*. Disposable. Written after the feature-spec is drafted, approved with it before any code.
> Follows DDD canonical order. Decisions are numbered **D1…** so ADR-0030 can cite them.

## Decisions

**D1 — A persisted `Enquiry` aggregate, answered through muzbar (option B).** The requirement is
*"neither side sees the other's address until the seller replies"*, and there is no inbound mail.

| Option | For | Against |
|---|---|---|
| A. Fire-and-forget mail, `Reply-To:` the buyer | Smallest: no table, no seller page, no aggregate (a handler + a mail). | The seller sees the buyer's address **on receipt** — before anyone replied. Contradicts the requirement for the buyer's half; "the buyer consented by writing" is a reinterpretation, not the spec (Q1). Nothing to teach: a mail with a header. |
| **B. `Enquiry` aggregate; the seller answers on `/enquiries/{id}`; the answer mail carries `Reply-To:` the seller** *(chosen)* | Keeps the requirement exactly (spec *who sees what*). The seller **consents** to revealing their address by pressing "Send answer" under a sentence that says so; the buyer by replying. Needs only Postgres + the existing mail path. A real aggregate with two rules about *who* and *how often* (L-23, L-24) — Constitution §2. | One table, two routes more. One round only: after the answer, muzbar is out of the loop. A seller hitting "reply" on the enquiry *mail* reaches nobody (said in the mail). |
| C. Inbound relay (`reply+<token>@muzbar.com`, both sides masked forever) | Fully masked, multi-round. | New infrastructure: MX, an inbound webhook/parser, bounce handling, a token in every mail, a mail-borne attack surface. Constitution §5's one-box budget; not for a first contact feature. |

**D2 — The message text is never stored** (Q2). `Enquiry` holds ids and timestamps; the text goes
from the command to the `Relay` port and nowhere else. Nothing reads it after the mail is queued;
not storing it removes it from erasure, dumps, logs of SQL parameters for our own tables, and any
future admin page. Residual (ADR-0010 amendment): the serialized `SendEmailMessage` in
`messenger_messages` until delivered, and in `failed` indefinitely after exhausted retries.

**D3 — `Enquiry` lives in `Listing`; `Listing::enquire()` is its factory.** "A buyer asks the seller
about an advert" is marketplace language and both parties already have Listing names (`SellerId`,
new `BuyerId`). The rules *about the listing* — it must be published (L-21), it must not be the
buyer's own (L-22) — are decided **by the listing**, which knows its status and seller; it hands back
a new aggregate holding the listing's **id**, never the object (ADR-0009). Same shape as
`Attribute::newOption()` (ADR-0017): the parent decides, the child is separate because it has its own
lifecycle (answered later, by someone else) and its own unbounded count. Not in `Notification`:
that context owns *muzbar telling a user something* (alerts, lifecycle); this is one member writing
to another.

**D4 — The Identity crossing is a port that *delivers*, not one that *returns addresses*.**
`Domain/Listing/Port/Relay` (Listing's words):

```php
interface Relay
{
    /** To the enquiry's seller. Carries no address, name or id of the buyer, and no Reply-To (L-25). */
    public function forwardEnquiry(Enquiry $enquiry, ListingTitle $title, MessageText $text): void;

    /** To the enquiry's buyer, Reply-To the seller's address — the reveal the seller chose (L-25). */
    public function forwardAnswer(Enquiry $enquiry, ListingTitle $title, MessageText $text): void;
}
```

Adapter `Infrastructure/Identity/Integration/RelayForListing` — **with the data's owner** (ADR-0019
d.4): it resolves `SellerId`/`BuyerId` → Identity's `UserId` → `UserRepository::findById()` → the
address, builds the `TemplatedEmail` and calls `MailerInterface::send()`. The addresses exist in one
class, for one method call. The rejected alternative, `Mailboxes::addressOf(SellerId): string`, would
carry PII through Listing's Application layer — one `logger->info($command)` from a leak — and leave
*which header gets which address* (the whole of L-25) to a handler that should not know what a header
is. A missing account (unreachable today: sign-in requires a verified account, nothing deletes one)
throws `\RuntimeException` with ids only → 500 → Sentry.

**D5 — No domain event.** The mail *is* the use case (the member asked muzbar to send something), not a
consequence of a state change, so the handler calls the port (the `TwigPasswordResetMailer` shape),
not a listener (the `NotifyUserOnPasswordChanged` shape). An `EnquirySent` with no consumer is
YAGNI, and the one payload a listener would want — the text — must never be in an event (ADR-0008
"never a secret", extended to private text as ADR-0029 did to PII). Recorded in ADR-0030.

**D6 — Two writes, two orders, opposite answers** (ADR-0009's rule; each call site names the other):
- **`SendEnquiryHandler`: save the enquiry, then relay.** Crash/failure between them leaves an
  enquiry row that no mail points at — **inert**: the seller never learns of it, the buyer sees a 500
  and retries. The reverse would mail the seller a link to an enquiry that does not exist.
- **`AnswerEnquiryHandler`: relay, then save `answered_at`.** Failure between them leaves a queued
  answer with `answered_at` still NULL — the seller may answer again, so the buyer may get **two**
  answers (benign). The reverse leaves `answered_at` set with no mail — L-24 then refuses every retry
  and the buyer **never** gets the answer while the seller believes it was sent (harmful).
  The same benign duplicate is the accepted double-click race. `ponytail:` comment at the call site:
  *upgrade to a conditional `UPDATE … WHERE answered_at IS NULL` + the enqueue in one transaction
  (both are on the default connection — `doctrine://default`) if duplicates are ever reported.*

**D7 — Three limiters, keyed by ids, consumed only for a request that would send** (the daily
sender cap is D13). In
`rate_limiter.yaml`, `sliding_window`, default pool (so `ClearsRateLimiters` covers them):
`seller_contact_sender` (10 / 1 hour, key = the sender's user id) and `seller_contact_listing`
(20 / 24 hours, key = the canonical listing id). **Not IP**: the sender is signed in, so the account
is the honest subject, and a shared IP (CGNAT, an office) would otherwise lock out strangers.
Controller order: **published check → form valid (CSRF + text parsed, L-26 included) → sender
hourly → sender daily (D13) → listing → handler**, so a 404, a typo or a forged token costs no token (AC-8/10/11, mutation (n)). A
listing-limiter refusal after the sender's token was spent is accepted. **No answer limiter**: L-24
caps answers at one per enquiry, and enquiries are already limited. The roadmap said "one more
limiter" — it is three: two subjects (a sender, a listing), three numbers.

**D8 — Routes and the overlay.**
- `GET|POST /listings/{id}/contact` → `app_listing_contact`; `GET|POST /enquiries/{id}` →
  `app_enquiry`. Both `#[IsGranted('ROLE_USER')]` **and** anchored `access_control` lines
  (`^/listings/[^/]+/contact$`, `^/enquiries(/|$)`) — the ADR-0015 belt and braces. **No route
  `requirements`** (a route-level 404 would differ from the controller's — ADR-0021).
- The listing page's link sits in `aside.listing-relay` **after** `article.listing`, with the layout's
  `is_granted('IS_AUTHENTICATED')` branch: anonymous → `path('app_login', {_target_path:
  path('app_listing_contact', {id})})` + `data-auth-overlay`; signed in → the route directly. Outside
  the article because `PublicListingTest` asserts `article.listing` is byte-identical for anonymous and
  signed-in viewers (no per-viewer content inside it) — the test stays unchanged (mutation (u)).
- **No GET writes** (ADR-0015): both GETs are reads; the enquiry is created by the POST only.
- Seller-only page: `NotTheSeller`, `EnquiryNotFound`, `InvalidEnquiryId` → one 404 (the
  `SellController` pattern). The seller id comes from `SecurityUser::id()` only.

**D9 — `MessageText` is the `ListingDescription` rule with three fixes.** Trim is
**`trim($raw, " \t\n\r")`** — never PHP's default list, which also strips `\0` and `\x0B` and would
launder `"Hi\0"` into `"Hi"` (the ADR-0029 `trim(' ')` lesson; `ListingDescription` itself still has
this bug at its edges — noted in Risks, not fixed here). Refusal regex `/[^\P{Cc}\t\n\r]/u`, compared
with `0 !==` so `false` (invalid UTF-8) is a refusal. Length by `mb_strlen`, 1–2000. Three named
constructors — `blank()`, `tooLong(int $length)` (the count only), `containsControlCharacters()` —
with fixed sentences; no part of the input is ever echoed.

**D10 — No tree lock.** `SendEnquiryHandler` reads a `Listing` and writes an `Enquiry`; it never writes
a `Listing`, so ADR-0019 d.5 (as amended 2026-11-28: *every write of a `Listing`*) does not apply.
The status race (withdrawn mid-POST) is harmless (failure contract).

**D11 — Mail headers are built only from stored, validated values.** `To`/`Reply-To` from Identity's
`Email` VO (validated at registration), the subject from `ListingTitle` (L-3 refuses every `\p{Cc}`,
so no CR/LF), `From` from `mailer.yaml`. The text goes only into the body (Twig context). Symfony Mime
encodes headers regardless — this is the second line. AC-14 proves a CRLF in the text stays in the
body.

**D12 — Logging.** Success logs nothing. Refusals are 4xx and log nothing. The two failure paths
log `error` with **ids only** (`enquiry_id`, `listing_id`) — never the text, never an address
(Sentry's scrubber is the second line, ADR-0013). Known residual, same class as the existing email
footgun: on a request that *ends in an error*, prod's `fingers_crossed` flush writes `doctrine` debug
records — including the `messenger_messages` INSERT's serialized mail (text + addresses) — to the
box's container log. Not Sentry (breadcrumbs and bodies are stripped). Accepted; recorded in ADR-0030.

**D13 — A daily sender cap: `seller_contact_sender_daily`, 20 / 24 hours, sliding, key = sender id**
(owner, 2026-12-01). The hourly cap alone allows 240 a day from one account; the daily one bounds a
patient spammer to 20. Consumed right after the hourly one under the same rules (D7), so an hourly
refusal costs no daily token; a daily refusal after the hourly token was spent is accepted. 429 text:
*"You have sent a lot of messages today. Please try again later."*

**D14 — No links in a first message (L-26): a precise rule on a probe, with a recorded ceiling.**
`MessageText` keeps one type and gains a second named constructor: `fromString()` (D9 — the answer's
door) and **`firstMessage()`** = `fromString()` + L-26 (the enquiry's door). Not a second type (the
text is the same kind of thing) and not a boolean (a flag at a call site is unreadable); the handler
that knows the situation picks the door.
- **Probe** (for checking only — the returned text is the input, byte-for-byte): remove every
  `\p{Cf}` (zero-width space/joiner, word joiner, BOM, soft hyphen); fold `．` U+FF0E, `。` U+3002,
  `｡` U+FF61 to `.`; `mb_strtolower`.
- **A link** is a probe match of any of:
  1. a scheme: `~[a-z][a-z0-9+.\-]*://~` (`http://`, `https://`, `ftp://`, …);
  2. `~(?<![\p{L}\p{N}])www\.~u`;
  3. a domain-shaped token whose **last label is on `LINK_TLDS`**:
     `~(?<![\p{L}\p{N}_\-])(?:[\p{L}\p{N}](?:[\p{L}\p{N}\-]*[\p{L}\p{N}])?\.)+(?:TLDS)(?![\p{L}\p{N}_\-])~u`.
- **`LINK_TLDS`** (a class constant, one line to grow): `com net org info biz io co me app dev xyz
  shop site online store top link click ru ua se de eu uk fr pl nl fi dk cz kz su ly gl cc tv`. Left
  out on purpose: TLDs that are common English words after a missing space (`to no it us by so at
  is`). `me` stays (it is `t.me`); `co` stays (`.co.uk`).
- **False positives (accepted):** a missing space after a full stop before a listed TLD (`call.me`,
  `deal.com`) — the 422 names the problem and the fix is one space. `e.g.`, `i.e.`, `3.5mm`, `v2.0`,
  `No.1`, `great.Thanks` do **not** trip (one-letter or unlisted last labels).
- **False negatives (the ceiling):** `example dot com`, `e x a m p l e . c o m`, homoglyph TLDs
  (Cyrillic `сom`), unlisted TLDs (`.guitars`, `.рф`), bare IPs, QR codes in a later image feature.
  `ponytail:` comment on the constant: *catches the ordinary forms and the free Unicode tricks; not an
  arms race — the report button (D15) is the backstop; widen the list or add a rule when reports show
  a pattern.*
- **The answer is exempt** (it uses `fromString()`): the seller is the abuse *target*, not the
  source; their answer already reveals their address by design; and a seller's link (their shop, more
  photos) is the most useful thing an answer can hold. Spam flows buyer → seller; the rule sits on that
  edge only.
- Error: `InvalidMessageText::containsLink()` — *"Links aren't allowed in a first message."*

**D15 — "Report as spam" is a fact on the `Enquiry`, nothing more.** `Enquiry::report(SellerId $by,
\DateTimeImmutable $at): void` — **L-27** only the enquiry's seller (`NotTheSeller`, same as L-23);
**L-28** reported at most once, a repeat is a **no-op** (returns, keeps the first `reported_at` — a
double-click is not an error), independent of answering in both directions (Q11). No event, no mail,
no threshold, no automatic block: a report is evidence for the owner, and an automatic consequence
would hand every seller a button that silences a buyer site-wide. Route `POST /enquiries/{id}/report`
(`app_enquiry_report`, POST-only — a GET is a 405, ADR-0015), CSRF via `isCsrfTokenValid('enquiry-
report-<id>', …)` (a one-button form has no fields to build), already under `^/enquiries(/|$)`. One
write, no relay — no D6 ordering question. **Suspension is a future Identity slice** (it acts on a
`User`; Listing only records the fact).

**D16 — The owner reads reports with a read-only console command.** `muzbar:listing:spam-reports
[--limit=50]` in `Infrastructure/Listing/Console/SpamReportsCommand`, one DBAL statement:
```sql
SELECT buyer_id,
       count(*) FILTER (WHERE reported_at IS NOT NULL) AS reported,
       count(*) AS sent,
       max(reported_at) AS last_reported_at
FROM listing_enquiry
GROUP BY buyer_id
HAVING count(*) FILTER (WHERE reported_at IS NOT NULL) > 0
ORDER BY reported DESC, last_reported_at DESC
LIMIT :limit
```
Ids only — it never joins `identity_user` (ADR-0019 d.4; and an address in terminal scrollback is an
address in a screenshot). The owner maps a buyer id to an account with `dbal:run-sql` (CLAUDE.md
command line). Full scan, no index: `ponytail:` *add a partial index on `(buyer_id) WHERE
reported_at IS NOT NULL` if this ever takes more than a second.* The SQL lives in the command (one
statement, one reader — no read-model class for it).

## Domain layer (pure PHP) — `App\Domain\Listing`

- **Aggregate `Entity/Enquiry`** (`final class`, no `RecordsEvents`):
  - Constructed only through `Listing::enquire()` (an `@internal` static `Enquiry::open(...)`, public
    only because PHP has no package visibility — the `AttributeOption::create()` note).
  - `answer(SellerId $by, \DateTimeImmutable $at): void` — **L-23** (`NotTheSeller::cannotAnswer()`),
    then **L-24** (`EnquiryAlreadyAnswered`), check-before-assign. Not blocked by a report.
  - `report(SellerId $by, \DateTimeImmutable $at): void` — **L-27** (`NotTheSeller::cannotReport()`),
    then **L-28** (already reported → return, no change). Not blocked by an answer (D15).
  - Readers: `id()`, `listingId()`, `sellerId()`, `buyerId()`, `sentAt()`, `answeredAt(): ?…`,
    `isAnswered(): bool`, `reportedAt(): ?…`.
  - Docblock: L-21…L-28; "holds no text and no address" (D2); D6's two orders named.
- **`Listing::enquire(EnquiryId $id, BuyerId $buyer, \DateTimeImmutable $now): Enquiry`** — **L-21**
  (`ListingNotPublished::cannotEnquire($id)`), then **L-22** (`CannotEnquireAboutOwnListing`). L-22
  compares `$buyer->toString() === $this->sellerId->toString()` **on purpose**: two roles of one
  person are two types, and `UuidIdShape::equals()` across types is a `TypeError` by design
  (ADR-0009 amendment) — the comment says so. No state change, no event.
- **Invariants (Listing series continues after L-20):**
  - **L-21** — an enquiry is sent only about a **published** listing (checked at send; an enquiry
    outlives a later withdrawal — Q5).
  - **L-22** — a member cannot enquire about their own listing.
  - **L-23** — only the enquiry's seller may answer it.
  - **L-24** — an enquiry is answered at most once.
  - **L-25** — the relay reveals an address only by answering: the enquiry mail carries no address,
    name or id of the buyer and no `Reply-To`; the answer mail carries the seller's address as
    `Reply-To`; muzbar never sends the buyer's address to anyone. **Kept by the `Relay` adapter**
    (its port docblock states it; AC-6/17/28 test it) — a Domain rule whose only enforcement point is
    an adapter, because headers are where it lives. Stated in the Domain so nobody "simplifies" the
    adapter.
  - **L-26** — a first message (an enquiry's text) contains no link (D14). Kept by
    `MessageText::firstMessage()`; an answer is exempt.
  - **L-27** — only the enquiry's seller may report it as spam.
  - **L-28** — an enquiry is reported at most once; a repeat report changes nothing and is not an
    error. Reporting and answering are independent. A report triggers nothing.
- **Value objects** (`final readonly`):
  - `ValueObject/MessageText` — D9 (`fromString()`) + D14 (`firstMessage()`, `LINK_TLDS`).
    `MAX_LENGTH = 2000`.
  - `ValueObject/EnquiryId`, `ValueObject/BuyerId` — `use UuidIdShape;` + `malformed()` hooks
    (`InvalidEnquiryId`, `InvalidBuyerId`); join `UuidIdShapeTest`'s ring.
- **Exceptions:** `InvalidMessageText` (`blank()`, `tooLong()`, `containsControlCharacters()`,
  `containsLink()`),
  `InvalidEnquiryId`, `InvalidBuyerId`, `CannotEnquireAboutOwnListing`, `EnquiryAlreadyAnswered`,
  `EnquiryNotFound`; new named constructors `ListingNotPublished::cannotEnquire()`,
  `NotTheSeller::cannotAnswer()`, `NotTheSeller::cannotReport()`. Fixed messages, ids at most,
  never text or addresses.
- **Domain events:** none (D5).
- **Ports:** `Port/EnquiryRepository` — `nextIdentity(): EnquiryId`, `get(EnquiryId): Enquiry`
  (throws `EnquiryNotFound`), `save(Enquiry): void`. `Port/Relay` — D4.

## Application layer — `App\Application\Listing`

- **Command `SendEnquiry`** (`final readonly`, no defaults): `string $listingId`, `string $buyerId`,
  `string $text`.
- **`SendEnquiryHandler`** (`ListingRepository`, `EnquiryRepository`, `Relay`, `Clock`):
  **`MessageText::firstMessage`** (L-26) → `ListingId`/`BuyerId` → `listings->get()` (→ `ListingNotFound`) →
  `$listing->enquire(enquiries->nextIdentity(), $buyer, clock->now())` → **`enquiries->save()` then
  `relay->forwardEnquiry($enquiry, $listing->title(), $text)`** (D6 comment naming the answer handler).
  Text parsed **first**, so a bad text never loads a listing. Not in `holdSteady()` (D10 comment).
- **Command `AnswerEnquiry`** (no defaults): `string $enquiryId`, `string $sellerId`, `string $text`.
- **`AnswerEnquiryHandler`** (`EnquiryRepository`, `ListingRepository`, `Relay`, `Clock`):
  **`MessageText::fromString`** (links allowed, D14) → `EnquiryId` (malformed → `EnquiryNotFound`,
  one 404 path) → `enquiries->get()` →
  `$enquiry->answer($seller, now)` → `listings->get($enquiry->listingId())` for the title →
  **`relay->forwardAnswer()` then `enquiries->save()`** (D6 comment naming the send handler).
- **Command `ReportEnquiry`** (no defaults): `string $enquiryId`, `string $sellerId`.
- **`ReportEnquiryHandler`** (`EnquiryRepository`, `Clock`): `EnquiryId` (malformed →
  `EnquiryNotFound`) → `get()` → `report($seller, now)` → `save()`. One write, no relay, no lock.
- **Idempotency:** a report is idempotent by L-28. A repeated send POST is a second enquiry
  (rate-limited); a repeated answer is refused by L-24 except in the D6 race.

## Infrastructure layer

- **Persistence:**
  - `mapping/Enquiry.orm.xml` — table `listing_enquiry`: `id` (`listing_enquiry_id`, `<generator
    strategy="NONE"/>`), `listing_id` (`listing_listing_id`), `seller_id` (`listing_seller_id`),
    `buyer_id` (`listing_buyer_id`), `sent_at` / `answered_at` (`datetimetz_immutable`, the latter
    nullable). Picked up by the existing Listing mapping block.
  - DBAL types `EnquiryIdType`, `BuyerIdType` (registered `listing_enquiry_id`, `listing_buyer_id`).
  - `DoctrineEnquiryRepository` (implements the port; no `ServiceEntityRepository`; UUIDv7).
  - `DbalSellerDrafts::enquiryFor(string $enquiryId, string $sellerId): ?array{id, listingId, title,
    sentAt, answeredAt, reportedAt}` — one statement `listing_enquiry e JOIN listing_listing l ON l.id =
    e.listing_id WHERE e.id = :id AND e.seller_id = :seller`; malformed ids → null with no query. The
    seller's page reads through DBAL, never the EM (closed-EM footgun). The page never selects
    `buyer_id`.
- **HTTP / UI** (`Infrastructure/Listing/Http/Controller/EnquiryController`, one class, five actions):
  - `contactForm`/`contact` (`/listings/{id}/contact`): `findPublished($id)` → 404 (the exact
    `ListingController` 404); form built with `createFormBuilder()` (one `TextareaType` `text`, **no
    `Length`/`NotBlank` constraints** — the VO is the only bound; `trim: false` so Symfony's form trim
    cannot strip control characters before the VO sees them, the ADR-0029 lesson); on POST: valid →
    D7/D13's limiters → `SendEnquiry`. `InvalidMessageText` (incl. `containsLink()`) → field error 422
    — the controller parses `MessageText::firstMessage()` once *before* the limiters so a refused
    text costs no token (the handler parses again; parsing is pure);
    `CannotEnquireAboutOwnListing` → root error 422; `ListingNotFound`/`ListingNotPublished`/`InvalidListingId`
    → 404; limiter refusal → 429 re-render. Success → flash + 303 `/listings/{id}`.
  - `enquiry`/`answer` (`/enquiries/{id}`): `enquiryFor($id, $user)` → 404; answered → no form;
    POST → `AnswerEnquiry`; `InvalidMessageText` 422; `EnquiryAlreadyAnswered` 409 re-render (no
    form); `NotTheSeller`/`EnquiryNotFound` 404. Success → flash + 303. The page also renders the
    "Report as spam" button (its own `<form method="post">` with a CSRF token) or the
    *"You reported…"* line.
  - `report` (`POST /enquiries/{id}/report`, D15): bad token → 422 enquiry page with the
    session-expired root error; `ReportEnquiry`; `NotTheSeller`/`EnquiryNotFound` 404; success (first
    or repeat) → flash *"Thanks — your report was recorded."* + 303 `/enquiries/{id}`.
  - Invalid UTF-8 on re-render: the textarea value is `mb_scrub`bed (Twig escaping already
    substitutes; the listing-wizard lesson, if a component were involved — here a plain form).
  - Templates `listing/contact.html.twig`, `listing/enquiry.html.twig`; `listing/show.html.twig` gains
    `aside.listing-relay` after the article (D8). Minimal `.listing-relay` / form styles in the
    existing listing partial.
- **Mail** (`RelayForListing`, D4/D11): `email/enquiry.{txt,html}.twig`,
  `email/enquiry_answer.{txt,html}.twig`. HTML text through `|nl2br` (escape first). Absolute URLs
  (`ABSOLUTE_URL`; `DEFAULT_URI` irrelevant — always in a request, but correct anyway). No `->from()`
  (`mailer.yaml`). Subjects: `A muzbar member asked about “{title}”`, `The seller of “{title}”
  answered`. The enquiry mail's first line: *"Don't reply to this email — use the button below; that
  keeps your address private until you choose to answer."*
- **Async:** none new. `SendEmailMessage` → `async` (prod) / `sync` (test), as today.
- **Console:** `Infrastructure/Listing/Console/SpamReportsCommand` (D16), `#[AsCommand]`,
  read-only.
- **Rate limiting:** `rate_limiter.yaml` gains the three D7/D13 blocks with the house-style comment
  (two subjects, id not IP, why sliding); `ClearsRateLimiters`' docblock inventory updated.
- **Security:** two anchored `access_control` lines in `security.yaml`.
- **DI wiring:** `services.yaml` aliases `EnquiryRepository` → `DoctrineEnquiryRepository`, `Relay` →
  `RelayForListing`; `doctrine.yaml` two `dbal.types`. Land the port **with** its adapter (lazy-
  service footgun).

## Interface boundary & input contract

| Surface | Accepts | Rejects |
|---|---|---|
| `GET /listings/{id}/contact` | `ROLE_USER`, a published listing id | anonymous → `/login` (target stashed); non-public/unknown/malformed → the one 404 |
| `POST /listings/{id}/contact` | `form[text]`, `form[_token]`; any other field ignored | as GET; bad token 422; bad text 422; own listing 422; limiter 429 |
| `GET /enquiries/{id}` | `ROLE_USER` who is the enquiry's seller | anyone else / unknown / malformed → one 404; anonymous → `/login` |
| `POST /enquiries/{id}` | `form[text]`, `form[_token]` | as GET; bad token/text 422; already answered 409 |
| `POST /enquiries/{id}/report` | `_token` | not the seller / unknown / malformed → 404; bad token 422; `GET` → 405; repeat → 303 (no-op) |
| `muzbar:listing:spam-reports` | `--limit=<int>` (default 50) | — (read-only) |
| `MessageText::fromString` (answer) | 1–2000 chars after `trim(" \t\n\r")`, valid UTF-8, no `\p{Cc}` but `\t\n\r` | everything else |
| `MessageText::firstMessage` (enquiry) | as `fromString`, and no link (D14) | a scheme, `www.`, a listed-TLD domain token, after the probe |
| `Relay` | an `Enquiry`, its listing's `ListingTitle`, a `MessageText` | — (adapter throws on a missing account) |

Sender/seller id: **only** `SecurityUser::id()`. Never a request parameter.

## Data & migrations

- **New table** `listing_enquiry` (generated by `make migration.make`): `id uuid PRIMARY KEY`,
  `listing_id uuid NOT NULL`, `seller_id uuid NOT NULL`, `buyer_id uuid NOT NULL`,
  `sent_at timestamptz NOT NULL`, `answered_at timestamptz NULL`, `reported_at timestamptz NULL`
  (D15; in the same migration — the table is new). **No text column** (D2, AC-29). No FK
  (ADR-0009). **No secondary index**: every read is by PK (`enquiryFor()` adds `seller_id` as a filter
  on the PK row). An index on `seller_id`/`buyer_id` arrives with the first list page (non-goal).
- `seller_id` is **stored**, not derived through the listing: L-23 is decided in memory by the
  aggregate, and a listing's seller never changes.
- **No backfill. No change to existing tables.** `findPublished()` untouched.
- **GDPR / erasure:** `listing_enquiry` holds *who contacted whom about which listing* — on the erasure
  list for **both** parties' accounts (ADR-0009 amendment). The text is not in the database (D2);
  `messenger_messages`/`failed` rows are the residual (ADR-0010 amendment).
- **Deploy order:** migrate before or with the code; only the new routes touch the table.

## Test plan

- **Domain unit (no kernel):** `MessageTextTest` (AC-1/2, AC-23, incl. a source scan that `trim(` is
  always called with an explicit character list), `EnquiryTest` (AC-5, AC-25) + `ListingEnquireTest`
  (AC-3/4).
  `UuidIdShapeTest` ring + `EnquiryId`, `BuyerId`.
- **Functional (DAMA, `ClearsRateLimiters`, `MailerAssertionsTrait`):**
  - `SellerContactTest` — AC-6…AC-15, AC-22, AC-24's first half (limiter exhaustion through
    `limiter.seller_contact_sender`, `limiter.seller_contact_sender_daily`,
    `limiter.seller_contact_listing`; remaining-token checks for AC-8/10/11; Carol on the same client
    IP for AC-13).
  - `EnquiryAnswerTest` — AC-16…AC-21, AC-24's second half (`mintToken()` for Bob's valid token on
    Ann's enquiry; a throwing `Relay` double by the concrete `RelayForListing` service id +
    `disableReboot()`).
  - `EnquiryReportTest` — AC-26.
  - `SpamReportsCommandTest` — AC-27 (`CommandTester`, the statement recorder, an address scan).
  - `RelayPrivacyTest` — AC-28/29 (every header and part of both mails; every page of the flow; the
    `information_schema` shape; a `TestHandler` on all channels).
  - `PublicListingTest` — AC-12's links (the existing `article.listing` equality and `seller_id` scan
    untouched); `IntendedActionRedirectTest` gains `/listings/{id}/contact` and `/enquiries/{id}`.
  - `ListingIsolationTest` / `SearchIsolationTest` — AC-30.
- **Performance:** none (no search path; every read is a PK lookup).

## Risks / open questions

1. **Shape (Q1).** If the owner picks A, delete D1's B half, D6's answer order, L-23/L-24 and the
   table; L-25 becomes "the enquiry mail's `Reply-To` is the buyer".
2. **One round only.** After the answer, the conversation is ordinary email. A buyer who wants a
   second muzbar-relayed message sends a new enquiry (rate-limited). Ceiling stated in ADR-0030; C
   (inbound) is the upgrade path, with its own ADR.
3. **Phishing through the relay.** Bounded by sign-in (verified email), 10/hour + 20/day per sender,
   20/listing/day, no links in a first message (D14, with its ceiling) and the report button (D15).
   What reports *lead to* is the owner's call by hand until an Identity suspension slice exists.
4. **Mail volume / SMTP cost** (PRD §9 risk): worst case per account 10 mails/hour. Fine at launch.
5. **Private text in the queue** (D2/D12). `failed` keeps it indefinitely; the erasure design must
   reach `messenger_messages` too — named in the ADR-0010 amendment.
6. **`ListingDescription` uses `trim()`'s default list** (found while planning D9): `"desc\0"` is
   laundered to `"desc"` at the edges (stored without the NUL, so not the pdo_pgsql truncation bug —
   only a silent edit). Out of scope; a one-line `fix/` later, or ignore — it stores nothing harmful.
7. **ADR work (T0):** **new ADR-0030** (D1–D16 with alternatives — incl. D14's ceiling and why the
   answer is exempt, D15's "a report is a fact, not a verdict"); amendments to **ADR-0009**
   (erasure list gains `listing_enquiry`; D6's two orders as the third pair of opposite answers;
   cross-type id comparison by value for two roles of one person), **ADR-0010** (private text in
   queue rows and `failed`; mail called from a handler through a context port whose adapter lives in
   another context), **ADR-0015** (two new protected routes; overlay trigger outside the article),
   **ADR-0019** (first adapter in `Infrastructure/Identity/Integration`, the reverse direction of
   `CategoriesForListing`; "a port names a need, not data"). ADR-0021 d.10 / ADR-0029: **unchanged**
   (the public read is not touched) — no amendment.
