# Task List: seller-contact-relay

> Ordered, small tasks in DDD canonical order. Each should be reviewable in < 5 minutes and is one
> commit on `feature/seller-contact-relay`. Run `make check` before each commit. Check off as you go.

**Status:** Approved 2026-12-01 — Q1–Q11 as recommended (Q1 = B), anti-spam additions included.

**Rules for the whole slice:**
- **The message text is never stored, logged, or put in an event** — command → `Relay` → mail body.
- **Addresses exist only inside `RelayForListing`.** Nothing under `Domain/Listing` or
  `Application/Listing` imports Identity or holds an email string. The spam-reports command prints ids
  only.
- The enquiry mail has **no `Reply-To`**; the answer mail's `Reply-To` is **the seller** (L-25).
- Send: **save, then relay**. Answer: **relay, then save**. Each call site names the other (D6).
- Enquiry text through **`MessageText::firstMessage()`** (L-26, no links); answer text through
  **`fromString()`** — the exemption is deliberate (D14), say so at both call sites.
- A report is a fact: no mail, no event, no automatic consequence (D15).
- No GET writes. Sender/seller id from the session only. No route `requirements`.
- `trim($raw, " \t\n\r")`, never bare `trim()`; regex `/u`, compared with `0 !==`.
- Limiters keyed by ids, consumed only after the published check and a valid form, in the order
  hourly → daily → listing (D7, D13).

## Decisions & prerequisites
- [x] **T0:** `/adr` → **ADR-0030** (plan D1–D16, alternatives A/B/C, the one-round ceiling, D14's
      link-rule ceiling and the answer's exemption, D15 "a report is a fact, not a verdict") + dated
      amendments to ADR-0009, ADR-0010, ADR-0015, ADR-0019 (plan Risk 7). No code.

## Domain — `Listing`
- [x] **T1:** `MessageText::fromString()` + `InvalidMessageText` (D9).
- [x] **T2:** `MessageText::firstMessage()` — the probe, the three link rules, `LINK_TLDS` with its
      `ponytail:` ceiling comment, `InvalidMessageText::containsLink()` (D14, L-26).
- [x] **T3:** `EnquiryId`, `BuyerId` (`UuidIdShape`) + `InvalidEnquiryId`, `InvalidBuyerId`.
- [x] **T4:** `Enquiry` aggregate (`open()` `@internal`, `answer()` with L-23 → L-24 before assign,
      readers) + `EnquiryAlreadyAnswered`, `EnquiryNotFound`, `NotTheSeller::cannotAnswer()`; docblock
      L-21…L-28.
- [x] **T5:** `Enquiry::report()` (L-27, L-28 no-op) + `NotTheSeller::cannotReport()`, `reportedAt()`.
- [x] **T6:** `Listing::enquire()` (L-21 → L-22, by-value id comparison with its comment) +
      `ListingNotPublished::cannotEnquire()`, `CannotEnquireAboutOwnListing`.
- [x] **T7:** Ports `EnquiryRepository` (`nextIdentity`, `get`, `save`) and `Relay` (D4, L-25 in its
      docblock).

## Application
- [x] **T8:** `SendEnquiry` + `SendEnquiryHandler` (`firstMessage()` first; save → relay; D6 + D10 +
      D14 comments).
- [x] **T9:** `AnswerEnquiry` + `AnswerEnquiryHandler` (`fromString()` with the D14 exemption comment;
      relay → save; D6 comment + `ponytail:`).
- [x] **T10:** `ReportEnquiry` + `ReportEnquiryHandler` (get → report → save).

## Infrastructure
- [x] **T11:** DBAL types `EnquiryIdType`, `BuyerIdType` + `doctrine.yaml`; `Enquiry.orm.xml`
      (incl. nullable `reported_at`); `DoctrineEnquiryRepository`; `services.yaml` alias;
      `make migration.make` → `listing_enquiry` with all seven columns; migrate dev + test; second
      `make migration.make` empty.
- [x] **T12:** `RelayForListing` in `Infrastructure/Identity/Integration/` + the four mail templates;
      `services.yaml` alias `Relay` → it (no port without its adapter).
- [ ] **T13:** `rate_limiter.yaml` — `seller_contact_sender`, `seller_contact_sender_daily`,
      `seller_contact_listing` (house-style comment); `ClearsRateLimiters` docblock inventory.
- [ ] **T14:** `DbalSellerDrafts::enquiryFor()` (incl. `reportedAt`).
- [ ] **T15:** `EnquiryController` — contact GET/POST (published check → `firstMessage()` → hourly →
      daily → listing → handler; 404/422/429) + `listing/contact.html.twig`; two anchored
      `access_control` lines.
- [ ] **T16:** `EnquiryController` — enquiry GET/POST (404/409/422) + `listing/enquiry.html.twig`.
- [ ] **T17:** `EnquiryController` — `POST /enquiries/{id}/report` (CSRF, 404/422, 303 + flash) +
      the button / *"You reported…"* line on the enquiry page.
- [ ] **T18:** `SpamReportsCommand` (`muzbar:listing:spam-reports`, `--limit`, D16 statement,
      `ponytail:` index note).
- [ ] **T19:** `listing/show.html.twig` `aside.listing-relay` after the article (D8) + minimal styles.

## Tests (qa)
- [ ] **T20:** Domain unit — `MessageTextTest` (AC-1/2, AC-23, the `trim(` scan), `EnquiryTest`
      (AC-5, AC-25), `ListingEnquireTest` (AC-3/4); `UuidIdShapeTest` ring.
- [ ] **T21:** `SellerContactTest` — AC-6…AC-15, AC-22, AC-24 (send half).
- [ ] **T22:** `EnquiryAnswerTest` — AC-16…AC-21, AC-24 (answer half); throwing `Relay` double.
- [ ] **T23:** `EnquiryReportTest` — AC-26; `SpamReportsCommandTest` — AC-27.
- [ ] **T24:** `RelayPrivacyTest` — AC-28, AC-29; `PublicListingTest` + `IntendedActionRedirectTest`
      for AC-12; `ListingIsolationTest`/`SearchIsolationTest` for AC-30.
- [ ] **T25:** Mutations (a)–(ag) from AC-31, each run and recorded in the commit message.

## Docs
- [ ] **T26:** `CLAUDE.md` status entry + a footgun block (*text never stored/logged/evented; addresses
      only in `RelayForListing`; enquiry mail no `Reply-To`, answer mail `Reply-To` seller; the two
      save orders; three limiters keyed by id after validation; `firstMessage()` vs `fromString()` —
      never "align" them; `LINK_TLDS` leaves English-word TLDs out on purpose; a report triggers
      nothing — suspension is an Identity slice; the link lives outside `article.listing`*) + the
      `muzbar:listing:spam-reports` line under *Commands*; `docs/roadmap.md` item 10 ticked with a
      one-line summary (and a deferred "member suspension (Identity)" note);
      `FORboehpyk.md` chapter ("a port names a need, not data"; "the mail is the use case"; two save
      orders in one slice; one text type, two doors; a report is a fact, not a verdict; not storing as
      a privacy feature).

## Verify
- [ ] **T27:** `/verify` → reviewer PASS, AC-1…AC-32 checked, `make test` twice, CI-mode run green,
      `messenger-worker` running.
