# Technical Plan: admin-users

> New ADR: **ADR-0043 — account administration on the web; roles stay on the console** (amends
> ADR-0005's 2026-11-14 amendment, point 2: "no web UI for roles" holds; "no web UI for accounts" is
> lifted). Depends on ADR-0042's moderation lists.

## Decisions

**D1 — Identity owns the pages and its own read model.** `Infrastructure/Identity/Http/Controller/
UserAdminController`, reads through a new `DbalUsers` (Identity Infrastructure, `identity_user` only).
Links to a member's listings/places are **URLs** to admin-moderation's filtered lists — Identity counts
nothing it does not own (ADR-0019 d.4).

**D2 — Create = email only; born passwordless and unverified (I-30).** New named constructor
`User::registerByAdmin(UserId, Email, \DateTimeImmutable $at): self` — `passwordHash = null`,
`emailVerifiedAt = null`, `[Role::User]`, records `UserRegistered` (it *is* a registration, and a
future welcome-mail listener must see it). The existing `IssueVerificationOnUserRegistered` sends the
verification mail — no new mail code. **I-30:** an admin-created account holds no password and no
proof of the mailbox; it becomes usable (I-5) only through a proof by the person — the verification
link, a password reset (which verifies, ADR-0011), or Google (I-29 has no password to discard). Why not
a password field: the admin would know a member's password. Why not "create verified": the admin's
typo would hand a stranger's mailbox an account that looks proven. Bypasses `REGISTRATION_OPEN` on
purpose (the admin onboarding a shop while public sign-up is closed).

**D3 — No role changes on the web (ADR-0005 stands).** A stolen admin session must not be able to mint
admins; "who is an admin" stays decided by shell access. The page shows roles and the
`grant-role` console line. This also keeps admin-moderation D4's trigger (`taken_down_by` before a
second admin) on the console path where the runbook can name it. Q1.

**D4 — "Edit" is two actions, not a form.** `VerifyUserEmail` (existing, by email — break-glass, as the
console command) and `RequestPasswordReset` (existing; the handler's own rules, neutral on unknown).
The public limiter lives in `PasswordResetController`, so calling the handler from the admin
controller consumes none — on purpose (the admin is not an anonymous visitor).

**D5 — Uniqueness: pre-check + index, re-render through DBAL** (the Editorial/Category shape): a unique
violation in `flush()` closes the EM, so the 422 re-render reads nothing through it.

**D6 — Search is a substring `ILIKE` with escaped wildcards**, no index (`ponytail:` a trigram index on
`identity_user.email` when the list slows — thousands of rows are a seq scan in ms). Never interpolate.

## Domain layer

- `User::registerByAdmin()` (I-30, docblock contrasting `register()` and `registerWithOAuth()`).
- No new VO, event, port or exception (`EmailAlreadyRegistered`-style refusal: reuse the existing
  "email taken" exception the registration handler throws — verify its name at implement).

## Application layer

- `CreateUserAccount(string $email)` + handler: `Email::fromString` → `existsByEmail` refusal →
  `nextIdentity` → `registerByAdmin($clock->now())` → `save` → dispatch released events. Returns the id.
- Reuses `VerifyUserEmailHandler`, `RequestPasswordResetHandler` unchanged.

## Infrastructure layer

- `DbalUsers::page(?string $q, int $page)` (1 statement) and `find(string $id)` (1 statement): email,
  `email_verified_at`, `password_hash IS NOT NULL AS has_password`, `jsonb_array_length(oauth_identities) > 0`
  (verify the column name), roles, `registered_at`. Never selects the hash or the identities' content.
- `UserAdminController` (`/admin/users`, `admin_user_index|show|new|verify_email|send_password_link`),
  `templates/identity/admin/{index,show,new}.html.twig` extending the admin layout; `@source
  "../../templates/identity/admin";` in `admin.css`; menu section **Members**.
- admin-moderation templates: owner/seller id → `path('admin_user_show', {id})` (the route exists now).
- Pager: the third copy → extract one `{% macro pager %}` into `admin/_pager.html.twig`, used by all three.

## Data & migrations

None (`identity_user.email` already unique).

## Test plan

- Domain: `UserRegisterByAdminTest` (I-30; event recorded; `isUsable()` false).
- Feature: `AdminUsersTest` (list/search/escaping/budgets/404), `AdminCreateUserTest` (AC-4…AC-7, the
  end-to-end reset in **one** `KernelBrowser` — the session footgun), `AdminUserActionsTest` (AC-8…AC-10),
  privacy scan (AC-11), `AdminLayoutTest` (new dir).

## Risks / open questions

- **Q1:** web role changes (grant/revoke `ROLE_ADMIN`) wanted after all? Then ADR-0043 needs the threat
  model ADR-0005 asked for (re-auth before grant, never yourself, never the last admin) and
  admin-moderation's `taken_down_by` lands first. Lean: no.
- **Q2:** a dedicated invitation mail (own wording, longer link life than reset's 1 hour)? Lean: later;
  the verification mail + "Forgot password" already works.
- **Q3:** email change by the admin? Lean: own slice (re-verification, outstanding reset/verify tokens,
  Google `sub` unaffected).
