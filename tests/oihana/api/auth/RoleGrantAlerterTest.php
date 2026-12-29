<?php

namespace tests\oihana\api\auth ;

use Closure ;
use DateTimeImmutable ;
use DateTimeZone ;
use RuntimeException ;

use oihana\api\auth\CurrentCaller ;
use oihana\api\auth\m2m\ServiceCall ;
use oihana\api\auth\RoleGrantAlerter ;
use oihana\api\enums\Config ;
use oihana\api\init\AfterResponse ;
use oihana\api\mail\SecurityAlertMailer ;

use oihana\arango\enums\Arango ;
use oihana\arango\models\Documents ;
use oihana\arango\models\Edges ;

use oihana\models\notices\AfterInsert ;

use oihana\signals\Signal ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use Psr\Log\LogLevel ;

use Symfony\Component\Mailer\MailerInterface ;

use tests\oihana\api\mail\RecordingMailer ;
use tests\oihana\api\middlewares\RecordingLogger ;

use xyz\oihana\schema\auth\Role ;
use xyz\oihana\schema\auth\User ;

use function oihana\core\env\processUserName ;

/**
 * The email that leaves when an account receives the role `superadmin` : to whom, by whom, when — and the role is given
 * whatever happens to the email.
 */
#[CoversClass( RoleGrantAlerter::class )]
final class RoleGrantAlerterTest extends TestCase
{
    /**
     * The accounts the model knows, by the field they are looked for by, then its value.
     */
    private const array ACCOUNTS =
    [
        Schema::_KEY =>
        [
            '7' => [ Schema::GIVEN_NAME => 'Paul' , Schema::FAMILY_NAME => 'Morel' , Schema::EMAIL => 'paul@example.com' ] ,
            '8' => [ Schema::GIVEN_NAME => "Paul\n  Par    : Marie" ] ,
            '9' => [] ,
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
     * What the models were asked.
     *
     * @var list<array<string, mixed>>
     */
    private array $read = [] ;

    protected function setUp() :void
    {
        $this->logger = new RecordingLogger() ;
        $this->mailer = new RecordingMailer() ;
        $this->read   = [] ;
    }

    public function testTheEmailSaysToWhomByWhomAndWhen() :void
    {
        $this->give( $this->alerter( caller : new CurrentCaller()->identify( 'account-1' ) ) , '7' , 'r1' ) ;

        $this->assertCount( 1 , $this->mailer->emails ) ;
        $this->assertSame( '[STAGING] Sécurité : rôle superadmin donné à Paul Morel' , $this->mailer->emails[ 0 ]->getSubject() ) ;
        $this->assertSame
        (
            [
                'Le rôle « superadmin » a été donné à Paul Morel.' ,
                '' ,
                '  Compte : Paul Morel (paul@example.com)' ,
                '  Par    : Léa Martin' ,
                '  Le     : 29/12/2026 14:05' ,
                '  Fiche  : https://app.example.com/admin/users/7' ,
                '' ,
                'Si ce n\'était pas prévu :' ,
                '  - demander à la personne qui a donné le rôle ;' ,
                '  - ce rôle ne se retire pas depuis l\'application : sur le serveur, command:auth:superadmin:delete supprime le compte.' ,
            ] ,
            $this->body()
        ) ;
    }

    public function testAnOrdinaryRoleAlertsNobody() :void
    {
        $this->give( $this->alerter() , '7' , 'r2' ) ;

        $this->assertSame( [] , $this->mailer->emails ) ;
        $this->assertSame( [] , $this->logger->lines ) ;
        $this->assertCount( 1 , $this->read , 'The name of the role is enough : the account is not read.' ) ;
    }

    public function testTheRolesToWatchAreASetting() :void
    {
        $alerter = $this->alerter( watched : [ 'admin' ] ) ;

        $this->give( $alerter , '7' , 'r1' ) ;
        $this->assertSame( [] , $this->mailer->emails ) ;

        $this->give( $alerter , '7' , 'r2' ) ;
        $this->assertCount( 1 , $this->mailer->emails ) ;
        $this->assertContains( '  - retirer le rôle depuis la fiche du compte.' , $this->body() ) ;
    }

    public function testNothingIsReadWithoutARoleToWatch() :void
    {
        $this->give( $this->alerter( watched : [] ) , '7' , 'r1' ) ;

        $this->assertSame( [] , $this->read ) ;
        $this->assertSame( [] , $this->mailer->emails ) ;
    }

    public function testOnlyTheFieldsOfTheEmailAreRead() :void
    {
        $this->give( $this->alerter( caller : new CurrentCaller()->identify( 'account-1' ) ) , '7' , 'r1' ) ;

        $this->assertSame
        (
            [
                [ Schema::_KEY       , 'r1'        , [ Schema::NAME ] ] ,
                [ Schema::_KEY       , '7'         , [ Schema::GIVEN_NAME , Schema::FAMILY_NAME , Schema::EMAIL ] ] ,
                [ Schema::IDENTIFIER , 'account-1' , [ Schema::GIVEN_NAME , Schema::FAMILY_NAME ] ] ,
            ] ,
            array_map( static fn( array $init ) :array => [ $init[ Arango::KEY ] , $init[ Arango::VALUE ] , array_keys( (array) $init[ Arango::QUERY_FIELDS ] ) ] , $this->read )
        ) ;
    }

    /**
     * @return array<string, array{0: Closure():array{0: ?CurrentCaller, 1: ?ServiceCall, 2: bool}, 1: string}>
     */
    public static function givers() :array
    {
        $service = static fn( ?string $name ) :array =>
        [
            new CurrentCaller()->identify( 'service:42' ) ,
            new ServiceCall()->identify( '42' , $name ) ,
            false ,
        ] ;

        return
        [
            'a service account'              => [ static fn() => $service( 'partner' ) , 'le compte de service partner' ] ,
            'a service account without name' => [ static fn() => $service( null )      , 'le compte de service 42' ] ,
            'a service only suspected'       => [ static fn() => [ new CurrentCaller()->identify( 'account-1' ) , new ServiceCall()->suspect( '42' ) , false ] , 'Léa Martin' ] ,
            'an account without a name'      => [ static fn() => [ new CurrentCaller()->identify( 'account-9' ) , null , false ] , 'un compte sans nom (identifiant account-9)' ] ,
            'nobody, over HTTP'              => [ static fn() => [ new CurrentCaller() , null , false ] , 'personne de connecté' ] ,
            'no record of the caller'        => [ static fn() => [ null , null , false ] , 'personne de connecté' ] ,
            'a command of the server'        => [ static fn() => [ new CurrentCaller() , null , true ] , 'une commande du serveur, lancée par ' . ( processUserName() ?? 'un compte inconnu' ) ] ,
        ] ;
    }

    /**
     * @param Closure():array{0: ?CurrentCaller, 1: ?ServiceCall, 2: bool} $who      Who calls.
     * @param string                                                       $expected What the email says.
     */
    #[DataProvider( 'givers' )]
    public function testTheEmailNamesWhoGaveTheRole( Closure $who , string $expected ) :void
    {
        [ $caller , $service , $console ] = $who() ;

        $this->give( $this->alerter( caller : $caller , service : $service , console : $console ) , '7' , 'r1' ) ;

        $this->assertContains( '  Par    : ' . $expected , $this->body() ) ;
    }

    public function testANameCannotAddALineToTheEmail() :void
    {
        $this->give( $this->alerter() , '8' , 'r1' ) ;

        $this->assertContains( '  Compte : Paul Par : Marie' , $this->body() ) ;
        $this->assertCount( 1 , array_filter( $this->body() , static fn( string $line ) :bool => str_starts_with( $line , '  Par ' ) ) ) ;
    }

    public function testAnAccountWithoutANameIsToldByItsKey() :void
    {
        $this->give( $this->alerter() , '9' , 'r1' ) ;

        $this->assertSame( '[STAGING] Sécurité : rôle superadmin donné au compte 9' , $this->mailer->emails[ 0 ]->getSubject() ) ;
    }

    public function testWithoutAnAddressThePageOfTheAccountIsLeftOut() :void
    {
        $this->give( $this->alerter( accountUrl : '' ) , '7' , 'r1' ) ;

        $this->assertStringNotContainsString( 'Fiche' , implode( "\n" , $this->body() ) ) ;
    }

    public function testTheEmailWaitsForTheResponseAndKeepsTheTimeOfTheGift() :void
    {
        $released = 0 ;
        $minute   = 5 ;
        $after    = new AfterResponse( $this->logger , function() use ( &$released ) :void { $released++ ; } ) ;
        $alerter  = $this->alerter( after : $after , clock : function() use ( &$minute ) :DateTimeImmutable { return $this->date( $minute ) ; } ) ;

        $this->give( $alerter , '7' , 'r1' ) ;

        $this->assertSame( [] , $this->read , 'Nothing is read before the response.' ) ;
        $this->assertSame( [] , $this->mailer->emails ) ;

        $minute = 59 ;
        $after->run() ;

        $this->assertSame( 1 , $released ) ;
        $this->assertCount( 1 , $this->mailer->emails ) ;
        $this->assertContains( '  Le     : 29/12/2026 14:05' , $this->body() ) ;
    }

    public function testARoleGivenIsLoggedEvenWhenTheEmailCannotLeave() :void
    {
        $this->give( $this->alerter( mailer : new RecordingMailer( 'no route' ) ) , '7' , 'r1' ) ;

        $this->assertSame( [ LogLevel::WARNING , LogLevel::ERROR ] , array_column( $this->logger->lines , 'level' ) ) ;
        $this->assertSame( 'The role "superadmin" was given to the account 7.' , $this->logger->lines[ 0 ][ 'message' ] ) ;
    }

    public function testARoleThatCannotBeReadIsLoggedAndDoesNotThrow() :void
    {
        $this->give( $this->alerter( roles : $this->model( static fn() => throw new RuntimeException( 'base down' ) ) ) , '7' , 'r1' ) ;

        $this->assertSame( [] , $this->mailer->emails ) ;
        $this->assertSame( [ LogLevel::ERROR , LogLevel::ERROR ] , array_column( $this->logger->lines , 'level' ) ) ;
        $this->assertStringContainsString( 'nobody is alerted' , $this->logger->lines[ 1 ][ 'message' ] ) ;
    }

    public function testAnAccountThatCannotBeReadStillAlerts() :void
    {
        $this->give( $this->alerter( users : $this->model( static fn() => throw new RuntimeException( 'base down' ) ) ) , '7' , 'r1' ) ;

        $this->assertContains( 'Le rôle « superadmin » a été donné au compte 7.' , $this->body() ) ;
        $this->assertContains( '  Compte : 7' , $this->body() ) ;
    }

    public function testAnEdgeWithoutItsEndsIsIgnored() :void
    {
        $alerter = $this->alerter() ;

        $alerter->onRoleGiven( new AfterInsert( data : null ) ) ;
        $alerter->onRoleGiven( new AfterInsert( data : (object) [ Schema::_FROM => 'users/7' ] ) ) ;
        $alerter->onRoleGiven( new AfterInsert( data : (object) [ Schema::_TO   => 'roles/r1' ] ) ) ;

        $this->assertSame( [] , $this->read ) ;
    }

    public function testRegisteredTwiceItAlertsOnce() :void
    {
        $edges   = $this->edges() ;
        $alerter = $this->alerter( edges : $edges ) ;

        $this->assertSame( $alerter , $alerter->register() ) ;
        $alerter->register() ;

        $edges->afterInsert?->emit( $this->given( '7' , 'r1' ) ) ;

        $this->assertCount( 1 , $this->mailer->emails ) ;
    }

    public function testAListenerThatFailsDoesNotSilenceTheAlert() :void
    {
        $edges = $this->edges() ;

        $edges->afterInsert?->connect( static fn() => throw new RuntimeException( 'the rights cannot be copied' ) ) ;

        $this->alerter( edges : $edges )->register() ;

        try
        {
            $edges->afterInsert?->emit( $this->given( '7' , 'r1' ) ) ;
            $this->fail( 'The other listener was expected to fail.' ) ;
        }
        catch( RuntimeException $exception )
        {
            $this->assertSame( 'the rights cannot be copied' , $exception->getMessage() ) ;
        }

        $this->assertCount( 1 , $this->mailer->emails ) ;
    }

    /**
     * The alerter under test. Without a caller, it runs over HTTP and nobody is connected.
     *
     * @param Edges|null             $edges      The edges user → role.
     * @param Documents|null         $users      The model of the accounts ; `null` : the one of {@see self::ACCOUNTS}.
     * @param Documents|null         $roles      The model of the roles ; `null` : `r1` is `superadmin`, `r2` is `admin`.
     * @param MailerInterface|null   $mailer     The mailer ; `null` : the one that keeps the emails.
     * @param CurrentCaller|null     $caller     Who is connected.
     * @param ServiceCall|null       $service    The service account that calls.
     * @param list<string>           $watched    The roles to watch.
     * @param string                 $accountUrl The address of the page of an account.
     * @param AfterResponse|null     $after      What waits for the response.
     * @param bool                   $console    Whether a command runs.
     * @param Closure|null           $clock      The clock ; `null` : 29/12/2026 14:05.
     *
     * @return RoleGrantAlerter
     */
    private function alerter
    (
        ?Edges           $edges      = null ,
        ?Documents       $users      = null ,
        ?Documents       $roles      = null ,
        ?MailerInterface $mailer     = null ,
        ?CurrentCaller   $caller     = null ,
        ?ServiceCall     $service    = null ,
        array            $watched    = [ 'superadmin' ] ,
        string           $accountUrl = 'https://app.example.com/admin/users/{userId}' ,
        ?AfterResponse   $after      = null ,
        bool             $console    = false ,
        ?Closure         $clock      = null
    )
    :RoleGrantAlerter
    {
        $names = [ 'r1' => 'superadmin' , 'r2' => 'admin' ] ;

        return new RoleGrantAlerter
        (
            userHasRoles  : $edges ?? $this->edges() ,
            users         : $users ?? $this->model( static fn( string $key , string $value ) => new User( self::ACCOUNTS[ $key ][ $value ] ?? [] ) ) ,
            roles         : $roles ?? $this->model( static fn( string $key , string $value ) => new Role( [ Schema::NAME => $names[ $value ] ?? null ] ) ) ,
            mailer        : new SecurityAlertMailer
            (
                mailer : $mailer ?? $this->mailer ,
                alerts : [ Config::ENABLED => true , Config::ENVIRONMENT => 'staging' , Config::EMAILS => [ 'ops@example.com' ] ] ,
                sender : [ Config::FROM => 'noreply@example.com' ] ,
                logger : $this->logger ,
            ) ,
            caller        : $caller ,
            serviceCall   : $service ,
            watched       : $watched ,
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
     * The edges user → role, with the signal of an insertion.
     *
     * @return Edges
     */
    private function edges() :Edges
    {
        $edges = static::getStubBuilder( Edges::class )->disableOriginalConstructor()->onlyMethods([ 'get' ])->getStub() ;

        $edges->afterInsert = new Signal() ;

        return $edges ;
    }

    /**
     * Tells an alerter that a role was given.
     *
     * @param RoleGrantAlerter $alerter The alerter.
     * @param string           $user    The key of the account.
     * @param string           $role    The key of the role.
     *
     * @return void
     */
    private function give( RoleGrantAlerter $alerter , string $user , string $role ) :void
    {
        $alerter->onRoleGiven( $this->given( $user , $role ) ) ;
    }

    /**
     * The notice of a role given.
     *
     * @param string $user The key of the account.
     * @param string $role The key of the role.
     *
     * @return AfterInsert
     */
    private function given( string $user , string $role ) :AfterInsert
    {
        return new AfterInsert( data : (object) [ Schema::_FROM => 'users/' . $user , Schema::_TO => 'roles/' . $role ] ) ;
    }

    /**
     * A model that keeps what it is asked.
     *
     * @param Closure(string,string):mixed $answer What it answers, for the field and the value looked for.
     *
     * @return Documents
     */
    private function model( Closure $answer ) :Documents
    {
        $model = static::getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'get' ])->getStub() ;

        $model->method( 'get' )->willReturnCallback( function( array $init ) use ( $answer ) :mixed
        {
            $this->read[] = $init ;

            return $answer( $init[ Arango::KEY ] , $init[ Arango::VALUE ] ) ;
        } ) ;

        return $model ;
    }
}
