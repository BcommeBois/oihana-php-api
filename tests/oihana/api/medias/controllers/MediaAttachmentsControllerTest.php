<?php

namespace tests\oihana\api\medias\controllers ;

use InvalidArgumentException ;
use ReflectionClass ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\MediaAttacher ;
use oihana\api\medias\MediaProperties ;
use oihana\api\medias\MediaResource ;
use oihana\api\medias\MediaResources ;
use oihana\api\medias\controllers\MediaAttachmentsController ;
use oihana\arango\enums\Arango ;
use oihana\controllers\enums\Skin ;
use oihana\auth\CapabilityEnforcerInterface ;
use oihana\auth\enums\CapabilityAction ;
use oihana\enums\http\RequestAttribute ;
use oihana\models\interfaces\DocumentsModel ;
use oihana\models\interfaces\ExistModel ;
use oihana\models\interfaces\GetModel ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Psr\Http\Message\ResponseInterface as Response ;

use Slim\Psr7\Factory\ServerRequestFactory ;
use Slim\Psr7\Response as SlimResponse ;

use tests\oihana\api\controllers\ControllerContainer ;
use tests\oihana\api\medias\MediaLinksModel ;
use tests\oihana\api\medias\MediaPropertiesModel ;

use function oihana\api\medias\helpers\mediaCatalogueCapability ;
use function oihana\api\medias\helpers\mediaManageCapability ;
use function oihana\api\medias\helpers\mediaTrashCondition ;
use tests\oihana\api\medias\controllers\traits\MediaAccountsStubTrait ;

/**
 * Tests of {@see MediaAttachmentsController} : the routes `/shops/{id}/medias` of the administration.
 *
 * The shops 12 and 14 exist. The type `shops` has a `logo` and a gallery `photos` (2 media at most), from `posters`
 * and `sheets`. The media 1, 2, 3, 9 are posters ; 6 is a sheet. The user `u42` reads the
 * posters only, unless a test grants more.
 *
 * @package tests\oihana\api\medias\controllers
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaAttachmentsController::class )]
final class MediaAttachmentsControllerTest extends TestCase
{
    use MediaAccountsStubTrait ;

    private MediaAttacher $attacher ;

    private Catalogues $catalogues ;

    private MediaLinksModel $links ;

    /**
     * The skins the media were read in.
     *
     * @var list<mixed>
     */
    private array $skins = [] ;

    /**
     * @var array<int|string, array<string, mixed>>
     */
    private array $records =
    [
        '1' => [ 'author' => self::USER , 'owner' => self::USER , 'name' => 'front.webp'  , 'catalogue' => 'posters' , 'encodingFormat' => 'image/webp'      , 'contentSize' => 1024 , 'trashed' => null ] ,
        '2' => [ 'author' => 'u7' , 'owner' => 'u7' , 'name' => 'back.webp'   , 'catalogue' => 'posters' , 'encodingFormat' => 'image/webp'      , 'contentSize' => 1024 , 'trashed' => null ] ,
        '3' => [ 'name' => 'side.webp'   , 'catalogue' => 'posters' , 'encodingFormat' => 'image/webp'      , 'contentSize' => 1024 , 'trashed' => null ] ,
        '6' => [ 'name' => 'sheet.pdf'   , 'catalogue' => 'sheets'  , 'encodingFormat' => 'application/pdf' , 'contentSize' => 2048 , 'trashed' => null ] ,
        '9' => [ 'name' => 'old.webp'    , 'catalogue' => 'posters' , 'encodingFormat' => 'image/webp'      , 'contentSize' => 1024 , 'trashed' => null ] ,
    ] ;

    private MediaProperties $properties ;

    private MediaResource $shops ;

    protected function setUp() :void
    {
        $this->links      = new MediaLinksModel() ;
        $this->shops      = new MediaResource( 'shops' , 'places' , 'models:shops' , '/shops' ) ;
        $this->catalogues = new Catalogues
        ([
            new Catalogue( 'posters' , 'Posters' , [ 'image/*' ]         , 2097152 , maxPixels : 4000000 , trashDays : 30 ) ,
            new Catalogue( 'sheets'  , 'Sheets'  , [ 'application/pdf' ] , 2097152 ) ,
        ]) ;

        $properties = new MediaProperties( new MediaPropertiesModel() , new MediaResources( [ $this->shops ] ) , $this->catalogues ) ;

        $properties->create( [ 'resource' => 'shops' , 'name' => 'logo'   , 'catalogues' => [ 'posters' , 'sheets' ] ] ) ;
        $properties->create( [ 'resource' => 'shops' , 'name' => 'photos' , 'catalogues' => [ 'posters' , 'sheets' ] , 'max' => 2 ] ) ;

        $medias = $this->createStub( GetModel::class ) ;

        $medias->method( 'get' )->willReturnCallback
        (
            function( array $init = [] ) :?object
            {
                $key = $init[ Arango::VALUE ] ?? null ;

                return is_string( $key ) && isset( $this->records[ $key ] ) ? (object) [ '_key' => $key , ...$this->records[ $key ] ] : null ;
            }
        ) ;

        $this->attacher   = new MediaAttacher( $this->links , $medias , $properties , 'medias' ) ;
        $this->properties = $properties ;
    }

    /**
     * Asks a route of the controller.
     *
     * @param array<string, mixed>      $args
     * @param array<string, mixed>|null $body
     * @param list<string>              $granted
     */
    private function ask( string $method , array $args , ?array $body = null , array $granted = [] ) :Response
    {
        $request = new ServerRequestFactory()->createServerRequest( 'GET' , '/shops' )->withAttribute( RequestAttribute::USER_ID , 'u42' ) ;

        if ( $body !== null )
        {
            $request = $request->withParsedBody( $body ) ;
        }

        $response = $this->controller( $granted )->{ $method }( $request , new SlimResponse() , $args ) ;

        $this->assertInstanceOf( Response::class , $response ) ;

        return $response ;
    }

    /**
     * Builds the controller : `u42` reads the posters, and holds the capabilities given.
     *
     * @param list<string> $granted
     */
    private function controller( array $granted = [] ) :MediaAttachmentsController
    {
        $granted    = [ mediaCatalogueCapability( 'posters' ) , ...$granted ] ;
        $reflection = new ReflectionClass( MediaAttachmentsController::class ) ;
        $controller = $reflection->newInstanceWithoutConstructor() ;

        $enforcer = $this->createStub( CapabilityEnforcerInterface::class ) ;

        $enforcer->method( 'has' )->willReturnCallback
        (
            fn( string $userId , string $object , string $capability , string $prefix = CapabilityAction::PARAM ) :bool =>
                $userId === 'u42' && $object === '/medias' && $prefix === CapabilityAction::PARAM && in_array( $capability , $granted , true )
        ) ;

        $shops = $this->createStub( ExistModel::class ) ;

        $shops->method( 'exist' )->willReturnCallback( static fn( array $init = [] ) :bool => in_array( $init[ Arango::VALUE ] ?? null , [ '12' , '14' ] , true ) ) ;

        $model = $this->createStub( DocumentsModel::class ) ;

        $model->method( 'list' )->willReturnCallback
        (
            function( array $init = [] ) :array
            {
                $this->skins[] = $init[ Arango::SKIN ] ?? null ;

                $binds      = (array) ( $init[ Arango::BINDS ] ?? [] ) ;
                $keys       = (array) ( $binds[ MediaAttachmentsController::BIND_KEYS ] ?? [] ) ;
                $readable   = (array) ( $binds[ MediaAttachmentsController::BIND ] ?? [] ) ;
                $conditions = (array) ( $init[ Arango::CONDITIONS ] ?? [] ) ;
                $trash      = in_array( mediaTrashCondition( true ) , $conditions , true ) ;
                $found      = [] ;

                foreach ( $this->records as $key => $record )
                {
                    if ( in_array( (string) $key , $keys , true ) && in_array( $record[ 'catalogue' ] , $readable , true ) && ( $record[ 'trashed' ] !== null ) === $trash )
                    {
                        $found[] = (object) [ '_key' => (string) $key , ...$record ] ;
                    }
                }

                return $found ;
            }
        ) ;

        $reflection->getProperty( 'attacher'           )->setValue( $controller , $this->attacher ) ;
        $reflection->getProperty( 'baseUrl'            )->setValue( $controller , 'https://api.example.org' ) ;
        $reflection->getProperty( 'capabilityEnforcer' )->setValue( $controller , $enforcer ) ;
        $reflection->getProperty( 'capabilityObject'   )->setValue( $controller , '/medias' ) ;
        $reflection->getProperty( 'catalogues'         )->setValue( $controller , $this->catalogues ) ;
        $reflection->getProperty( 'container'          )->setValue( $controller , ControllerContainer::create( [ 'models:shops' => $shops ] ) ) ;
        $reflection->getProperty( 'model'              )->setValue( $controller , $model ) ;
        $reflection->getProperty( 'resource'           )->setValue( $controller , $this->shops ) ;

        return $this->withAccounts( $controller ) ;
    }

    /**
     * Decodes the body of a response.
     *
     * @return array<mixed>
     */
    private static function json( Response $response ) :array
    {
        $json = json_decode( (string) $response->getBody() , true ) ;

        return is_array( $json ) ? $json : [] ;
    }

    /**
     * Returns the key of a link.
     */
    private static function keyOf( object $link ) :string
    {
        $key = ( (array) $link )[ '_key' ] ?? null ;

        return is_string( $key ) ? $key : '' ;
    }

    /**
     * Returns an item of the result of a response, as a table, by its place ; or a field of it.
     *
     * @param array<mixed> $items The items.
     *
     * @return mixed
     */
    private static function item( array $items , int $index , string ...$path ) :mixed
    {
        $value = $items[ $index ] ?? null ;

        foreach ( $path as $name )
        {
            $value = is_array( $value ) ? ( $value[ $name ] ?? null ) : null ;
        }

        return $value ;
    }

    /**
     * Returns the result of a response.
     *
     * @return array<mixed>
     */
    private static function resultOf( Response $response ) :array
    {
        $result = self::json( $response )[ 'result' ] ?? [] ;

        return is_array( $result ) ? $result : [] ;
    }

    public function testReadsTheMediaOfAResourceTheCallerReads() :void
    {
        $this->attacher->attach( $this->shops , '12' , 'photos' , '2' ) ;
        $this->attacher->attach( $this->shops , '12' , 'photos' , '6' ) ;
        $this->attacher->attach( $this->shops , '12' , 'logo'   , '1' ) ;

        $response = $this->ask( 'list' , [ 'id' => '12' ] ) ;
        $items    = self::resultOf( $response ) ;

        $this->assertSame( 200 , $response->getStatusCode() ) ;
        $this->assertCount( 2 , $items , 'the sheet is of a catalogue the caller does not read' ) ;
        $this->assertSame( [ 'logo' , 'photos' ] , array_column( $items , 'property' ) ) ;
        $this->assertSame( 'front.webp' , self::item( $items , 0 , 'media' , 'name' ) ) ;
        $this->assertSame( 'manual' , self::item( $items , 0 , 'origin' ) ) ;
        $this->assertSame( 0 , self::item( $items , 1 , 'position' ) ) ;

        $this->assertCount( 1 , self::resultOf( $this->ask( 'list' , [ 'id' => '12' , 'property' => 'logo' ] ) ) ) ;
    }

    /**
     * Without a skin, a model serves every field : the waveform of every sound would come with the media of a resource.
     */
    public function testTheMediaOfAResourceAreReadAsAList() :void
    {
        $this->attacher->attach( $this->shops , '12' , 'photos' , '2' ) ;

        $this->ask( 'list' , [ 'id' => '12' ] ) ;

        $this->assertNotSame( [] , $this->skins ) ;

        foreach ( $this->skins as $skin )
        {
            $this->assertSame( Skin::DEFAULT , $skin ) ;
        }
    }

    public function testAResourceThatIsNotThereAnswers404() :void
    {
        $this->assertSame( 404 , $this->ask( 'list' , [ 'id' => '99' ] )->getStatusCode() ) ;
        $this->assertSame( 404 , $this->ask( 'post' , [ 'id' => '99' , 'property' => 'photos' ] , [ 'media' => '1' ] )->getStatusCode() ) ;
    }

    public function testAMediaInTheTrashIsShownOnlyToWhoeverManagesItsCatalogue() :void
    {
        $this->attacher->attach( $this->shops , '12' , 'photos' , '9' ) ;

        $this->records[ 9 ][ 'trashed' ] = '2027-01-02T10:00:00+01:00' ;

        $this->assertSame( 404 , $this->ask( 'put' , [ 'id' => '14' , 'property' => 'logo' ] , [ 'media' => '9' ] )->getStatusCode() , 'a media in the trash is never linked' ) ;

        $this->assertSame( [] , self::resultOf( $this->ask( 'list' , [ 'id' => '12' ] ) ) ) ;

        $items = self::resultOf( $this->ask( 'list' , [ 'id' => '12' ] , granted : [ mediaManageCapability( 'posters' ) ] ) ) ;

        $this->assertCount( 1 , $items ) ;
        $this->assertSame( [ '_key' , 'name' , 'trashed' , 'purgeDate' ] , array_keys( (array) self::item( $items , 0 , 'media' ) ) ) ;
        $this->assertIsString( self::item( $items , 0 , 'media' , 'purgeDate' ) ) ;
    }

    public function testLinksAMedia() :void
    {
        $response = $this->ask( 'post' , [ 'id' => '12' , 'property' => 'photos' ] , [ 'media' => '1' ] ) ;

        $this->assertSame( 201 , $response->getStatusCode() ) ;
        $this->assertSame( 'front.webp' , self::item( [ self::resultOf( $response ) ] , 0 , 'media' , 'name' ) ) ;
        $this->assertSame( [ '0:medias/1' ] , $this->links->order( 'places/12' , 'photos' ) ) ;
        $this->assertSame( [ self::USER ] , array_column( $this->links->edges , 'author' ) , 'the user who links, by its key' ) ;
    }

    public function testALinkRefusedAnswersItsStatusAndItsReason() :void
    {
        $this->ask( 'post' , [ 'id' => '12' , 'property' => 'photos' ] , [ 'media' => '1' ] ) ;

        $twice = $this->ask( 'post' , [ 'id' => '12' , 'property' => 'photos' ] , [ 'media' => '1' ] ) ;

        $this->assertSame( 409 , $twice->getStatusCode() ) ;
        $this->assertSame( 'alreadyAttached' , self::json( $twice )[ 'reason' ] ?? null ) ;

        $this->assertSame( 404 , $this->ask( 'post' , [ 'id' => '12' , 'property' => 'photos' ] , [ 'media' => '6' ] )->getStatusCode() , 'a media the caller does not read' ) ;
        $this->assertSame( 404 , $this->ask( 'post' , [ 'id' => '12' , 'property' => 'banner' ] , [ 'media' => '2' ] )->getStatusCode() , 'a property unknown' ) ;
        $this->assertSame( 422 , $this->ask( 'post' , [ 'id' => '12' , 'property' => 'photos' ] , [ 'media' => '2' , 'position' => -1 ] )->getStatusCode() ) ;

        $this->ask( 'post' , [ 'id' => '12' , 'property' => 'photos' ] , [ 'media' => '2' ] ) ;

        $full = $this->ask( 'post' , [ 'id' => '12' , 'property' => 'photos' ] , [ 'media' => '3' ] ) ;

        $this->assertSame( 409 , $full->getStatusCode() ) ;
        $this->assertSame( 'propertyFull' , self::json( $full )[ 'reason' ] ?? null ) ;
    }

    public function testReplacesTheMediaOfAPropertyOfOneMedia() :void
    {
        $this->ask( 'put' , [ 'id' => '12' , 'property' => 'logo' ] , [ 'media' => '1' ] ) ;

        $response = $this->ask( 'put' , [ 'id' => '12' , 'property' => 'logo' ] , [ 'media' => '2' ] ) ;

        $this->assertSame( 200 , $response->getStatusCode() ) ;
        $this->assertSame( [ '0:medias/2' ] , $this->links->order( 'places/12' , 'logo' ) ) ;
        $this->assertSame( 422 , $this->ask( 'put' , [ 'id' => '12' , 'property' => 'photos' ] , [ 'media' => '1' ] )->getStatusCode() ) ;
    }

    public function testTheSameMediaIsTakenAgainWhateverTheRulesBecame() :void
    {
        $this->ask( 'put' , [ 'id' => '12' , 'property' => 'logo' ] , [ 'media' => '1' ] ) ;

        $this->properties->change( 'shops.logo' , [ 'maxBytes' => 100 ] ) ;

        $this->assertSame( 200 , $this->ask( 'put' , [ 'id' => '12' , 'property' => 'logo' ] , [ 'media' => '1' ] )->getStatusCode() ) ;
        $this->assertSame( 422 , $this->ask( 'put' , [ 'id' => '12' , 'property' => 'logo' ] , [ 'media' => '2' ] )->getStatusCode() ) ;
        $this->assertSame( [ '0:medias/1' ] , $this->links->order( 'places/12' , 'logo' ) ) ;
    }

    public function testMovesAndRemovesALink() :void
    {
        $this->attacher->attach( $this->shops , '12' , 'photos' , '1' ) ;

        $second = self::keyOf( $this->attacher->attach( $this->shops , '12' , 'photos' , '2' ) ) ;

        $this->assertSame( 422 , $this->ask( 'patch' , [ 'id' => '12' , 'property' => 'photos' , 'link' => $second ] , [] )->getStatusCode() ) ;
        $this->assertSame( 200 , $this->ask( 'patch' , [ 'id' => '12' , 'property' => 'photos' , 'link' => $second ] , [ 'position' => 0 ] )->getStatusCode() ) ;
        $this->assertSame( [ '0:medias/2' , '1:medias/1' ] , $this->links->order( 'places/12' , 'photos' ) ) ;

        $this->assertSame( 204 , $this->ask( 'delete' , [ 'id' => '12' , 'property' => 'photos' , 'link' => $second ] )->getStatusCode() ) ;
        $this->assertSame( [ '0:medias/1' ] , $this->links->order( 'places/12' , 'photos' ) ) ;
        $this->assertSame( 404 , $this->ask( 'delete' , [ 'id' => '12' , 'property' => 'photos' , 'link' => $second ] )->getStatusCode() ) ;
    }

    public function testALinkOfASourceIsNeitherMovedNorRemovedByHand() :void
    {
        $link = self::keyOf( $this->attacher->attach( $this->shops , '12' , 'photos' , '1' , origin : 'catalog' ) ) ;

        $response = $this->ask( 'delete' , [ 'id' => '12' , 'property' => 'photos' , 'link' => $link ] ) ;

        $this->assertSame( 409 , $response->getStatusCode() ) ;
        $this->assertSame( 'managedBySource' , self::json( $response )[ 'reason' ] ?? null ) ;
        $this->assertSame( 409 , $this->ask( 'patch' , [ 'id' => '12' , 'property' => 'photos' , 'link' => $link ] , [ 'position' => 1 ] )->getStatusCode() ) ;
    }

    public function testNeedsTheLinksAndADeclaredType() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        new MediaAttachmentsController
        (
            ControllerContainer::create() ,
            [
                MediaAttachmentsController::ATTACHER   => $this->attacher ,
                MediaAttachmentsController::CATALOGUES => $this->catalogues ,
                MediaAttachmentsController::RESOURCE   => 'posters' ,
                MediaAttachmentsController::RESOURCES  => new MediaResources( [ $this->shops ] ) ,
            ]
        ) ;
    }

    /**
     * A media said to be sent for a resource may leave the media library with it : only one the caller sent.
     */
    public function testAMediaIsSaidToBeSentForTheResourceOnlyByWhoSentIt() :void
    {
        foreach ( [ 'post' => 'photos' , 'put' => 'logo' ] as $method => $property )
        {
            $args = [ 'id' => '12' , 'property' => $property ] ;

            $this->links->edges = [] ;

            $this->assertSame( 422 , $this->ask( $method , $args , [ 'media' => '1' , 'own' => 'yes' ] )->getStatusCode() , $method ) ;

            $refused = $this->ask( $method , $args , [ 'media' => '2' , 'own' => true ] ) ;

            $this->assertSame( [ 409 , 'notOwn' ] , [ $refused->getStatusCode() , self::json( $refused )[ 'reason' ] ?? null ] , $method ) ;
            $this->assertSame( [] , $this->links->edges , $method ) ;

            $own = self::resultOf( $this->ask( $method , $args , [ 'media' => '1' , 'own' => true ] ) ) ;

            $this->assertTrue( $own[ 'own' ] ?? null , $method ) ;
        }

        $chosen = self::resultOf( $this->ask( 'put' , [ 'id' => '12' , 'property' => 'logo' ] , [ 'media' => '2' ] ) ) ;

        $this->assertFalse( $chosen[ 'own' ] ?? null , 'nothing said : chosen in the media library' ) ;
    }

    public function testTheLastMediaOfAPropertyThatNeedsItIsNotTakenOut() :void
    {
        $this->properties->change( 'shops.logo' , [ 'required' => true ] ) ;

        $link    = $this->attacher->attach( $this->shops , '12' , 'logo' , '1' ) ;
        $refused = $this->ask( 'delete' , [ 'id' => '12' , 'property' => 'logo' , 'link' => self::keyOf( $link ) ] ) ;
        $json    = self::json( $refused ) ;

        $this->assertSame( [ 409 , 'requiredProperty' , 1 ] , [ $refused->getStatusCode() , $json[ 'reason' ] ?? null , $json[ 'count' ] ?? null ] ) ;
        $this->assertCount( 1 , $this->links->edges ) ;
    }
}
