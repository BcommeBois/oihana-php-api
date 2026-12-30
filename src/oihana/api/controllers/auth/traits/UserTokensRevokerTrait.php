<?php

namespace oihana\api\controllers\auth\traits;

use Throwable;

use DI\Container;

use oihana\api\auth\ExpectedAccountLocks;

use oihana\arango\auth\traits\models\UsersModelTrait;
use oihana\arango\enums\Arango;
use oihana\enums\Char;
use oihana\enums\http\HttpStatusCode;
use oihana\zitadel\enums\ZitadelErrorId;
use oihana\zitadel\enums\ZitadelOutput;
use oihana\zitadel\traits\ZitadelClientTrait;

use xyz\oihana\schema\auth\User;

use org\schema\constants\Schema;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

use function oihana\core\container\resolveDependency;

/**
 * Reusable cutter for a user's authentication chain.
 *
 * Invalidates every active access token and refresh token of a given
 * user in two coordinated steps :
 *
 * 1. Sets `user.tokensInvalidBefore` on the Arango user row to the
 *    current epoch-seconds timestamp. The authentication middleware
 *    rejects every subsequent request whose JWT `iat` falls before
 *    this cutoff with a `401`, even if the token is still
 *    cryptographically valid.
 *
 * 2. Runs a lock + immediate-unlock dance against the Zitadel
 *    Management API. The lock invalidates every active refresh
 *    token the user holds on the IdP side
 *    (Zitadel ≥ 2.17.3 / CVE-2023-22492). The unlock is run
 *    right after so the user can re-login normally through the
 *    standard authorization flow.
 *
 * Both steps are best-effort. An Arango failure is logged and the
 * method returns `false` ; a Zitadel failure is logged at the
 * appropriate level (`warning` / `error` / `critical`) but does NOT
 * propagate — the Arango cutoff alone is enough to protect the API
 * surface, and the controller must not surface a `500` to the admin
 * just because the IdP is hiccuping.
 *
 * Designed to be composed by controllers handling the bulk session
 * revocation endpoints : `DELETE /me/sessions` (self-service "log me
 * out everywhere") and `DELETE /users/{id}/sessions` (admin "revoke
 * everything"). The matching surgical endpoints
 * (`DELETE /me/sessions/{id}` and admin equivalent) do NOT call this
 * trait — only the bulk flow needs to cut the refresh chain.
 *
 * Zitadel tells that lock as it tells one that follows too many wrong
 * passwords : with {@see self::EXPECTED_LOCKS}, it is announced first, and
 * {@see \oihana\api\auth\LoginAlerter} alerts nobody.
 *
 * Requires :
 * - {@see UsersModelTrait}    for `$usersModel` (Arango cutoff)
 * - {@see ZitadelClientTrait} for `$zitadelClient` (lock/unlock dance)
 *
 * @package oihana\api\controllers\auth\traits
 * @author  Marc Alcaraz
 */
trait UserTokensRevokerTrait
{
    use UsersModelTrait    ,
        ZitadelClientTrait ;

    /**
     * Init key for the {@see ExpectedAccountLocks} service.
     */
    public const string EXPECTED_LOCKS = 'expectedLocks' ;

    /**
     * Where the lock is announced ; `null` : it is not, and the alert of the locks takes it for a true one.
     */
    protected ?ExpectedAccountLocks $expectedLocks = null ;

    /**
     * Backoff delays (milliseconds) between unlock retry attempts.
     *
     * The array length defines the total number of attempts (one
     * entry = one wait *before* the next attempt). The last entry
     * is never slept on — once the last attempt has been made the
     * loop exits whatever the outcome.
     *
     * Declared as a writable property rather than a `const` so test
     * fixtures can override it to `[ 0 , 0 , 0 ]` and keep the loop
     * deterministic without sleeping for real.
     *
     * @var int[]
     */
    protected array $unlockRetryDelaysMs = [ 100 , 500 , 2000 ] ;

    /**
     * Sets where the locks are announced.
     *
     * @param array<string, mixed> $init      The options : {@see self::EXPECTED_LOCKS}.
     * @param Container|null       $container The container the service is read from.
     *
     * @return static
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    protected function initializeExpectedLocks( array $init , ?Container $container ) :static
    {
        $this->expectedLocks = resolveDependency( $init[ self::EXPECTED_LOCKS ] ?? null , $container ) ;

        return $this ;
    }

    /**
     * Invalidates every active access and refresh token of the user.
     *
     * Runs the two-step cut described in the trait docblock.
     * Best-effort by design : the Arango step is the primary
     * protection guarantee, the Zitadel step is the IdP-side reach.
     *
     * @param string $userKey ArangoDB `_key` of the user document
     *                        (NOT the Zitadel identifier).
     *
     * @return bool `true` when the Arango cutoff has been written
     *              successfully — the minimum protection guarantee
     *              of the flow. `false` when the Arango write itself
     *              failed ; the caller can decide to render a `500`
     *              in that case.
     */
    protected function revokeAllUserTokens( string $userKey ) :bool
    {
        if( $userKey === '' || $this->usersModel === null )
        {
            $this->logger?->warning( 'revokeAllUserTokens: missing $userKey or $usersModel — skipped.' ) ;
            return false ;
        }

        $identifier = $this->resolveUserIdentifier( $userKey ) ;
        $arangoOk   = $this->stampTokensInvalidBefore( $userKey ) ;

        $this->cutZitadelRefreshChain( $userKey , $identifier ) ;

        return $arangoOk ;
    }

    /**
     * Runs a single `unlockUser` attempt and retries on transient
     * failure with the {@see $unlockRetryDelaysMs} backoff schedule.
     *
     * A `200` on any attempt is a success, and so is the refusal that
     * tells that the user is not locked : an earlier attempt unlocked it,
     * and its answer was lost. Any other outcome (`5xx`, transport error,
     * `no_token`) triggers a wait + retry until the schedule is
     * exhausted.
     *
     * @param string $identifier Zitadel user identifier.
     *
     * @return bool `true` when one of the attempts succeeded (or the
     *              user was already unlocked) ; `false` when every
     *              attempt failed and the user is left locked.
     */
    private function attemptUnlockWithRetry( string $identifier ) :bool
    {
        if( $this->zitadelClient === null )
        {
            return false ;
        }

        $count = count( $this->unlockRetryDelaysMs ) ;

        foreach( $this->unlockRetryDelaysMs as $i => $delayMs )
        {
            $result = $this->zitadelClient->unlockUser( $identifier ) ;

            $ok = ( $result[ ZitadelOutput::SUCCESS ] ?? false )
               || $this->isLockStateRefusal( $result , ZitadelErrorId::USER_NOT_LOCKED ) ;

            if( $ok )
            {
                return true ;
            }

            // Sleep before the next attempt ; never after the last one
            if( $i < $count - 1 && $delayMs > 0 )
            {
                usleep( $delayMs * 1000 ) ;
            }
        }

        return false ;
    }

    /**
     * Orchestrates the Zitadel side of the cut : lock + retry-unlock.
     *
     * Bails out silently when the {@see ZitadelClient} is not wired
     * (legacy callers) or when the user has no resolvable Zitadel
     * identifier (orphan / pre-Zitadel rows). In both cases the
     * Arango `tokensInvalidBefore` cutoff already gives the API
     * surface its protection ; the IdP-side cut is best-effort.
     *
     * A user that is locked already, or deactivated, is treated as
     * managed by another admin and left untouched (no unlock attempted)
     * to avoid clobbering an external gesture.
     *
     * @param string      $userKey    Arango `_key` of the user, for log context only.
     * @param string|null $identifier Zitadel user identifier, or null when unresolvable.
     *
     * @return void
     */
    private function cutZitadelRefreshChain( string $userKey , ?string $identifier ) :void
    {
        if( $this->zitadelClient === null )
        {
            $this->logger?->info
            (
                "revokeAllUserTokens: no ZitadelClient wired, skipping lock/unlock for user $userKey. "
                . "Local tokensInvalidBefore cutoff stays in effect."
            ) ;
            return ;
        }

        if( $identifier === null )
        {
            $this->logger?->warning
            (
                "revokeAllUserTokens: user $userKey has no Zitadel identifier — refresh tokens will "
                . "NOT be invalidated server-side. The local tokensInvalidBefore cutoff still protects "
                . "the API surface."
            ) ;
            return ;
        }

        $this->expectedLocks?->expect( $identifier ) ;

        $lockResult   = $this->zitadelClient->lockUser( $identifier ) ;
        $lockStatus   = $lockResult[ ZitadelOutput::STATUS  ] ?? 0     ;
        $lockSuccess  = $lockResult[ ZitadelOutput::SUCCESS ] ?? false ;

        if( !$lockSuccess )
        {
            $this->expectedLocks?->take( $identifier ) ; // no lock was set : the next one is a true one
        }

        if( $this->isLockStateRefusal( $lockResult , ZitadelErrorId::USER_NOT_LOCKABLE ) )
        {
            $this->logger?->warning
            (
                "revokeAllUserTokens: user $identifier was already locked or deactivated on Zitadel — "
                . "abstaining from unlock to avoid clobbering an external admin gesture. That state already "
                . "keeps its refresh tokens from being used; local tokensInvalidBefore cutoff stays in effect."
            ) ;
            return ;
        }

        if( !$lockSuccess )
        {
            $errorTag = $lockResult[ ZitadelOutput::ERROR ] ?? '?' ;

            $this->logger?->error
            (
                "revokeAllUserTokens: Zitadel lockUser($identifier) failed "
                . "(status=$lockStatus, error=$errorTag). Refresh tokens NOT invalidated server-side; "
                . "local tokensInvalidBefore cutoff in effect as fallback."
            ) ;
            return ;
        }

        if( !$this->attemptUnlockWithRetry( $identifier ) )
        {
            $this->logger?->critical
            (
                "revokeAllUserTokens: Zitadel unlockUser($identifier) FAILED after "
                . count( $this->unlockRetryDelaysMs ) . " attempts. USER IS LOCKED ON ZITADEL — "
                . "manual unlock required. Local tokensInvalidBefore was set; refresh tokens "
                . "are invalidated."
            ) ;
        }
    }

    /**
     * Tells whether Zitadel refused a lock, or an unlock, for the state of the user : what was asked is done already.
     *
     * Zitadel answers a `400`, as to a request that is wrong : the identifier of the error tells them apart. The `409` some
     * versions could answer is accepted too.
     *
     * @param array<string, mixed> $result  What the client of Zitadel gave back.
     * @param string               $errorId The identifier expected ({@see ZitadelErrorId}).
     *
     * @return bool Whether the state of the user is the reason.
     */
    private function isLockStateRefusal( array $result , string $errorId ) :bool
    {
        return ( $result[ ZitadelOutput::STATUS ] ?? 0 ) === HttpStatusCode::CONFLICT
            || ZitadelErrorId::bodyMatchesAny( $result[ ZitadelOutput::RAW_BODY ] ?? Char::EMPTY , [ $errorId ] ) ;
    }

    /**
     * Loads the user row and reads its Zitadel identifier.
     *
     * Best-effort : any load failure is logged at `warning` level
     * and the method returns `null`, letting the caller proceed
     * with the Arango cutoff in isolation.
     *
     * @param string $userKey Arango `_key` of the user document.
     *
     * @return string|null Zitadel user identifier, or `null` when
     *                     the row is missing / unloadable / has no
     *                     identifier.
     */
    private function resolveUserIdentifier( string $userKey ) :?string
    {
        if( $this->usersModel === null )
        {
            return null ;
        }

        try
        {
            $user = $this->usersModel->get
            ([
                Arango::KEY   => Schema::_KEY ,
                Arango::VALUE => $userKey ,
            ]) ;

            $identifier = is_object( $user ) ? ( $user->identifier ?? null ) : null ;

            return is_string( $identifier ) && $identifier !== '' ? $identifier : null ;
        }
        catch( Throwable $e )
        {
            $this->logger?->warning
            (
                "revokeAllUserTokens: failed to load user $userKey to resolve Zitadel identifier: "
                . $e->getMessage()
            ) ;
            return null ;
        }
    }

    /**
     * Writes `tokensInvalidBefore = now` on the user row.
     *
     * Single source of truth for the cutoff write ; any later
     * comparison side (the authentication middleware) reads the
     * field through {@see User::TOKENS_INVALID_BEFORE} so the shape
     * stays in sync.
     *
     * Best-effort : any database failure is logged at `warning`
     * level and the method returns `false`.
     *
     * @param string $userKey Arango `_key` of the user document.
     *
     * @return bool `true` when the update was issued ; `false` when
     *              the underlying call threw.
     */
    private function stampTokensInvalidBefore( string $userKey ) :bool
    {
        if( $this->usersModel === null )
        {
            return false ;
        }

        try
        {
            $this->usersModel->update
            ([
                Arango::KEY   => Schema::_KEY ,
                Arango::VALUE => $userKey ,
                Arango::DOC   =>
                [
                    User::TOKENS_INVALID_BEFORE => time() ,
                ] ,
            ]) ;

            return true ;
        }
        catch( Throwable $e )
        {
            $this->logger?->warning
            (
                "revokeAllUserTokens: failed to set tokensInvalidBefore on user $userKey: "
                . $e->getMessage()
            ) ;
            return false ;
        }
    }
}
