<?php

namespace oihana\api\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * Enumeration of `$_SESSION` superglobal keys used across the
 * authentication flow controllers (login, callback, logout, …).
 *
 * Centralises the keys so they are not scattered as magic strings
 * across the controllers that read / write them. New keys are
 * added on a need basis when migrating other controllers
 * (LoginController, LogoutController, …) to this enumeration.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\enums
 */
class SessionKey
{
    use ConstantsTrait ;

    /**
     * The Zitadel `id_token` returned by the token exchange, kept
     * across the session for the logout flow which needs it as the
     * `id_token_hint` parameter on the Zitadel end-session endpoint.
     */
    public const string ID_TOKEN = 'id_token' ;

    /**
     * The PKCE `code_verifier`, generated and stored when the login
     * flow starts (`LoginController`) and consumed at the callback
     * step (`CallbackController`).
     */
    public const string PKCE_CODE_VERIFIER = 'pkce_code_verifier' ;

    /**
     * The PKCE `state` nonce, stored when the login flow starts and
     * checked against the `state` query parameter on callback as an
     * anti-CSRF guard.
     */
    public const string PKCE_STATE = 'pkce_state' ;

    /**
     * The deep-link URL the user was trying to reach before being
     * redirected to the login flow. Consumed at callback time to
     * build the final post-login redirect.
     */
    public const string POST_LOGIN_REDIRECT = 'post_login_redirect' ;
}
