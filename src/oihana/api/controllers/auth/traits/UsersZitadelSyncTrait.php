<?php

namespace oihana\api\controllers\auth\traits;

use Throwable;

use oihana\api\enums\ApiReason;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\Output;
use oihana\zitadel\enums\ZitadelOutput;
use oihana\zitadel\schema\constants\Zitadel;

use org\schema\constants\Schema;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

use function oihana\masking\maskEmailPartially;

/**
 * Zitadel synchronisation steps for {@see \oihana\api\controllers\auth\UsersController}.
 *
 * Keeps the two OIDC-sync steps of the user lifecycle out of the controller
 * body : enriching a creation with the Zitadel user id
 * ({@see self::enrichWithZitadel()}), and pushing a name change to the Zitadel
 * human profile on update ({@see self::syncIdentityToZitadel()}).
 *
 * Relies on the host class exposing `$this->zitadelClient` (see
 * {@see \oihana\zitadel\traits\ZitadelClientTrait}), `$this->logger`, and the
 * inherited `fail()` responder.
 *
 * @package oihana\api\controllers\auth\traits
 * @author  Marc Alcaraz
 */
trait UsersZitadelSyncTrait
{
    /**
     * Enrich the request body with the Zitadel user identifier.
     *
     * If no `identifier` is already in the body, this method resolves the user
     * in Zitadel — matching an existing account by email, or creating a fresh
     * one — and injects the resulting user ID into the request's parsed body.
     * The caller checks beforehand that the Zitadel client exists.
     *
     * When Zitadel was asked and gave no user ID — `createUser` refused, or a
     * match came back without an id — the third element is `true` : the caller
     * must not insert the user, who could never log in. A body without email
     * asks Zitadel nothing and is left to the model validation.
     *
     * @param Request|null $request The incoming request.
     *
     * @return array{0: Request|null, 1: string|null, 2: bool} A tuple of the
     *         potentially modified request, the Zitadel `state` of a pre-existing
     *         account matched by email (e.g. `USER_STATE_ACTIVE`), and whether
     *         Zitadel refused to give a user ID. The state is `null` when no
     *         enrichment happened or when a brand-new account was created — only
     *         an existing match carries a state worth reacting to.
     */
    private function enrichWithZitadel( ?Request $request ) :array
    {
        if( !$this->zitadelClient || !$request )
        {
            return [ $request , null , false ] ;
        }

        $body = $request->getParsedBody() ;

        if( !is_array( $body ) )
        {
            return [ $request , null , false ] ;
        }

        // Skip if identifier is already provided
        if( !empty( $body[ Schema::IDENTIFIER ] ?? null ) )
        {
            return [ $request , null , false ] ;
        }

        $email     = $body[ Schema::EMAIL      ] ?? '' ;
        $firstName = $body[ Schema::GIVEN_NAME  ] ?? '' ;
        $lastName  = $body[ Schema::FAMILY_NAME ] ?? '' ;

        if( empty( $email ) )
        {
            return [ $request , null , false ] ;
        }

        // Try to find existing user in Zitadel
        $zitadelUser = $this->zitadelClient->findUserByEmail( $email ) ;

        if( $zitadelUser )
        {
            // The Management v1 `users/_search` result carries the user id
            // in `id`. `userId` is the v2 create-response shape — accepted
            // too so the link survives an upstream payload-shape change.
            $resolvedIdentifier = $zitadelUser->id ?? $zitadelUser->{ Zitadel::USER_ID } ?? null ;

            if( !$resolvedIdentifier )
            {
                $this->logger?->warning( 'Zitadel findUserByEmail(' . maskEmailPartially( $email ) . ') returned a payload without an id — the user is not created.' ) ;
                return [ $request , null , true ] ;
            }

            $body[ Schema::IDENTIFIER ] = $resolvedIdentifier ;

            // Surface the existing account's state so the caller can skip a
            // redundant invitation when the user is already active.
            return [ $request->withParsedBody( $body ) , (string) ( $zitadelUser->state ?? '' ) , false ] ;
        }
        else
        {
            // Create the Zitadel user via the v2 User API with a verified
            // email and NO credential. The v2 endpoint does not put the
            // user in INITIAL state, so Zitadel stays silent (no init
            // mail, no verification mail). The activation flow is fully
            // driven by our own invitation pipeline — when the user
            // follows the MJML invitation link they hit the Zitadel
            // password-reset endpoint and pick their first real password.
            $created = $this->zitadelClient->createUser
            (
                $email ,
                $firstName ,
                $lastName ,
                isEmailVerified: true
            ) ;

            $resolvedIdentifier = $created?->{ Zitadel::USER_ID } ?? null ;

            if( !$resolvedIdentifier )
            {
                // Both findUserByEmail and createUser came back empty. A user
                // inserted now would have no Zitadel identifier : it could
                // not log in, nor be invited, nor be created again under the
                // same email. The detailed root cause is in the request()
                // error log (HTTP status + response body).
                $this->logger?->warning( 'Zitadel createUser(' . maskEmailPartially( $email ) . ') returned null — the user is not created. Check the preceding `ZitadelClient: POST … → HTTP …` log for the rejection reason.' ) ;
                return [ $request , null , true ] ;
            }

            $body[ Schema::IDENTIFIER ] = $resolvedIdentifier ;
        }

        // A freshly created account carries no actionable state — it still
        // needs the invitation to set a first password.
        return [ $request->withParsedBody( $body ) , null , false ] ;
    }

    /**
     * Synchronises the `givenName` / `familyName` change from a PATCH
     * body to the Zitadel human profile, before letting the parent
     * Arango update run.
     *
     * Returns `null` when the caller should proceed with the parent
     * PATCH (no identity change requested, no Zitadel binding, or
     * Zitadel update succeeded). Returns a 502 {@see Response} when
     * Zitadel rejected the update, and a 503 when the user is bound to
     * Zitadel but the client is not configured — the parent PATCH must
     * be skipped in both cases so Arango never drifts ahead of the OIDC
     * profile.
     *
     * Decision matrix :
     *
     * - Body has neither `givenName` nor `familyName`        → null (no-op)
     * - Body field present but empty / too long              → null (let parent::patch return 422)
     * - Body values strictly equal current                   → null (no Zitadel call)
     * - `current.identifier` missing                         → null (never bound to Zitadel)
     * - `current.identifier` present, no Zitadel client      → 503 + `zitadel_not_configured`
     * - Zitadel call throws or returns non-success           → 502 + `zitadel_sync_failed`
     * - Zitadel call returns 2xx                             → null (caller proceeds with Arango)
     *
     * @param Request|null  $request  The current PSR-7 request.
     * @param Response|null $response The current PSR-7 response.
     * @param mixed         $body     The parsed body (raw — usually array).
     * @param object|null   $current  The hydrated target user (FULL skin).
     *
     * @return Response|null `null` to proceed, a 502 Response on Zitadel failure.
     */
    private function syncIdentityToZitadel
    (
        ?Request  $request  ,
        ?Response $response ,
        mixed     $body     ,
        ?object   $current  ,
    )
    :?Response
    {
        if( !is_array( $body ) || $current === null )
        {
            return null ;
        }

        $hasGiven  = array_key_exists( Schema::GIVEN_NAME  , $body ) ;
        $hasFamily = array_key_exists( Schema::FAMILY_NAME , $body ) ;

        if( !$hasGiven && !$hasFamily )
        {
            return null ;
        }

        $bodyGiven  = $hasGiven  ? $body[ Schema::GIVEN_NAME  ] : null ;
        $bodyFamily = $hasFamily ? $body[ Schema::FAMILY_NAME ] : null ;

        // Pre-check basic shape — invalid values (empty, too long) are
        // left for `parent::patch` to reject with a standard 422 from
        // the model `RULES` block. Skipping Zitadel here keeps the
        // error surface coherent : one validation source of truth, no
        // 502 noise on a body that was malformed to begin with.
        $isValidName = static fn( mixed $v ) :bool =>
            is_string( $v ) && $v !== '' && mb_strlen( $v ) <= 100 ;

        if( $hasGiven  && !$isValidName( $bodyGiven  ) )
        {
            return null ;
        }

        if( $hasFamily && !$isValidName( $bodyFamily ) )
        {
            return null ;
        }

        $currentGiven  = (string) ( $current->{Schema::GIVEN_NAME}  ?? '' ) ;
        $currentFamily = (string) ( $current->{Schema::FAMILY_NAME} ?? '' ) ;

        $changed =
               ( $hasGiven  && $bodyGiven  !== $currentGiven  )
            || ( $hasFamily && $bodyFamily !== $currentFamily ) ;

        if( !$changed )
        {
            return null ;
        }

        $identifier = $current->{ Schema::IDENTIFIER } ?? null ;

        if( !is_string( $identifier ) || $identifier === '' )
        {
            // Never bound to Zitadel : parent::patch updates the Arango
            // row alone.
            return null ;
        }

        if( $this->zitadelClient === null )
        {
            return $this->fail
            (
                request  : $request ,
                response : $response ,
                code     : HttpStatusCode::SERVICE_UNAVAILABLE ,
                details  : 'Zitadel client is not configured' ,
                options  : [ Output::REASON => ApiReason::ZITADEL_NOT_CONFIGURED ]
            ) ;
        }

        // Effective values to push : the body's value when it changed,
        // the current value otherwise. Sending both fields together
        // keeps Zitadel's `displayName` recompute coherent — partial
        // updates would leave a stale "given old + family new" name.
        $effectiveGiven  = $hasGiven  ? (string) $bodyGiven  : $currentGiven  ;
        $effectiveFamily = $hasFamily ? (string) $bodyFamily : $currentFamily ;

        try
        {
            $result = $this->zitadelClient->updateUserProfile
            (
                $identifier ,
                $effectiveGiven ,
                $effectiveFamily
            ) ;
        }
        catch( Throwable $e )
        {
            return $this->fail
            (
                request  : $request ,
                response : $response ,
                code     : HttpStatusCode::BAD_GATEWAY ,
                details  : 'Zitadel profile sync failed: ' . $e->getMessage() ,
                options  : [ Output::REASON => ApiReason::ZITADEL_SYNC_FAILED ]
            ) ;
        }

        if( !( $result[ ZitadelOutput::SUCCESS ] ?? false ) )
        {
            $zitadelStatus = $result[ ZitadelOutput::STATUS ] ?? '?' ;
            return $this->fail
            (
                request  : $request ,
                response : $response ,
                code     : HttpStatusCode::BAD_GATEWAY ,
                details  : "Zitadel profile sync failed (status $zitadelStatus)" ,
                options  : [ Output::REASON => ApiReason::ZITADEL_SYNC_FAILED ]
            ) ;
        }

        return null ;
    }
}
