<?php

namespace tests\oihana\api\auth ;

use Closure ;
use DateTimeImmutable ;
use DateTimeZone ;
use RuntimeException ;

use oihana\api\auth\CurrentCaller ;
use oihana\api\auth\OwnedServicesAlerter ;
use oihana\api\enums\Config ;
use oihana\api\init\AfterResponse ;
use oihana\api\mail\SecurityAlertMailer ;

use oihana\arango\enums\Arango ;
use oihana\arango\models\Documents ;

use oihana\models\notices\AfterDelete ;

use oihana\signals\Signal ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Psr\Log\LogLevel ;

use tests\oihana\api\mail\RecordingMailer ;
use tests\oihana\api\middlewares\RecordingLogger ;

use xyz\oihana\schema\auth\Service ;
use xyz\oihana\schema\auth\User ;

/**
 * The email that leaves when the service accounts of a person stop with the account of that person : disabled, they are left as
 * they are ; removed, they are written inactive. The account is disabled or removed whatever happens to the email.
 */
#[CoversClass( OwnedServicesAlerter::class )]
final class OwnedServicesAlerterTest extends TestCase
{
    /**
     * The accounts the model knows, by the field they are looked for by, then its value.
     */
    private const array ACCOUNTS =
    [
        Schema::_KEY =>
        [
            '7' => [ Schema::GIVEN_NAME => 'Paul' , Schema::FAMILY_NAME => 'Morel' , Schema::EMAIL => 'paul@example.com' ] ,
        ] ,
        Schema::IDENTIFIER =>
        [
            'account-1' => [ Schema::GIVEN_NAME => 'Léa' , Schema::FAMILY_NAME => 'Martin' ] ,
        ] ,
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
     * The services : two of Paul work, one is already inactive, one has expired ; the last one is of somebody else.
     */
    private OwnedServicesModel $services ;

    /**
     * The model of the accounts, with the signal of a removal.
     */
    private Documents $users ;

    protected function setUp() :void
    {
        $this->logger   = new RecordingLogger() ;
        $this->mailer   = new RecordingMailer() ;
        $this->services = new OwnedServicesModel
        ([
            's1' => $this->service( '7' , 'Partner export' ) ,
            's2' => $this->service( '7' , 'Warehouse screen' , [ Service::PROTECTED => true , Service::EXPIRES_AT => '2027-01-01T00:00:00Z' ] ) ,
            's3' => $this->service( '7' , 'Former partner' , [ Schema::ACTIVE => false , Service::DISABLED_REASON => 'compromised' ] ) ,
            's4' => $this->service( '7' , 'Trial' , [ Service::EXPIRES_AT => '2026-12-01T00:00:00Z' ] ) ,
            's5' => $this->service( '8' , 'Somebody else' ) ,
        ]) ;

        $this->users = $this->accounts( static fn( string $key , string $value ) :User => new User( self::ACCOUNTS[ $key ][ $value ] ?? [] ) ) ;
    }

    // =========================================================================
    // An account disabled
    // =========================================================================

    public function testADisabledAccountTellsWhichServicesStop() :void
    {
        $before = $this->services->services ;

        $this->alerter()->onAccountDisabled( '7' ) ;

        $this->assertCount( 1 , $this->mailer->emails ) ;
        $this->assertSame( '[STAGING] Sécurité : 2 accès de machine arrêtés avec le compte de Paul Morel' , $this->mailer->emails[ 0 ]->getSubject() ) ;
        $this->assertSame
        (
            [
                'Le compte de Paul Morel a été désactivé.' ,
                'Ces accès de machine ne fonctionnent plus :' ,
                '  - Partner export' ,
                '  - Warehouse screen (protégé)' ,
                '' ,
                '  Par    : Léa Martin' ,
                '  Le     : 29/12/2026 14:05' ,
                '  Fiche  : https://app.example.com/admin/users/7' ,
                '' ,
                'Ils fonctionneront de nouveau si le compte est réactivé.' ,
            ] ,
            $this->body()
        ) ;

        $this->assertSame( [ 'doc.active == true' , 'doc.owner == @ownedServicesOwner' ] , $this->services->asked[ 0 ][ Arango::CONDITIONS ] ) ;
        $this->assertSame( $before , $this->services->services , 'The services work again with the account : nothing is written.' ) ;
    }

    public function testOneServiceIsToldInTheSingular() :void
    {
        $this->services->services[ 's2' ][ Schema::ACTIVE ] = false ;

        $this->alerter( accountUrl : '' )->onAccountDisabled( '7' ) ;

        $this->assertSame( '[STAGING] Sécurité : 1 accès de machine arrêté avec le compte de Paul Morel' , $this->mailer->emails[ 0 ]->getSubject() ) ;
        $this->assertContains( 'Cet accès de machine ne fonctionne plus :' , $this->body() ) ;
        $this->assertContains( 'Il fonctionnera de nouveau si le compte est réactivé.' , $this->body() ) ;
        $this->assertStringNotContainsString( 'Fiche' , implode( "\n" , $this->body() ) ) ;
    }

    public function testNoEmailLeavesWhenNoServiceWasWorking() :void
    {
        $this->services->services[ 's1' ][ Schema::ACTIVE      ] = false ;
        $this->services->services[ 's2' ][ Service::EXPIRES_AT ] = 'unreadable' ;

        $this->alerter()->onAccountDisabled( '7' ) ;
        $this->alerter()->onAccountDisabled( '9' ) ;

        $this->assertSame( [] , $this->mailer->emails ) ;
        $this->assertSame( [] , $this->logger->lines ) ;
    }

    public function testTheEmailWaitsForTheResponseAndKeepsTheTimeOfTheChange() :void
    {
        $minute = 5 ;
        $after  = new AfterResponse( $this->logger , static fn() => null ) ;

        $this->alerter( after : $after , clock : function() use ( &$minute ) :DateTimeImmutable { return $this->date( $minute ) ; } )->onAccountDisabled( '7' ) ;

        $this->assertSame( [] , $this->services->asked , 'Nothing is read before the response.' ) ;

        $minute = 59 ;
        $after->run() ;

        $this->assertContains( '  Le     : 29/12/2026 14:05' , $this->body() ) ;
    }

    public function testAnAccountThatCannotBeReadStillAlerts() :void
    {
        $this->users = $this->accounts( static fn() => throw new RuntimeException( 'base down' ) ) ;

        $this->alerter()->onAccountDisabled( '7' ) ;

        $this->assertSame( '[STAGING] Sécurité : 2 accès de machine arrêtés avec le compte 7' , $this->mailer->emails[ 0 ]->getSubject() ) ;
        $this->assertContains( 'Le compte 7 a été désactivé.' , $this->body() ) ;
    }

    public function testServicesThatCannotBeReadAreLoggedAndDoNotThrow() :void
    {
        $this->services->broken = true ;

        $this->alerter()->onAccountDisabled( '7' ) ;

        $this->assertSame( [] , $this->mailer->emails ) ;
        $this->assertSame( [ LogLevel::ERROR ] , array_column( $this->logger->lines , 'level' ) ) ;
        $this->assertStringContainsString( 'account 7 cannot be read' , $this->logger->lines[ 0 ][ 'message' ] ) ;
    }

    // =========================================================================
    // An account removed
    // =========================================================================

    public function testARemovedAccountStopsItsServicesForGood() :void
    {
        $this->remove( $this->alerter() , $this->paul() ) ;

        foreach( [ 's1' , 's2' , 's4' ] as $key )
        {
            $this->assertSame( false                  , $this->services->services[ $key ][ Schema::ACTIVE           ] , $key ) ;
            $this->assertSame( '2026-12-29T13:05:00Z' , $this->services->services[ $key ][ Service::DISABLED_AT     ] , $key ) ;
            $this->assertSame( 'account-1'            , $this->services->services[ $key ][ Service::DISABLED_BY     ] , $key ) ;
            $this->assertSame( 'owner_deleted'        , $this->services->services[ $key ][ Service::DISABLED_REASON ] , $key ) ;
        }

        $this->assertSame( 'compromised' , $this->services->services[ 's3' ][ Service::DISABLED_REASON ] , 'A service already inactive keeps its reason.' ) ;
        $this->assertTrue( $this->services->services[ 's5' ][ Schema::ACTIVE ] ) ;

        $this->assertSame
        (
            [
                'Le compte de Paul Morel a été supprimé.' ,
                'Ces accès de machine ne fonctionnent plus :' ,
                '  - Partner export' ,
                '  - Warehouse screen (protégé)' ,
                '' ,
                '  Par    : Léa Martin' ,
                '  Le     : 29/12/2026 14:05' ,
                '' ,
                'Ils sont arrêtés pour de bon : un accès de machine ne change pas de propriétaire.' ,
                'Si un programme s\'en sert encore, créer un nouvel accès au nom d\'une autre personne.' ,
            ] ,
            $this->body()
        ) ;
    }

    public function testTheServicesAreStoppedBeforeTheResponse() :void
    {
        $after = new AfterResponse( $this->logger , static fn() => null ) ;

        $this->remove( $this->alerter( after : $after ) , $this->paul() ) ;

        $this->assertFalse( $this->services->services[ 's1' ][ Schema::ACTIVE ] ) ;
        $this->assertSame( [] , $this->mailer->emails ) ;

        $after->run() ;

        $this->assertCount( 1 , $this->mailer->emails ) ;
    }

    public function testAServiceThatCannotBeWrittenDoesNotKeepTheOthersActive() :void
    {
        $this->services->locked = [ 's1' ] ;

        $this->remove( $this->alerter() , $this->paul() ) ;

        $this->assertTrue ( $this->services->services[ 's1' ][ Schema::ACTIVE ] ) ;
        $this->assertFalse( $this->services->services[ 's2' ][ Schema::ACTIVE ] ) ;
        $this->assertCount( 1 , $this->mailer->emails ) ;
        $this->assertStringContainsString( 'service s1, whose owner was removed, cannot be written inactive : write refused' , $this->logger->lines[ 0 ][ 'message' ] ) ;
    }

    public function testSeveralAccountsRemovedAtOnceAreAllTold() :void
    {
        $this->remove( $this->alerter() , [ $this->paul() , new User( [ Schema::_KEY => '8' ] ) , null ] ) ;

        $this->assertCount( 2 , $this->mailer->emails ) ;
        $this->assertSame( '[STAGING] Sécurité : 1 accès de machine arrêté avec le compte 8' , $this->mailer->emails[ 1 ]->getSubject() ) ;
        $this->assertContains( 'Il est arrêté pour de bon : un accès de machine ne change pas de propriétaire.' , $this->body() ) ;
    }

    public function testNothingRemovedReadsNothing() :void
    {
        $this->remove( $this->alerter() , null ) ;

        $this->assertSame( [] , $this->services->asked ) ;
    }

    public function testACommandOfTheServerIsNamedAndWritesNobody() :void
    {
        $this->remove( $this->alerter( caller : null , console : true ) , $this->paul() ) ;

        $this->assertNull( $this->services->services[ 's1' ][ Service::DISABLED_BY ] ) ;
        $this->assertNotSame( [] , preg_grep( '/^  Par    : une commande du serveur, lancée par /' , $this->body() ) ) ;
    }

    public function testANameCannotAddALineToTheEmailAndAServiceWithoutOneIsToldByItsKey() :void
    {
        $this->services->services[ 's1' ][ Schema::NAME ] = "Export\n  Par    : Marie" ;
        $this->services->services[ 's2' ][ Schema::NAME ] = null ;

        $this->remove( $this->alerter() , $this->paul() ) ;

        $this->assertContains( '  - Export Par : Marie'  , $this->body() ) ;
        $this->assertContains( '  - accès s2 (protégé)' , $this->body() ) ;
    }

    public function testRegisteredTwiceItAlertsOnceAndBeforeAListenerThatFails() :void
    {
        $this->users->afterDelete?->connect( static fn() => throw new RuntimeException( 'the rights cannot be removed' ) ) ;

        $alerter = $this->alerter() ;

        $this->assertSame( $alerter , $alerter->register() ) ;
        $alerter->register() ;

        try
        {
            $this->users->afterDelete?->emit( new AfterDelete( data : $this->paul() ) ) ;
            $this->fail( 'The other listener was expected to fail.' ) ;
        }
        catch( RuntimeException $exception )
        {
            $this->assertSame( 'the rights cannot be removed' , $exception->getMessage() ) ;
        }

        $this->assertCount( 1 , $this->services->asked , 'The services are read once.' ) ;
        $this->assertCount( 1 , $this->mailer->emails ) ;
        $this->assertFalse( $this->services->services[ 's1' ][ Schema::ACTIVE ] ) ;
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    /**
     * The model of the accounts.
     *
     * @param Closure(string,string):mixed $answer What it answers, for the field and the value looked for.
     *
     * @return Documents
     */
    private function accounts( Closure $answer ) :Documents
    {
        $model = static::getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'get' ])->getStub() ;

        $model->method( 'get' )->willReturnCallback( static fn( array $init ) :mixed => $answer( $init[ Arango::KEY ] , $init[ Arango::VALUE ] ) ) ;

        $model->afterDelete = new Signal() ;

        return $model ;
    }

    /**
     * The alerter under test : Léa is connected, and it is 14:05 on the 29/12/2026.
     *
     * @param CurrentCaller|null $caller     Who is connected.
     * @param string             $accountUrl The address of the page of an account.
     * @param AfterResponse|null $after      What waits for the response.
     * @param bool               $console    Whether a command runs.
     * @param Closure|null       $clock      The clock.
     *
     * @return OwnedServicesAlerter
     */
    private function alerter
    (
        ?CurrentCaller $caller     = new CurrentCaller() ,
        string         $accountUrl = 'https://app.example.com/admin/users/{userId}' ,
        ?AfterResponse $after      = null ,
        bool           $console    = false ,
        ?Closure       $clock      = null
    )
    :OwnedServicesAlerter
    {
        return new OwnedServicesAlerter
        (
            services      : $this->services ,
            users         : $this->users ,
            mailer        : new SecurityAlertMailer
            (
                mailer : $this->mailer ,
                alerts : [ Config::ENABLED => true , Config::ENVIRONMENT => 'staging' , Config::EMAILS => [ 'ops@example.com' ] ] ,
                sender : [ Config::FROM => 'noreply@example.com' ] ,
                logger : $this->logger ,
            ) ,
            caller        : $caller?->identify( 'account-1' ) ,
            accountUrl    : $accountUrl ,
            afterResponse : $after ,
            logger        : $this->logger ,
            console       : $console ,
            clock         : $clock ?? fn() :DateTimeImmutable => $this->date( 5 ) ,
        ) ;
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
        return new DateTimeImmutable( '2026-12-29 14:00' , new DateTimeZone( 'Europe/Paris' ) )->setTime( 14 , $minute ) ;
    }

    /**
     * Paul, as the base gives him back when he is removed.
     *
     * @return User
     */
    private function paul() :User
    {
        return new User( [ Schema::_KEY => '7' , ...self::ACCOUNTS[ Schema::_KEY ][ '7' ] ] ) ;
    }

    /**
     * Tells an alerter that accounts were removed.
     *
     * @param OwnedServicesAlerter $alerter The alerter.
     * @param mixed                $data    What the base gave back.
     *
     * @return void
     */
    private function remove( OwnedServicesAlerter $alerter , mixed $data ) :void
    {
        $alerter->onAccountDeleted( new AfterDelete( data : $data ) ) ;
    }

    /**
     * An active service.
     *
     * @param string               $owner The key of its owner.
     * @param string               $name  Its name.
     * @param array<string, mixed> $more  What else it has.
     *
     * @return array<string, mixed>
     */
    private function service( string $owner , string $name , array $more = [] ) :array
    {
        return [ Schema::OWNER => $owner , Schema::NAME => $name , Schema::ACTIVE => true , ...$more ] ;
    }
}
