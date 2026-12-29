<?php

namespace oihana\api\controllers\auth\traits;

use Throwable;

use oihana\arango\enums\Arango;

use org\iso\Iso8601Format;
use org\schema\constants\Schema;

use xyz\oihana\schema\auth\User;
use xyz\oihana\schema\constants\InvitationStatus;

/**
 * Maintains the denormalized `invitationStatus` field on the user document.
 *
 * The user-side `invitationStatus` is a projection of the latest invitation
 * row associated with a user, used by the admin UI to filter and sort users
 * by lifecycle state without an AQL sub-query against the invitations
 * collection on every read.
 *
 * Every controller that mutates an invitation row must also touch the user
 * mirror to keep the two collections aligned. This trait centralises that
 * write so each controller (UsersInviteController, InvitationsController,
 * future cron jobs) shares a single, audited implementation.
 *
 * Consumers must already expose a `$usersModel` property — typically by
 * also using {@see CurrentUserTrait} which initialises it from the DI
 * container.
 *
 * @package oihana\api\controllers\auth\traits
 * @author  Marc Alcaraz
 */
trait InvitationLifecycleTrait
{
    /**
     * Pure helper that resolves the value `user.invitationStatus` should
     * carry given the user's activation state and the latest invitation
     * row attached to that user.
     *
     * The contract:
     *  - `loginsCount > 0`  → returns `null` (the user is activated; the
     *    mirror is irrelevant and must not be overwritten).
     *  - no invitation row  → the user was never invited, or the invitation
     *    was removed once it had ended long ago. What the user already says
     *    is then the only trace left, and it is returned as-is — except
     *    `pending`, which becomes {@see InvitationStatus::EXPIRED} : an
     *    invitation that is gone cannot be waited for. Without any trace,
     *    {@see InvitationStatus::NONE}.
     *  - otherwise          → returns the `actionStatus` of the latest
     *    invitation as-is.
     *
     * Side-effect free: this is the canonical decision the resync command
     * (and any future cron job) consults before writing.
     *
     * @param int|null    $loginsCount         The user's `loginsCount` field.
     * @param string|null $latestActionStatus  `actionStatus` of the most
     *                                         recent invitation row, or null
     *                                         when none exists.
     * @param string|null $current             The user's `invitationStatus` field.
     *
     * @return string|null  The target status, or `null` to skip the mirror.
     */
    protected function computeMirrorTarget( ?int $loginsCount , ?string $latestActionStatus , ?string $current = null ) :?string
    {
        if( $loginsCount !== null && $loginsCount > 0 )
        {
            return null ;
        }

        if( $latestActionStatus === null || $latestActionStatus === '' )
        {
            return match( $current )
            {
                null , ''                 => InvitationStatus::NONE ,
                InvitationStatus::PENDING => InvitationStatus::EXPIRED ,
                default                   => $current ,
            } ;
        }

        return $latestActionStatus ;
    }

    /**
     * Materializes the latest invitation status onto the user document.
     *
     * Failures are swallowed: an invitation row update must not fail because
     * the user-side mirror could not be written. The original write is the
     * source of truth; the mirror is a UX optimisation. A caller whose only
     * job is the mirror — the resync command — calls
     * {@see writeUserInvitationStatus()} instead, which lets the failure through.
     *
     * @param string $userKey The ArangoDB user `_key`.
     * @param string $status  One of {@see \xyz\oihana\schema\constants\InvitationStatus} values.
     *
     * @return void
     */
    protected function setUserInvitationStatus( string $userKey , string $status ) :void
    {
        try
        {
            $this->writeUserInvitationStatus( $userKey , $status ) ;
        }
        catch( Throwable $e )
        {
            $this->logger?->warning( "Failed to mirror invitationStatus on user $userKey: " . $e->getMessage() ) ;
        }
    }

    /**
     * Writes the invitation status onto the user document, and lets a failed
     * write through.
     *
     * Writes nothing when no users model is wired or the key is empty.
     *
     * @param string $userKey The ArangoDB user `_key`.
     * @param string $status  One of {@see \xyz\oihana\schema\constants\InvitationStatus} values.
     *
     * @return void
     *
     * @throws Throwable When the users model refuses the write.
     */
    protected function writeUserInvitationStatus( string $userKey , string $status ) :void
    {
        if( !isset( $this->usersModel ) || !$this->usersModel || $userKey === '' )
        {
            return ;
        }

        $this->usersModel->update
        ([
            Arango::KEY   => Schema::_KEY ,
            Arango::VALUE => $userKey ,
            Arango::DOC   =>
            [
                User::INVITATION_STATUS => $status ,
                Schema::MODIFIED        => gmdate( Iso8601Format::DATE_TIME_ZULU ) ,
            ] ,
        ]) ;
    }
}
