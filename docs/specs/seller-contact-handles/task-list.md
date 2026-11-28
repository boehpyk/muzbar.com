# Task List: seller-contact-handles

> Ordered, small tasks in DDD canonical order. Each should be reviewable in < 5 minutes and is one
> commit on `feature/seller-contact-handles`. Run `make check` before each commit. Check off as you go.

**Status:** Approved 2026-11-28 — Q1–Q7 as recommended.

**Rules for the whole slice:**
- Nothing under `Domain/Listing` or `Application/Listing` imports Identity. **No `User` change.**
- **The public read never selects `seller_id`**; it appears once, in `p.seller_id = l.seller_id`.
  The opt-in is decided in SQL (`CASE WHEN …_shown`), never by PHP on a raw handle.
- Handles are **never copied** onto `listing_listing`. No GET writes.
- The seller id comes from the session only. No VO, exception or log line echoes a handle.
- Profile writes are **not** inside `holdSteady()` (plan D6) — say so at the call site.

## Decisions & prerequisites
- [x] **T0:** `/adr` → **ADR-0029** (plan D1–D9, alternatives, consequences) + dated amendments to
      ADR-0007 (D2), ADR-0009 (erasure list), ADR-0015 (D5), ADR-0019 (D6), ADR-0021 (D4). No code.

## Domain — `Listing`
- [x] **T1:** `PhoneNumber`, `TelegramHandle` + `InvalidPhoneNumber`, `InvalidTelegramHandle` (fixed
      messages). Settle plan Risk 1 (Telegram's `_`/`__` rules) by trying it.
- [x] **T2:** `SellerProfile` (`start()`, `changeContacts()` with L-18 before assignment, readers) +
      `ContactChannelEmpty`; docblock with L-18…L-20.
- [x] **T3:** Port `SellerProfileRepository` (`find`, `save`).

## Application
- [x] **T4:** `ChangeSellerContacts` (no defaults) + `ChangeSellerContactsHandler` (blank → null,
      phone → Telegram → L-18; outside `holdSteady()` with the D6 comment).

## Infrastructure
- [x] **T5:** DBAL types `PhoneNumberType`, `TelegramHandleType` + `doctrine.yaml` registration.
- [x] **T6:** `SellerProfile.orm.xml` + `DoctrineSellerProfileRepository` + `services.yaml` alias.
- [x] **T7:** `make migration.make` → `listing_seller_profile`; migrate dev + test; prove a second
      `make migration.make` is empty. (Same commit as T6 if the suite needs the table.)
- [ ] **T8:** `DbalSellerDrafts::findPublished()` → plan D4's statement (`LEFT JOIN`, two `CASE`
      columns, `PublicRow` widened, docblock rewritten) + `contactsOf()`.
- [ ] **T9:** Move `ProfileController` to `Infrastructure/Listing/Http/Controller/`; GET prefill,
      POST → handler, exception → field mapping, 409 on the PK race (`ponytail:` comment);
      `listing/profile.html.twig`; delete `identity/profile.html.twig`.
- [ ] **T10:** `listing/show.html.twig` "Contact the seller" section (`tel:`, `https://t.me/`,
      `rel="nofollow noopener"`, the empty sentence, the Q3 note) + `.listing-contact` styles.

## Tests (qa)
- [ ] **T11:** Domain unit — `PhoneNumberTest`, `TelegramHandleTest`, `SellerProfileTest`
      (AC-1…AC-7).
- [ ] **T12:** `SellerProfilePageTest` (from `Identity/ProfilePageTest`) — AC-8…AC-12, AC-21, the
      409 race.
- [ ] **T13:** `PublicListingTest` — AC-13…AC-18; rewrite the `seller_id` assertion to strip exactly
      `p.seller_id = l.seller_id` (AC-14); leave the account-row scan alone.
- [ ] **T14:** `SearchIsolationTest` + `listing_seller_profile` (AC-19); confirm
      `ListingIsolationTest`, `IntendedActionRedirectTest`, `LoginOverlayMarkupTest` green
      (AC-20, AC-22).
- [ ] **T15:** Mutations (a)–(q) from AC-23, each run and recorded in the commit message.

## Docs
- [ ] **T16:** `CLAUDE.md` status entry + a short footgun block (*the public read joins on
      `seller_id` once and never selects it; handles derived, never copied; `trim(' ')` not `trim()`;
      a new channel = VO + column pair + one `CASE`*); `docs/roadmap.md` item 8 ticked with a
      one-line summary; `FORboehpyk.md` chapter ("one person, two models"; the predicate that
      widened a privacy test by exactly one string).

## Verify
- [ ] **T17:** `/verify` → reviewer PASS, AC-1…AC-24 checked, `make test` twice, CI-mode run green.
