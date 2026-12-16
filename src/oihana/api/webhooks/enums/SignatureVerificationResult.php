<?php

namespace oihana\api\webhooks\enums;

use oihana\reflect\traits\ConstantsTrait;

/**
 * Outcome of {@see \oihana\api\webhooks\ZitadelSignatureVerifier::verify()}.
 *
 * Each constant maps a distinct rejection reason so the caller can audit-log
 * the exact cause without relying on ad-hoc string matching. `VALID` is the
 * only positive outcome — anything else means the request must be refused.
 *
 * @package oihana\api\webhooks\enums
 * @author  Marc Alcaraz
 */
class SignatureVerificationResult
{
    use ConstantsTrait ;

    /**
     * Header is well-formed and fresh but the HMAC does not match the
     * expected value. Either the body was tampered with in transit or
     * the verifier was configured with the wrong shared secret.
     */
    public const string BAD_SIGNATURE = 'bad_signature' ;

    /**
     * Signature header present but unparseable (missing `t` / `v1` parts,
     * non-numeric timestamp, non-hex signature, etc.).
     */
    public const string MALFORMED_HEADER = 'malformed_header' ;

    /**
     * No signature header at all (or empty value).
     */
    public const string MISSING_HEADER = 'missing_header' ;

    /**
     * Header is well-formed but the timestamp is outside the accepted
     * replay-protection window. Either the request is too old (replay
     * attempt) or the clocks are skewed by more than
     * {@see \oihana\api\webhooks\ZitadelSignatureVerifier::DEFAULT_MAX_AGE}.
     */
    public const string STALE_TIMESTAMP = 'stale_timestamp' ;

    /**
     * The signature header is present, well-formed, fresh and matches the expected HMAC.
     */
    public const string VALID = 'valid' ;
}
