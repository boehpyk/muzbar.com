# ADR-0043: Account administration on the web — roles stay on the console, and an account may be born without a credential

- **Status:** Accepted
- **Date:** 2026-12-21
- **Established by** the `admin-users` slice ([spec](../specs/archive/admin-users/feature-spec.md);
  [plan](../specs/archive/admin-users/technical-plan.md) D1–D7; owner approved 2026-12-21 with Q1–Q5 at the
  planner's recommendation) — slice 2 of 3 of the admin work (after `admin-moderation`, before
  `identity-erasure`, which takes ADR-0044 and I-31).
- **Amends** ADR-0005 (the 2026-11-14 amendment's point 2: "no web UI" now binds **roles** only) and
  ADR-0014 (I-27 narrowed; `passwordDiscarded` made true to its name) — see the dated 2026-12-21
  amendments at the foot of each.
- **Applied, not amended:** ADR-0008 (events after save), ADR-0011 d.4/d.6 (a reset invalidates
  outstanding links and verifies the email), ADR-0019 d.4 (Identity reads only its own table), ADR-0042
  D8/D9 (admin read models, one statement, `page` 1…10 000).

## Context

The owner wants to manage member accounts from `/admin`: find one by email, see its state, create one
for a shop onboarded by hand, and help a stuck member (confirm the email, send a password link). Forces:

- **ADR-0005's 2026-11-14 amendment** made `ROLE_ADMIN` console-only and said "no web UI for roles".
  Its reason — *an admin who can mint admins needs its own threat model* — is about roles, not about
  accounts in general.
- **An admin must never know a member's password.** A password field on an admin form would give the
  admin one.
- **Verification is a claim about the mailbox.** Creating an account "verified" on the admin's word
  would make a typo a false claim that the account is reachable.
- **ADR-0014's I-27** — "a `User` holds a password, a linked identity, or both" — is true today because
  every creation path supplies one. An account created from an email alone holds neither.
- `RequestPasswordReset` already names "an admin action" as a second adapter; a successful reset also
  verifies the email (ADR-0011 d.6). `VerifyUserEmail` is the console break-glass.

## Decision

1. **Identity owns the pages and its own read model** (`UserAdminController`, `DbalUsers` over
   `identity_user` only). A member's listings and places are reached by **URL** to admin-moderation's
   `?seller=` / `?owner=` lists — Identity counts nothing it does not own.
2. **Create = email only: `User::registerByAdmin()`.** No password, no identity, unverified,
   `[ROLE_USER]`, and it records `UserRegistered` — it *is* a registration, so the existing listener
   sends the ordinary verification mail. No new mail code. Bypasses `REGISTRATION_OPEN` on purpose
   (that switch guards the public form against bots).
3. **I-30 — an admin-created account holds no credential and is unverified at birth.** It reaches a
   credential only through the person: a password reset (which also verifies) or a Google sign-in on
   the same address (I-29 then has no password to discard).
4. **I-27 is narrowed** from "a `User` holds a password, a linked identity, or both" to: **every
   creation path except `registerByAdmin()` (I-30) yields a credential, and no transition removes a
   user's last credential.** I-29 drops a password only in the call that adds an identity; a future
   unlink must still re-check it. The old wording would be false the moment this slice ships; the new
   one is what the code enforces.
5. **`UserOAuthIdentityLinked::$passwordDiscarded` records a discard only when a password existed.**
   Linking Google to an admin-created account discards nothing, so the event must not say it did.
   No behaviour change for any account that existed before this slice.
6. **No role changes on the web.** Roles are shown, with the `grant-role` console line. A stolen admin
   session must not mint admins; "who is an admin" stays decided by shell access, and ADR-0042 D4's
   trigger (`taken_down_by` before a second admin) stays on the console path its runbook names.
7. **"Edit" is two actions, not a form:** *verify email* (`VerifyUserEmailHandler`) and *send password
   link* (`RequestPasswordResetHandler`), both unchanged, both keyed by the stored email. I-21 (three
   links per hour per account) binds the admin too — it protects the mailbox, not the form. The public
   per-IP limiter is not consumed.
8. **Uniqueness: the handler's `existsByEmail()` pre-check, the unique index as the guarantee.** A lost
   race is the same `EmailAlreadyRegistered`; the EntityManager is then closed, so the 422 renders
   nothing through it.
9. **Search is a substring `ILIKE … ESCAPE '\'`** with `%`, `_` and `\` escaped in PHP; a `q` that is
   not a 1…180-char valid-UTF-8 string free of control characters is dropped. No index (`ponytail:` a
   `pg_trgm` GIN on `email` when the list slows).
10. **No email change, no password field, no delete, no suspend, no impersonation** in this slice.

## Alternatives

- **A password field on create** — the admin would know the member's password.
- **Create verified** — the admin's word is not proof of the mailbox; a typo becomes a false claim.
- **A dedicated invitation mail with a longer link** — declined for now (Q2); the verification mail
  plus "Send password link" covers onboarding.
- **Keep I-27 and refuse credential-less accounts** — forces one of the two rejected options above.
- **Web role editing** — needs re-auth before grant, never-yourself, never-the-last-admin and
  `taken_down_by` first; nothing needs it yet (Q1).

## Consequences

- Easy: no port, no migration, no new event or mail; two existing handlers gain a second adapter.
- An admin-created person who clicks the **verification** link lands on "please sign in" with no
  password (Q4, accepted): the admin sends the password link, or the person uses "Forgot your
  password?" or Google.
- "Verify email" on a credential-less account yields a verified account nobody can sign into (Q5,
  accepted: only the mailbox owner or Google on that address can ever get in).
- An admin "Send password link" invalidates a link the member just requested (ADR-0011 d.4).
- Watch: a future unlink re-checks I-27; a future role-edit control (mutation (f)) needs its own ADR.
