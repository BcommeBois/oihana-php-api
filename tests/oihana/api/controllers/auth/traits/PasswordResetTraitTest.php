<?php

namespace tests\oihana\api\controllers\auth\traits;

use RuntimeException;

use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\TestCase;

use Psr\Log\LoggerAwareTrait;
use Psr\Log\LogLevel;

use Symfony\Component\Mailer\Exception\TransportException;

use oihana\api\controllers\auth\traits\PasswordResetTrait;
use oihana\api\enums\Config;
use oihana\api\mail\MailerService;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\enums\HashAlgorithm;
use oihana\zitadel\ZitadelClient;

use org\schema\constants\Schema;

use tests\oihana\api\middlewares\RecordingLogger;

use xyz\oihana\schema\auth\PasswordReset;

/**
 * The fixture surface of {@see PasswordResetTraitTest} : the trait, initialized without a
 * container, its steps exposed, and a journal. Named so its constants — the trait's
 * initialization keys — can be read from the test.
 */
class PasswordResetFixture
{
    use LoggerAwareTrait ,
        PasswordResetTrait ;

    public RecordingLogger $journal ;

    /**
     * Initializes the trait without a container : every dependency is an instance.
     *
     * @param array<string, mixed> $init The initialization keys.
     */
    public function __construct( array $init )
    {
        $this->journal = new RecordingLogger() ;
        $this->setLogger( $this->journal ) ;
        $this->initializePasswordReset( $init , null ) ;
    }

    /**
     * The audit hash of an address.
     */
    public function hash( string $email ) :string
    {
        return $this->hashEmailForAudit( $email ) ;
    }

    /**
     * Sends the reset mail carrying the given link.
     */
    public function mail( object $user , string $url ) :bool
    {
        return $this->sendPasswordResetEmail( $user , $url ) ;
    }

    /**
     * Runs the flow.
     *
     * @return array{ zitadel: bool , sessionsRevoked: int , emailSent: bool }
     */
    public function reset( object $user , bool $revokeSessions = true ) :array
    {
        return $this->performPasswordReset( $user , $revokeSessions ) ;
    }

    /**
     * The link mailed for the given code.
     */
    public function url( string $code ) :string
    {
        return $this->buildResetUrl( $code ) ;
    }
}

/**
 * The shared reset flow, read on what it hands to Zitadel, to the model and to the mailer.
 *
 * The three reset controllers reach it through their own route ; this test drives the trait
 * alone, so the branches the controllers never take — the inline revocation no caller opts
 * into, a failing write, a refused email — are each seen once.
 *
 * @package tests\oihana\api\controllers\auth\traits
 * @author  Marc Alcaraz
 */
#[CoversTrait( PasswordResetTrait::class )]
final class PasswordResetTraitTest extends TestCase
{
    /**
     * The clear code Zitadel hands back.
     */
    private const string CODE = 'code+one/two' ;

    // ---------------------------------------------------------------- the flow

    /**
     * Without an identifier, a key or an e-mail, the flow does not start : nothing is asked
     * from Zitadel.
     */
    public function testAnIncompleteUserIsNotReset() :void
    {
        $zitadel = $this->createMock( ZitadelClient::class ) ;
        $zitadel->expects( $this->never() )->method( 'requestPasswordResetCode' ) ;

        $surface = $this->surface([ PasswordResetFixture::ZITADEL_CLIENT => $zitadel ]) ;

        $user = $this->user() ;
        unset( $user->{ Schema::IDENTIFIER } ) ;

        $this->assertSame( $this->summary() , $surface->reset( $user ) ) ;
    }

    /**
     * A Zitadel client that throws is logged and read as a refusal : nothing is written and
     * no mail goes.
     */
    public function testAThrowingZitadelIsARefusal() :void
    {
        $zitadel = $this->createStub( ZitadelClient::class ) ;
        $zitadel->method( 'requestPasswordResetCode' )->willThrowException( new RuntimeException( 'unreachable' ) ) ;

        $mailer = $this->createMock( MailerService::class ) ;
        $mailer->expects( $this->never() )->method( 'sendTemplate' ) ;

        $surface = $this->surface
        ([
            PasswordResetFixture::ZITADEL_CLIENT => $zitadel ,
            PasswordResetFixture::MAILER         => $mailer ,
        ]) ;

        $this->assertSame( $this->summary() , $surface->reset( $this->user() ) ) ;

        $this->assertSame( LogLevel::WARNING , $surface->journal->lines[ 0 ][ 'level' ] ) ;
        $this->assertSame( 'Zitadel requestPasswordResetCode failed for user 42: unreachable' , $surface->journal->lines[ 0 ][ 'message' ] ) ;
    }

    /**
     * The happy path : the code is stored hashed, the mail carries the configured link with
     * the encoded code, the configured identity of the sender and the TTL in hours.
     */
    public function testTheCodeIsStoredHashedAndTheLinkMailed() :void
    {
        $stored = null ;

        $resets = $this->getMockBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'insert' ])->getMock() ;
        $resets->expects( $this->once() )->method( 'insert' )->willReturnCallback
        (
            function( array $init ) use ( &$stored ) :object
            {
                $stored = $init[ Arango::DOC ] ;
                return (object) $stored ;
            }
        ) ;

        $sent   = null ;
        $mailer = $this->createMock( MailerService::class ) ;
        $mailer->expects( $this->once() )->method( 'sendTemplate' )->willReturnCallback
        (
            function( string $to , string $subject , string $template , array $variables = [] , ?string $toName = null ) use ( &$sent ) :void
            {
                $sent = compact( 'to' , 'subject' , 'template' , 'variables' , 'toName' ) ;
            }
        ) ;

        $surface = $this->surface
        ([
            PasswordResetFixture::ZITADEL_CLIENT        => $this->zitadel() ,
            PasswordResetFixture::PASSWORD_RESETS_MODEL => $resets ,
            PasswordResetFixture::MAILER                => $mailer ,
            PasswordResetFixture::EMAIL_CONFIG          =>
            [
                Config::LOGO_URL      => 'https://app.example.com/logo.png' ,
                Config::COMPANY_NAME  => 'Example' ,
                Config::SUPPORT_EMAIL => 'support@example.com' ,
            ] ,
            PasswordResetFixture::PASSWORD_RESET_CONFIG =>
            [
                Config::CONFIRM_URL => 'https://app.example.com/reset?token={token}' ,
                Config::TTL_SECONDS => 7200 ,
            ] ,
        ]) ;

        $this->assertSame
        (
            [ 'zitadel' => true , 'sessionsRevoked' => 0 , 'emailSent' => true ] ,
            $surface->reset( $this->user() , false )
        ) ;

        $this->assertSame( hash( HashAlgorithm::SHA256 , self::CODE ) , $stored[ PasswordReset::TOKEN ] ) ;
        $this->assertSame( '42'                                     , $stored[ Schema::OBJECT        ] ) ;
        $this->assertSame( PasswordReset::ACTION_STATUS_PENDING     , $stored[ Schema::ACTION_STATUS ] ) ;
        $this->assertSame( 'alice@example.com'                      , $stored[ PasswordReset::EMAIL  ] ) ;
        $this->assertSame
        (
            7200 ,
            strtotime( $stored[ Schema::END_TIME ] ) - strtotime( $stored[ Schema::START_TIME ] ) ,
            'The deadline is the configured TTL after the request.'
        ) ;

        $this->assertSame( 'alice@example.com'                       , $sent[ 'to'       ] ) ;
        $this->assertSame( PasswordResetFixture::RESET_EMAIL_SUBJECT  , $sent[ 'subject'  ] ) ;
        $this->assertSame( PasswordResetFixture::RESET_EMAIL_TEMPLATE , $sent[ 'template' ] ) ;
        $this->assertSame( 'Alice Doe'                               , $sent[ 'toName'   ] ) ;
        $this->assertSame
        (
            [
                'firstName'       => 'Alice' ,
                'companyName'     => 'Example' ,
                'logoUrl'         => 'https://app.example.com/logo.png' ,
                'resetUrl'        => 'https://app.example.com/reset?token=' . rawurlencode( self::CODE ) ,
                'expirationHours' => 2 ,
                'supportEmail'    => 'support@example.com' ,
            ] ,
            $sent[ 'variables' ]
        ) ;
    }

    /**
     * The opt-in revocation, which no controller takes today, revokes the active sessions of
     * the user and counts them.
     */
    public function testTheOptInRevocationCountsTheRevokedSessions() :void
    {
        $sessions = $this->getMockBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'list' , 'update' ])->getMock() ;
        $sessions->expects( $this->once()       )->method( 'list'   )->willReturn([ (object) [ Schema::_KEY => 's-1' ] , (object) [ Schema::_KEY => 's-2' ] ]) ;
        $sessions->expects( $this->exactly( 2 ) )->method( 'update' ) ;

        $surface = $this->surface
        ([
            PasswordResetFixture::ZITADEL_CLIENT => $this->zitadel() ,
            PasswordResetFixture::SESSIONS_MODEL => $sessions ,
        ]) ;

        $this->assertSame
        (
            [ 'zitadel' => true , 'sessionsRevoked' => 2 , 'emailSent' => false ] ,
            $surface->reset( $this->user() )
        ) ;
    }

    /**
     * Without a password-resets model and without a mailer, the code is still issued : the
     * summary says nothing was mailed, and the default link is the relative confirm route.
     */
    public function testWithoutModelNorMailerTheCodeIsStillIssued() :void
    {
        $surface = $this->surface([ PasswordResetFixture::ZITADEL_CLIENT => $this->zitadel() ]) ;

        $this->assertSame
        (
            [ 'zitadel' => true , 'sessionsRevoked' => 0 , 'emailSent' => false ] ,
            $surface->reset( $this->user() , false )
        ) ;

        $this->assertSame( '/password-reset/confirm?token=' . rawurlencode( self::CODE ) , $surface->url( self::CODE ) ) ;
    }

    /**
     * A refused write is logged : the user still gets the e-mail, whose link will fail on the
     * confirm route rather than crash the request.
     */
    public function testARefusedWriteIsLoggedAndTheMailStillGoes() :void
    {
        $resets = $this->createStub( Documents::class ) ;
        $resets->method( 'insert' )->willThrowException( new RuntimeException( 'write refused' ) ) ;

        $mailer = $this->createMock( MailerService::class ) ;
        $mailer->expects( $this->once() )->method( 'sendTemplate' ) ;

        $surface = $this->surface
        ([
            PasswordResetFixture::ZITADEL_CLIENT        => $this->zitadel() ,
            PasswordResetFixture::PASSWORD_RESETS_MODEL => $resets ,
            PasswordResetFixture::MAILER                => $mailer ,
        ]) ;

        $this->assertTrue( $surface->reset( $this->user() , false )[ 'emailSent' ] ) ;

        $this->assertSame( LogLevel::WARNING , $surface->journal->lines[ 0 ][ 'level' ] ) ;
        $this->assertSame( 'Failed to persist password_reset for user 42: write refused' , $surface->journal->lines[ 0 ][ 'message' ] ) ;
    }

    // ---------------------------------------------------------------- the mail

    /**
     * A transport failure is logged and answered `false`.
     */
    public function testATransportFailureIsLoggedAndAnsweredFalse() :void
    {
        $mailer = $this->createStub( MailerService::class ) ;
        $mailer->method( 'sendTemplate' )->willThrowException( new TransportException( 'smtp down' ) ) ;

        $surface = $this->surface([ PasswordResetFixture::MAILER => $mailer ]) ;

        $this->assertFalse( $surface->mail( $this->user() , 'https://app.example.com/reset' ) ) ;

        $this->assertSame( LogLevel::WARNING , $surface->journal->lines[ 0 ][ 'level' ] ) ;
        $this->assertSame( 'Password-reset email dispatch failed: smtp down' , $surface->journal->lines[ 0 ][ 'message' ] ) ;
    }

    /**
     * Without an address no mail is attempted — a guard the flow never reaches, since it
     * checks the address before starting.
     */
    public function testAUserWithoutAddressIsNotMailed() :void
    {
        $mailer = $this->createMock( MailerService::class ) ;
        $mailer->expects( $this->never() )->method( 'sendTemplate' ) ;

        $surface = $this->surface([ PasswordResetFixture::MAILER => $mailer ]) ;

        $user = $this->user() ;
        unset( $user->{ Schema::EMAIL } ) ;

        $this->assertFalse( $surface->mail( $user , 'https://app.example.com/reset' ) ) ;
    }

    /**
     * A TTL given as a numeric string is read as seconds ; one that is not positive falls back
     * to the default of one hour.
     */
    public function testTheTtlIsReadFromANumericStringOrDefaults() :void
    {
        $sent   = [] ;
        $mailer = $this->createStub( MailerService::class ) ;
        $mailer->method( 'sendTemplate' )->willReturnCallback
        (
            function( string $to , string $subject , string $template , array $variables = [] ) use ( &$sent ) :void
            {
                $sent[] = $variables[ 'expirationHours' ] ;
            }
        ) ;

        $this->surface
        ([
            PasswordResetFixture::MAILER                => $mailer ,
            PasswordResetFixture::PASSWORD_RESET_CONFIG => [ Config::TTL_SECONDS => '10800' ] ,
        ])
        ->mail( $this->user() , 'https://app.example.com/reset' ) ;

        $this->surface
        ([
            PasswordResetFixture::MAILER                => $mailer ,
            PasswordResetFixture::PASSWORD_RESET_CONFIG => [ Config::TTL_SECONDS => 0 ] ,
        ])
        ->mail( $this->user() , 'https://app.example.com/reset' ) ;

        $this->surface
        ([
            PasswordResetFixture::MAILER                => $mailer ,
            PasswordResetFixture::PASSWORD_RESET_CONFIG => 'not a section' ,
        ])
        ->mail( $this->user() , 'https://app.example.com/reset' ) ;

        $this->assertSame( [ 3 , 1 , 1 ] , $sent ) ;
    }

    /**
     * The audit hash of an address ignores its case.
     */
    public function testTheAuditHashIgnoresTheCase() :void
    {
        $surface = $this->surface( [] ) ;

        $this->assertSame( hash( HashAlgorithm::SHA256 , 'alice@example.com' ) , $surface->hash( 'Alice@Example.com' ) ) ;
    }

    // ----------------------------------------------------------------- helpers

    /**
     * The summary of a flow that did nothing.
     *
     * @return array{ zitadel: bool , sessionsRevoked: int , emailSent: bool }
     */
    private function summary() :array
    {
        return [ 'zitadel' => false , 'sessionsRevoked' => 0 , 'emailSent' => false ] ;
    }

    /**
     * A surface composing the trait, initialized with the given keys, and a journal.
     *
     * @param array<string, mixed> $init The initialization keys.
     */
    private function surface( array $init ) :PasswordResetFixture
    {
        return new PasswordResetFixture( $init ) ;
    }

    /**
     * Alice, with everything the flow needs.
     */
    private function user() :object
    {
        return (object)
        [
            Schema::_KEY        => '42' ,
            Schema::IDENTIFIER  => 'sub-42' ,
            Schema::EMAIL       => 'alice@example.com' ,
            Schema::GIVEN_NAME  => 'Alice' ,
            Schema::FAMILY_NAME => 'Doe' ,
        ] ;
    }

    /**
     * A Zitadel client that issues the fixture code.
     */
    private function zitadel() :ZitadelClient
    {
        $zitadel = $this->createStub( ZitadelClient::class ) ;
        $zitadel->method( 'requestPasswordResetCode' )->willReturn( self::CODE ) ;

        return $zitadel ;
    }
}
