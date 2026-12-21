<?php

namespace tests\oihana\api\mail\helpers;

use oihana\api\enums\Config;

use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\TestCase;

use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;

use function oihana\api\mail\helpers\buildSmtpDsn;

#[CoversFunction( 'oihana\api\mail\helpers\buildSmtpDsn' )]
class BuildSmtpDsnTest extends TestCase
{
    // -------------------------------------------------------------------------
    // Scalar / null inputs
    // -------------------------------------------------------------------------

    public function testNullReturnsNull() :void
    {
        $this->assertNull( buildSmtpDsn( null ) ) ;
    }

    public function testEmptyStringReturnsNull() :void
    {
        $this->assertNull( buildSmtpDsn( '' ) ) ;
    }

    public function testStringIsReturnedAsIs() :void
    {
        $dsn = 'smtps://user:pass@smtp.example.com:465' ;

        $this->assertSame( $dsn , buildSmtpDsn( $dsn ) ) ;
    }

    public function testEmptyArrayReturnsNull() :void
    {
        $this->assertNull( buildSmtpDsn( [] ) ) ;
    }

    public function testMissingHostReturnsNull() :void
    {
        // A `secure` without a `host` is not enough to build a DSN.
        $this->assertNull( buildSmtpDsn( [ Config::SECURE => 'tls' ] ) ) ;
    }

    // -------------------------------------------------------------------------
    // Explicit `dsn` override
    // -------------------------------------------------------------------------

    public function testExplicitDsnShortCircuitsAndWinsOverHost() :void
    {
        $dsn = buildSmtpDsn(
        [
            Config::DSN  => 'smtps://override.example.com' ,
            Config::HOST => 'ignored.example.com' ,
            Config::PORT => 1234 ,
        ] ) ;

        $this->assertSame( 'smtps://override.example.com' , $dsn ) ;
    }

    public function testEmptyDsnIsIgnoredAndHostIsUsed() :void
    {
        $dsn = buildSmtpDsn(
        [
            Config::DSN  => '' ,
            Config::HOST => 'smtp.example.com' ,
        ] ) ;

        $this->assertSame( 'smtp://smtp.example.com:587' , $dsn ) ;
    }

    // -------------------------------------------------------------------------
    // `secure` → scheme + default port
    // -------------------------------------------------------------------------

    public function testDefaultSecureIsStartTls() :void
    {
        // No `secure` → STARTTLS (smtp:// on 587).
        $this->assertSame
        (
            'smtp://smtp.example.com:587' ,
            buildSmtpDsn( [ Config::HOST => 'smtp.example.com' ] )
        ) ;
    }

    public function testSslMapsToSmtpsAnd465() :void
    {
        $this->assertSame
        (
            'smtps://smtp.example.com:465' ,
            buildSmtpDsn( [ Config::HOST => 'smtp.example.com' , Config::SECURE => 'ssl' ] )
        ) ;
    }

    public function testSmtpsMapsToSmtpsAnd465() :void
    {
        $this->assertSame
        (
            'smtps://smtp.example.com:465' ,
            buildSmtpDsn( [ Config::HOST => 'smtp.example.com' , Config::SECURE => 'smtps' ] )
        ) ;
    }

    public function testNoneMapsToSmtpAnd25() :void
    {
        $this->assertSame
        (
            'smtp://smtp.example.com:25' ,
            buildSmtpDsn( [ Config::HOST => 'smtp.example.com' , Config::SECURE => 'none' ] )
        ) ;
    }

    public function testUnknownSecureFallsBackToStartTls() :void
    {
        $this->assertSame
        (
            'smtp://smtp.example.com:587' ,
            buildSmtpDsn( [ Config::HOST => 'smtp.example.com' , Config::SECURE => 'garbage' ] )
        ) ;
    }

    public function testSecureIsCaseInsensitive() :void
    {
        $this->assertSame
        (
            'smtps://smtp.example.com:465' ,
            buildSmtpDsn( [ Config::HOST => 'smtp.example.com' , Config::SECURE => 'SSL' ] )
        ) ;
    }

    // -------------------------------------------------------------------------
    // Explicit `port` override
    // -------------------------------------------------------------------------

    public function testExplicitPortOverridesSchemeDefault() :void
    {
        $this->assertSame
        (
            'smtp://smtp.example.com:2525' ,
            buildSmtpDsn( [ Config::HOST => 'smtp.example.com' , Config::PORT => 2525 ] )
        ) ;
    }

    public function testExplicitPortKeptEvenWithImplicitTls() :void
    {
        $this->assertSame
        (
            'smtps://smtp.example.com:587' ,
            buildSmtpDsn( [ Config::HOST => 'smtp.example.com' , Config::SECURE => 'ssl' , Config::PORT => 587 ] )
        ) ;
    }

    // -------------------------------------------------------------------------
    // Credentials
    // -------------------------------------------------------------------------

    public function testUsernameOnlyIsAppended() :void
    {
        $this->assertSame
        (
            'smtp://noreply@smtp.example.com:587' ,
            buildSmtpDsn( [ Config::HOST => 'smtp.example.com' , Config::USERNAME => 'noreply' ] )
        ) ;
    }

    public function testUsernameAndPasswordAreUrlEncoded() :void
    {
        // `@` → %40 and `:` → %3A so they do not break the DSN authority.
        $this->assertSame
        (
            'smtp://user%40domain:p%40ss%3Aword@smtp.example.com:587' ,
            buildSmtpDsn(
            [
                Config::HOST     => 'smtp.example.com' ,
                Config::USERNAME => 'user@domain' ,
                Config::PASSWORD => 'p@ss:word' ,
            ] )
        ) ;
    }

    public function testEmptyStringPasswordIsKeptAsEmptySecret() :void
    {
        // A non-null (even empty) password produces the `user:@host` form.
        $this->assertSame
        (
            'smtp://user:@smtp.example.com:587' ,
            buildSmtpDsn(
            [
                Config::HOST     => 'smtp.example.com' ,
                Config::USERNAME => 'user' ,
                Config::PASSWORD => '' ,
            ] )
        ) ;
    }

    // -------------------------------------------------------------------------
    // `timeout`
    // -------------------------------------------------------------------------

    public function testTheTimeoutReachesTheTransport() :void
    {
        $dsn = buildSmtpDsn( [ Config::HOST => 'smtp.example.com' , Config::TIMEOUT => 10 ] ) ;

        $this->assertSame( 'smtp://smtp.example.com:587?timeout=10' , $dsn ) ;

        $transport = Transport::fromDsn( $dsn ) ;

        $this->assertInstanceOf( EsmtpTransport::class , $transport ) ;

        $stream = $transport->getStream() ;

        $this->assertInstanceOf( SocketStream::class , $stream ) ;
        $this->assertSame( 10.0 , $stream->getTimeout() ) ;
    }

    public function testATimeoutThatIsNotAPositiveNumberIsIgnored() :void
    {
        foreach ( [ 0 , -5 , '' , 'soon' , null , true , [ 10 ] ] as $timeout )
        {
            $this->assertSame( 'smtp://smtp.example.com:587' , buildSmtpDsn( [ Config::HOST => 'smtp.example.com' , Config::TIMEOUT => $timeout ] ) ) ;
        }
    }
}
