<?php

namespace tests\oihana\api\auth ;

use DateTimeImmutable ;
use DateTimeZone ;
use RuntimeException ;

use oihana\api\auth\enums\LoginAlertOutcome ;
use oihana\api\auth\ExpectedAccountLocks ;
use oihana\api\auth\LoginAlerter ;
use oihana\api\auth\traits\AccountAlertTrait ;
use oihana\api\enums\Config ;
use oihana\api\init\AfterResponse ;
use oihana\api\mail\SecurityAlertMailer ;
use oihana\api\webhooks\ZitadelEvent ;

use oihana\arango\enums\Arango ;
use oihana\arango\models\Documents ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\CoversTrait ;
use PHPUnit\Framework\Attributes\TestWith ;
use PHPUnit\Framework\TestCase ;

use Psr\Log\LogLevel ;

use tests\oihana\api\auth\casbin\mocks\InMemoryMemcached ;
use tests\oihana\api\mail\RecordingMailer ;
use tests\oihana\api\middlewares\RecordingLogger ;

use xyz\oihana\schema\auth\User ;
use xyz\oihana\schema\constants\Oihana ;
use xyz\oihana\schema\enumerations\AuditActionType ;

/**
 * The alerts of the wrong passwords and of the locked accounts : when they leave, what they say, what they write.
 */
#[CoversClass( LoginAlerter::class )]
#[CoversTrait( AccountAlertTrait::class )]
final class LoginAlerterTest extends TestCase
{
    /**
     * The accounts the API knows, by their identifier in Zitadel.
     */
    private const array ACCOUNTS =
    [
        'account-1' => [ Schema::_KEY => '7' , Schema::GIVEN_NAME => 'Paul' , Schema::FAMILY_NAME => 'Morel' , Schema::EMAIL => 'paul@example.com' ] ,
        'account-2' => [ Schema::_KEY => '9' ] ,
    ] ;

    /**
     * What was logged.
     */
    private RecordingLogger $logger ;

    /**
     * The mailer behind the alerts.
     */
    private RecordingMailer $mailer ;

    /**
     * What counts.
     */
    private InMemoryMemcached $memcached ;

    /**
     * The audit lines written.
     *
     * @var list<array<string, mixed>>
     */
    private array $traces = [] ;

    protected function setUp() :void
    {
        $this->logger    = new RecordingLogger() ;
        $this->mailer    = new RecordingMailer() ;
        $this->memcached = new InMemoryMemcached() ;
        $this->traces    = [] ;
    }

    public function testTheFifthWrongPasswordAlerts() :void
    {
        $alerter = $this->alerter() ;

        for( $minute = 1 ; $minute <= 4 ; $minute++ )
        {
            $this->assertSame( LoginAlertOutcome::COUNTED , $alerter->onPasswordFailed( $this->failed( $minute ) ) ) ;
        }

        $this->assertSame( [] , $this->mailer->emails ) ;
        $this->assertSame( [] , $this->traces ) ;

        $this->assertSame( LoginAlertOutcome::ALERTED , $alerter->onPasswordFailed( $this->failed( 5 ) ) ) ;

        $this->assertSame( [ '[STAGING] Sécurité : mots de passe ratés, compte « Paul Morel »' ] , $this->subjects() ) ;
        $this->assertSame
        (
            [
                'Au moins 5 mots de passe ratés en 15 minutes sur le compte « Paul Morel ».' ,
                '' ,
                '  Compte : Paul Morel (paul@example.com)' ,
                '  Le     : 29/12/2026 14:05' ,
                '  Fiche  : https://app.example.com/admin/users/7' ,
                '' ,
                'Zitadel ne dit pas d\'où viennent ces essais.' ,
                '' ,
                'À faire :' ,
                '  - demander à la personne si c\'est elle qui se trompait ;' ,
                '  - si ce n\'est pas elle, regarder ses sessions et lui faire changer son mot de passe.' ,
                '' ,
                'Les prochains essais ratés sur ce compte n\'enverront pas de courriel pendant 60 minutes.' ,
            ] ,
            $this->body()
        ) ;
    }

    public function testTheAuditLineNamesTheAccountAndNobodyAsTheAuthor() :void
    {
        $this->fail5( $this->alerter() ) ;

        $this->assertCount( 1 , $this->traces ) ;
        $this->assertSame
        (
            [
                Schema::ADDITIONAL_TYPE => AuditActionType::LOGIN ,
                Schema::AGENT           => null ,
                Schema::IDENTIFIER      => null ,
                Oihana::EVENT           => 'login.password_failed' ,
                Oihana::IP              => null ,
                Oihana::OUTCOME         => 'failure' ,
                Oihana::RESOURCE        => 'users' ,
                Oihana::RESOURCE_ID     => '7' ,
            ] ,
            $this->traces[ 0 ]
        ) ;
    }

    public function testTheAuditLineIsKeptAsLongAsTheOthers() :void
    {
        $this->alerter( purgeAfter : 1095 )->onAccountLocked( $this->failed( 1 ) ) ;

        $this->assertArrayHasKey( 'purgeAt' , $this->traces[ 0 ] ) ;
    }

    public function testNothingMoreLeavesDuringTheSilence() :void
    {
        $alerter = $this->alerter() ;

        $this->fail5( $alerter ) ;

        $this->assertSame( LoginAlertOutcome::SILENCED , $alerter->onPasswordFailed( $this->failed( 6 ) ) ) ;
        $this->assertCount( 1 , $this->mailer->emails ) ;
        $this->assertCount( 1 , $this->traces ) ;
        $this->assertSame( 3600 , $this->memcached->expirations[ 'login:alerted:account-1' ] ) ;
    }

    public function testEachAccountIsCountedApart() :void
    {
        $alerter = $this->alerter() ;

        $this->fail5( $alerter ) ;
        $this->assertSame( LoginAlertOutcome::COUNTED , $alerter->onPasswordFailed( $this->failed( 5 , 'account-2' ) ) ) ;

        $this->fail5( $alerter , 'account-2' ) ;
        $this->assertCount( 2 , $this->mailer->emails ) ;
        $this->assertStringEndsWith( 'mots de passe ratés, compte 9' , $this->subjects()[ 1 ] ) ;
    }

    public function testTheWrongPasswordsLeaveTheWindowOneByOne() :void
    {
        $alerter = $this->alerter() ;

        foreach( [ 1 , 2 , 3 , 4 ] as $minute )
        {
            $alerter->onPasswordFailed( $this->failed( $minute ) ) ;
        }

        $this->assertSame( LoginAlertOutcome::COUNTED , $alerter->onPasswordFailed( $this->failed( 16 ) ) , 'That of 14:01 is 15 minutes old.' ) ;
        $this->assertSame( LoginAlertOutcome::ALERTED , $alerter->onPasswordFailed( $this->failed( 16 ) ) ) ;
        $this->assertSame( 960 , $this->memcached->expirations[ 'login:failed:account-1:' . intdiv( $this->date( 1 )->getTimestamp() , 60 ) ] ) ;
    }

    public function testTheThresholdTheWindowAndTheSilenceAreSettings() :void
    {
        $alerter = $this->alerter( threshold : 2 , window : 120 , silence : 0 ) ;

        $this->assertSame( LoginAlertOutcome::COUNTED , $alerter->onPasswordFailed( $this->failed( 1 ) ) ) ;
        $this->assertSame( LoginAlertOutcome::COUNTED , $alerter->onPasswordFailed( $this->failed( 3 ) ) ) ;
        $this->assertSame( LoginAlertOutcome::ALERTED , $alerter->onPasswordFailed( $this->failed( 4 ) ) ) ;
        $this->assertSame( LoginAlertOutcome::ALERTED , $alerter->onPasswordFailed( $this->failed( 4 ) ) , 'Without a silence, each one alerts.' ) ;

        $this->assertSame( 'Au moins 2 mots de passe ratés en 2 minutes sur le compte « Paul Morel ».' , $this->body()[ 0 ] ) ;
        $this->assertStringNotContainsString( 'prochains essais' , implode( "\n" , $this->body() ) ) ;
    }

    #[TestWith([ 0 , 900 ])]
    #[TestWith([ 5 , 0   ])]
    public function testTheAlertOfTheWrongPasswordsCanBeTurnedOff( int $threshold , int $window ) :void
    {
        $this->assertSame( LoginAlertOutcome::DISABLED , $this->alerter( threshold : $threshold , window : $window )->onPasswordFailed( $this->failed( 1 ) ) ) ;
        $this->assertSame( [] , $this->memcached->store ) ;
    }

    public function testMemcachedDownAlertsNobodyAndIsLogged() :void
    {
        $this->memcached->down = true ;

        $this->assertSame( LoginAlertOutcome::COUNTED , $this->alerter( threshold : 1 )->onPasswordFailed( $this->failed( 1 ) ) ) ;
        $this->assertSame( LogLevel::ERROR , $this->logger->lines[ 0 ][ 'level' ] ) ;
        $this->assertSame( 'A wrong password cannot be counted : Memcached does not answer.' , $this->logger->lines[ 0 ][ 'message' ] ) ;
    }

    public function testADateToComeReadsAsNow() :void
    {
        $this->alerter( threshold : 1 )->onPasswordFailed( new ZitadelEvent( 'account-1' , createdAt : '2027-06-01T00:00:00Z' ) ) ;

        $this->assertContains( '  Le     : 29/12/2026 14:30' , $this->body() ) ;
    }

    public function testALockedAccountAlertsAtOnce() :void
    {
        $this->assertSame( LoginAlertOutcome::ALERTED , $this->alerter()->onAccountLocked( $this->failed( 5 ) ) ) ;

        $this->assertSame( [ '[STAGING] Sécurité : compte « Paul Morel » verrouillé' ] , $this->subjects() ) ;
        $this->assertSame
        (
            [
                'Le compte « Paul Morel » est verrouillé : plus personne ne peut s\'y connecter.' ,
                '' ,
                '  Compte : Paul Morel (paul@example.com)' ,
                '  Le     : 29/12/2026 14:05' ,
                '  Fiche  : https://app.example.com/admin/users/7' ,
                '' ,
                'La cause la plus courante : trop de mots de passe ou de codes ratés. Un compte peut aussi être verrouillé à la main dans Zitadel.' ,
                '' ,
                'À faire :' ,
                '  - demander à la personne si c\'est elle qui se trompait ;' ,
                '  - une fois la cause connue, déverrouiller le compte dans la console de Zitadel.' ,
            ] ,
            $this->body()
        ) ;
        $this->assertSame( 'account.locked'        , $this->traces[ 0 ][ Oihana::EVENT ] ) ;
        $this->assertSame( AuditActionType::UPDATE , $this->traces[ 0 ][ Schema::ADDITIONAL_TYPE ] ) ;
        $this->assertSame( 'success'               , $this->traces[ 0 ][ Oihana::OUTCOME ] ) ;
        $this->assertSame( '7'                     , $this->traces[ 0 ][ Oihana::RESOURCE_ID ] ) ;
    }

    public function testALockSetByTheApiAlertsNobodyOnce() :void
    {
        $locks   = new ExpectedAccountLocks( $this->memcached ) ;
        $alerter = $this->alerter( locks : $locks ) ;

        $locks->expect( 'account-1' ) ;

        $this->assertSame( LoginAlertOutcome::EXPECTED , $alerter->onAccountLocked( $this->failed( 1 ) ) ) ;
        $this->assertSame( [] , $this->mailer->emails ) ;
        $this->assertSame( [] , $this->traces ) ;

        $this->assertSame( LoginAlertOutcome::ALERTED , $alerter->onAccountLocked( $this->failed( 2 ) ) , 'The next one is a true one.' ) ;
    }

    public function testAnAccountTheApiDoesNotKnowIsToldByItsIdentifier() :void
    {
        $alerter = $this->alerter() ;

        $this->fail5( $alerter , 'stranger-1' ) ;

        $this->assertStringEndsWith( 'mots de passe ratés, compte inconnu de l\'API' , $this->subjects()[ 0 ] ) ;
        $this->assertSame( 'Au moins 5 mots de passe ratés en 15 minutes sur un compte inconnu de l\'API.' , $this->body()[ 0 ] ) ;
        $this->assertSame( '  Compte : identifiant stranger-1 dans Zitadel' , $this->body()[ 2 ] ) ;
        $this->assertStringNotContainsString( 'Fiche' , implode( "\n" , $this->body() ) ) ;
        $this->assertNull( $this->traces[ 0 ][ Oihana::RESOURCE_ID ] ) ;

        $alerter->onAccountLocked( $this->failed( 5 , 'stranger-1' ) ) ;

        $this->assertSame( 'Un compte inconnu de l\'API est verrouillé : plus personne ne peut s\'y connecter.' , $this->body()[ 0 ] ) ;
    }

    public function testWithoutAnAddressTheEmailHasNoLink() :void
    {
        $this->alerter( accountUrl : '' )->onAccountLocked( $this->failed( 1 ) ) ;

        $this->assertStringNotContainsString( 'Fiche' , implode( "\n" , $this->body() ) ) ;
    }

    public function testAnAuditLineThatCannotBeWrittenDoesNotStopTheEmail() :void
    {
        $audit = static::getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'insert' ])->getStub() ;
        $audit->method( 'insert' )->willThrowException( new RuntimeException( 'write refused' ) ) ;

        $this->assertSame( LoginAlertOutcome::ALERTED , $this->alerter( audit : $audit )->onAccountLocked( $this->failed( 1 ) ) ) ;
        $this->assertCount( 1 , $this->mailer->emails ) ;
        $this->assertContains
        (
            'The audit line of a security alert cannot be written : write refused' ,
            array_column( $this->logger->lines , 'message' )
        ) ;
    }

    public function testWithoutAModelNoAuditLineIsWritten() :void
    {
        $alerter = new LoginAlerter( $this->users() , $this->alerts() , $this->memcached ) ;

        $this->assertSame( LoginAlertOutcome::ALERTED , $alerter->onAccountLocked( $this->failed( 1 ) ) ) ;
        $this->assertCount( 1 , $this->mailer->emails ) ;
    }

    public function testTheEmailLeavesAfterTheResponse() :void
    {
        $after = new AfterResponse( release : static fn() => null ) ;

        $this->alerter( after : $after )->onAccountLocked( $this->failed( 1 ) ) ;
        $this->assertSame( [] , $this->mailer->emails ) ;

        $after->run() ;
        $this->assertCount( 1 , $this->mailer->emails ) ;
    }

    /**
     * Builds the alerter ; it is 14:30.
     *
     * @param int                       $threshold  The wrong passwords that make an alert.
     * @param int                       $window     The seconds they are counted over.
     * @param int                       $silence    The seconds without another alert.
     * @param int                       $purgeAfter The days an audit line is kept.
     * @param string                    $accountUrl The address of the page of an account.
     * @param Documents|null            $audit      The model of the audit logs ; one that keeps the lines by default.
     * @param ExpectedAccountLocks|null $locks      The locks the API sets.
     * @param AfterResponse|null        $after      What keeps the email for after the response.
     *
     * @return LoginAlerter
     */
    private function alerter
    (
        int                   $threshold  = 5 ,
        int                   $window     = 900 ,
        int                   $silence    = 3600 ,
        int                   $purgeAfter = 0 ,
        string                $accountUrl = 'https://app.example.com/admin/users/{userId}' ,
        ?Documents            $audit      = null ,
        ?ExpectedAccountLocks $locks      = null ,
        ?AfterResponse        $after      = null
    )
    :LoginAlerter
    {
        return new LoginAlerter
        (
            users         : $this->users() ,
            mailer        : $this->alerts() ,
            memcached     : $this->memcached ,
            auditLogs     : $audit ?? $this->audit() ,
            expectedLocks : $locks ,
            threshold     : $threshold ,
            window        : $window ,
            silence       : $silence ,
            purgeAfter    : $purgeAfter ,
            accountUrl    : $accountUrl ,
            afterResponse : $after ,
            logger        : $this->logger ,
            clock         : fn() :DateTimeImmutable => $this->date( 30 ) ,
        ) ;
    }

    /**
     * What sends the emails.
     *
     * @return SecurityAlertMailer
     */
    private function alerts() :SecurityAlertMailer
    {
        return new SecurityAlertMailer
        (
            mailer : $this->mailer ,
            alerts : [ Config::ENABLED => true , Config::ENVIRONMENT => 'staging' , Config::EMAILS => [ 'ops@example.com' ] ] ,
            sender : [ Config::FROM => 'noreply@example.com' ] ,
            logger : $this->logger ,
        ) ;
    }

    /**
     * A model that keeps the audit lines.
     *
     * @return Documents
     */
    private function audit() :Documents
    {
        $model = static::getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'insert' ])->getStub() ;

        $model->method( 'insert' )->willReturnCallback( function( array $init ) :object
        {
            $this->traces[] = $init[ Arango::DOC ] ;

            return (object) $init[ Arango::DOC ] ;
        } ) ;

        return $model ;
    }

    /**
     * The lines of the last email, after the one that says where it comes from.
     *
     * @return list<string>
     */
    private function body() :array
    {
        $this->assertNotSame( [] , $this->mailer->emails , 'An email was expected.' ) ;

        return array_slice( explode( "\n" , (string) $this->mailer->emails[ count( $this->mailer->emails ) - 1 ]->getTextBody() ) , 2 ) ;
    }

    /**
     * The 29/12/2026 at 14 h, and some minutes.
     *
     * @param int $minute The minutes.
     *
     * @return DateTimeImmutable
     */
    private function date( int $minute ) :DateTimeImmutable
    {
        return new DateTimeImmutable( '2026-12-29 14:00' , new DateTimeZone( date_default_timezone_get() ) )->setTime( 14 , $minute ) ;
    }

    /**
     * Gives five wrong passwords in a minute.
     *
     * @param LoginAlerter $alerter The alerter.
     * @param string       $account The identifier of the account.
     *
     * @return void
     */
    private function fail5( LoginAlerter $alerter , string $account = 'account-1' ) :void
    {
        for( $i = 0 ; $i < 5 ; $i++ )
        {
            $alerter->onPasswordFailed( $this->failed( 5 , $account ) ) ;
        }
    }

    /**
     * An event about an account.
     *
     * @param int    $minute  The minute it happened, after 14 h.
     * @param string $account The identifier of the account.
     *
     * @return ZitadelEvent
     */
    private function failed( int $minute , string $account = 'account-1' ) :ZitadelEvent
    {
        return new ZitadelEvent( $account , createdAt : $this->date( $minute )->format( DATE_ATOM ) ) ;
    }

    /**
     * The subjects of the emails.
     *
     * @return list<string|null>
     */
    private function subjects() :array
    {
        return array_map( static fn( $email ) :?string => $email->getSubject() , $this->mailer->emails ) ;
    }

    /**
     * The model of the accounts.
     *
     * @return Documents
     */
    private function users() :Documents
    {
        $model = static::getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'get' ])->getStub() ;

        $model->method( 'get' )->willReturnCallback( function( array $init ) :?User
        {
            $this->assertSame( Schema::IDENTIFIER , $init[ Arango::KEY ] ) ;

            $account = self::ACCOUNTS[ $init[ Arango::VALUE ] ] ?? null ;

            return $account === null ? null : new User( $account ) ;
        } ) ;

        return $model ;
    }
}
