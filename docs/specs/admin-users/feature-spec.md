# Feature Spec: admin-users

> The *what & why*. Disposable. Must not contradict the [Constitution](../../constitution.md) or an
> accepted ADR — this slice **amends ADR-0005** (ADR-0043) and says so.

- **Feature:** admin-users — browse, search, view, create and act on member accounts under `/admin/users`
- **Bounded context(s):** `Identity` (`User`). No other context is read: links to the moderation lists
  are URLs, not queries.
- **Related PRD items:** PRD §2 persona *Admin*; owner scope addition 2026-12-21 ("users with full CRUD")
- **Status:** Draft
- **Date:** 2026-12-21
- **Slice order:** 2 of 3 — after [admin-moderation](../archive/admin-moderation/feature-spec.md) (whose
  `?owner=` / `?seller=` filters it links to), before [identity-erasure](../identity-erasure/feature-spec.md)
  (the **D** of CRUD, its own slice — see admin-moderation's *Why three slices*).

## Ubiquitous language (this slice)

| Term | Means | Not to be confused with |
|---|---|---|
| **Account** | An Identity `User`: email, optional password, linked Google identities, roles, verification. | *Seller*, *owner*, *subscriber* — the same person's id in other contexts, never the account. |
| **Admin-created account** | An account the admin made with an email only: no password, unverified, unusable until the person proves the mailbox (I-30). | *Registered* — the person did it themselves (with a password) or through Google. |
| **Password link** | The existing password-reset mail, sent at the admin's request. A successful reset also verifies the email (ADR-0011). | An *invitation* — not built (Q2). |

## User story

As the **admin**, I want to find any account by email, see its state and what it owns, create an
account for someone (a shop I onboard by hand), and help a stuck member (confirm their email, send them
a password link), so that I can support members without shell access for routine work.

## In scope

- `GET /admin/users?q=&page=` — accounts, newest first, 20 per page; `q` = case-insensitive substring of
  the email. Columns: email, verified, password set, Google linked, roles, registered at.
- `GET /admin/users/{id}` — the account; links "Listings" → `/admin/listings?seller=<id>`, "Places" →
  `/admin/places?owner=<id>`; roles read-only with the console line to change them.
- `GET|POST /admin/users/new` — email only; creates an admin-created account; the person gets the
  ordinary verification mail.
- `POST /admin/users/{id}/verify-email` — the break-glass `VerifyUserEmail`, from the web.
- `POST /admin/users/{id}/send-password-link` — the existing `RequestPasswordReset`.
- admin-moderation's owner/seller id cells become links to `/admin/users/{id}`.
- Menu: **Members → Users**.

## Non-goals (explicit — hold the line)

- **No role changes on the web** — `ROLE_ADMIN` stays console-only (ADR-0005 amendment 2026-11-14
  stands; Q1). Roles are shown, not edited.
- **No email change** (re-verification, OAuth-by-`sub`, outstanding challenges — its own slice; Q3).
- **No password field** anywhere in admin — an admin never knows a member's password.
- **No delete** — `identity-erasure`.
- No suspend/ban (a future Identity slice; PRD "user ban capabilities"), no impersonation, no
  login history, no counts of a member's listings/places (Identity reads no other context's table).
- No dedicated invitation mail (Q2).

## Acceptance criteria

- [ ] AC-1: All five routes under `/admin/users`, both locks (as admin-moderation AC-1).
- [ ] AC-2: List: every account, `id DESC`, 20 per page, **1 statement** (`COUNT(*) OVER ()`), user
  refresh excluded. `q` matches `email ILIKE '%' || escaped(q) || '%'` with `%`, `_` and `\` escaped:
  `q=%` matches only emails containing `%` (i.e. none), not every row. `q` blank, non-string or > 254
  chars is dropped. `page` 1…10 000 else 1.
- [ ] AC-3: Show: **1 statement**; unknown/malformed id → 404. Shows whether a Google identity is linked,
  **never** the provider `sub`, never the password hash.
- [ ] AC-4: Create with a new email → account with **no password, unverified, `[ROLE_USER]`**,
  `UserRegistered` recorded and dispatched after save → the existing listener queues exactly **one**
  verification mail; 303 to the show page, flash "Account created. A verification mail was sent."
  Works with `REGISTRATION_OPEN=0`.
- [ ] AC-5: Create with an email already held (any case/whitespace form `Email` normalises) → 422 on the
  field "An account with this email already exists.", nothing written; a lost race at the unique index →
  the same 422 (re-rendered without the closed EntityManager).
- [ ] AC-6: Create with an invalid email → 422 with `Email`'s own message.
- [ ] AC-7: An admin-created account **cannot sign in** with the login form (no password) and is not
  usable until verified (I-5); after the person follows the password link and sets a password, they can
  sign in and the email is verified (ADR-0011) — end-to-end in one test client.
- [ ] AC-8: Verify-email on an unverified account → verified, flash "Email marked as verified."; on a
  verified one → flash "Already verified.", nothing written.
- [ ] AC-9: Send-password-link → exactly one reset mail to that address (the existing template and
  1-hour link); does **not** consume the public `password_reset_request` limiter.
- [ ] AC-10: CSRF before lookup on every POST (same 403 for known/unknown/malformed id); GETs write nothing.
- [ ] AC-11: Emails appear only on `/admin/users*` pages; no new log line, flash or Sentry context carries
  an address (scan the `app` channel at warning+, `GoogleSignInPrivacyTest`'s shape).
- [ ] AC-12: The admin-moderation lists/show pages link owner/seller ids to `/admin/users/{id}`; the
  user page links back with `?owner=`/`?seller=`; menu has **Members → Users** with correct `aria-current`.
- [ ] AC-13: Mutations — (a) `registerByAdmin()` sets a password or verifies; (b) no `UserRegistered` (no
  mail); (c) unescaped `LIKE` (`q=%` lists everyone); (d) the show page renders the OAuth `sub`; (e) the
  create re-render reads through the EM after a unique violation (500); (f) a role-edit control exists
  (scan the template for `grant`/`revoke` forms); (g) CSRF after lookup; (h) both locks removed;
  (i) send-password-link consumes the public limiter.

## Failure contract

| Condition | Expected behaviour |
|---|---|
| Not admin | login redirect / 403 |
| Bad CSRF | 403 before lookup |
| Unknown/malformed id | 404 |
| Email taken / invalid | 422 on the field, nothing written |
| Mail transport down | the mail is queued (`async`, ADR-0010); the action still succeeds |
| Malformed `q`/`page` | dropped, 200 |
