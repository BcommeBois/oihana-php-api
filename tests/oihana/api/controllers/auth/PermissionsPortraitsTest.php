<?php

namespace tests\oihana\api\controllers\auth ;

use InvalidArgumentException ;
use ReflectionProperty ;
use RuntimeException ;

use oihana\api\controllers\auth\PermissionsController ;
use oihana\arango\enums\Arango ;
use oihana\arango\models\Documents ;
use oihana\auth\CapabilityEnforcerInterface ;
use oihana\auth\PermissionSubjectResolverInterface ;
use oihana\medias\enums\MediaRelation ;
use oihana\medias\MediaPortraitFallback ;
use oihana\medias\MediaPortraits ;
use oihana\models\interfaces\ListModel ;

use PHPUnit\Framework\Attributes\CoversClass ;

use Psr\Http\Message\ResponseInterface as Response ;

use tests\oihana\api\auth\HoldersFixtureTrait ;
use tests\oihana\api\controllers\ControllerContainer ;
use tests\oihana\api\medias\PortraitTestCase ;

/**
 * The users who hold a permission have their photo, read once for the whole list.
 *
 * Léa Martin (`73005`) has a photo in the media library ; the others have none.
 *
 * @package tests\oihana\api\controllers\auth
 * @author  Marc Alcaraz
 */
#[CoversClass( PermissionsController::class )]
final class PermissionsPortraitsTest extends PortraitTestCase implements MediaPortraitFallback
{
    use HoldersFixtureTrait ;

    /**
     * The persons without a photo in the media library, one list for each reading.
     *
     * @var list<list<string>>
     */
    private array $asked = [] ;

    protected function setUp() :void
    {
        parent::setUp() ;

        $this->portraits->replace( '73005' , $this->photo( 'black' ) ) ;
    }

    /**
     * Nobody has a photo elsewhere : what was asked is kept.
     *
     * @param list<string> $persons
     *
     * @return array<array-key, string>
     */
    public function addresses( array $persons ) :array
    {
        $this->asked[] = $persons ;

        return [] ;
    }

    public function testTheUsersWhoHoldAPermissionHaveTheirPhoto() :void
    {
        $access = $this->answer( $this->permissionsController() , 'access' , 'quotes' )[ 1 ] ;
        $users  = $access[ 'users' ] ?? null ;

        $this->assertIsArray( $users ) ;
        $this->assertSame( 4 , $users[ 'total' ] ?? null ) ;
        $this->assertIsArray( $users[ 'items' ] ?? null ) ;
        $this->assertSame( array_search( '73005' , array_column( $users[ 'items' ] , '_key' ) , true ) , array_search( self::USERS . '/73005/image' , self::photosOf( $users[ 'items' ] ) , true ) , 'the photo of Léa is on her line' ) ;
        $this->assertCount( 4 , self::photosOf( $users[ 'items' ] ) ) ;
        $this->assertCount( 1 , array_filter( self::photosOf( $users[ 'items' ] ) ) ) ;
        $this->assertCount( 1 , $this->asked ) ;
        $this->assertStringNotContainsString( '"image"' , (string) json_encode( $access[ 'roles' ] ?? null ) ) ;
    }

    /**
     * Whoever may not read the users is given no list of them, and no photo is read.
     */
    public function testAListOfUsersTheCallerCannotReadIsNotMade() :void
    {
        $access = $this->answer( $this->permissionsController( [ PermissionsController::REQUIRES => [ 'users' => 'refused' ] ] ) , 'access' , 'quotes' )[ 1 ] ;

        $this->assertArrayHasKey( 'roles' , $access ) ;
        $this->assertArrayNotHasKey( 'users' , $access ) ;
        $this->assertSame( [] , $this->asked ) ;
    }

    /**
     * Without the option, the answer is what it was ; and with it, the photo is all it gains.
     */
    public function testThePhotoIsAllTheAnswerGains() :void
    {
        $without = $this->answer( $this->permissionsController( [ MediaRelation::PORTRAITS => null ] ) , 'access' , 'quotes' )[ 1 ] ;

        $this->assertStringNotContainsString( '"image"' , (string) json_encode( $without ) ) ;
        $this->assertSame( [] , $this->asked ) ;

        $with = $this->answer( $this->permissionsController() , 'access' , 'quotes' )[ 1 ] ;

        $this->assertStringContainsString( '"image"' , (string) json_encode( $with ) ) ;
        $this->assertSame( $without , self::withoutImages( $with ) ) ;
    }

    public function testAReadingThatFailsKeepsNothingFromBeingShown() :void
    {
        $medias = $this->createStub( ListModel::class ) ;

        $medias->method( 'list' )->willThrowException( new RuntimeException( 'The database is down.' ) ) ;

        $broken  = new MediaPortraits( $this->attacher , $this->recorder() , $this->releaser() , $this->purger() , $medias , $this->catalogues , $this->users , self::USERS ) ;
        $without = $this->answer( $this->permissionsController( [ MediaRelation::PORTRAITS => null ] ) , 'access' , 'quotes' ) ;

        $this->assertSame( $without , $this->answer( $this->permissionsController( [ MediaRelation::PORTRAITS => $broken ] ) , 'access' , 'quotes' ) ) ;
    }

    public function testAnOptionThatReadsNoPhotoIsRefused() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        $this->permissionsController( [ MediaRelation::PORTRAITS => $this ] ) ;
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    /**
     * Asks a controller, and gives the status with the result.
     *
     * @param array<string, mixed>|null $body
     * @param array<string, string>     $query
     *
     * @return array{ int , array<mixed> }
     */
    private function answer( object $controller , string $method , string $key = '' , ?array $body = null , array $query = [] ) :array
    {
        $request  = $this->request( 'GET' , '/' )->withQueryParams( $query )->withParsedBody( $body ) ;
        $response = $controller->{ $method }( $request , $this->response() , [ Arango::ID => $key ] ) ;

        $this->assertInstanceOf( Response::class , $response ) ;

        $result = self::json( $response )[ 'result' ] ?? null ;

        $this->assertIsArray( $result , (string) $response->getBody() ) ;

        return [ $response->getStatusCode() , $result ] ;
    }

    /**
     * @param array<string, mixed> $options
     */
    private function permissionsController( array $options = [] ) :PermissionsController
    {
        $model = static::getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods( [ 'get' ] )->getStub() ;

        $model->method( 'get' )->willReturn( (object) [ '_key' => 'quotes' , 'subject' => 'quotes:list' ] ) ;

        $controller = new PermissionsController( ControllerContainer::create() ,
        [
            Arango::MODEL                  => $model ,
            PermissionsController::HOLDERS => $this->holders() ,
            MediaRelation::PORTRAITS       => $this->photos() ,
            ...$options ,
        ]) ;

        $enforcer = $this->createStub( CapabilityEnforcerInterface::class ) ;
        $resolver = $this->createStub( PermissionSubjectResolverInterface::class ) ;

        $enforcer->method( 'enforceObjectAction' )->willReturnCallback( static fn( string $user , string $object ) :bool => $object !== 'refused' ) ;
        $resolver->method( 'resolve' )->willReturnCallback( static fn( string $subject ) :array => [ 'object' => $subject , 'action' => 'GET' ] ) ;

        new ReflectionProperty( $controller , 'capabilityEnforcer' )->setValue( $controller , $enforcer ) ;
        new ReflectionProperty( $controller , 'permissionSubjectResolver' )->setValue( $controller , $resolver ) ;

        return $controller ;
    }

    /**
     * The photos, with this test for the persons who have none.
     */
    private function photos() :MediaPortraits
    {
        return new MediaPortraits
        (
            $this->attacher ,
            $this->recorder() ,
            $this->releaser() ,
            $this->purger() ,
            $this->records ,
            $this->catalogues ,
            $this->users ,
            self::USERS ,
            fallback : $this
        ) ;
    }

    /**
     * The address of the photo of each record that has an `image`, null when it is empty.
     *
     * @param array<mixed> $records
     *
     * @return list<mixed>
     */
    private static function photosOf( array $records ) :array
    {
        $photos = [] ;

        foreach ( $records as $record )
        {
            if ( is_array( $record ) && array_key_exists( 'image' , $record ) )
            {
                $photos[] = is_array( $record[ 'image' ] ) ? ( $record[ 'image' ][ 'contentUrl' ] ?? null ) : $record[ 'image' ] ;
            }
        }

        return $photos ;
    }

    /**
     * Takes every `image` out of an answer.
     *
     * @param array<mixed> $answer
     *
     * @return array<mixed>
     */
    private static function withoutImages( array $answer ) :array
    {
        unset( $answer[ 'image' ] ) ;

        return array_map( static fn( mixed $value ) :mixed => is_array( $value ) ? self::withoutImages( $value ) : $value , $answer ) ;
    }
}
