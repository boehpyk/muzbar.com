<?php

declare(strict_types=1);

namespace App\Domain\Identity\Port;

use App\Domain\Identity\Entity\User;
use App\Domain\Identity\Exception\EmailAlreadyRegistered;
use App\Domain\Identity\ValueObject\Email;
use App\Domain\Identity\ValueObject\OAuthIdentity;
use App\Domain\Identity\ValueObject\UserId;

/**
 * The collection of Users, as the Domain wants to talk about it.
 *
 * One repository per aggregate root — there is no `RoleRepository`, because a role is reached
 * through the user that holds it. The interface is declared here and implemented in
 * `Infrastructure`: dependency inversion is what lets the Domain state its needs without knowing
 * that Postgres exists.
 */
interface UserRepository
{
    /**
     * Mints the identity for a User that does not exist yet.
     *
     * The repository generates the id — not the database — so a `User` is complete and valid the
     * moment it is constructed, before it has ever met a transaction. Nothing in the codebase can
     * then depend on a post-flush auto-increment, which means aggregates can raise events carrying
     * their own id, be passed around, or be discarded on a validation failure without ever having
     * touched the database.
     *
     * It also keeps UUID generation — a vendor concern (`symfony/uid`) — out of the Domain,
     * without the Domain having to hand-roll UUIDv7 out of `random_bytes`.
     */
    public function nextIdentity(): UserId;

    /**
     * Persists the aggregate, new or changed.
     *
     * The declared throw is worth dwelling on. Email uniqueness (invariant I-6) spans *all* users, so no
     * single aggregate can protect it — an aggregate only ever sees itself. The real guarantee is
     * therefore a database unique index, and the adapter's job is to catch that constraint
     * violation and translate it back into this domain exception. The Domain must never learn what
     * a SQL constraint is; it only knows the rule was broken. `RegisterUserHandler` also
     * pre-checks with `existsByEmail()`, which loses a race by design — the pre-check is for a
     * good error message, the index is for the truth.
     *
     * @throws EmailAlreadyRegistered when the stored email collides with an existing one
     */
    public function save(User $user): void;

    public function findById(UserId $id): ?User;

    public function findByEmail(Email $email): ?User;

    public function existsByEmail(Email $email): bool;

    /**
     * The user this provider identity is linked to, if any — how a returning provider sign-in is
     * recognised (the subject is the identifier, not the email; ADR-0014).
     *
     * Matches provider and subject exactly. That one `(provider, subject)` belongs to at most one
     * user is guaranteed by the application, not by an index: an identity is only ever attached
     * after this lookup missed, and only to the single user owning the asserted email.
     */
    public function findByOAuthIdentity(OAuthIdentity $identity): ?User;

    /**
     * Deletes the account and what Identity keeps beside it: the pre-launch signup of its address and
     * both kinds of challenge, the account row last. The last step of an erasure (ADR-0044) — call
     * `User::assertErasable()` first; everything other contexts hold must already be gone.
     */
    public function erase(User $user): void;
}
