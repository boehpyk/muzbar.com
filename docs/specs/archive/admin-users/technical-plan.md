# Technical Plan: admin-users

> New ADR: **ADR-0043 — account administration on the web; roles stay on the console; an account may be
> born without a credential** (amends ADR-0005's 2026-11-14 amendment point 2 — "no web UI for roles"
> holds, "no web UI for accounts" is lifted — and ADR-0014's I-27). Depends on ADR-0042's moderation
> lists (merged, `3247315`). identity-erasure takes ADR-0044 and I-31.

## Facts checked against `main` @ `3247315` (the draft's "verify at implement" notes, resolved)

| Question | Answer (citation, paths under `src/src/`) |
|---|---|
| Email-taken exception | `Domain/Identity/Exception/EmailAlreadyRegistered::withEmail(Email, ?\Throwable)`; thrown by the pre-check `RegisterUserHandler.php:62-64` **and** by `DoctrineUserRepository::save()` translating `UniqueConstraintViolationException` (`DoctrineUserRepository.php:79-88`, EM closed afterwards). Controller maps it to the fixed sentence (`RegistrationController.php:93-101`). |
| `UserRepository` | has `existsByEmail()`, `findByEmail()`, `findById()`, `nextIdentity()`, `save()` (`Domain/Identity/Port/UserRepository.php:252-283`). **No port change.** |
| `identity_user` columns | `id`, `email` (varchar 180, `uniq_identity_user_email`), `password_hash` (nullable), `roles` (jsonb), `oauth_identities` (jsonb, `[{"provider","subject"}]`), `email_verified_at`, `registered_at`, `password_changed_at` (`mapping/User.orm.xml`). |
| `Email` | `Email::fromString()` = `mb_strtolower(trim())`, `MAX_LENGTH = 180`; `InvalidEmail::malformed()` / `tooLong()` (`Domain/Identity/ValueObject/Email.php:29-49`). |
| Verify command | `Application/Identity/Command/VerifyUserEmail(string $email)` → `VerifyUserEmailHandler` (by email; `UserNotFound`; idempotent via `User::verifyEmail()`, `User.php:253-261`). Returns `void` — no outcome, so the controller decides "Already verified" from its own read. |
| Reset command | `Application/Identity/Command/RequestPasswordReset(string $email)` → `RequestPasswordResetHandler` (`UserNotFound`, `TooManyPasswordResetRequests` at 3/hour — `RequestPasswordResetHandler.php:151`, invalidates outstanding links, mails via `PasswordResetMailer`). Its docblock already names "an admin action" as a second adapter (`RequestPasswordReset.php:171`). |
| Public reset limiter | consumed only in `PasswordResetController.php:178` (per IP), so calling the handler from another controller consumes none. |
| `REGISTRATION_OPEN` | `#[Autowire(env: 'bool:REGISTRATION_OPEN')]` on `RegistrationController::__invoke()` only (`RegistrationController.php:40-48`); nothing else reads it. |
| Verification listener | `IssueVerificationOnUserRegistered` dispatches `RequestEmailVerification` for every `UserRegistered`, returns on `EmailAlreadyVerified`, logs ids only on anything else (`EventListener/IssueVerificationOnUserRegistered.php:76-116`). Does not look at the password → a passwordless unverified account gets the ordinary mail. |
| Login with no password | `SecurityUser::getPassword()` returns the nullable hash (`Security/SecurityUser.php:107`); Symfony's `CheckCredentialsListener` rejects a null password with `BadCredentialsException` before `VerifiedAccountUserChecker::checkPostAuth()` (which refuses `!isUsable()`) is reached. |
| `isUsable()` | `= isEmailVerified()` (`User.php:282-285`). |
| Reset verifies | `ResetPasswordWithTokenHandler.php:135` `changePassword()`, `:156` `verifyEmail()` (ADR-0011 d.6) — so the end-to-end of AC-7 holds with no code change. |
| Google on an admin-created account | `linkOAuthIdentity()` on an unverified account sets `passwordHash = null` and `passwordDiscarded = true` regardless of whether a hash existed (`User.php:168-182`); nothing reads the flag today (grep), but it would be a false fact. |
| Admin conventions | `#[Route('/admin/…')]` + `#[IsGranted('ROLE_ADMIN')]` at class level, `Requirement::UUID` on `{id}`, `assertToken()` before the handler, `page()` 1…10 000 (`Directory/Http/Controller/PlaceAdminController.php:37-141`); one-statement pages with `COUNT(*) OVER ()` (`DbalPlaces::forAdmin()`, `:242-268`). |
| Layout | `templates/admin/layout.html.twig` sets `{% set kind = … %}` and `route` in the shared context — **never name a controller variable `kind`**; menu sections are `<p>` headings + `_self.item()`. |
| Numbering | highest Identity invariant in use: I-29; I-31 is reserved by identity-erasure → **I-30** is free. Highest ADR: 0042 → **0043**. |

## Decisions

**D1 — Identity owns the pages and its own read model.** `Infrastructure/Identity/Http/Controller/
UserAdminController`, reading through a new `Infrastructure/Identity/Persistence/Doctrine/DbalUsers`
(`identity_user` only). Links to a member's listings/places are **URLs** to admin-moderation's filtered
lists — Identity counts nothing it does not own (ADR-0019 d.4).

**D2 — Create = email only; born without a credential and unverified (I-30); I-27 narrowed.** New named
constructor `User::registerByAdmin(UserId, Email, \DateTimeImmutable $registeredAt): self` —
`passwordHash = null`, no identities, `emailVerifiedAt = null`, `[Role::User]`, records `UserRegistered`
(it *is* a registration; the existing listener sends the verification mail and a future welcome listener
must see it). No new mail code.

- **I-30:** an account created by the admin holds no credential and is unverified at birth. It reaches a
  credential only through the person: a password reset (which also verifies, ADR-0011 d.6) or a Google
  sign-in on the same address (I-29 then has no password to discard).
- **I-27 (amended):** *was* "a `User` holds a password, a linked identity, or both". *Now:* "every
  creation path except `registerByAdmin()` (I-30) yields a credential, and **no transition removes a
  user's last credential**" — I-29 drops a password only in the call that adds an identity; a future
  unlink must still re-check it (ADR-0014 line 88 stands). This is the honest statement the code
  enforces; the old one would be false the moment this slice ships. ADR-0043 records it and amends
  ADR-0014.
- **Why not a password field:** the admin would know a member's password. **Why not "create verified":**
  verification is a claim about the mailbox; a typo would make it a false one. (The web verify-email
  action, D4, is the console break-glass moved to the web — an explicit admin attestation, used when a
  member says the mail never came, not a creation default.)
- Bypasses `REGISTRATION_OPEN` on purpose (the admin onboarding a shop while public sign-up is closed;
  the switch exists against bots, `RegistrationController.php:44-46`).
- **Small Domain fix while here:** `linkOAuthIdentity()` sets `$passwordDiscarded = $this->hasPassword()`
  before clearing, so `UserOAuthIdentityLinked` stops claiming a discard on an account that never had a
  password (I-29's comment updated; no behaviour change for any existing account).

**D3 — No role changes on the web (ADR-0005 point 2 stands for roles).** A stolen admin session must not
mint admins; "who is an admin" stays decided by shell access. The page shows roles and the `grant-role`
console line. Keeps ADR-0042 D4's trigger (`taken_down_by` before a second admin) on the console path the
runbook names. Q1.

**D4 — "Edit" is two actions, not a form.** `VerifyUserEmailHandler` and `RequestPasswordResetHandler`,
both unchanged, both keyed by email: the controller reads the row through `DbalUsers::find($id)` (404 if
absent; also what decides "Already verified." without calling the handler) and passes the stored email.
`UserNotFound` from either handler (deleted in between) → 404. `TooManyPasswordResetRequests` → error flash
(I-21 holds for the admin too — the cap protects the mailbox, not the form). The public per-IP limiter is
not consumed — on purpose (the admin is not an anonymous visitor).

**D5 — Uniqueness: pre-check + index; the 422 reads nothing through the EM.** The handler pre-checks
`existsByEmail()`; the adapter translates a lost race into the same exception and the EM is then closed.
The `new` page renders only the submitted form, so nothing on it touches the EM (the layout reads only
`app.user`, already loaded). The test drives the race by a swapped repository that skips the pre-check.

**D6 — Search is a substring `ILIKE` with escaped wildcards**, `ESCAPE '\'` spelled out, pattern built in
PHP (`'%'.addcslashes($q, '%_\\').'%'`), never interpolated. No index (`ponytail:` a `pg_trgm` GIN on
`identity_user.email` when the list slows — thousands of rows are a seq scan in ms). `q` is parsed at the
controller: string, trimmed, 1…180 chars, `mb_check_encoding()`, no `\p{Cc}` — else dropped.

**D7 — Pager: the third copy is extracted** into `templates/admin/_pager.html.twig` (an include taking
`route`, `filters`, `page`, `perPage`, `total`), used by places, listings and users — discharging the
`ponytail:` in both moderation index templates.

## Domain layer (pure PHP)

- **Aggregate:** `User::registerByAdmin()` (I-30; docblock contrasting `register()` and
  `registerWithOAuth()`, and naming the I-27 amendment); `linkOAuthIdentity()`'s `passwordDiscarded`
  fix (D2). Class docblock: I-27 wording updated.
- **Value objects / events / ports / exceptions:** none new. Reuses `UserRegistered`,
  `EmailAlreadyRegistered`, `InvalidEmail`, `UserNotFound`, `TooManyPasswordResetRequests`.

## Application layer

- **Command:** `Application/Identity/Command/CreateUserAccount(string $email)` — primitives only, as
  `RegisterUser`.
- **Handler:** `Application/Identity/Handler/CreateUserAccountHandler(UserRepository, Clock,
  DomainEventDispatcher)`: `Email::fromString` → `existsByEmail` → `EmailAlreadyRegistered` →
  `nextIdentity()` → `User::registerByAdmin(…, $clock->now())` → `save()` → dispatch released events
  (after save, ADR-0008). Returns `UserId`. One aggregate, one save.
- **Idempotency:** none needed — a double submit is the second create's 422.
- Reuses `VerifyUserEmailHandler`, `RequestPasswordResetHandler` unchanged.

## Infrastructure layer

- **Persistence:** `DbalUsers` (Identity, `identity_user` only), `PER_PAGE = 20`, `MAX_PAGE = 10_000`:
  - `page(?string $q, int $page): array{rows: list<…>, total: int}` — 1 statement:
    `SELECT id, email, roles, registered_at, email_verified_at IS NOT NULL AS verified,
    password_hash IS NOT NULL AS has_password, oauth_identities <> '[]'::jsonb AS has_google,
    COUNT(*) OVER () AS total FROM identity_user [WHERE email ILIKE :pattern ESCAPE '\'] ORDER BY id DESC
    LIMIT 20 OFFSET :offset`.
  - `find(string $id): ?array` — the same columns plus `email_verified_at`, 1 statement.
  - Never selects `password_hash` or `oauth_identities` themselves (AC-3, mutation d). `roles` decoded
    with `json_decode`.
- **HTTP / UI:** `UserAdminController` (`#[Route('/admin/users')]`, `#[IsGranted('ROLE_ADMIN')]`):
  `admin_user_index` (GET ``), `admin_user_new` (GET|POST `/new`, declared **before** `/{id}`),
  `admin_user_show` (GET `/{id}`), `admin_user_verify_email` (POST `/{id}/verify-email`),
  `admin_user_send_password_link` (POST `/{id}/send-password-link`) — `Requirement::UUID` on every `{id}`,
  CSRF token ids `verify-email-<id>` / `send-password-link-<id>`, 303 back to show.
  `Infrastructure/Identity/Form/CreateUserFormType` + `CreateUserFormData`: one `TextType` `email`, no
  `Assert\Email`/`Length` (the VO is the only parser and its message is the contract — the listing-form
  rule). Templates `templates/identity/admin/{index,show,new}.html.twig` extend `admin/layout.html.twig`;
  no variable named `kind`.
- **Layout:** menu section **Members** with `Users` (`route starts with 'admin_user_'`);
  the header comment's directory list gains `identity/admin/`; `assets/styles/admin.css` gains
  `@source "../../templates/identity/admin";`.
- **admin-moderation:** `templates/directory/admin/show.html.twig:15` and
  `templates/listing/admin/show.html.twig:17` — the id links to `path('admin_user_show', {id: …})`;
  index cells unchanged (they keep the filter link). Both index templates' pagers → the partial (D7).
- **Async:** none new — both mails already go through `async` (ADR-0010).
- **DI wiring:** none — autowired; no new port.

## Interface boundary & input contract

| Input | Contract |
|---|---|
| `q` | from `$request->query->all()` (never `InputBag::get`), string, trimmed, 1…180 chars, valid UTF-8, no `\p{Cc}`; else dropped |
| `page` | `^[1-9]\d{0,4}$`, ≤ 10 000, else 1 (copied from `PlaceAdminController::page()`) |
| `{id}` | `Requirement::UUID`, then `find()`; absent → 404 |
| `email` (create) | raw string to `CreateUserAccount`; `Email` decides |
| `_token` | `isCsrfTokenValid()` first in every POST action |

## Data & migrations

None (`uniq_identity_user_email` already exists; `password_hash` already nullable).

## Test plan

- **Domain unit:** `tests/Unit/Domain/Identity/Entity/UserRegisterByAdminTest` — I-30 (no hash, no
  identity, unverified, `[ROLE_USER]`, `isUsable()` false, `UserRegistered` only); a later
  `changePassword()` + `verifyEmail()` makes it usable; `linkOAuthIdentity()` on it records
  `passwordDiscarded = false`, and on a password-holding unverified account still `true`
  (`UserOAuthTest` extended).
- **Integration:** `tests/Integration/Identity/CreateUserAccountHandlerTest` (pre-check, lost race through
  the adapter, events after save); `DbalUsersTest` (escaping of `%`, `_`, `\`; order; total; columns).
- **Functional:** `tests/Functional/Admin/AdminUsersTest` (AC-1…AC-3, AC-10 GET half, budgets),
  `AdminCreateUserTest` (AC-4…AC-7; the end-to-end in **one** `KernelBrowser` with `disableReboot()`),
  `AdminUserActionsTest` (AC-8…AC-10; `ClearsRateLimiters` in `setUp()`), `AdminUserPrivacyTest` (AC-11),
  `AdminLayoutTest` extended (AC-12; `identity/admin` ≥ 3 templates), the moderation tests for the links
  and the pager (AC-12, AC-13).
- **Mutations:** AC-14 (a)–(k), each run by hand and recorded in the PR.

## Risks / open questions

- **Q1:** web role changes (grant/revoke `ROLE_ADMIN`)? Then ADR-0043 needs the threat model ADR-0005 asked
  for (re-auth before grant, never yourself, never the last admin) and `taken_down_by` lands first.
  **Recommend: no.**
- **Q2:** a dedicated invitation mail (own wording, longer link life than reset's 1 hour)?
  **Recommend: later**; verification mail + the admin's "Send password link" covers onboarding.
- **Q3:** email change by the admin? **Recommend: own slice** (re-verification, outstanding reset/verify
  tokens; Google `sub` unaffected).
- **Q4 (new):** after an admin-created person clicks the **verification** link they land on `/login` with
  "Your email address is verified — please sign in." (`EmailVerificationController.php:318`) but have no
  password. **Recommend: accept for this slice** — the admin onboarding someone by hand sends the password
  link (which verifies too); the person can also use "Forgot your password?" (`login.html.twig:55`) or
  Google. Rewording the flash for credential-less accounts needs a new `VerificationOutcome` case — a
  follow-up if it ever confuses anyone.
- **Q5 (new):** should "Verify email" be hidden for a credential-less account (it yields a verified account
  nobody can sign into)? **Recommend: no** — harmless (only the mailbox owner or Google on that address can
  ever get in) and the console already allows it.
- **Risk:** `RequestPasswordResetHandler` invalidates outstanding links — an admin click kills a link the
  member just requested. Accepted (it is the handler's rule, ADR-0011 d.4); the flash says a link was sent.
