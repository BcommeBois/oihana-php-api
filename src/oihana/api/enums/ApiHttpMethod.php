<?php

namespace oihana\api\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * Domain-specific HTTP controller method names that complement the
 * generic {@see \oihana\enums\http\HttpMethod} set with API-flavoured
 * controller method names referenced by the route DI definitions.
 *
 * Kept local to the project (and namespaced under `oihana\api\enums`)
 * rather than pushed upstream to `oihana/php-enums` because the values
 * are intimately tied to specific endpoints and would pollute the
 * generic enum with concerns that belong to this app.
 *
 * Used as the value of `Route::METHOD` in DI route definitions so the
 * route knows which controller method to dispatch to. Example :
 *
 * ```php
 * Routes::ME_SESSION_DELETE_CURRENT => fn( $c ) => new DeleteRoute
 * (
 *     $c ,
 *     [
 *         Route::CONTROLLER_ID => Controllers::ME_SESSIONS ,
 *         Route::ROUTE         => Paths::ME_SESSION_CURRENT ,
 *         Route::METHOD        => ApiHttpMethod::deleteCurrent ,
 *     ]
 * ) ;
 * ```
 *
 * @package oihana\api\enums
 * @author  Marc Alcaraz
 */
class ApiHttpMethod
{
    use ConstantsTrait ;

    /**
     * Controller method bound to `DELETE /me/sessions/current` — the
     * voluntary logout endpoint for external PKCE clients (NextJS,
     * mobile, B2B partner) that run their own logout flow and need
     * to notify the API before wiping their cookies.
     *
     * Dispatches to {@see \oihana\api\controllers\auth\MeSessionsController::deleteCurrent()}.
     */
    public const string deleteCurrent = 'deleteCurrent' ;

    /**
     * Controller method bound to `GET /logs/{id}/lines` — returns
     * a tail of the requested log file. Sits alongside the generic
     * `list` / `count` actions on the same controller.
     *
     * Dispatches to {@see \oihana\api\controllers\LogsController::lines()}.
     */
    public const string lines = 'lines' ;

    /**
     * Controller method bound to `POST /me/email/confirm` — the
     * public confirm endpoint that finalises an in-flight email
     * change for the current user (rate-limited via publicAuth).
     * Distinct from the generic `post` action that initiates the
     * change request.
     *
     * Dispatches to {@see \oihana\api\controllers\auth\MeEmailController::postConfirm()}.
     */
    public const string postConfirm = 'postConfirm' ;

    /**
     * Controller method bound to `POST /services/{id}/rotate-key`
     * and `POST /me/services/{id}/rotate-key` — mints a fresh
     * Service Account key on Zitadel and revokes the previous one.
     * Shared by the admin and self-service surfaces, only the
     * ownership check differs.
     *
     * Dispatches to {@see \oihana\api\controllers\auth\ServicesController::rotateKey()}
     * and {@see \oihana\api\controllers\auth\MeServicesController::rotateKey()}.
     */
    public const string rotateKey = 'rotateKey' ;

    /**
     * Counts a journal by slice of time — the verb behind `/history/stats`.
     */
    public const string stats = 'stats' ;

    /**
     * Adds a selection up rather than listing it — the verb behind `/summary`.
     */
    public const string summary = 'summary' ;
}
