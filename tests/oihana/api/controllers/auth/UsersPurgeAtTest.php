<?php

namespace tests\oihana\api\controllers\auth ;

use oihana\api\controllers\auth\traits\DisabledAccountRetentionTrait ;
use oihana\api\controllers\auth\UsersController ;
use oihana\arango\enums\Arango ;
use oihana\arango\models\Documents ;
use oihana\arango\models\Edges ;
use oihana\controllers\enums\ControllerParam ;
use oihana\enums\http\HttpStatusCode ;
use oihana\enums\http\RequestAttribute ;
use oihana\enums\Output ;
use oihana\signals\Signal ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\CoversTrait ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use Psr\Http\Message\ResponseInterface ;
use Psr\Log\LoggerInterface ;
use Psr\Log\LogLevel ;

use RuntimeException ;

use Slim\Psr7\Factory\ServerRequestFactory ;
use Slim\Psr7\Response ;

use tests\oihana\api\controllers\ControllerContainer ;
use tests\oihana\api\middlewares\RecordingLogger ;

use xyz\oihana\schema\auth\User ;

/**
 * The date from which a disabled account may be removed, in the answers of `/users/{id}`. It is said when the command would remove
 * the account, and null whenever it would keep it. The accounts are fictional.
 *
 * @package tests\oihana\api\controllers\auth
 * @author  Marc Alcaraz
 */
#[CoversClass( UsersController::class )]
#[CoversTrait( DisabledAccountRetentionTrait::class )]
final class UsersPurgeAtTest extends TestCase
{
    /**
     * An account disabled on the 1st of June 2030.
     */
    private const array DISABLED = [ '_key' => '12' , 'status' => 'disabled' , 'disabledAt' => '2030-06-01T10:12:00Z' , 'protected' => false ] ;

    /**
     * How many times the superadmin role was read.
     */
    private int $rolesRead = 0 ;

    /**
     * The date follows the one of the disabling, in UTC, whatever the way the base writes it.
     */
    public function testADisabledAccountSaysFromWhenItMayBeRemoved() :void
    {
        $this->assertSame( '2031-06-01T10:12:00Z' , $this->user()[ 'purgeAt' ] ?? null ) ;
        $this->assertSame( '2030-07-01T10:12:00Z' , $this->user( days : 30 )[ 'purgeAt' ] ?? null ) ;
        $this->assertSame( '2031-06-01T10:12:00Z' , $this->user( [ 'disabledAt' => '2030-06-01T12:12:00.250+02:00' ] )[ 'purgeAt' ] ?? null ) ;
        $this->assertSame( '2031-06-01T10:12:00Z' , $this->user( method : 'patch' )[ 'purgeAt' ] ?? null ) ;
        $this->assertSame( '2031-06-01T10:12:00Z' , $this->user( [ 'protected' => null ] )[ 'purgeAt' ] ?? null ) ;
    }

    /**
     * @return array<string, array{ 0: array<string, mixed>, 1?: int, 2?: object|null }>
     */
    public static function kept() :array
    {
        return
        [
            'an active account'               => [ [ 'status' => 'active' , 'disabledAt' => null ] ] ,
            'an active one with an old date'  => [ [ 'status' => 'active' ] ] ,
            'a protected account'             => [ [ 'protected' => true ] ] ,
            'a superadmin'                    => [ [ '_key' => 'root' ] ] ,
            'disabled without a date'         => [ [ 'disabledAt' => null ] ] ,
            'disabled with an empty date'     => [ [ 'disabledAt' => '' ] ] ,
            'disabled with a date unreadable' => [ [ 'disabledAt' => 'long ago' ] ] ,
            'accounts kept for ever'          => [ [] , 0 ] ,
            'a negative number of days'       => [ [] , -1 ] ,
            'no superadmin role'              => [ [] , 365 , null ] ,
            'a superadmin role without a key' => [ [] , 365 , (object) [ 'name' => 'superadmin' ] ] ,
        ] ;
    }

    /**
     * @param array<string, mixed> $account
     */
    #[DataProvider( 'kept' )]
    public function testAnAccountNoRemovalIsPlannedForHasNoDate( array $account , int $days = 365 , ?object $role = new User( [ '_key' => 'sa' ] ) ) :void
    {
        $user = $this->user( $account , $days , $role ) ;

        $this->assertArrayHasKey( 'purgeAt' , $user ) ;
        $this->assertNull( $user[ 'purgeAt' ] ) ;
    }

    /**
     * The roles are read for a disabled account alone : the others answer as fast as before.
     */
    public function testTheRolesAreReadForADisabledAccountAlone() :void
    {
        $this->user( [ 'status' => 'active' , 'disabledAt' => null ] ) ;
        $this->user( days : 0 ) ;

        $this->assertSame( 0 , $this->rolesRead ) ;

        $this->user() ;

        $this->assertSame( 1 , $this->rolesRead ) ;
    }

    /**
     * @return array<string, array{ 0: list<string> }>
     */
    public static function unread() :array
    {
        return [ 'the state' => [ [ 'status' ] ] , 'the date' => [ [ 'disabledAt' ] ] , 'the protection' => [ [ 'protected' ] ] ] ;
    }

    /**
     * An answer that did not read what tells the date says nothing : a null would say that no removal is planned.
     *
     * @param list<string> $fields
     */
    #[DataProvider( 'unread' )]
    public function testAnAnswerThatDidNotReadItSaysNothing( array $fields ) :void
    {
        $user = $this->user( without : $fields ) ;

        $this->assertSame( '12' , $user[ '_key' ] ?? null ) ;
        $this->assertArrayNotHasKey( 'purgeAt' , $user ) ;
    }

    /**
     * An active account says null even when the rest was not read.
     */
    public function testAnActiveAccountNeedsNothingElse() :void
    {
        $user = $this->user( [ 'status' => 'active' ] , without : [ 'disabledAt' , 'protected' ] ) ;

        $this->assertArrayHasKey( 'purgeAt' , $user ) ;
        $this->assertNull( $user[ 'purgeAt' ] ) ;
    }

    /**
     * Without the option, an answer is what it was.
     */
    public function testWithoutTheDaysNothingIsAdded() :void
    {
        foreach( [ null , '365' ] as $days )
        {
            $this->assertArrayNotHasKey( 'purgeAt' , $this->user( days : $days ) ) ;
        }
    }

    /**
     * Roles that cannot be read are logged, and the user is served without the date.
     */
    public function testRolesThatCannotBeReadLeaveTheDateOut() :void
    {
        $logger = new RecordingLogger() ;
        $user   = $this->user( role : new RuntimeException( 'base down' ) , logger : $logger ) ;

        $this->assertSame( '12' , $user[ '_key' ] ?? null ) ;
        $this->assertArrayNotHasKey( 'purgeAt' , $user ) ;
        $this->assertSame( [ LogLevel::WARNING ] , array_column( $logger->lines , 'level' ) ) ;
        $this->assertStringContainsString( 'base down' , $logger->lines[ 0 ][ 'message' ] ) ;
    }

    /**
     * A list does not say it : it would read the roles of each account.
     */
    public function testAListDoesNotSayIt() :void
    {
        $users = $this->user( method : 'list' ) ;

        $this->assertSame( '12' , $users[ 0 ][ '_key' ] ?? null ) ;
        $this->assertArrayNotHasKey( 'purgeAt' , $users[ 0 ] ) ;
        $this->assertSame( 0 , $this->rolesRead ) ;
    }

    /**
     * Reads a user through the controller, and gives the result of its answer. A controller leaves the null fields out of its answer ;
     * here they are kept, to tell a removal that is not planned from one that is not known.
     *
     * @param array<string, mixed> $account What changes in {@see self::DISABLED}.
     * @param mixed                $days    The days a disabled account is kept.
     * @param object|null          $role    The superadmin role, or what its reading raises.
     * @param string               $method  `get`, `list` or `patch`.
     * @param list<string>         $without The fields the answer did not read.
     * @param RecordingLogger      $logger  The log.
     *
     * @return array<array-key, mixed>
     */
    private function user
    (
        array           $account = []                          ,
        mixed           $days    = 365                         ,
        ?object         $role    = new User( [ '_key' => 'sa' ] ) ,
        string          $method  = 'get'                       ,
        array           $without = []                          ,
        RecordingLogger $logger  = new RecordingLogger()
    )
    :array
    {
        $document = array_diff_key( [ ...self::DISABLED , ...$account ] , array_flip( $without ) ) ;
        $read     = static fn() :User => new User( $document ) ;
        $model    = $this->documents
        ([
            'exist'     => static fn() :bool   => true ,
            'foundRows' => static fn() :int    => 1 ,
            'get'       => $read ,
            'list'      => static fn() :array  => [ $read() ] ,
            'update'    => static fn() :object => (object) [ Schema::_KEY => $document[ '_key' ] ] ,
        ]) ;

        $roles = $this->documents
        ([
            'get' => function() use ( $role ) :?object
            {
                $this->rolesRead++ ;

                return $role instanceof RuntimeException ? throw $role : $role ;
            } ,
        ]) ;

        $controller = new UsersController( ControllerContainer::create( [ LoggerInterface::class => $logger ] ) ,
        [
            Arango::MODEL                           => $model ,
            ControllerParam::JSON_SERIALIZE_OPTIONS => [] ,
            UsersController::PURGE_DISABLED_AFTER   => $days ,
            UsersController::ROLES_MODEL            => $roles ,
            UsersController::USER_HAS_ROLES         => $this->userHasRoles() ,
        ]) ;

        $request  = new ServerRequestFactory()->createServerRequest( $method === 'patch' ? 'PATCH' : 'GET' , '/' )
                                              ->withAttribute( RequestAttribute::USER_ID , 'u42' )
                                              ->withParsedBody( [] ) ;
        $response = $controller->{ $method }( $request , new Response() , [ Arango::ID => $document[ '_key' ] ] ) ;

        $this->assertInstanceOf( ResponseInterface::class , $response ) ;
        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() , (string) $response->getBody() ) ;

        $body = json_decode( (string) $response->getBody() , true ) ;

        $this->assertIsArray( $body ) ;
        $this->assertIsArray( $body[ Output::RESULT ] ?? null ) ;

        return $body[ Output::RESULT ] ;
    }

    /**
     * A model whose methods answer.
     *
     * @param array<string, callable> $methods The answers, by method.
     *
     * @return Documents
     */
    private function documents( array $methods ) :Documents
    {
        $model = static::getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods( array_keys( $methods ) )->getStub() ;

        foreach( $methods as $method => $answer )
        {
            $model->method( $method )->willReturnCallback( $answer ) ;
        }

        return $model ;
    }

    /**
     * The roles of the accounts : `root` is a superadmin.
     *
     * @return Edges
     */
    private function userHasRoles() :Edges
    {
        $edges = static::getStubBuilder( Edges::class )->disableOriginalConstructor()->onlyMethods( [ 'count' ] )->getStub() ;

        $edges->method( 'count' )->willReturnCallback
        (
            static fn( array $init ) :int => $init[ Arango::BINDS ] === [ 'userId' => 'users/root' , 'roleId' => 'roles/sa' ] ? 1 : 0
        ) ;

        $edges->from = $this->documents( [ 'get' => static fn() :null => null ] ) ;
        $edges->to   = $this->documents( [ 'get' => static fn() :null => null ] ) ;

        $edges->from->afterDelete = new Signal() ;
        $edges->from->collection  = 'users' ;
        $edges->to->afterDelete   = new Signal() ;
        $edges->to->collection    = 'roles' ;

        return $edges ;
    }
}
