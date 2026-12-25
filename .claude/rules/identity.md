---
paths:
  - "src/src/*/Identity/**"
  - "src/templates/identity/**"
  - "src/templates/admin/**"
  - "src/config/packages/security.yaml"
  - "src/config/packages/knpu_oauth2_client.yaml"
  - "src/tests/**/Identity/**"
  - "src/tests/Functional/Admin/**"
---

# Identity: sign-in, Google, reset, pruning, account administration

- **The prune predicate is `expires_at` and nothing else** — never `redeemed_at`, `invalidated_at`,
  `email_verified_at` or `password_changed_at`, in any layer. The two challenge tables *disagree
  about what "dead" means*, deliberately, so a "dead" predicate would be the rejected `Challenge`
  base class re-derived in SQL where no unit test can reach it. `expires_at` is the one column both
  define identically and a ceiling on every other reason a row is finished.
- **The two retention windows are inverted relative to the lifetimes and that is the design**:
  verification keeps rows **7 days** after a **24-hour** link, reset keeps them **30 days** after a
  **one-hour** link. Retention measures the question a row answers *after* it stops working. Each
  constant's docblock names its twin and gives the reason, and a unit test fails loudly if anyone
  "aligns" them.
- An **elapsed interval is not an instant**: the `Clock` port is whole-second by contract, so a
  duration is measured with `hrtime(true)`. `Clock` remains the only source of "now" for anything the
  Domain sees.
- **Redis is now load-bearing for account recovery, not merely for its throttling.** The reset flow
  stashes the plaintext token in the **session** between `GET /reset-password/{token}` and the form
  it redirects to, so that a live account-takeover credential never sits in the URL of a page the
  user types into ([ADR-0011](../../docs/adr/0011-password-reset-challenges-modelled-in-the-domain.md)
  decision 8). Sessions are Redis-backed, so **Redis down breaks password reset outright** — the
  route answers with the neutral invalid-link redirect, which is indistinguishable from a bad token,
  so the failure presents to the user as "your link doesn't work" and to the operator as nothing at
  all. Accepted knowingly; recorded here because it is the cost side of that decision and is easy to
  forget when reading only the benefit.
- **Google's `redirect_uri` is only as right as `trusted_proxies`.** It is built from the request's
  scheme and host, so behind Traefik it is `https://muzbar.com/...` only when trust is configured.
  **Prod trust comes solely from `TRUSTED_PROXIES` in the box `.env`** — there is no `when@prod`
  block, and the image's `src/.env` sets it empty (trust nobody). The box `.env` lacked it until
  2026-11-14, so rate limiters were one global bucket and `isSecure()` false from launch; only the
  first Google deploy's smoke check noticed. `KernelBrowser`
  never goes through a proxy, so **only `deploy.yml`'s smoke check** (`location` of
  `/connect/google` contains the https `redirect_uri`) can catch it. It also fails when
  `GOOGLE_CLIENT_ID` is empty on the box — by design.
- **knpu does no PKCE unless you pick `OAuth2PKCEClient`, and that needs `type: generic`.** The
  default `OAuth2Client` and league's `Google` (`getPkceMethod()` returns null) both silently skip
  it, and the flow still works — so nothing tells you. League also **always adds the `profile`
  scope**; `GoogleProvider` (ours, `final`) removes it. Do not "simplify" back to `type: google`.
- **A passwordless `SecurityUser` has `getPassword() === null`.** Symfony's
  `CheckCredentialsListener` then rejects form login with the same `BadCredentialsException` as a
  wrong password — that is the design (AC-14). Code reading `passwordHash()` must handle `null`.
- **`UserRegistered` now fires for users who are already verified** (Google provisioning). A listener
  on it must not assume "unverified": `IssueVerificationOnUserRegistered` returns early on
  `EmailAlreadyVerified`, or every Google sign-up becomes an `error` → Sentry.
- **The OAuth test seam is the provider's HTTP client, not the provider.** `when@test` in
  `knpu_oauth2_client.yaml` re-declares `knpu.oauth2.provider.google` with
  `FakeGoogleHttpClient` (Guzzle `MockHandler`) as its `httpClient`, so the real scopes, state check,
  PKCE body and error mapping all run. An empty mock queue throws, so no test can reach Google. Take
  the `state` from the start response's `Location`, stay in **one** `KernelBrowser`, and
  `disableReboot()` before scripting it.

**Account administration** ([ADR-0043](../../docs/adr/0043-account-administration-on-the-web-roles-stay-on-the-console-an-account-may-be-born-without-a-credential.md)):

- **Never put stored user data inside a command a page offers to paste.** `FILTER_VALIDATE_EMAIL`
  accepts `` a`id`b@x.com `` and `a$HOME@x.com`, and anyone can register one; Twig escapes HTML, not
  shell. The account page shows `grant-role <email> ROLE_ADMIN` (found by `/verify`).
- **No role edit on the web** — `ROLE_ADMIN` is granted only from the console (ADR-0005). A role
  control fails `AdminUsersTest`'s template scan (mutation (f)).
- **I-27 is narrowed: an admin-created account holds no credential** (I-30). Code that assumes a
  `User` has a password *or* a Google identity is wrong for those rows until the person sets one.
- **The admin's password link calls `RequestPasswordResetHandler` directly** — it skips the public
  per-IP limiter but **still meets I-21** (3/h per account): a fourth is an error flash, not a 500.
- **The show/list SQL never selects `password_hash` or `oauth_identities`** — derive booleans in SQL
  (`AdminUsersTest` asserts the recorded SQL, mutation (d)).
- **A lost race at `uniq_identity_user_email` closes the EM** — the create page re-renders from the
  submitted form only; never `refresh`/`flush` after it (mutation (e)).
