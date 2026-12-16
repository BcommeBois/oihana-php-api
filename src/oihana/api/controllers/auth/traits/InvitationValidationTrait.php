<?php

namespace oihana\api\controllers\auth\traits;

use ReflectionException;
use Throwable;

use xyz\oihana\schema\auth\Invitation;

/**
 * Shared invitation lookup, freshness check and lazy expiration writeback.
 *
 * Used by {@see \oihana\api\controllers\auth\InvitationValidateController}
 * to validate invitation tokens carried by the Next.js direct-link
 * confirm page, and meant to be reused by future cleanup / audit jobs
 * that need the same hashing strategy, freshness predicate and
 * `expired` writeback.
 *
 * Consumer requirements:
 *
 * - `$this->model` (DocumentsController) — wired by the parent controller,
 *   used for both the read (`findInvitationByToken`) and the lazy
 *   `markExpired` writeback. When `$this->model` is null all methods are
 *   no-ops (returning `null` / `false`).
 *
 * The `token` field is deliberately kept out of the invitations DI
 * `AQL::FILTERS` whitelist — it is a SHA-256 hash of a one-time secret and
 * must stay opaque to URL-level filter consumers. The lookup therefore
 * builds its FILTER clause through a raw `equal()` condition with a bind.
 *
 * @package oihana\api\controllers\auth\traits
 * @author  Marc Alcaraz
 */
trait InvitationValidationTrait
{
    use AddressedTokenTrait ;

    /**
     * Looks up an invitation document by the SHA-256 hash of the clear token.
     *
     * The bound Arango model hydrates rows into `Invitation` instances via
     * the `AQL::SCHEMA => Invitation::class` wiring declared in the
     * invitations DI definition, so the return type is the concrete schema
     * class — not a bare `object`.
     *
     * @param string $clearCode The opaque clear verification code carried by
     *                          the activation link (`?token=...`).
     *
     * @return Invitation|null The invitation document, or null when none matches.
     *
     * @throws Throwable When the underlying model raises.
     */
    protected function findInvitationByToken( string $clearCode ) :?Invitation
    {
        $invitation = $this->findByTokenHash( $this->model , Invitation::TOKEN , $clearCode ) ;

        return $invitation instanceof Invitation ? $invitation : null ;
    }

    /**
     * Writes that this invitation has run out, and never throws.
     *
     * @param string|null $key The Arango key of the invitation.
     *
     * @return bool `true` when the write landed. The caller decides what `false` means :
     * reading a status ignores it, creating the next invitation refuses.
     *
     * @throws ReflectionException
     */
    protected function markExpired( ?string $key ) :bool
    {
        return $this->markTokenExpired( $this->model , $key , Invitation::ACTION_STATUS_EXPIRED , Invitation::class ) ;
    }
}
