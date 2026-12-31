<?php

namespace tests\oihana\api\controllers\auth ;

use oihana\api\controllers\auth\MeServicesController ;
use oihana\api\controllers\auth\ServicesController ;
use oihana\api\controllers\auth\traits\ServiceOwnerStatusTrait ;
use oihana\api\controllers\auth\UserServicesController ;
use oihana\arango\enums\Arango ;
use oihana\arango\models\Documents ;
use oihana\controllers\enums\ControllerParam ;
use oihana\enums\http\HttpStatusCode ;
use oihana\enums\http\RequestAttribute ;
use oihana\enums\Output ;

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

use xyz\oihana\schema\auth\Service ;
use xyz\oihana\schema\auth\User ;

/**
 * The state of the owner beside each service, in the answers of `/services`. The accounts are fictional.
 *
 * @package tests\oihana\api\controllers\auth
 * @author  Marc Alcaraz
 */
#[CoversClass( ServicesController::class )]
#[CoversTrait( ServiceOwnerStatusTrait::class )]
final class ServicesOwnerStatusTest extends TestCase
{
    /**
     * The state of the accounts that exist, by their key.
     */
    private const array ACCOUNTS = [ '12' => 'active' , '34' => 'disabled' ] ;

    /**
     * What the accounts were asked, a reading each.
     *
     * @var list<array<array-key, mixed>>
     */
    private array $asked = [] ;

    /**
     * A page reads its accounts in one go, each once, and nothing but their state.
     */
    public function testAListSaysTheStateOfEachOwnerInOneReading() :void
    {
        $services = $this->answer( 'list' , [ [ 'owner' => '12' ] , [ 'owner' => '34' ] , [ 'owner' => '56' ] , [ 'owner' => '12' ] , [ 'owner' => null ] ] ) ;

        $this->assertSame( [ 'active' , 'disabled' , 'deleted' , 'active' , null ] , array_column( $services , 'ownerStatus' ) ) ;
        $this->assertSame( [ '12' , '34' , '56' , '12' , null ]                    , array_column( $services , 'owner'       ) ) ;

        $this->assertCount( 1 , $this->asked ) ;
        $this->assertSame( [ 'doc._key IN @owners' ]                 , $this->asked[ 0 ][ Arango::CONDITIONS ] ) ;
        $this->assertSame( [ 'owners' => [ '12' , '34' , '56' ] ]    , $this->asked[ 0 ][ Arango::BINDS ] ) ;
        $this->assertSame( 3                                         , $this->asked[ 0 ][ Arango::LIMIT ] ) ;
        $this->assertSame( [ Schema::_KEY , User::STATUS ]           , array_keys( $this->asked[ 0 ][ Arango::QUERY_FIELDS ] ) ) ;
    }

    /**
     * One service, and the service read again once it is changed.
     */
    public function testOneServiceSaysItToo() :void
    {
        foreach( [ 'get' , 'patch' ] as $method )
        {
            $service = $this->answer( $method , [ [ 'owner' => '34' ] ] ) ;

            $this->assertSame( 'disabled' , $service[ 'ownerStatus' ] ?? null , $method ) ;
            $this->assertSame( '34'       , $service[ 'owner' ]       ?? null , $method ) ;
        }
    }

    /**
     * A list where nobody owns anything asks nothing.
     */
    public function testWithoutAnOwnerNoAccountIsRead() :void
    {
        $services = $this->answer( 'list' , [ [ 'owner' => null ] , [ 'owner' => '' ] ] ) ;

        $this->assertSame( [ null , null ] , array_column( $services , 'ownerStatus' ) ) ;
        $this->assertSame( [] , $this->asked ) ;
        $this->assertSame( [] , $this->answer( 'list' , [] ) ) ;
    }

    /**
     * A state that is not known is not said : the owner was not read, or is not a key.
     */
    public function testAnOwnerThatWasNotReadHasNoState() :void
    {
        $services = $this->answer( 'list' , [ [ 'name' => 'nightfall' ] , [ 'owner' => [ '_key' => '12' ] ] ] ) ;

        $this->assertCount( 2 , $services ) ;
        $this->assertArrayNotHasKey( 'ownerStatus' , $services[ 0 ] ) ;
        $this->assertArrayNotHasKey( 'ownerStatus' , $services[ 1 ] ) ;
    }

    /**
     * Accounts that cannot be read do not take the services away.
     */
    public function testAccountsThatCannotBeReadAreLoggedAndTheServicesServed() :void
    {
        $logger   = new RecordingLogger() ;
        $services = $this->answer( 'list' , [ [ 'owner' => '12' ] ] , logger : $logger , failing : true ) ;

        $this->assertSame( '12' , $services[ 0 ][ 'owner' ] ?? null ) ;
        $this->assertArrayNotHasKey( 'ownerStatus' , $services[ 0 ] ) ;
        $this->assertSame( [ LogLevel::WARNING ] , array_column( $logger->lines , 'level' ) ) ;
        $this->assertStringContainsString( 'base down' , $logger->lines[ 0 ][ 'message' ] ) ;
    }

    /**
     * Without the model of the accounts, an answer is what it was.
     */
    public function testWithoutTheModelOfTheAccountsNothingIsAdded() :void
    {
        $services = $this->answer( 'list' , [ [ 'owner' => '12' ] ] , [ ServicesController::USERS_MODEL => null ] ) ;

        $this->assertSame( '12' , $services[ 0 ][ 'owner' ] ?? null ) ;
        $this->assertArrayNotHasKey( 'ownerStatus' , $services[ 0 ] ) ;
    }

    /**
     * @return array<string, array{ 0: class-string }>
     */
    public static function ownedLists() :array
    {
        return [ 'my services' => [ MeServicesController::class ] , 'the services of a user' => [ UserServicesController::class ] ] ;
    }

    /**
     * The lists of the services of one person say nothing more : their owner is known already.
     *
     * @param class-string $class
     */
    #[DataProvider( 'ownedLists' )]
    public function testTheServicesOfOnePersonAreWhatTheyWere( string $class ) :void
    {
        $services = $this->answer( 'list' , [ [ 'owner' => '12' ] ] , class : $class ) ;

        $this->assertSame( '12' , $services[ 0 ][ 'owner' ] ?? null ) ;
        $this->assertArrayNotHasKey( 'ownerStatus' , $services[ 0 ] ) ;
    }

    /**
     * The model of the accounts, which notes what it is asked.
     *
     * @param bool $failing Whether its lists fail.
     *
     * @return Documents
     */
    private function accounts( bool $failing ) :Documents
    {
        $model = static::getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods( [ 'exist' , 'get' , 'list' ] )->getStub() ;

        $model->method( 'exist' )->willReturn( true ) ;
        $model->method( 'get'   )->willReturn( (object) [ Schema::_KEY => '12' , Schema::IDENTIFIER => 'u42' ] ) ; // the caller, who owns what they change
        $model->method( 'list'  )->willReturnCallback( function( array $init ) use ( $failing ) :array
        {
            if( $failing )
            {
                throw new RuntimeException( 'base down' ) ;
            }

            $this->asked[] = $init ;
            $found         = array_intersect_key( self::ACCOUNTS , array_flip( $init[ Arango::BINDS ][ 'owners' ] ) ) ;

            return array_map
            (
                static fn( int|string $key , string $status ) :object => (object) [ Schema::_KEY => (string) $key , User::STATUS => $status ] ,
                array_keys( $found ) ,
                $found
            ) ;
        }) ;

        return $model ;
    }

    /**
     * Asks a controller, and gives the result of its answer. A controller leaves the null fields out of its answer ; here they are
     * kept, to tell a null state from one that is not said.
     *
     * @param string                     $method   `get`, `list` or `patch`.
     * @param list<array<string, mixed>> $services What the services hold.
     * @param array<string, mixed>       $options  What changes in the options of the controller.
     * @param class-string               $class    The controller.
     * @param RecordingLogger            $logger   The log.
     * @param bool                       $failing  Whether the accounts cannot be read.
     *
     * @return array<array-key, mixed>
     */
    private function answer
    (
        string          $method                             ,
        array           $services                           ,
        array           $options = []                       ,
        string          $class   = ServicesController::class ,
        RecordingLogger $logger  = new RecordingLogger()    ,
        bool            $failing = false
    )
    :array
    {
        $model = static::getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods( [ 'exist' , 'foundRows' , 'get' , 'list' , 'update' ] )->getStub() ;
        $read  = static fn( array $service ) :Service => new Service( [ Schema::_KEY => '7' , ...$service ] ) ;

        $model->method( 'exist'     )->willReturn( true ) ;
        $model->method( 'foundRows' )->willReturn( count( $services ) ) ;
        $model->method( 'get'       )->willReturnCallback( static fn() :Service => $read( $services[ 0 ] ) ) ;
        $model->method( 'list'      )->willReturnCallback( static fn() :array => array_map( $read , $services ) ) ;
        $model->method( 'update'    )->willReturn( (object) [ Schema::_KEY => '7' ] ) ;

        $controller = new $class
        (
            ControllerContainer::create( [ LoggerInterface::class => $logger ] ) ,
            [
                Arango::MODEL                           => $model ,
                ControllerParam::JSON_SERIALIZE_OPTIONS => [] ,
                ServicesController::USERS_MODEL         => $this->accounts( $failing ) ,
                ...$options ,
            ]
        ) ;

        $request  = new ServerRequestFactory()->createServerRequest( $method === 'patch' ? 'PATCH' : 'GET' , '/' )
                                              ->withAttribute( RequestAttribute::USER_ID , 'u42' )
                                              ->withParsedBody( [] ) ;
        $response = $controller->{ $method }( $request , new Response() , [ Arango::ID => '7' ] ) ;

        $this->assertInstanceOf( ResponseInterface::class , $response ) ;
        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() , (string) $response->getBody() ) ;

        $body = json_decode( (string) $response->getBody() , true ) ;

        $this->assertIsArray( $body ) ;
        $this->assertIsArray( $body[ Output::RESULT ] ?? null ) ;

        return $body[ Output::RESULT ] ;
    }
}
