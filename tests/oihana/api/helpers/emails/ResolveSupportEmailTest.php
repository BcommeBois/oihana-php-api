<?php

namespace tests\oihana\api\helpers\emails ;

use PHPUnit\Framework\TestCase ;

use function oihana\api\helpers\emails\resolveSupportEmail ;

/**
 * Unit coverage for the support-address resolver.
 *
 * The key behaviour is that a blank value (empty / whitespace / non-string)
 * is treated as unset, so an explicit `supportEmail = ""` falls back to the
 * SMTP sender instead of yielding an empty `mailto:` in the rendered email.
 */
class ResolveSupportEmailTest extends TestCase
{
    public function testExplicitSupportEmailWins() :void
    {
        $email = resolveSupportEmail
        (
            [ 'supportEmail' => 'support@example.com' ] ,
            [ 'from' => 'noreply@example.com' ]
        ) ;

        $this->assertSame( 'support@example.com' , $email ) ;
    }

    public function testEmptySupportEmailFallsBackToSmtpFrom() :void
    {
        $this->assertSame( 'noreply@example.com' , resolveSupportEmail(
            [ 'supportEmail' => '' ] ,
            [ 'from' => 'noreply@example.com' ]
        ) ) ;

        $this->assertSame( 'noreply@example.com' , resolveSupportEmail(
            [ 'supportEmail' => '   ' ] ,
            [ 'from' => 'noreply@example.com' ]
        ) ) ;
    }

    public function testAbsentSupportEmailFallsBackToSmtpFrom() :void
    {
        $this->assertSame( 'noreply@example.com' , resolveSupportEmail(
            [] ,
            [ 'from' => 'noreply@example.com' ]
        ) ) ;
    }

    public function testEmailsFromIsPreferredOverSmtpFrom() :void
    {
        $this->assertSame( 'desk@example.com' , resolveSupportEmail(
            [ 'from' => 'desk@example.com' ] ,
            [ 'from' => 'noreply@example.com' ]
        ) ) ;
    }

    public function testEverythingBlankYieldsEmptyString() :void
    {
        $this->assertSame( '' , resolveSupportEmail( [] , [] ) ) ;
        $this->assertSame( '' , resolveSupportEmail(
            [ 'supportEmail' => '' , 'from' => null ] ,
            [ 'from' => '   ' ]
        ) ) ;
    }

    public function testResultIsTrimmed() :void
    {
        $this->assertSame( 'support@example.com' , resolveSupportEmail(
            [ 'supportEmail' => '  support@example.com  ' ] ,
            []
        ) ) ;
    }

    public function testNonStringCandidatesAreIgnored() :void
    {
        $this->assertSame( 'noreply@example.com' , resolveSupportEmail(
            [ 'supportEmail' => 123 , 'from' => [ 'x' ] ] ,
            [ 'from' => 'noreply@example.com' ]
        ) ) ;
    }
}
