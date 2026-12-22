# Feature Spec: admin-users

> The *what & why*. Disposable. Must not contradict the [Constitution](../../../constitution.md) or an
> accepted ADR — this slice **amends ADR-0005** (point 2 of its 2026-11-14 amendment) and **ADR-0014's
> I-27**, both through the new ADR-0043, and says so.

- **Feature:** admin-users — browse, search, view, create and help member accounts under `/admin/users`
- **Bounded context(s):** `Identity` (aggregate `User`). No other context is read: links to the
  moderation lists are URLs, not queries (ADR-0019 d.4).
- **Related PRD items:** PRD §2 persona *Admin*; owner scope addition 2026-12-21 ("users with full CRUD")
- **Status:** Approved 2026-12-21; implemented 2026-12-22; `/verify` PASS 2026-12-22 in two iterations (the MAJOR: the account page's pasteable `grant-role` line carried the stored email — shell syntax an address may hold; now a `<email>` placeholder)
- **Date:** 2026-12-21 (draft written during admin-moderation; re-checked against `main` @ `3247315`)
- **Slice order:** 2 of 3 — after [admin-moderation](../admin-moderation/feature-spec.md) (merged,
  `3247315`; its `?owner=` / `?seller=` filters are linked to), before
  [identity-erasure](../../identity-erasure/feature-spec.md) (the **D** of CRUD, ADR-0044, I-31).

### Changed from the draft (re-check against the merged code)

1. **I-27 is amended, not ignored.** ADR-0014's I-27 ("a `User` holds a password, a linked identity, or
   both") is stated as true *by every creation path* (identity-google-oauth technical-plan §Invariants).
   An email-only account holds **neither**, so the draft's I-30 silently broke I-27. ADR-0043 narrows
   I-27 (see technical plan D2) and amends ADR-0014.
2. **`q` is bounded by `Email::MAX_LENGTH` = 180** (`Email.php:29`), not 254, and a `q` with a control
   character or invalid UTF-8 is **dropped** (pdo_pgsql truncates at NUL; invalid UTF-8 is SQLSTATE 22021
   → 500 — the CLAUDE.md free-text footgun).
3. **Send-password-link can be refused by I-21** (`TooManyPasswordResetRequests`, 3 per hour per account,
   `RequestPasswordResetHandler.php:151`) — the draft had no answer for it (AC-9, failure contract).
4. **Owner/seller id links:** only the two **show** pages change (id → account page); the index cells
   keep linking to the filtered list (both are useful; the account page links back to the filters).
5. **Malformed id = route-level 404** via `Requirement::UUID`, as admin-moderation does
   (`PlaceAdminController.php:69`) — admin pages need no 404 parity.
6. `UserOAuthIdentityLinked::$passwordDiscarded` would be `true` when Google is linked to an
   admin-created account that never had a password (`User.php:168-182`). One-line Domain fix in T1.

## Ubiquitous language (this slice)

| Term | Means | Not to be confused with |
|---|---|---|
| **Account** | An Identity `User`: email, optional password, linked Google identities, roles, verification. | *Seller*, *owner*, *subscriber* — the same person's id in other contexts, never the account. |
| **Admin-created account** | An account the admin made with an email only: **no credential**, unverified, unusable (I-5) until verified, and unable to sign in until the person sets a password (reset link) or signs in with Google (I-30). | *Registered* — the person did it themselves (with a password) or through Google. |
| **Credential** | A password hash or a linked OAuth identity (I-27). | *Verification* — a fact about the mailbox, not a way in. |
| **Password link** | The existing password-reset mail (`RequestPasswordReset`), sent at the admin's request. A successful reset also verifies the email (ADR-0011 d.6, `ResetPasswordWithTokenHandler.php:156`). | An *invitation* — not built (Q2). |

## User story

As the **admin**, I want to find any account by email, see its state, create an account for someone (a
shop I onboard by hand), and help a stuck member (confirm their email, send them a password link), so
that I can support members without shell access for routine work.

## In scope

- `GET /admin/users?q=&page=` — accounts, newest first, 20 per page; `q` = case-insensitive substring of
  the email. Columns: email, verified, password set, Google linked, roles, registered at.
- `GET /admin/users/{id}` — the account; links "Listings" → `/admin/listings?seller=<id>`, "Places" →
  `/admin/places?owner=<id>`; roles read-only, with the `grant-role` console line to change them.
- `GET|POST /admin/users/new` — email only; creates an admin-created account; the person gets the
  ordinary verification mail (through the existing `UserRegistered` listener).
- `POST /admin/users/{id}/verify-email` — the break-glass `VerifyUserEmail`, from the web.
- `POST /admin/users/{id}/send-password-link` — the existing `RequestPasswordReset`.
- admin-moderation's **show** pages link the owner/seller id to `/admin/users/{id}`.
- Menu: section **Members**, item **Users**.

## Non-goals (explicit — hold the line)

- **No role changes on the web** — `ROLE_ADMIN` stays console-only (ADR-0005 2026-11-14 amendment, point 2
  *for roles* stands; Q1). Roles are shown, not edited.
- **No email change** (re-verification, outstanding challenges — its own slice; Q3).
- **No password field** anywhere in admin — an admin never knows a member's password.
- **No delete** — `identity-erasure`.
- No suspend/ban (a future Identity slice; PRD "user ban capabilities"), no impersonation, no login
  history, no counts of a member's listings/places (Identity reads no other context's table).
- No dedicated invitation mail and no change to the verification mail/landing wording (Q2, Q4).
- No change to `REGISTRATION_OPEN` (it guards `/register` only; admin create ignores it on purpose).

## Acceptance criteria

- [x] AC-1: All five routes under `/admin/users`, both locks (`^/admin(/|$)` + `#[IsGranted('ROLE_ADMIN')]`);
  anonymous → login redirect, `ROLE_USER` → 403 (as admin-moderation AC-1).
- [x] AC-2: List: every account, `id DESC` (UUIDv7 = newest first), 20 per page, **1 statement**
  (`COUNT(*) OVER ()`), the user refresh excluded. `q` matches `email ILIKE :pattern ESCAPE '\'` with `%`,
  `_` and `\` escaped in PHP: `q=%` lists only emails containing `%` (none), not every row; `q=_` likewise.
  `q` trimmed; blank, non-string (`q[]=x`), longer than 180 chars, invalid UTF-8 or containing a control
  character (`\p{Cc}`) → **dropped**, 200, and no statement fails. `page` 1…10 000 else 1.
- [x] AC-3: Show: **1 statement**; unknown id → 404; malformed id → route 404, no statement. Shows whether a
  password is set and whether Google is linked — the SQL **never selects** `password_hash`'s value or
  `oauth_identities`' content (assert on the recorded SQL, not the HTML).
- [x] AC-4: Create with a new email → account with **no password, no OAuth identity, unverified,
  `[ROLE_USER]`**; `UserRegistered` recorded and dispatched after save → the existing listener queues
  exactly **one** verification mail; 303 to the show page, flash "Account created. A verification mail
  was sent." Works with `REGISTRATION_OPEN=0`.
- [x] AC-5: Create with an email already held (any case/whitespace form `Email` normalises —
  `mb_strtolower(trim())`) → 422 on the field "An account with this email already exists.", nothing
  written; a lost race at `uniq_identity_user_email` (the adapter throws the same `EmailAlreadyRegistered`)
  → the same 422, rendered without touching the closed EntityManager.
- [x] AC-6: Create with an invalid email → 422 with `InvalidEmail`'s own message on the field (the
  `RegistrationController` precedent; the admin typed it).
- [x] AC-7: An admin-created account **cannot sign in** with the login form (no password → Symfony's
  `BadCredentialsException`, the wrong-password message) and is not usable (I-5) until verified. After the
  admin sends a password link and the person sets a password, they **can** sign in and the email is
  verified — end-to-end in **one** `KernelBrowser`.
- [x] AC-8: Verify-email on an unverified account → verified, one `UserEmailVerified`, flash "Email marked
  as verified."; on a verified one → flash "Already verified.", no event, nothing written.
- [x] AC-9: Send-password-link → exactly one reset mail to that address (existing template, 1-hour link),
  flash "Password link sent."; does **not** consume the public `password_reset_request` limiter (consumed
  only in `PasswordResetController.php:178`). A fourth link within the hour (I-21) → flash error "Three
  password links were sent in the last hour. Try again later.", no mail, the live link untouched.
- [x] AC-10: CSRF before lookup on every POST (the same 403 for a known and an unknown well-formed id);
  GETs write nothing (`QueryRecordingStatement` scan).
- [x] AC-11: Emails appear only in `/admin/users*` responses; no new log line, flash or Sentry context
  carries an address (scan the `app` channel at warning+, `GoogleSignInPrivacyTest`'s shape).
- [x] AC-12: The admin place and listing **show** pages link the owner/seller id to `/admin/users/{id}`;
  the account page links to `?owner=` / `?seller=`; the menu has **Members → Users** with `aria-current`
  on every `admin_user_*` route and on no other item (`AdminLayoutTest`'s cases extended); every template
  under `templates/identity/admin/` extends the admin layout and has its `@source` line.
- [x] AC-13: The three admin pagers render through one partial, `admin/_pager.html.twig` (the
  `ponytail:` in both moderation index templates is discharged); existing pager tests stay green.
- [x] AC-14: Mutations, each must turn a test red — (a) `registerByAdmin()` sets a password or verifies;
  (b) no `UserRegistered` (no mail); (c) unescaped `LIKE` (`q=%` lists everyone); (d) the show/list SQL
  selects `password_hash` or `oauth_identities`; (e) the create re-render calls `refresh`/`flush` on the EM after a
  unique violation (500) — *amended 2026-12-22: a plain `findOneBy` on the closed EM still works, so
  only operations that need an open EM bite; the test won*; (f) a role-edit control exists (template scan for `grant`/`revoke` forms);
  (g) CSRF after lookup; (h) both locks removed; (i) send-password-link consumes the public limiter;
  (j) the `\p{Cc}`/UTF-8 drop removed (`q=a%00b` → 500); (k) `passwordDiscarded` back to unconditional
  `true` on an admin-created account linked to Google.

## Failure contract

| Condition | Expected behaviour |
|---|---|
| Not signed in / not admin | login redirect / 403 |
| Bad CSRF | 403 before lookup on the id routes; on `POST /admin/users/new` the form's own CSRF check is a 422 with nothing written (Symfony form behaviour, as every admin create form) — *amended 2026-12-22, the test won* |
| Unknown id | 404 |
| Malformed id | route 404 (`Requirement::UUID`) |
| Email taken (pre-check or lost race) / invalid | 422 on the field, nothing written |
| Fourth password link in an hour (I-21) | 303 to show, error flash, no mail, nothing written |
| Account vanished between lookup and handler (`UserNotFound`) | 404 |
| Mail transport down | the mail is queued (`async`, ADR-0010); the action still succeeds |
| Malformed `q`/`page` | dropped, 200 |
