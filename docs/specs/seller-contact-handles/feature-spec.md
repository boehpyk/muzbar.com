# Feature Spec: seller-contact-handles

> The *what & why*. Disposable: it dies once the feature ships and its behaviour lives in tests +
> code. Make it **executable** (measurable, enumerated), not pretty. Must not contradict the
> [Constitution](../../constitution.md) or an accepted ADR.

- **Feature:** `seller-contact-handles`, Phase 2 item **8 of 15** — the first of the two
  seller-contact slices (item 10, `seller-contact-relay`, is the second)
- **Bounded context(s):** **`Listing`** — a new aggregate, **`SellerProfile`**, keyed by the
  seller's id; the public listing page's one statement gains the opted-in handles. **`Identity`**
  changes by **one file moving out**: the `/profile` placeholder controller (ADR-0015) moves to
  `Infrastructure/Listing` and gets real content. **No `User` change, no Identity Domain or
  Application change. No Search change.**
- **Related PRD items:** §6 (*"exposing only the seller's explicitly preferred external channels
  (e.g. … phone, or Telegram handles)"*), §4 narrative (*"He hits the Telegram link on the primary
  listing"*), Constitution §8 (email isolation; "explicitly chosen external channels (phone,
  Telegram)").
- **Governing ADRs:** [ADR-0007](../../adr/0007-persistence-conventions-for-domain-aggregates.md)
  (mapping, DBAL types — **amended**: a 1:1 aggregate borrows its owner's id),
  [ADR-0009](../../adr/0009-email-verification-tokens-modelled-in-the-domain.md) (reference by id, no
  FK; erasure owns orphans), [ADR-0015](../../adr/0015-intended-action-redirect-and-login-overlay.md)
  (`/profile` stops being a placeholder; no GET changes state — **amended**),
  [ADR-0019](../../adr/0019-listing-context-cross-context-ports-leaf-only-under-one-lock-in-two-modes.md)
  (`SellerId` is Listing's word for the user; d.5 "every Listing write inside `holdSteady()`" —
  **amended** to say *every write of a `Listing`*), [ADR-0021](../../adr/0021-listing-lifecycle-in-the-aggregate-completeness-on-public-writes-dispatch-after-commit.md)
  d.10 (the public read never selects `seller_id` — **amended**, see AC-14),
  [ADR-0023](../../adr/0023-search-is-a-read-only-projection-over-catalog-and-listing-tables.md)
  (Search never reads seller data — unchanged), and **ADR-0029** (new, task T0).
- **Status:** Approved 2026-11-28 — Q1–Q7 as recommended
- **Date:** 2026-11-28

> **What this slice teaches, beyond the feature.**
>
> 1. **One person, two models.** Identity's `User` is *who you are and how you sign in*. The
>    marketplace's **seller** is *how a buyer reaches you*. Putting a phone number on `User` is the
>    "god user" every codebase grows; DDD's answer is a second model of the same person in the
>    context that needs it, sharing only the id. `SellerProfile` **borrows** `SellerId` as its own
>    identity — the first aggregate here whose id is minted by another context.
> 2. **A read-side privacy rule that changes on purpose, by exactly one predicate.** The public read
>    still never *selects* `seller_id` and PHP still never holds it. It now *joins* on it, once, and
>    the select list gains two columns, each gated by its own opt-in **in SQL**. The test widens by
>    that one predicate and nothing else.
> 3. **Derived, not copied.** A listing never stores its seller's handles. Withdrawing consent is one
>    row update and every listing stops showing the channel on its next view — there is nothing to
>    sweep, because there is no copy.
> 4. **A whitelist is stricter than the `\p{Cc}` rule.** Both VOs accept a closed ASCII alphabet, so
>    NUL, control characters, invalid UTF-8 and look-alike digits are refused by construction, not
>    by a second check.

## Ubiquitous language (this slice)

| Term | Means | Not to be confused with |
|---|---|---|
| **Seller profile** | Listing's model of a seller *as buyers see them*: today only their contact channels. One per seller, identified by the seller's id. | the Identity `User` (sign-in, roles); `/account` (the signed-in user's own account page) |
| **Contact channel** | A way a buyer can reach the seller outside muzbar. This slice has exactly two: **phone** and **Telegram**. | the mail relay (item 10, a form — not a channel the seller publishes) |
| **Handle** | The value of a channel: a `PhoneNumber` or a `TelegramHandle`. | free text — a handle is parsed, never stored as typed |
| **Shown** (opt-in) | The seller's per-channel consent for the handle to appear on their published listings. Off by default. | "present": a handle can be stored and not shown |
| **Phone number** | E.164: `+`, then 7–15 digits, first digit 1–9. Stored and rendered in that form (`+46701234567`). | a national number (`070…`) — refused, the country code is required |
| **Telegram handle** | A Telegram username without the `@`: 5–32 of `[A-Za-z0-9_]`, starts with a letter, does not end with `_`, no `__`. Stored as entered (case kept), rendered `@handle`, linked `https://t.me/handle`. | a display name, a phone number, a `t.me` URL — all refused |

## User story

As a **gear seller**, I want **to add my phone number and Telegram username to my profile and choose,
per channel, whether buyers see it** so that **a buyer who finds my listing can reach me directly —
without muzbar ever showing my email address**.

As a **gear buyer** (anonymous or signed in — Q1), I want **the seller's chosen channels on the listing
page as tappable links** (`tel:`, `t.me`) so that **I can arrange the deal in the app I already use**.

## In scope

- **`/profile` gets real content** (replaces ADR-0015's placeholder; same path, same route name
  `app_profile`, same `access_control` line): heading "Your seller profile", a form with
  **Phone** (text) + **"Show on my listings"** (checkbox), **Telegram username** (text) + **"Show on
  my listings"** (checkbox), **Save**. Help text: *"Shown to anyone who opens one of your published
  listings. We never show your email address."* PRG: success → 303 to `/profile` with flash
  *"Profile saved."*
- **Validation as VOs** in the Listing Domain (`PhoneNumber`, `TelegramHandle`) and one aggregate rule
  (L-18: a channel can be shown only if it holds a handle).
- **Blank = clear.** An empty field stores no handle (and must then be un-ticked — L-18).
- **The public listing page** (`/listings/{id}`) shows a **"Contact the seller"** section with each
  **shown** handle: phone as `<a href="tel:+46701234567">+46701234567</a>`, Telegram as
  `<a href="https://t.me/bassmax" rel="nofollow noopener">@bassmax</a>`; with no shown channel, one
  sentence: *"The seller hasn't shared a way to contact them yet."* Plus (Q3) *"Contact details are
  provided by the seller; muzbar does not verify them."*
- **Derived at read time.** Turning a channel off, clearing it or changing it is reflected on every
  one of the seller's published listings on the next page view. Nothing is copied onto
  `listing_listing`.

## Non-goals (explicit, hold the line)

- **No public seller page** (`/sellers/{id}` or similar), no seller name/avatar/bio, no "other
  listings by this seller". The handles appear on listing pages only.
- **No contact data on `/browse`** or anywhere in Search (ADR-0023; `SearchIsolationTest` already
  refuses `seller_id`, and gains `listing_seller_profile`).
- **No verification** of ownership — no SMS code, no Telegram bot. A seller can type any number or
  username (Q3's disclaimer is the honest answer).
- **No other channels** (WhatsApp, Signal, email, website). Adding one is a column pair + a VO.
- **No per-listing choice** of channels — one profile, all listings.
- **No country-aware phone parsing** (no libphonenumber — Q4). No grouping of digits on display.
- **No rule that a listing needs a shown channel to be published** (Q6) — that would be a
  cross-aggregate invariant that withdrawing consent breaks retroactively.
- **No obfuscation** of handles in the HTML (image, JS reveal, `data-` scrambling) — it stops no
  scraper that matters and breaks screen readers and copy-paste.
- **No domain event** (no consumer; a phone number in an event is personal data in every listener,
  log line and queue row — ADR-0008's "never a secret", applied to PII).
- **No account deletion / data export.** Erasure is the GDPR-erasure design's job; this slice adds one
  table to its list (plan §Data).
- **The relay** (item 10).

## Acceptance criteria (the Definition of Done checklist)

Fixture: Ann (seller, verified) owns published listing **P**, draft **D**; Bob (verified) has no
listings and no profile row; Ann has no profile row at the start of each test unless stated.

### Value objects (Domain unit, no kernel)

- [ ] **AC-1 (phone accepted + normalised)** — `PhoneNumber::fromInput()` returns `+46701234567` for
      each of `+46701234567`, `+46 70 123 45 67`, `+46-70-123-45-67`, `0046 70 123 45 67`,
      `  +46 70 123 45 67  ` (ASCII spaces trimmed); `+1 2025550123` → `+12025550123`; `+2981234` (7 digits) and a
      15-digit number accepted.
- [ ] **AC-2 (phone refused)** — `InvalidPhoneNumber` for: `0701234567` (no country code),
      `46701234567`, `+0461234567` and `000461234567` (country code starts with 0), 6 digits, 16
      digits, `++46…`, `+46 (0)70 123`, `+46.70.123`, `+46/70`, `+46 70 abc`, `tel:+46…`, a 33-byte
      input, `"+4670\0123456"`, `"+4670\x7F123456"`, `"+4670\xC3"` (invalid UTF-8), full-width
      `＋４６７０１２３４５６７`, Arabic-Indic digits `+٤٦٧٠١٢٣٤٥٦٧`. The exception's message is a
      fixed sentence and **contains no part of the input**.
- [ ] **AC-3 (Telegram accepted)** — `TelegramHandle::fromInput()` accepts `bassmax`, `@bassmax`
      (one `@` stripped), `BassMax` (stored as `BassMax` — case kept), `bass_max_5`, a 5-char and a
      32-char name, surrounding ASCII spaces trimmed. `toString()` has no `@`.
- [ ] **AC-4 (Telegram refused)** — `InvalidTelegramHandle` for: 4 chars, 33 chars, `5bassmax`,
      `_bassmax`, `bassmax_`, `bass__max`, `@@bassmax`, `bass max`, `bass-max`, `bass.max`,
      `t.me/bassmax`, `https://t.me/bassmax`, `bassmäx`, `"bassmax\0"`, `"bass\x01max"`, `"bassma\xC3"`,
      `+46701234567`. Fixed message, no input echoed.
- [ ] **AC-5 (blank)** — for both VOs the caller maps `''` / whitespace-only to **no handle** (null);
      neither `fromInput()` is ever handed a blank string (the handler's job, AC-8).

### Aggregate (Domain unit)

- [ ] **AC-6 (L-18)** — `SellerProfile::start($ann)` shows nothing and holds nothing.
      `changeContacts(null, true, …)` throws `ContactChannelEmpty` (phone);
      `changeContacts(…, null, true)` throws it (Telegram); when **both** are wrong the phone one is
      thrown; **nothing is assigned** when it throws (check-before-assign: the prior state is intact).
- [ ] **AC-7 (store without showing)** — `changeContacts($phone, false, $tg, false)` stores both and
      shows neither; ticking later shows them without re-entering. Changing a handle keeps its
      `shown` as given in the same call (the call replaces all four values).

### Application / Feature (real DB, DAMA)

- [ ] **AC-8 (save)** — Ann, signed in, `POST /profile` with phone `+46 70 123 45 67` shown,
      Telegram `@BassMax` shown → 303 `/profile`, flash *"Profile saved."*; one
      `listing_seller_profile` row with `seller_id` = Ann's id, `phone` = `+46701234567`,
      `phone_shown` = true, `telegram` = `BassMax`, `telegram_shown` = true. A second save **updates**
      the same row (still one row). Blank fields store `NULL`.
- [ ] **AC-9 (refusals re-render)** — each of: an invalid phone, an invalid Telegram, "show" ticked on
      a blank field → **422**, the form re-rendered with the seller's input intact and the error on
      that field (texts in the failure contract); **no row written or changed**.
- [ ] **AC-10 (only your own)** — the seller id comes from the session only: a `POST /profile` from
      Bob that also carries `seller_id`/`sellerId` fields with Ann's id changes **Bob's** row only;
      Ann's row is byte-identical. Anonymous `GET`/`POST /profile` → redirect to `/login` (entry
      point), nothing written.
- [ ] **AC-11 (GET prefill, GET writes nothing)** — `GET /profile` for Ann after AC-8 shows her
      stored values and ticks; for Bob (no row) an empty form, and **`listing_seller_profile` still
      has no row for Bob** after the GET (ADR-0015: no GET changes state). Statements on the GET:
      exactly **1** against `listing_seller_profile`, none against `listing_listing` (the
      `identity_user` refresh excluded, as listing-wizard AC-8).
- [ ] **AC-12 (CSRF)** — `POST /profile` with a missing/invalid token → 422 with the form's CSRF
      error; nothing written.

### Public listing page

- [ ] **AC-13 (shown channels appear)** — Ann's phone and Telegram both shown → anonymous
      `GET /listings/P` → 200 with `href="tel:+46701234567"` and
      `href="https://t.me/BassMax"` (and `@BassMax` as text) inside `section.listing-contact`.
- [ ] **AC-14 (privacy — the amended ADR-0021 d.10)** — with Ann's phone stored and **not shown** and
      Telegram shown: the HTML contains the Telegram link and **not** the phone (neither `+46701234567`
      nor `46701234567` nor `701234567`); and, over every SQL statement of the anonymous and the signed-in-
      as-Ann GET (`QueryRecordingStatement`): **`seller_id` occurs only inside the exact predicate
      `p.seller_id = l.seller_id`** — strip that one string and no statement contains `seller_id`;
      the listing statement's select list names `phone` and `telegram` only through
      `CASE WHEN p.phone_shown THEN p.phone END` / `CASE WHEN p.telegram_shown THEN p.telegram END`.
      The existing AC-22 scan (every ≥ 4-char string of Ann's `identity_user` row, her email, her id)
      stays green **unchanged**.
- [ ] **AC-15 (consent withdrawn = gone on the next view)** — after AC-13, Ann saves with phone
      un-ticked → `GET /listings/P` no longer contains the phone; Ann clears Telegram (blank,
      un-ticked) → no Telegram either and the *"hasn't shared"* sentence appears. No statement of the
      save touches `listing_listing` (nothing copied — the recorder proves it).
- [ ] **AC-16 (no profile row)** — Bob-equivalent: a published listing whose seller has **no**
      profile row → 200 (not 404), *"The seller hasn't shared a way to contact them yet."*
- [ ] **AC-17 (statement budget unchanged)** — the public page still issues **3** statements without
      values and **≤ 5** with (listing-publish AC-24): the handles ride the existing `listing_listing`
      statement; no new statement.
- [ ] **AC-18 (404 parity unchanged)** — draft, withdrawn, unknown and malformed ids still give the
      one identical 404, with and without a profile row for the seller (the join must not turn a
      404 into a 200 or vice versa).
- [ ] **AC-19 (Search untouched)** — `SearchIsolationTest` additionally fails on
      `listing_seller_profile` under `Infrastructure/Search`; `/browse` HTML for a result by Ann
      contains neither handle.

### Cross-cutting

- [ ] **AC-20 (context isolation)** — `ListingIsolationTest` stays green: `listing_seller_profile`
      appears only under `Infrastructure/Listing` (and the migration); nothing under
      `Domain/Listing` or `Application/Listing` imports Identity. `ProfilePageTest`'s *"no email, no
      role"* test still passes against the new page.
- [ ] **AC-21 (silence)** — every refusal in AC-2/4/6/9 is a 422, not logged at `error`;
      `RecordingSentryTransport` stays empty; no log record of the request contains the submitted
      phone or handle.
- [ ] **AC-22 (overlay + intended action unchanged)** — the layout's "Profile" link is still the
      ADR-0015 overlay trigger; `IntendedActionRedirectTest` green with `/profile` as target.
- [ ] **AC-23 (tests bite)** — each mutation fails a named test (recorded in the commit message):
      - (a) drop L-18 in `changeContacts()` → AC-6 / AC-9
      - (b) assign before checking L-18 → AC-6 (prior state intact)
      - (c) select `p.phone` raw (no `CASE`) in `findPublished()` → AC-14
      - (d) gate Telegram on `phone_shown` (swapped flags) → AC-14
      - (e) select `l.seller_id` or `p.seller_id` in the public read → AC-14
      - (f) `INNER JOIN` instead of `LEFT JOIN` → AC-16
      - (g) a second statement for the handles → AC-17
      - (h) `PhoneNumber` with `/u` + `\d` (Unicode digits) → AC-2
      - (i) `PhoneNumber` accepting a number without `+`/`00` → AC-2
      - (j) `TelegramHandle` allowing a trailing `_` or a leading digit → AC-4
      - (k) `ltrim($raw, '@')` (strips every `@`) → AC-4 (`@@bassmax`)
      - (l) `trim()` with PHP's default character list (eats `\0`) in either VO → AC-2 / AC-4
      - (m) seller id taken from the request body → AC-10
      - (n) `GET /profile` creates the row → AC-11
      - (o) blank keeps the old handle instead of clearing → AC-8 / AC-15
      - (p) exception message interpolates the input → AC-2 / AC-4
      - (q) `PostgresSearch` joins `listing_seller_profile` → AC-19
- [ ] **AC-24** — `make check` green, `make test` passes **twice in a row**, Deptrac 0 violations with
      `--fail-on-uncovered`, `make migration.make` empty after T7, CI-mode run
      (`php -d zend.assertions=-1 vendor/bin/phpunit`) green.

---

## Failure contract

| Condition | Expected behaviour | Kind |
|---|---|---|
| Invalid phone | `InvalidPhoneNumber` → 422, on `phone`: *"Enter the number with its country code, using digits, spaces or hyphens — e.g. +46 70 123 45 67."* Nothing written. | user error |
| Invalid Telegram username | `InvalidTelegramHandle` → 422, on `telegram`: *"Enter a Telegram username: 5–32 letters, digits or underscores, starting with a letter — e.g. @bassmax."* | user error |
| "Show" ticked on a blank field | `ContactChannelEmpty` → 422, on that field: *"Enter a phone number to show it."* / *"Enter a Telegram username to show it."* | user error |
| Two errors at once | The handler parses phone, then Telegram, then L-18; the **first** refusal is reported (one per round trip — a two-field form, accepted). | by design |
| Missing/invalid CSRF token | 422, the form's CSRF error; nothing written. | tampering |
| Anonymous `GET`/`POST /profile` | Firewall entry point → `/login` (target path stashed, ADR-0015). | authz |
| A request naming another seller | Impossible: the id comes from the session; extra body fields are ignored (AC-10). | authz |
| Two tabs save different values | Last commit wins; each save replaces all four values. | concurrency |
| Two *first* saves at once (double-click before any row exists) | One INSERT wins; the other hits the primary key (23505). The controller catches `UniqueConstraintViolationException` from the handler and re-renders the form **409** with the submitted input and the root error *"Your profile was just saved in another window. Check it and save again."* Never a 500. | concurrency |
| Seller un-ticks or clears a channel | Every published listing stops showing it on the next view; nothing else changes. | by design |
| Seller has no profile row | Listing page 200 with the *"hasn't shared"* sentence. | by design |
| Seller account later deleted (future) | The profile row is orphaned (no FK, ADR-0009); the erasure design deletes it (plan §Data). | deferred |
| Deploy window: code before migration | `/profile` and **every** public listing page 500 until `migrate` creates the table (seconds) — the public read now joins it. Logged at `error` → Sentry. Accepted, as previous Listing slices; run the migration first if the deploy order allows. | deploy |
| Postgres down | The usual 500. | dependency |

---

## Open questions for the owner

Each has a recommended default; the plan is written to the default.

- **Q1 — Who sees the handles: anyone, or signed-in visitors only?**
  **Recommend: anyone (anonymous).** The PRD's buyer taps Telegram on his phone; a sign-in wall
  before a phone number costs the marketplace its core loop, and the seller opted in to *public*
  display with a help text that says so. Scraping exposure is real but bounded: listing ids are
  UUIDv7 (not enumerable), the way to find them is `/browse` (30/min per IP), and the relay (item 10)
  is the signed-in, private channel for sellers who don't want this. Signed-in-only would add an
  auth branch to the one public route whose rule is "no auth branch" (ADR-0021 d.10).
- **Q2 — A separate "show" tick per channel, or "a filled-in channel is shown"?**
  **Recommend: the tick** (roadmap: "opted in per channel"), **off by default** — explicit consent,
  and a seller can pause a channel without retyping it. Cost: one rule (L-18) and one possible
  "I typed my number and forgot to tick" — the page states each channel's status after saving.
- **Q3 — A one-line "not verified by muzbar" note under the handles?**
  **Recommend: yes.** Anyone can type anyone's number; one sentence is the honest price of not
  verifying.
- **Q4 — Phone format: E.164 with a mandatory country code, no libphonenumber?**
  **Recommend: yes.** Sellers are in SE/UA/EU; a national `070…` is ambiguous across them. A format
  check is enough because the buyer, not muzbar, dials it. Known ceiling: a `+46 070…` (trunk 0
  kept) passes and is wrong; add libphonenumber when real data shows it matters.
- **Q5 — Accept a pasted `t.me/…` URL or 4-character collectible usernames?**
  **Recommend: no to both.** Refuse with a message showing the expected form; 5–32 is Telegram's
  ordinary username rule. Either is a small, later widening of `TelegramHandle` alone.
- **Q6 — May a listing be published when its seller shows no channel?**
  **Recommend: yes.** Making it a publish rule is a cross-aggregate invariant that un-ticking a box
  would break on every published listing at once (the `required`-is-never-retroactive argument).
  The relay (item 10) gives every listing a channel.
- **Q7 — `/profile` belongs to Listing now: keep the URL and route name, move the controller?**
  **Recommend: yes** — `/profile`, `app_profile`, the `access_control` line and the layout's overlay
  link stay; `ProfileController` moves from `Infrastructure/Identity` to `Infrastructure/Listing`
  and the template to `listing/profile.html.twig`. ADR-0015 amendment.
