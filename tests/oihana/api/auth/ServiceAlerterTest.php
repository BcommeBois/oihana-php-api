<?php

namespace tests\oihana\api\auth ;

use DateTimeImmutable ;
use DateTimeZone ;
use RuntimeException ;

use oihana\api\auth\AlertSilence ;
use oihana\api\auth\CurrentCaller ;
use oihana\api\auth\m2m\ServiceCall ;
use oihana\api\auth\ServiceAlerter ;
use oihana\api\auth\traits\DeferredAlertTrait ;
use oihana\api\enums\Config ;
use oihana\api\init\AfterResponse ;
use oihana\api\mail\SecurityAlertMailer ;

use oihana\arango\enums\Arango ;
use oihana\arango\models\Documents ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\CoversTrait ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use Psr\Log\LogLevel ;

use tests\oihana\api\auth\casbin\mocks\InMemoryMemcached ;
use tests\oihana\api\mail\RecordingMailer ;
use tests\oihana\api\middlewares\RecordingLogger ;

use xyz\oihana\schema\auth\Permission ;
use xyz\oihana\schema\auth\Service ;
use xyz\oihana\schema\auth\User ;

/**
 * The emails that leave when a service account is created, given a new key, or allowed more than before.
 *
 * @package tests\oihana\api\auth
 * @author  Marc Alcaraz
 */
#[CoversClass( ServiceAlerter::class )]
#[CoversTrait( DeferredAlertTrait::class )]
final class ServiceAlerterTest extends TestCase
{
    /**
     * What was logged.
     */
    private RecordingLogger $logger ;

    /**
     * The mailer behind the alerts.
     */
    private RecordingMailer $mailer ;

    /**
     * The number of documents read.
     */
    private int $read = 0 ;

    /**
     * The service, as the base holds it ; `null` : none.
     */
    private ?object $service = null ;

    /**
     * The timezone of PHP before the test.
     */
    private string $timezone = '' ;

    protected function setUp() :void
    {
        $this->timezone = date_default_timezone_get() ;

        date_default_timezone_set( 'Europe/Paris' ) ;

        $this->logger  = new RecordingLogger() ;
        $this->mailer  = new RecordingMailer() ;
        $this->read    = 0 ;
        $this->service = $this->service() ;
    }

    protected function tearDown() :void
    {
        date_default_timezone_set( $this->timezone ) ;
    }

    // ---------------------------------------------------------------- created

    public function testACreationSaysWhoseServiceItIsAndWhatToDo() :void
    {
        $this->alerter()->onCreated( '41' ) ;

        $this->assertSame( '[STAGING] Sécurité : accès de machine créé, « export-stock »' , $this->mailer->emails[ 0 ]->getSubject() ) ;
        $this->assertSame
        (
            [
                'L\'accès de machine « export-stock » a été créé. Son fichier de clé permet à un programme de se connecter sans mot de passe.' ,
                '' ,
                '  Accès        : export-stock' ,
                '  Propriétaire : Paul Morel' ,
                '  Par          : Léa Martin' ,
                '  Le           : 12/01/2027 12:40' ,
                '  Expire       : jamais' ,
                '  Adresses     : toutes' ,
                '  Fiche        : https://app.example.com/admin/services/41' ,
                '' ,
                'Si ce n\'était pas prévu :' ,
                '  - demander à la personne qui l\'a créé ;' ,
                '  - si ce n\'est pas elle, désactiver l\'accès depuis sa fiche, puis fermer les sessions de cette personne.' ,
            ] ,
            $this->body()
        ) ;
        $this->assertSame( [ LogLevel::WARNING ] , array_column( $this->logger->lines , 'level' ) ) ;
        $this->assertSame( 'The service 41 was created by account-1.' , $this->logger->lines[ 0 ][ 'message' ] ) ;
    }

    public function testACreationSaysTheEndInTheTimezoneOfPhpAndTheAddresses() :void
    {
        $this->service = $this->service( [ Service::EXPIRES_AT => '2027-01-31T23:30:00Z' , Service::ALLOWED_IPS => [ '203.0.113.7' , '198.51.100.*' ] ] ) ;

        $this->alerter()->onCreated( '41' ) ;

        $this->assertContains( '  Expire       : 01/02/2027 00:30' , $this->body() ) ;
        $this->assertContains( '  Adresses     : 203.0.113.7, 198.51.100.*' , $this->body() ) ;
    }

    public function testAnUnreadableEndIsGivenAsItIs() :void
    {
        $this->service = $this->service( [ Service::EXPIRES_AT => 'soon' ] ) ;

        $this->alerter()->onCreated( '41' ) ;

        $this->assertContains( '  Expire       : soon' , $this->body() ) ;
    }

    /**
     * 🚨 A base that does not answer must not hide a creation.
     */
    public function testAServiceThatCannotBeReadIsToldByItsKey() :void
    {
        $this->alerter( failing : true )->onCreated( '41' ) ;

        $this->assertContains( '  Accès        : 41' , $this->body() ) ;
        $this->assertContains( '  Propriétaire : inconnu' , $this->body() ) ;
        $this->assertStringContainsString( '« 41 »' , (string) $this->mailer->emails[ 0 ]->getSubject() ) ;
    }

    public function testAnOwnerWithoutANameIsToldByItsKey() :void
    {
        $this->service = $this->service( [ Schema::OWNER => '999' ] ) ;

        $this->alerter()->onCreated( '41' ) ;

        $this->assertContains( '  Propriétaire : 999' , $this->body() ) ;
    }

    public function testWithoutAnAddressThePageIsLeftOut() :void
    {
        $this->alerter( serviceUrl : '' )->onCreated( '41' ) ;

        $this->assertStringNotContainsString( 'Fiche' , implode( "\n" , array_slice( $this->body() , 0 , 9 ) ) ) ;
    }

    public function testAServiceThatCreatesAnotherIsNamed() :void
    {
        $this->alerter( caller : new CurrentCaller()->identify( 'service:42' ) , call : new ServiceCall()->identify( '42' , 'partner' ) )->onCreated( '41' ) ;

        $this->assertContains( '  Par          : le compte de service partner' , $this->body() ) ;
    }

    public function testACallerNobodyKnowsIsLoggedAsSuch() :void
    {
        $this->alerter( caller : new CurrentCaller() )->onCreated( '41' ) ;

        $this->assertSame( 'The service 41 was created by an unknown caller.' , $this->logger->lines[ 0 ][ 'message' ] ) ;
        $this->assertContains( '  Par          : personne de connecté' , $this->body() ) ;
    }

    public function testTheEmailWaitsForTheResponseAndKeepsTheTimeOfTheGesture() :void
    {
        $minute = 40 ;
        $after  = new AfterResponse( $this->logger , static function() :void {} ) ;

        $this->alerter( after : $after , clock : function() use ( &$minute ) :DateTimeImmutable { return $this->date( $minute ) ; } )->onCreated( '41' ) ;

        $this->assertSame( 0  , $this->read , 'Nothing is read before the response.' ) ;
        $this->assertSame( [] , $this->mailer->emails ) ;

        $minute = 59 ;
        $after->run() ;

        $this->assertContains( '  Le           : 12/01/2027 12:40' , $this->body() ) ;
    }

    // ---------------------------------------------------------------- key renewed

    public function testARenewalSaysThatTheEarlierKeyIsGone() :void
    {
        $this->alerter()->onKeyRenewed( '41' , true ) ;

        $this->assertSame( '[STAGING] Sécurité : clé renouvelée, accès de machine « export-stock »' , $this->mailer->emails[ 0 ]->getSubject() ) ;
        $this->assertSame
        (
            [
                'La clé de l\'accès de machine « export-stock » a été renouvelée. Un nouveau fichier de clé a été remis à la personne qui l\'a demandé.' ,
                '' ,
                '  Accès        : export-stock' ,
                '  Propriétaire : Paul Morel' ,
                '  Par          : Léa Martin' ,
                '  Le           : 12/01/2027 12:40' ,
                '  Ancienne clé : supprimée' ,
                '  Fiche        : https://app.example.com/admin/services/41' ,
                '' ,
                'Si ce n\'était pas prévu :' ,
                '  - demander à la personne qui l\'a renouvelée ;' ,
                '  - si ce n\'est pas elle, désactiver l\'accès depuis sa fiche.' ,
            ] ,
            $this->body()
        ) ;
        $this->assertSame( 'The key of the service 41 was renewed by account-1.' , $this->logger->lines[ 0 ][ 'message' ] ) ;
    }

    public function testARenewalSaysThatTheEarlierKeyMayStillWork() :void
    {
        $this->alerter()->onKeyRenewed( '41' , false ) ;

        $this->assertContains( '  Ancienne clé : peut-être encore valable, renouveler de nouveau' , $this->body() ) ;
    }

    public function testACreationAndARenewalAreNeverSilenced() :void
    {
        $alerter = $this->alerter( silence : $this->silence() ) ;

        $alerter->onPolicyGiven( '41' , '5' ) ;
        $alerter->onCreated    ( '41' ) ;
        $alerter->onKeyRenewed ( '41' , true ) ;
        $alerter->onKeyRenewed ( '41' , true ) ;

        $this->assertCount( 4 , $this->mailer->emails ) ;
    }

    // ---------------------------------------------------------------- widened

    public function testAPolicyGivenIsToldByItsName() :void
    {
        $this->alerter( silence : $this->silence() )->onPolicyGiven( '41' , '5' ) ;

        $this->assertSame( '[STAGING] Sécurité : accès de machine « export-stock » élargi' , $this->mailer->emails[ 0 ]->getSubject() ) ;
        $this->assertSame
        (
            [
                'L\'accès de machine « export-stock » peut faire plus qu\'avant.' ,
                '' ,
                '  Changement   : la politique « Lecture des clients » a été ajoutée' ,
                '  Accès        : export-stock' ,
                '  Propriétaire : Paul Morel' ,
                '  Par          : Léa Martin' ,
                '  Le           : 12/01/2027 12:40' ,
                '  Fiche        : https://app.example.com/admin/services/41' ,
                '' ,
                'Les autres changements de cette personne sur cet accès n\'enverront pas de courriel pendant 15 minutes : regarder la fiche.' ,
                '' ,
                'Si ce n\'était pas prévu :' ,
                '  - demander à la personne qui l\'a changé ;' ,
                '  - si ce n\'est pas elle, désactiver l\'accès depuis sa fiche.' ,
            ] ,
            $this->body()
        ) ;
        $this->assertSame( 'The service 41 was given more by account-1.' , $this->logger->lines[ 0 ][ 'message' ] ) ;
    }

    public function testAPermissionGivenIsToldByItsSubject() :void
    {
        $this->alerter()->onPermissionGiven( '41' , '6' ) ;

        $this->assertContains( '  Changement   : le droit « customers:list » a été ajouté' , $this->body() ) ;
    }

    public function testARightThatIsNotFoundIsToldByItsKey() :void
    {
        $alerter = $this->alerter() ;

        $alerter->onPolicyGiven    ( '41' , '998' ) ;
        $alerter->onPermissionGiven( '41' , '999' ) ;

        $this->assertContains( '  Changement   : la politique « 998 » a été ajoutée' , $this->body() ) ;
        $this->assertContains( '  Changement   : le droit « 999 » a été ajouté'      , $this->body( 1 ) ) ;
    }

    public function testSeveralWideningsOfAServiceBySomeoneSendOneEmailAndAreAllLogged() :void
    {
        $silence = $this->silence() ;
        $alerter = $this->alerter( silence : $silence ) ;

        $alerter->onPolicyGiven    ( '41' , '5' ) ;
        $alerter->onPermissionGiven( '41' , '6' ) ;

        $this->assertCount( 1 , $this->mailer->emails ) ;
        $this->assertCount( 2 , $this->logger->lines  ) ;

        $this->alerter( caller : new CurrentCaller()->identify( 'account-2' ) , silence : $silence )->onPermissionGiven( '41' , '6' ) ;

        $this->assertCount( 2 , $this->mailer->emails , 'Someone else sends their own.' ) ;

        $alerter->onPermissionGiven( '42' , '6' ) ;

        $this->assertCount( 3 , $this->mailer->emails , 'Another service sends its own.' ) ;
    }

    public function testWithoutASilenceEachWideningSendsItsEmailAndPromisesNothing() :void
    {
        $alerter = $this->alerter() ;

        $alerter->onPolicyGiven    ( '41' , '5' ) ;
        $alerter->onPermissionGiven( '41' , '6' ) ;

        $this->assertCount( 2 , $this->mailer->emails ) ;
        $this->assertStringNotContainsString( 'minutes' , implode( "\n" , $this->body() ) ) ;
    }

    /**
     * What a change of a service tells.
     *
     * @return array<string, array{0:array<string, mixed>, 1:array<string, mixed>, 2:list<string>}>
     */
    public static function changes() :array
    {
        $ips = Service::ALLOWED_IPS ;
        $end = Service::EXPIRES_AT ;

        return
        [
            'an address added'                 => [ [ $ips => [ '192.0.2.1' ] ] , [ $ips => [ '192.0.2.1' , '203.0.113.7' ] ] , [ 'l\'adresse 203.0.113.7 a été ajoutée' ] ] ,
            'two addresses added'              => [ [ $ips => [ '192.0.2.1' ] ] , [ $ips => [ '203.0.113.7' , '203.0.113.8' ] ] , [ 'les adresses 203.0.113.7, 203.0.113.8 ont été ajoutées' ] ] ,
            'the list emptied'                 => [ [ $ips => [ '192.0.2.1' ] ] , [ $ips => [] ] , [ 'toutes les adresses sont maintenant acceptées' ] ] ,
            'the list removed'                 => [ [ $ips => [ '192.0.2.1' ] ] , [ $ips => null ] , [ 'toutes les adresses sont maintenant acceptées' ] ] ,
            'an unreadable list put right'     => [ [ $ips => '192.0.2.1' ] , [ $ips => [ '192.0.2.1' ] ] , [ 'l\'adresse 192.0.2.1 a été ajoutée' ] ] ,
            'a later end'                      => [ [ $end => '2027-01-31T11:00:00Z' ] , [ $end => '2027-12-31T11:00:00Z' ] , [ 'la date de fin passe du 31/01/2027 12:00 au 31/12/2027 12:00' ] ] ,
            'the end removed'                  => [ [ $end => '2027-01-31T11:00:00Z' ] , [ $end => null ] , [ 'la date de fin a été retirée' ] ] ,
            'an unreadable end put right'      => [ [ $end => 'soon' ] , [ $end => '2027-12-31T11:00:00Z' ] , [ 'la date de fin passe du soon au 31/12/2027 12:00' ] ] ,
            'active again'                     => [ [ Schema::ACTIVE => false ] , [ Schema::ACTIVE => true ] , [ 'l\'accès a été réactivé' ] ] ,
            'several at once'                  =>
            [
                [ $ips => [ '192.0.2.1' ] , $end => '2027-01-31T11:00:00Z' , Schema::ACTIVE => false ] ,
                [ $ips => []              , $end => null                   , Schema::ACTIVE => true  ] ,
                [ 'toutes les adresses sont maintenant acceptées' , 'la date de fin a été retirée' , 'l\'accès a été réactivé' ] ,
            ] ,
            'nothing'                          => [ [] , [] , [] ] ,
            'a new name'                       => [ [] , [ Schema::NAME => 'export-prices' ] , [] ] ,
            'an address removed'               => [ [ $ips => [ '192.0.2.1' , '203.0.113.7' ] ] , [ $ips => [ '192.0.2.1' ] ] , [] ] ,
            'a first list'                     => [ [ $ips => [] ] , [ $ips => [ '192.0.2.1' ] ] , [] ] ,
            'a sooner end'                     => [ [ $end => '2027-12-31T11:00:00Z' ] , [ $end => '2027-01-31T11:00:00Z' ] , [] ] ,
            'a first end'                      => [ [ $end => null ] , [ $end => '2027-01-31T11:00:00Z' ] , [] ] ,
            'the same end, written otherwise'  => [ [ $end => '2027-01-31T11:00:00Z' ] , [ $end => '2027-01-31T12:00:00+01:00' ] , [] ] ,
            'disabled'                         => [ [ Schema::ACTIVE => true ] , [ Schema::ACTIVE => false ] , [] ] ,
        ] ;
    }

    /**
     * @param array<string, mixed> $before   What the service held.
     * @param array<string, mixed> $after    What it holds now.
     * @param list<string>         $expected The changes told ; empty : no email.
     */
    #[DataProvider( 'changes' )]
    public function testOnlyWhatLetsAServiceDoMoreIsTold( array $before , array $after , array $expected ) :void
    {
        $alerter = $this->alerter() ;

        $this->service = $this->service( $before ) ;
        $snapshot      = $alerter->snapshot( '41' ) ;
        $this->service = $this->service( $after ) ;

        $alerter->onChanged( '41' , $snapshot ) ;

        if( $expected === [] )
        {
            $this->assertSame( [] , $this->mailer->emails ) ;
            $this->assertSame( [] , $this->logger->lines  ) ;
            return ;
        }

        $told = array_values( array_filter( $this->body() , static fn( string $line ) :bool => str_starts_with( $line , '  Changement' ) ) ) ;

        $this->assertSame( array_map( static fn( string $change ) :string => '  Changement   : ' . $change , $expected ) , $told ) ;
    }

    /**
     * 🚨 Widened then narrowed before the email leaves : the widening is told all the same.
     */
    public function testAChangeTakenBackAtOnceIsStillTold() :void
    {
        $after   = new AfterResponse( $this->logger , static function() :void {} ) ;
        $alerter = $this->alerter( after : $after ) ;

        $this->service = $this->service( [ Service::ALLOWED_IPS => [ '192.0.2.1' ] ] ) ;
        $snapshot      = $alerter->snapshot( '41' ) ;
        $this->service = $this->service( [ Service::ALLOWED_IPS => [] ] ) ;

        $alerter->onChanged( '41' , $snapshot ) ;

        $this->service = $this->service( [ Service::ALLOWED_IPS => [ '192.0.2.1' ] ] ) ;
        $after->run() ;

        $this->assertContains( '  Changement   : toutes les adresses sont maintenant acceptées' , $this->body() ) ;
    }

    public function testAServiceThatCannotBeReadIsNotComparedAndTheFailureIsLogged() :void
    {
        $alerter = $this->alerter( failing : true ) ;

        $this->assertNull( $alerter->snapshot( '41' ) ) ;

        $alerter->onChanged( '41' , null ) ;
        $alerter->onChanged( '41' , $this->service( [ Service::ALLOWED_IPS => [ '192.0.2.1' ] ] ) ) ;

        $this->assertSame( [] , $this->mailer->emails ) ;
        $this->assertCount( 2 , $this->logger->lines  ) ;
    }

    public function testAnEmailThatCannotLeaveThrowsNothingAndSilencesNothing() :void
    {
        $silence = $this->silence() ;

        $this->alerter( mailer : new RecordingMailer( 'no route' ) , silence : $silence )->onPolicyGiven( '41' , '5' ) ;
        $this->alerter( silence : $silence )->onPolicyGiven( '41' , '5' ) ;

        $this->assertCount( 1 , $this->mailer->emails ) ;
    }

    /**
     * The alerter under test. By default, Léa Martin is connected, and nothing silences.
     *
     * @param CurrentCaller|null                $caller     Who is connected.
     * @param ServiceCall|null                  $call       The service account that calls.
     * @param AlertSilence|null                 $silence    The silence.
     * @param string                            $serviceUrl The address of the page of a service.
     * @param RecordingMailer|null              $mailer     The mailer ; `null` : the one that keeps the emails.
     * @param AfterResponse|null                $after      What waits for the response.
     * @param callable():DateTimeImmutable|null $clock      The clock ; `null` : 12/01/2027 12:40.
     * @param bool                              $failing    Whether the services cannot be read.
     *
     * @return ServiceAlerter
     */
    private function alerter
    (
        ?CurrentCaller   $caller     = null ,
        ?ServiceCall     $call       = null ,
        ?AlertSilence    $silence    = null ,
        string           $serviceUrl = 'https://app.example.com/admin/services/{serviceId}' ,
        ?RecordingMailer $mailer     = null ,
        ?AfterResponse   $after      = null ,
        ?callable        $clock      = null ,
        bool             $failing    = false
    )
    :ServiceAlerter
    {
        return new ServiceAlerter
        (
            services      : $this->documents( fn() :?object => $failing ? throw new RuntimeException( 'the base is down' ) : $this->service ) ,
            users         : $this->documents( static fn( string $value ) :?object => match( $value )
            {
                'account-1' => new User( [ Schema::GIVEN_NAME => 'Léa'  , Schema::FAMILY_NAME => 'Martin' ] ) ,
                '7'         => new User( [ Schema::GIVEN_NAME => 'Paul' , Schema::FAMILY_NAME => 'Morel'  ] ) ,
                default     => null ,
            }) ,
            policies      : $this->documents( static fn( string $value ) :?object => $value === '5' ? (object) [ Schema::NAME         => 'Lecture des clients' ] : null ) ,
            permissions   : $this->documents( static fn( string $value ) :?object => $value === '6' ? (object) [ Permission::SUBJECT => 'customers:list'      ] : null ) ,
            mailer        : new SecurityAlertMailer
            (
                mailer : $mailer ?? $this->mailer ,
                alerts : [ Config::ENABLED => true , Config::ENVIRONMENT => 'staging' , Config::EMAILS => [ 'ops@example.com' ] ] ,
                sender : [ Config::FROM => 'noreply@example.com' ] ,
                logger : $this->logger ,
            ) ,
            caller        : $caller ?? new CurrentCaller()->identify( 'account-1' ) ,
            serviceCall   : $call ,
            silence       : $silence ,
            serviceUrl    : $serviceUrl ,
            afterResponse : $after ,
            logger        : $this->logger ,
            console       : false ,
            clock         : $clock ?? fn() :DateTimeImmutable => $this->date( 40 ) ,
        ) ;
    }

    /**
     * The lines of an email, after the one that says where it comes from.
     *
     * @param int $index The rank of the email.
     *
     * @return list<string>
     */
    private function body( int $index = 0 ) :array
    {
        $this->assertArrayHasKey( $index , $this->mailer->emails , 'An email was expected.' ) ;

        return array_slice( explode( "\n" , (string) $this->mailer->emails[ $index ]->getTextBody() ) , 2 ) ;
    }

    /**
     * The 12/01/2027 at 12 h, and some minutes.
     *
     * @param int $minute The minutes.
     *
     * @return DateTimeImmutable
     */
    private function date( int $minute ) :DateTimeImmutable
    {
        return new DateTimeImmutable( '2027-01-12 12:00' , new DateTimeZone( 'Europe/Paris' ) )->setTime( 12 , $minute ) ;
    }

    /**
     * A model that answers by the value it is asked for.
     *
     * @param callable(string):?object $answer What it answers.
     *
     * @return Documents
     */
    private function documents( callable $answer ) :Documents
    {
        $documents = $this->createStub( Documents::class ) ;

        $documents->method( 'get' )->willReturnCallback( function( array $init ) use ( $answer ) :?object
        {
            $this->read++ ;

            return $answer( (string) $init[ Arango::VALUE ] ) ;
        }) ;

        return $documents ;
    }

    /**
     * A service of Paul Morel, active, without an end, open to every address.
     *
     * @param array<string, mixed> $fields What it holds otherwise.
     *
     * @return object
     */
    private function service( array $fields = [] ) :object
    {
        return (object) ( $fields + [ Schema::NAME => 'export-stock' , Schema::OWNER => '7' , Schema::ACTIVE => true ] ) ;
    }

    /**
     * A silence of 15 minutes.
     *
     * @return AlertSilence
     */
    private function silence() :AlertSilence
    {
        return new AlertSilence( new InMemoryMemcached() ) ;
    }
}
