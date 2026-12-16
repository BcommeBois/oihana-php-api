<?php

namespace oihana\api\controllers\auth\traits;

use oihana\enums\Output;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Thin wrapper over {@see \oihana\controllers\traits\StatusTrait::fail()}
 * that always exposes a machine-readable `reason` field at the top level
 * of the error payload.
 *
 * The NextJS UI can then switch on `body.reason` (stable, machine-only
 * vocabulary) without parsing the human-readable `details` field. The
 * full envelope produced by `fail()` is preserved:
 *
 * ```json
 * {
 *   "status"  : "clientError",
 *   "code"    : 410,
 *   "message" : "Gone",
 *   "details" : "Reset token has expired",
 *   "reason"  : "expired"
 * }
 * ```
 *
 * Shared between the validate / confirm password-reset controllers (and
 * any future auth controller that needs the same flat-reason envelope).
 *
 * Depends on {@see \oihana\controllers\traits\StatusTrait::fail()} being
 * available via the host class (always true on consumer controllers that
 * extend `oihana\controllers\Controller`).
 *
 * @package oihana\api\controllers\auth\traits
 * @author  Marc Alcaraz
 */
trait FailWithReasonTrait
{
    /**
     * Wraps {@see fail()} and pins the machine `reason` as a top-level
     * field of the error body.
     *
     * @param ?Request  $request  PSR-7 request (or null in unit tests).
     * @param ?Response $response PSR-7 response to fill (or null).
     * @param int       $code     HTTP status code returned to the caller.
     * @param string    $details  Human-readable error detail (forwarded
     *                            to the `details` field of the envelope).
     * @param string    $reason   Machine-readable reason — typically a
     *                            constant from a controller-local
     *                            `<Subject>Reason` or `<Subject>Outcome`
     *                            enum.
     */
    protected function failWithReason
    (
        ?Request  $request ,
        ?Response $response ,
        int       $code ,
        string    $details ,
        string    $reason
    )
    :?Response
    {
        return $this->fail
        (
            $request ,
            $response ,
            $code ,
            $details ,
            [ Output::REASON => $reason ]
        ) ;
    }
}
