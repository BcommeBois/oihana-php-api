<?php

namespace tests\oihana\api\webhooks;

use oihana\api\webhooks\ZitadelSignatureVerifier;
use oihana\api\webhooks\enums\SignatureVerificationResult;
use oihana\enums\HashAlgorithm;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Tests for {@see ZitadelSignatureVerifier}.
 *
 * Each rejection branch (missing / malformed / stale / bad signature) is
 * exercised independently, plus the happy path. The signature is always
 * (re)computed locally with the same HMAC formula so the tests survive
 * any implementation tweak as long as the contract remains
 * `hmac_sha256( "<t>.<body>" , secret )`.
 */
#[CoversClass( ZitadelSignatureVerifier::class )]
class ZitadelSignatureVerifierTest extends TestCase
{
    private const string SECRET = 'shhh-this-is-a-test-secret' ;

    private function verifier( int $maxAge = ZitadelSignatureVerifier::DEFAULT_MAX_AGE ) :ZitadelSignatureVerifier
    {
        return new ZitadelSignatureVerifier( self::SECRET , $maxAge ) ;
    }

    private function header( int $timestamp , string $body , string $secret = self::SECRET ) :string
    {
        $signature = hash_hmac( HashAlgorithm::SHA256 , $timestamp . '.' . $body , $secret ) ;

        return 't=' . $timestamp . ',v1=' . $signature ;
    }

    public function testValidSignatureReturnsValid() :void
    {
        $body  = '{"event_type":"user.human.password.changed","aggregate_id":"42"}' ;
        $now   = time() ;
        $value = $this->header( $now , $body ) ;

        $result = $this->verifier()->verify( $body , $value ) ;

        $this->assertSame( SignatureVerificationResult::VALID , $result ) ;
    }

    public function testNullHeaderIsMissing() :void
    {
        $result = $this->verifier()->verify( '{}' , null ) ;

        $this->assertSame( SignatureVerificationResult::MISSING_HEADER , $result ) ;
    }

    public function testEmptyHeaderIsMissing() :void
    {
        $result = $this->verifier()->verify( '{}' , '   ' ) ;

        $this->assertSame( SignatureVerificationResult::MISSING_HEADER , $result ) ;
    }

    public function testHeaderWithoutTimestampIsMalformed() :void
    {
        $sig = hash_hmac( HashAlgorithm::SHA256 , '0.{}' , self::SECRET ) ;

        $result = $this->verifier()->verify( '{}' , 'v1=' . $sig ) ;

        $this->assertSame( SignatureVerificationResult::MALFORMED_HEADER , $result ) ;
    }

    public function testHeaderWithoutSignatureIsMalformed() :void
    {
        $result = $this->verifier()->verify( '{}' , 't=' . time() ) ;

        $this->assertSame( SignatureVerificationResult::MALFORMED_HEADER , $result ) ;
    }

    public function testNonNumericTimestampIsMalformed() :void
    {
        $sig = hash_hmac( HashAlgorithm::SHA256 , 'abc.{}' , self::SECRET ) ;

        $result = $this->verifier()->verify( '{}' , 't=abc,v1=' . $sig ) ;

        $this->assertSame( SignatureVerificationResult::MALFORMED_HEADER , $result ) ;
    }

    public function testNonHexSignatureIsMalformed() :void
    {
        $now = time() ;

        $result = $this->verifier()->verify( '{}' , 't=' . $now . ',v1=not-hex-zzz' ) ;

        $this->assertSame( SignatureVerificationResult::MALFORMED_HEADER , $result ) ;
    }

    public function testStaleTimestampInThePastIsRejected() :void
    {
        $body = '{}' ;
        $past = time() - 600 ; // 10 min ago, beyond default 5 min window

        $result = $this->verifier()->verify( $body , $this->header( $past , $body ) ) ;

        $this->assertSame( SignatureVerificationResult::STALE_TIMESTAMP , $result ) ;
    }

    public function testFarFutureTimestampIsRejected() :void
    {
        $body   = '{}' ;
        $future = time() + 600 ; // clock skew well beyond the window

        $result = $this->verifier()->verify( $body , $this->header( $future , $body ) ) ;

        $this->assertSame( SignatureVerificationResult::STALE_TIMESTAMP , $result ) ;
    }

    public function testWrongSecretIsRejected() :void
    {
        // The header was signed with a different secret — should fail HMAC compare.
        $body = '{}' ;
        $now  = time() ;

        $foreignHeader = $this->header( $now , $body , 'a-different-secret' ) ;

        $result = $this->verifier()->verify( $body , $foreignHeader ) ;

        $this->assertSame( SignatureVerificationResult::BAD_SIGNATURE , $result ) ;
    }

    public function testTamperedBodyIsRejected() :void
    {
        // Header signed for the original body. Caller passes a different
        // body — even by a single character — must trip BAD_SIGNATURE.
        $original = '{"v":1}' ;
        $tampered = '{"v":2}' ;
        $now      = time() ;

        $result = $this->verifier()->verify( $tampered , $this->header( $now , $original ) ) ;

        $this->assertSame( SignatureVerificationResult::BAD_SIGNATURE , $result ) ;
    }

    public function testCustomHeaderNameIsExposed() :void
    {
        $verifier = new ZitadelSignatureVerifier( self::SECRET , 300 , 'X-Custom-Sig' ) ;

        $this->assertSame( 'X-Custom-Sig' , $verifier->getHeaderName() ) ;
    }

    public function testCustomMaxAgeWindow() :void
    {
        // 60-second window — anything older than that should fail.
        $body     = '{}' ;
        $verifier = new ZitadelSignatureVerifier( self::SECRET , 60 ) ;

        $stillFresh = time() - 30 ; // inside 60s window
        $tooOld     = time() - 90 ; // outside 60s window

        $this->assertSame
        (
            SignatureVerificationResult::VALID ,
            $verifier->verify( $body , $this->header( $stillFresh , $body ) )
        ) ;

        $this->assertSame
        (
            SignatureVerificationResult::STALE_TIMESTAMP ,
            $verifier->verify( $body , $this->header( $tooOld , $body ) )
        ) ;
    }

    public function testHeaderSegmentOrderIsTolerant() :void
    {
        // Spec doesn't mandate an order; verifier must accept v1 before t.
        $body = '{}' ;
        $now  = time() ;
        $sig  = hash_hmac( HashAlgorithm::SHA256 , $now . '.' . $body , self::SECRET ) ;

        $result = $this->verifier()->verify( $body , 'v1=' . $sig . ',t=' . $now ) ;

        $this->assertSame( SignatureVerificationResult::VALID , $result ) ;
    }

    public function testHeaderWhitespaceAroundSegmentsIsTolerated() :void
    {
        $body = '{}' ;
        $now  = time() ;
        $sig  = hash_hmac( HashAlgorithm::SHA256 , $now . '.' . $body , self::SECRET ) ;

        $result = $this->verifier()->verify( $body , 't=' . $now . ' , v1=' . $sig ) ;

        $this->assertSame( SignatureVerificationResult::VALID , $result ) ;
    }

    public function testEmptySegmentsAreIgnored() :void
    {
        // A stray separator (`t=…,,v1=…` or a trailing comma) must not
        // break parsing — empty segments are skipped.
        $body = '{}' ;
        $now  = time() ;
        $sig  = hash_hmac( HashAlgorithm::SHA256 , $now . '.' . $body , self::SECRET ) ;

        $result = $this->verifier()->verify( $body , 't=' . $now . ',,v1=' . $sig . ',' ) ;

        $this->assertSame( SignatureVerificationResult::VALID , $result ) ;
    }

    public function testQuotedSegmentValuesAreTolerated() :void
    {
        // The shared parameter parser unquotes values, so a sender that
        // wraps the segments in double quotes is still accepted.
        $body = '{}' ;
        $now  = time() ;
        $sig  = hash_hmac( HashAlgorithm::SHA256 , $now . '.' . $body , self::SECRET ) ;

        $result = $this->verifier()->verify( $body , 't="' . $now . '",v1="' . $sig . '"' ) ;

        $this->assertSame( SignatureVerificationResult::VALID , $result ) ;
    }
}
