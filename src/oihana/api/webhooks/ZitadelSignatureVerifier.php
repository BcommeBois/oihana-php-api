<?php

namespace oihana\api\webhooks;

use oihana\api\webhooks\enums\SignatureVerificationResult;
use oihana\enums\Char;
use oihana\enums\HashAlgorithm;

use function oihana\core\strings\parseParameters;
use function oihana\http\helpers\signatures\verifyHmacSignature;

/**
 * HMAC-SHA256 signature verifier for Zitadel V2 webhook *Targets*.
 *
 * Each REST Webhook target configured with a JSON payload type is signed
 * by Zitadel with a shared secret and the signature is shipped in a
 * dedicated header. The signed string is the unix timestamp and the raw
 * request body, separated by a dot:
 *
 *     ZITADEL-Signature: t=<unix_ts>,v1=<hmac_sha256_hex>
 *     signed_string     = "<unix_ts>.<raw_body>"
 *
 * The verifier rejects any of the following:
 *  - no signature header at all,
 *  - malformed header (missing `t` / `v1`, non-numeric timestamp, non-hex signature),
 *  - stale timestamp (older than {@see self::$maxAge} — replay protection),
 *  - signature that does not match the expected HMAC.
 *
 * The envelope parsing is delegated to {@see \oihana\core\strings\parseParameters()}
 * and the HMAC verification to {@see \oihana\http\helpers\signatures\verifyHmacSignature()},
 * whose byte comparison is constant-time (safe against timing-side-channel
 * attacks). Only the Zitadel-specific framing (header key names, the
 * `<timestamp>.<body>` signed string, the replay window) lives here.
 *
 * The class is intentionally framework-agnostic: it takes a raw body
 * string and a header value rather than a PSR-7 request, so it can be
 * exercised straight from unit tests or replay tooling.
 *
 * @package oihana\api\webhooks
 * @author  Marc Alcaraz
 */
class ZitadelSignatureVerifier
{
    /**
     * Default name of the signature header sent by Zitadel.
     */
    public const string DEFAULT_HEADER_NAME = 'ZITADEL-Signature' ;

    /**
     * Default replay window in seconds (5 minutes — matches Stripe's default).
     */
    public const int DEFAULT_MAX_AGE = 300 ;

    /**
     * Header segment key for the signature value.
     */
    public const string SIGNATURE_KEY = 'v1' ;

    /**
     * Header segment key for the unix timestamp.
     */
    public const string TIMESTAMP_KEY = 't' ;

    /**
     * Builds a new verifier.
     *
     * @param string $secret      Shared HMAC secret obtained when the
     *                            Cible was created in the Zitadel console.
     * @param int    $maxAge      Replay window in seconds. Anything older
     *                            than this — or that far in the future —
     *                            is rejected. Default 300.
     * @param string $headerName  Override of the signature header name.
     *                            Useful for tests and for forward-compat
     *                            should Zitadel ever rename the header.
     */
    public function __construct
    (
        private readonly string $secret ,
        private readonly int    $maxAge     = self::DEFAULT_MAX_AGE ,
        private readonly string $headerName = self::DEFAULT_HEADER_NAME
    )
    {}

    /**
     * Returns the configured signature header name. Useful when the caller
     * wants to read the matching header off a PSR-7 request:
     *
     * ```php
     * $value = $request->getHeaderLine( $verifier->getHeaderName() ) ;
     * ```
     */
    public function getHeaderName() :string
    {
        return $this->headerName ;
    }

    /**
     * Verifies the signature against the raw body.
     *
     * @param string      $rawBody          The request body, exactly as
     *                                      received over the wire (NOT
     *                                      a re-serialised JSON — that
     *                                      would alter byte order and
     *                                      whitespace and break the HMAC).
     * @param string|null $signatureHeader  Value of the signature header.
     *                                      Pass `null` if the header is
     *                                      absent — it is treated as
     *                                      {@see SignatureVerificationResult::MISSING_HEADER}.
     */
    public function verify( string $rawBody , ?string $signatureHeader ) :string
    {
        if( $signatureHeader === null || trim( $signatureHeader ) === '' )
        {
            return SignatureVerificationResult::MISSING_HEADER ;
        }

        $parsed = $this->parseHeader( $signatureHeader ) ;

        if( $parsed === null )
        {
            return SignatureVerificationResult::MALFORMED_HEADER ;
        }

        [ $timestamp , $signature ] = $parsed ;

        if( abs( time() - $timestamp ) > $this->maxAge )
        {
            return SignatureVerificationResult::STALE_TIMESTAMP ;
        }

        $signed = $timestamp . Char::DOT . $rawBody ;

        if( !verifyHmacSignature( $signed , $signature , $this->secret , HashAlgorithm::SHA256 ) )
        {
            return SignatureVerificationResult::BAD_SIGNATURE ;
        }

        return SignatureVerificationResult::VALID ;
    }

    /**
     * Parses `t=<int>,v1=<hex>` → `[ timestamp, signature ]`, or `null`
     * if any required segment is missing or malformed.
     *
     * @return array{0:int,1:string}|null
     */
    private function parseHeader( string $header ) :?array
    {
        $params = parseParameters( $header , Char::COMMA , Char::EQUAL ) ;

        $timestamp = $params[ self::TIMESTAMP_KEY ] ?? null ;
        $signature = $params[ self::SIGNATURE_KEY ] ?? null ;

        if( $timestamp === null || !ctype_digit( $timestamp ) )
        {
            return null ;
        }

        if( $signature === null || !ctype_xdigit( $signature ) )
        {
            return null ;
        }

        return [ (int) $timestamp , $signature ] ;
    }
}
