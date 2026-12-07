# ADR-0029: Seller contact handles — a `SellerProfile` in `Listing`, derived on the public read

- **Status:** Accepted
- **Date:** 2026-11-28
- **Established by** the `seller-contact-handles` slice ([spec](../specs/seller-contact-handles/feature-spec.md)
  Q1–Q7; [plan](../specs/seller-contact-handles/technical-plan.md) D1–D9; owner accepted the
  recommendations, 2026-11-28) — Phase 2 item 8.
- **Amends** ADR-0007, ADR-0009, ADR-0015, ADR-0019 and ADR-0021 — see the dated 2026-11-28
  amendments at the foot of each.

## Context

The public listing page (`/listings/{id}`, ADR-0021 d.10) shows no seller data and no way to reach
the seller. PRD §6 asks for "the seller's explicitly preferred external channels (e.g. phone, or
Telegram handles)"; Constitution §8 forbids exposing the email. Three forces:

- **Who owns a phone number shown on an advert?** Identity's `User` is *who you are and how you sign
  in* (I-1…I-29, roles, OAuth). "How a buyer reaches the seller of this advert" is marketplace
  language, and Listing already calls that person the **seller** (ADR-0019 d.2).
- **The public read's privacy rule** (ADR-0021 d.10, listing-publish AC-22) is the strongest test in
  the repository: the page never selects `seller_id` and PHP never holds it. Showing *anything* about
  the seller must change it — the question is by how much.
- **Consent changes.** A seller who stops wanting calls must stop getting them on every listing at
  once, without a sweep that could be late or fail.

## Decision

1. **The handles live on a new aggregate, `SellerProfile`, in `Listing`** (D1) — one person, two
   models: `User` for sign-in, `SellerProfile` for how buyers reach the seller. They share only the id.
   Today the profile holds exactly two channels, phone and Telegram.
2. **Its identity is the `SellerId`; there is no `nextIdentity()`** (D2). The PK `seller_id` *is* L-20
   ("one profile per seller"). No FK (ADR-0009). First aggregate whose id another context mints —
   ADR-0007 amendment.
3. **Per-channel consent is stored; display is derived in SQL on every read** (D3, Q2). Columns
   `phone`, `phone_shown`, `telegram`, `telegram_shown`. **L-18** (a channel can be shown only if it
   holds a handle) is the aggregate's, checked before any assignment. **L-19** (a handle appears on
   the seller's published listings while shown) is one `CASE WHEN p.<channel>_shown THEN p.<channel>
   END` per channel in `DbalSellerDrafts::findPublished()` — never a PHP `if` on a raw value. Nothing
   is copied onto `listing_listing`, so withdrawing consent is one row update and needs no job.
4. **The public read joins on `seller_id`, once, and still never selects it** (D4) —
   `LEFT JOIN listing_seller_profile p ON p.seller_id = l.seller_id` (LEFT: a seller with no row
   still has a page). Same statement count. The privacy test widens by **exactly that predicate**.
5. **`/profile` moves to `Infrastructure/Listing`** (D5, Q7): same path, route name and
   `access_control` line; it stops being ADR-0015's placeholder.
6. **Profile writes run outside `holdSteady()`** (D6). The tree lock protects L-2 (a listing on a
   leaf); a profile reads no Catalog fact. ADR-0019 d.5 is reworded per aggregate.
7. **No domain event** (D7): no consumer, and the payload would be personal data in every listener,
   log line and queue row (ADR-0008's "never a secret", applied to PII).
8. **Parsing is a closed ASCII whitelist without `/u`; trim is `trim($raw, ' ')`** (D8). Phone is
   E.164 (`+` or `00`, then 7–15 digits, first 1–9; spaces/hyphens allowed on input, stored as
   `+digits`) — no libphonenumber (Q4). Telegram is 5–32 of `[A-Za-z0-9_]`, starting with a letter, no
   trailing `_`, no `__`; one leading `@` stripped; case kept (Q5: no `t.me` URLs, no 4-char names).
   NUL, control bytes, invalid UTF-8 and non-ASCII digits fail the same regex. Refusals echo no input.
9. **A first-save race is a 409, not a 500** (D9): the controller catches
   `UniqueConstraintViolationException` and re-renders without touching the (closed) EntityManager.
   Upgrade to `INSERT … ON CONFLICT` if it ever matters. Later saves are last-writer-wins.

Owner answers recorded: handles visible to anyone, signed in or not (Q1); a "not verified by muzbar"
note under them (Q3); a listing may be published with no shown channel (Q6 — a publish rule would
be a cross-aggregate invariant every un-tick breaks retroactively).

## Alternatives

- **Fields on `User` (Identity).** No new aggregate, but the god-user: marketplace fields on the auth
  aggregate, a sixth crossing into `identity_user` from the public page, `seller_id` in PHP to look it
  up, and listing-publish AC-22's whole-row scan would have to exempt two auth-table columns.
  Directory (Phase 3) will want a different contact model for a studio. Rejected.
- **A new `Seller` bounded context.** Purest, but a context with one aggregate and one rule (L-18),
  and a change to Constitution §4 for two columns. Revisit when the profile grows a name, bio and its
  own public page.
- **A surrogate UUID + unique `seller_id`.** A column with no reader. Rejected (decision 2).
- **Copy shown handles onto each listing at publish.** Consent withdrawal would need a sweep, and
  could be late. Rejected (decision 3).
- **Signed-in-only display (Q1).** Costs the core buyer loop and adds an auth branch to the one public
  route whose rule is "no auth branch". Rejected; the relay (item 10) is the private channel.

## Consequences

- **Easy:** a new channel is a VO, a column pair and one `CASE`. Consent changes are instant.
  `identity_user` still holds nothing public; AC-22's account-row scan is unchanged.
- **Hard / to watch:**
  - `seller_id` now appears in the public read's SQL — in one predicate. A second occurrence (a
    select, a `WHERE`) is a privacy regression; `PublicListingTest` strips exactly that string.
  - Every public listing page now depends on `listing_seller_profile`: migrate before or with the
    code, or the page 500s in the deploy window.
  - Handles are plain HTML for anyone (scraping bounded by non-enumerable ids and the `/browse`
    limiter; no obfuscation, on purpose). They are unverified (the Q3 note).
  - The row is personal data: the GDPR-erasure design deletes it with the account (ADR-0009's list).
    The known residual is the prod `fingers_crossed` flush writing `doctrine` SQL parameters to the
    box's container log on a request that ends in an `error` (the existing email footgun).

## Amendment, 2026-12-07 — the shape is copied into Directory, and guarded there by a version

Recorded by the `directory-provider-profile` slice ([ADR-0036](./0036-directory-context-service-provider-copied-lifecycle-geopoint-two-doubles-tick-guarded-by-version.md), decisions 6 and 10).

1. **The same tick, copied into a business context.** Directory's `ServiceProvider` holds phone,
   Telegram and website, each with a `*_shown` tick: shown ⇒ a handle (D-8, L-18's twin), display
   decided by one `CASE WHEN *_shown` per channel in the public read (L-19's twin). `PhoneNumber`
   and `TelegramHandle` are **copies**, not imports (ADR-0019 d.2), with no mirror test — the two
   contexts own their rules and may diverge. `SellerProfile`'s docblock names the twin.
2. **Same two-column hazard, different guard.** `SellerProfile`'s fix for two tabs (found by its
   `/verify`, recorded in CLAUDE.md) is a full-row `UPDATE` of the profile's four columns. Directory cannot copy it: its row also holds `status` and
   `published_at`, so a full-row write of a revise loaded before a concurrent withdraw would silently
   republish. Directory uses Doctrine's optimistic `version` instead (D-13): the overtaken save fails
   with a 409 and writes nothing. `SellerProfile` keeps its full-row `UPDATE` — it has no status
   to clobber, and two different answers are the point.
