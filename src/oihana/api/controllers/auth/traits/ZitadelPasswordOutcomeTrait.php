<?php

namespace oihana\api\controllers\auth\traits;

use oihana\api\controllers\auth\enums\ZitadelPasswordBranch;
use oihana\enums\http\HttpStatusCode;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

use oihana\zitadel\enums\ZitadelError;
use oihana\zitadel\enums\ZitadelErrorId;
use oihana\zitadel\enums\ZitadelMessageKeyword;
use oihana\zitadel\enums\ZitadelOutcome;
use oihana\zitadel\enums\ZitadelOutput;

/**
 * Translates an answer from Zitadel into the answer of a password surface.
 *
 * ### Why this translation is written down rather than guessed
 *
 * The API stores no password : when somebody sets one, Zitadel records it, and all the API
 * does is turn Zitadel's answer into its own. That turn is not obvious, and the reason is
 * **Zitadel answers the same status for unrelated things** :
 *
 * - **400** covers both a verification code it refused — expired, already consumed,
 *   malformed — and a password that breaks the policy. Only the body tells them apart, so
 *   the first becomes **410 Gone** (« ask for a new link », the caller can act) and the
 *   second a **400** carrying Zitadel's own message verbatim.
 * - **401 / 403** covers both a refused verification code — by far the frequent one — and
 *   our own service account no longer being accepted. The second is a **502**, because
 *   nothing the caller does will fix a rotated key that was not redeployed.
 *
 * Everything else is plumbing : a transport failure or a missing service account never
 * reached Zitadel (**502**), a 5xx says its instance is degraded (**502**), and an
 * unknown status is surfaced as **502** so a contract drift shows up instead of being
 * swallowed.
 *
 * ### What each surface keeps for itself
 *
 * Three surfaces translate : accepting an invitation, confirming a password reset, and
 * changing one's own password from `/me`. **Five of the seven branches are the same for the
 * three** ; the two that are not are the two ambiguous statuses above, and each surface
 * answers them through a hook :
 *
 * - {@see zitadelRefusalOutcome()} — what a 401/403 that is **not** the service account
 *   means here. The invitation and the reset answer `410`, because a refused code is what
 *   it usually is. `/me` has no verification code at all, so it keeps the default `null`
 *   and the refusal stays a `502`.
 * - {@see zitadelBadRequestOutcome()} — what the ambiguous 400 means here when it is not a
 *   policy violation. The invitation and the reset ask {@see isVerificationCodeError()} and
 *   answer `410` ; `/me` asks whether the **current** password was wrong and answers `401`.
 *
 * 🚨 **The three outcome vocabularies do not merge.** Each surface documents its own nine
 * codes for its own callers, and `/me` has one the others do not — a wrong current password.
 * The composing class states the six shared codes through {@see zitadelOutcomes()}, and the
 * two surface-specific ones travel inside the hooks.
 *
 * @package oihana\api\controllers\auth\traits
 * @author  Marc Alcaraz
 */
trait ZitadelPasswordOutcomeTrait
{
    /**
     * The details of a refusal when Zitadel sends no message of its own.
     */
    public const string PASSWORD_REJECTED = 'Password rejected by identity provider.' ;

    /**
     * The part of a refusal of Zitadel that says the service account of the API is no longer
     * accepted (gRPC code 16, `Unauthenticated`), read in lower case.
     */
    private const string UNAUTHENTICATED_MARK = 'unauthenticat' ;

    /**
     * The outcome codes this surface answers with, for the six branches it shares.
     *
     * Declared by the composing class rather than read off a constant : the three surfaces
     * document their codes for their own callers, and a shared vocabulary would make each
     * contract less readable, not more.
     *
     * @return array{
     *     success         : string ,
     *     unreachable     : string ,
     *     serverError     : string ,
     *     unauthenticated : string ,
     *     passwordPolicy  : string ,
     *     other           : string
     * }
     */
    abstract protected function zitadelOutcomes() :array ;

    /**
     * Audits a translated answer of Zitadel, then answers it : `204` when the password was
     * recorded, otherwise the refusal with its message and its outcome code.
     *
     * The three password surfaces end the same way once they hold their translated outcome ;
     * what each does before — its own reading of the outcome, its side effects on success —
     * stays in the surface. The composing class provides `writeAudit()`
     * ({@see PasswordOutcomeAuditTrait}), `failWithReason()` ({@see FailWithReasonTrait}) and
     * `extractZitadelMessage()` (`ZitadelOutcomeTrait`).
     *
     * @param Request|null         $request  The PSR-7 request.
     * @param Response|null        $response The PSR-7 response the route received.
     * @param string               $userId   The user the audit names.
     * @param array<string, mixed> $mapped   The translated outcome, from {@see mapZitadelOutcome()}.
     * @param array<string, mixed> $result   The raw answer of Zitadel.
     *
     * @return Response|null `204`, or the refusal.
     */
    protected function answerPasswordOutcome
    (
        ?Request  $request ,
        ?Response $response ,
        string    $userId ,
        array     $mapped ,
        array     $result
    )
    :?Response
    {
        $this->writeAudit
        (
            request        : $request ,
            userId         : $userId ,
            status         : $mapped[ ZitadelOutcome::CODE ] ,
            outcome        : $mapped[ ZitadelOutcome::OUTCOME ] ,
            zitadelStatus  : $result[ ZitadelOutput::STATUS ] ?? 0 ,
            zitadelMessage : $this->extractZitadelMessage( $result )
        ) ;

        if( $mapped[ ZitadelOutcome::CODE ] === HttpStatusCode::NO_CONTENT )
        {
            return $response?->withStatus( HttpStatusCode::NO_CONTENT ) ;
        }

        return $this->failWithReason
        (
            $request ,
            $response ,
            $mapped[ ZitadelOutcome::CODE ] ,
            $mapped[ ZitadelOutcome::MESSAGE ] ?? self::PASSWORD_REJECTED ,
            $mapped[ ZitadelOutcome::OUTCOME ]
        ) ;
    }

    /**
     * Tells a refused verification code from a password-policy violation, in a 400 body.
     *
     * Two stages, in this order : the **stable Zitadel error identifiers** first — audited
     * against `zitadel/zitadel @ main` on 2026-04-28 — then a keyword fallback on the
     * lowercased body, for the messages that carry no identifier.
     *
     * @param string $rawBody           The body as Zitadel sent it.
     * @param string $lowercaseRawBody  The same body, lowercased, for the keyword stage.
     *
     * @return bool `true` when the body is about the verification code.
     */
    protected function isVerificationCodeError( string $rawBody , string $lowercaseRawBody ) :bool
    {
        if( ZitadelErrorId::bodyMatchesAny( $rawBody , ZitadelErrorId::VERIFICATION_CODE_FAILURE_IDS ) )
        {
            return true ;
        }

        return ZitadelMessageKeyword::bodyMatchesAny
        (
            $lowercaseRawBody ,
            ZitadelMessageKeyword::VERIFICATION_CODE_FAILURE
        ) ;
    }

    /**
     * Turns Zitadel's answer into this surface's answer.
     *
     * @param array<array-key, mixed> $result The answer of the Zitadel client.
     *
     * @return array{ code: int , message: ?string , outcome: string } The outcome : an HTTP
     * status, a machine-readable code, and a message for the caller.
     */
    protected function mapZitadelOutcome( array $result ) :array
    {
        $outcomes = $this->zitadelOutcomes() ;

        if( ( $result[ ZitadelOutput::SUCCESS ] ?? false ) === true )
        {
            return ZitadelOutcome::create
            (
                HttpStatusCode::NO_CONTENT ,
                $outcomes[ ZitadelPasswordBranch::SUCCESS ] ,
            ) ;
        }

        $status   = (int)    ( $result[ ZitadelOutput::STATUS   ] ?? 0  ) ;
        $rawBody  = (string) ( $result[ ZitadelOutput::RAW_BODY ] ?? '' ) ;
        $error    = (string) ( $result[ ZitadelOutput::ERROR    ] ?? '' ) ;
        $bodyText = strtolower( $rawBody ) ;

        // Transport / token failure — never reached Zitadel, or did not get an HTTP
        // response back.
        if( $error === ZitadelError::TRANSPORT_ERROR || $error === ZitadelError::NO_TOKEN || $error === ZitadelError::NO_CLIENT )
        {
            return ZitadelOutcome::create
            (
                HttpStatusCode::BAD_GATEWAY ,
                $outcomes[ ZitadelPasswordBranch::UNREACHABLE ] ,
                'Identity provider unreachable.' ,
            ) ;
        }

        // Zitadel server-side error.
        if( $status >= 500 )
        {
            return ZitadelOutcome::create
            (
                HttpStatusCode::BAD_GATEWAY ,
                $outcomes[ ZitadelPasswordBranch::SERVER_ERROR ] ,
                'Identity provider error.' ,
            ) ;
        }

        // 401 / 403 — either our own Bearer service account was rejected (means our API
        // config is broken), or the surface has its own reading of the refusal.
        if( $status === HttpStatusCode::UNAUTHORIZED || $status === HttpStatusCode::FORBIDDEN )
        {
            // gRPC code 16 — the API's service account is no longer accepted. Surface as
            // 502 so it is not confused with a user-correctable problem.
            if( !str_contains( $bodyText , self::UNAUTHENTICATED_MARK ) )
            {
                $own = $this->zitadelRefusalOutcome( $rawBody , $bodyText ) ;

                if( isset( $own ) )
                {
                    return $own ;
                }
            }

            return ZitadelOutcome::create
            (
                HttpStatusCode::BAD_GATEWAY ,
                $outcomes[ ZitadelPasswordBranch::UNAUTHENTICATED ] ,
                'Identity provider authentication failed.' ,
            ) ;
        }

        // 400 — ambiguous : the surface reads the body first, and what is left is a
        // password-policy violation, whose message is forwarded verbatim.
        if( $status === HttpStatusCode::BAD_REQUEST )
        {
            $own = $this->zitadelBadRequestOutcome( $rawBody , $bodyText ) ;

            if( isset( $own ) )
            {
                return $own ;
            }

            return ZitadelOutcome::create
            (
                HttpStatusCode::BAD_REQUEST ,
                $outcomes[ ZitadelPasswordBranch::PASSWORD_POLICY ] ,
                $this->extractZitadelMessage( $result ) ?? self::PASSWORD_REJECTED ,
            ) ;
        }

        // Any other unexpected status — surface as 502 to signal a misconfiguration or a
        // Zitadel contract change.
        return ZitadelOutcome::create
        (
            HttpStatusCode::BAD_GATEWAY ,
            $outcomes[ ZitadelPasswordBranch::OTHER ] ,
            'Unexpected identity provider response.' ,
        ) ;
    }

    /**
     * What the ambiguous 400 means on this surface, when it is not a policy violation.
     *
     * @param string $rawBody  The body as Zitadel sent it.
     * @param string $bodyText The same body, lowercased.
     *
     * @return array{ code: int , message: ?string , outcome: string }|null The outcome, or
     * `null` to let it be a policy violation.
     */
    protected function zitadelBadRequestOutcome( string $rawBody , string $bodyText ) :?array
    {
        return null ;
    }

    /**
     * What a 401/403 that is not the service account means on this surface.
     *
     * @param string $rawBody  The body as Zitadel sent it.
     * @param string $bodyText The same body, lowercased.
     *
     * @return array{ code: int , message: ?string , outcome: string }|null The outcome, or
     * `null` to keep the refusal a 502.
     */
    protected function zitadelRefusalOutcome( string $rawBody , string $bodyText ) :?array
    {
        return null ;
    }
}
