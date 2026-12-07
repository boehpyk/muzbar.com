# ADR-0015: Intended-action redirect — one carrier, one writer, one validator; the login overlay is `/login` in a native dialog

- **Status:** Accepted
- **Date:** 2026-11-14
- **Established by** the `identity-login-overlay` slice ([spec](../specs/identity-login-overlay/feature-spec.md)).
- **Refines** [ADR-0005](./0005-auth-oauth2-google-plus-api-keys.md) — see its second 2026-11-14 amendment.

## Context

ADR-0005 promised that "any action-oriented task triggers the login/register overlay" and that "the
intended action is preserved across login/registration and OAuth round-trips". The roadmap named a
Symfony UX **Live Component** for the overlay. Implementing it surfaced four forces:

- **"Where was this visitor going?" is not a business fact.** It is navigation state of one browser
  session: no aggregate owns it, no invariant constrains it, nothing persists it. A Domain value
  object for it would be HTTP wearing a DDD costume.
- **Symfony already has a carrier.** The firewall's session target path (`_security.main.target_path`,
  `TargetPathTrait`) is written by the entry point on an anonymous `GET` of a protected route and read
  by `form_login`'s success handler and by our `GoogleAuthenticator`. It survives a failed password,
  the Google round trip (same session as `state`/PKCE), session-id migration on login, and the
  registration + verification trip in the same browser.
- **An open redirect is a trust-boundary bug.** Browsers strip TAB/CR/LF from URLs and treat `\` as
  `/`, so `/\t/evil.example` *becomes* `//evil.example` — a regex that checks "starts with `/`" is not
  a defence. And `GoogleAuthenticator` put the raw session value into a relative `Location`, bypassing
  the `HttpUtils` absolutisation that `form_login` gets for free.
- **Login cannot be a LiveAction without leaving `form_login`.** The firewall intercepts `POST /login`
  before any controller runs. The only alternative, `Security::login()`, is *programmatic* login: it
  skips password verification, `login_throttling` (a `CheckPassportEvent` listener) and the CSRF badge.

## Decision

1. **One carrier:** Symfony's session target path. No hidden form field, no query param on
   `/connect/google`, no second session key.
2. **One writer added:** `GET /login?_target_path=<path>`. Nothing else in this codebase writes the
   target path (the firewall entry point is Symfony's, and writes absolute same-host URLs). **A new
   writer must go through the validator.**
3. **One validator, at the writer:** `Infrastructure/Identity/Http/IntendedActionPath::fromUntrusted()`
   — a same-origin path of 1–2048 bytes, starting with exactly one `/`, no backslash, whitespace or
   control byte, and whose repeatedly percent-decoded, browser-normalised form does not start with
   `//`. Invalid values are ignored silently: never logged, never echoed. It is Infrastructure, not
   Domain — boundary validation with no business vocabulary.
4. **Defence in depth at the readers:** every reader redirects through
   `HttpUtils::createRedirectResponse()`. `form_login` already did; `GoogleAuthenticator` now does too.
   A raw `new RedirectResponse($target)` on a session value is an open redirect.
5. **The overlay is `/login`'s auth panel in a native `<dialog>`**, opened by ~40 lines of plain JS in
   `assets/app.js` with no library: fetch the trigger's `href`, lift `[data-auth-panel]` out with
   `DOMParser`, `showModal()`. Its forms do ordinary full-page submits through the same firewall. The
   no-JS path is the same URL. A trigger is any `a[data-auth-overlay]` whose `href` is
   `/login?_target_path=<intended action>`.
6. **The unverified registrant:** the target survives registration in the session and is honoured at
   the **first successful sign-in in that browser**. No auto-login after registering (I-5) and none on
   clicking the verification link. No navigation value in any mail.

## Alternatives

- **A Live Component overlay (the roadmap's wording):** rejected. With login out of reach (see
  Context), all that is left for it is opening and closing a box — a server round trip to do what
  `<dialog>` does natively. **Rule of thumb: a Live Component is for server-side state that changes as
  the user edits (the Phase 2 listing wizard); authentication is a firewall concern and goes through
  the firewall.**
- **Turbo Frame:** would keep a failed password inside the dialog, at the price of Turbo Drive going
  site-wide and the Google link needing `data-turbo="false"`. Not worth it for the first version.
- **Three carriers** (hidden `_target_path` in every form + a param on `/connect/google`): three
  validators, and `form_login`'s failure redirect drops the field, so the first typo loses the intent.
- **A signed/HMAC'd target token:** protects the integrity of a value we can simply validate.
- **Re-validating at the readers with `IntendedActionPath`:** wrong — the entry point legitimately
  writes absolute same-host URLs, which a relative-only validator rejects. `HttpUtils` is the right
  reader-side check.
- **Auto-login on clicking the verification link:** ADR-0009 makes that link replay-absorbing, so it
  would become a reusable login token sitting in a mailbox.
- **The target in the verification mail:** a navigation value crossing devices inside a security mail,
  with attacker-influenceable text. Cross-device verifiers land on `/account`.

## Consequences

- **Easy:** a future action link ("Sell Gear") becomes an overlay trigger by copying the "Profile"
  link's shape; a future protected route gets the redirect for free from the entry point. No Domain or
  Application code, no dependency, no new session key.
- **Hard / watched:** Symfony's own `_target_path` **POST** parameter is a second door we cannot remove
  without misconfiguring `form_login`; it is safe only because `HttpUtils` absolutises and host-checks,
  and a test proves it. A failed password in the overlay leaves the dialog for the full `/login` page.
  The background fetch consumes flash messages on the fetched page. The target lives only as long as
  the session — PHP's default 1440 s idle lifetime, not overridden — so a slow registrant lands on
  `/account`.
- **Accepted risk — "same origin" is not "harmless":** any site can send a victim to
  `/login?_target_path=<any same-origin path>` as a top-level navigation (SameSite=Lax cookies ride
  along), and after signing in the victim lands where the attacker chose. Nothing is exploitable today
  — the only state-changing GETs (`/verify-email/{token}`, `/reset-password/{token}`) act on the
  token's owner, not the signed-in user. It makes one rule permanent: **no GET route may change state
  on behalf of the signed-in user.** (Recorded at `/verify`.)

## Amendment, 2026-11-28 — `/profile` stops being a placeholder and moves to Listing

Recorded by the `seller-contact-handles` slice ([ADR-0029](./0029-seller-contact-handles-a-seller-profile-in-listing-derived-on-the-public-read.md), decision 5). `/profile` is now the seller's
contact form (`Infrastructure/Listing/Http/Controller/ProfileController`). Path, route name
`app_profile`, `#[IsGranted('ROLE_USER')]`, the anchored `access_control` line and the layout's
overlay link are unchanged, so this ADR's tests are untouched. **The accepted-risk rule binds it:**
`GET /profile` writes nothing — a seller with no row gets an empty form and still has no row.

## Amendment, 2026-12-01 — two more protected routes; an overlay trigger outside the article

Recorded by the `seller-contact-relay` slice ([ADR-0030](./0030-seller-contact-relay-an-enquiry-in-listing-relayed-through-a-port-that-delivers.md)).

`/listings/{id}/contact` and `/enquiries/{id}` (incl. `POST /enquiries/{id}/report`) carry
`#[IsGranted('ROLE_USER')]` **and** anchored `access_control` lines (`^/listings/[^/]+/contact$`,
`^/enquiries(/|$)`). Both GETs write nothing (the accepted-risk rule); the report route is POST-only.
The public listing page's "Message the seller" link is an overlay trigger (the layout's
`is_granted` branch, copied) placed in `aside.listing-relay` **after** `article.listing`, so the
article stays byte-identical for every viewer.

## Amendment, 2026-12-03 — `/alerts` protected; an overlay trigger whose target is a search

Recorded by the `search-alert-subscribe` slice ([ADR-0033](./0033-search-alerts-a-notification-context-criteria-as-surviving-browse-parameters-dormant-not-pruned.md), decisions 5 and 13).

`/alerts` and `/alerts/{id}/cancel` carry `#[IsGranted('ROLE_USER')]` **and** an anchored
`^/alerts(/|$)` line. The 0-result slot on `/browse` is the first overlay trigger whose
`_target_path` is a `/browse` URL **with a query** (`path('app_browse', search)`) — accepted by
`IntendedActionPath` as it is, so no new writer. After sign-in the member returns to the search and
subscribes with a POST: **the accepted-risk rule binds it** — no GET subscribes.

## Amendment, 2026-12-07 — `/my-places` protected; "Add Studio" is an overlay trigger

Recorded by the `directory-provider-profile` slice ([ADR-0036](./0036-directory-context-service-provider-copied-lifecycle-geopoint-two-doubles-tick-guarded-by-version.md), decisions 11 and 12).

`/my-places` and everything under it (`/my-places/new`, `/my-places/{id}/edit`,
`/my-places/{id}/withdraw`) carry `#[IsGranted('ROLE_USER')]` **and** an anchored
`^/my-places(/|$)` line; `/places/{id}` stays public. The layout gains **"Add Studio"** after
"Sell Gear" — the Profile link's shape: for a guest `path('app_login', {_target_path:
path('app_place_new')})` with `data-auth-overlay`, signed in a plain link. **The accepted-risk rule
binds it:** `GET /my-places/new` and the edit GET write nothing. Someone else's place on an owner
route is a 404, never `AccessDenied` — which would run the entry point and overwrite the stashed
target path.
