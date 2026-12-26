<?php

namespace tests\oihana\api\medias\controllers\traits ;

use InvalidArgumentException ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\MediaAttacher ;
use oihana\api\medias\MediaProperties ;
use oihana\api\medias\MediaPurger ;
use oihana\api\medias\MediaReleaser ;
use oihana\api\medias\MediaResource ;
use oihana\api\medias\MediaResources ;
use oihana\api\medias\Storages ;
use oihana\api\medias\controllers\traits\MediaPropertyWriteTrait ;
use oihana\api\medias\enums\MediaFieldType ;
use oihana\api\medias\enums\MediaOnRemove ;
use oihana\api\medias\enums\MediaRejection ;
use oihana\api\medias\enums\MediaRelation ;
use oihana\arango\controllers\enums\AQLType ;
use oihana\arango\enums\Arango ;
use oihana\auth\CapabilityEnforcerInterface ;
use oihana\auth\enums\CapabilityAction ;
use oihana\controllers\enums\ControllerParam ;
use oihana\enums\http\HttpMethod ;
use oihana\enums\http\RequestAttribute ;
use oihana\models\interfaces\DocumentsModel ;

use PHPUnit\Framework\Attributes\CoversTrait ;
use PHPUnit\Framework\TestCase ;

use Psr\Http\Message\ResponseInterface as Response ;
use Psr\Http\Message\ServerRequestInterface as Request ;

use ReflectionProperty ;

use Slim\Psr7\Factory\ServerRequestFactory ;
use Slim\Psr7\Response as SlimResponse ;

use tests\oihana\api\controllers\ControllerContainer ;
use tests\oihana\api\medias\MediaLinksModel ;
use tests\oihana\api\medias\MediaPropertiesModel ;
use tests\oihana\api\medias\MediaRecordsModel ;

/**
 * The media of a resource written with the resource : the shops 12 and 14 have a `name`, a `color`, a `logo` and a `cover`.
 *
 * The media 1 and 2 are posters the user `u42` reads, 3 a poster too heavy, 4 a poster in the trash, 5 a poster of a closed
 * folder, 6 a sheet no property takes, 7 a secret the user does not read, though the properties take it.
 *
 * @package tests\oihana\api\medias\controllers\traits
 * @author  Marc Alcaraz
 */
#[CoversTrait( MediaPropertyWriteTrait::class )]
final class MediaPropertyWriteTraitTest extends TestCase
{
    use MediaAccountsStubTrait ;

    private MediaAttacher $attacher ;

    private Catalogues $catalogues ;

    private MediaLinksModel $links ;

    private MediaRecordsModel $medias ;

    private MediaProperties $properties ;

    private MediaResource $shops ;

    /**
     * The shops, by key.
     *
     * @var array<int|string, array<mixed>>
     */
    private array $records = [ '12' => [ 'name' => 'North' , 'color' => '#000000' ] , '14' => [ 'name' => 'South' , 'color' => '#FFFFFF' ] ] ;

    /**
     * What happens between the check and the end of the write.
     *
     * @var ( callable() :void )|null
     */
    private mixed $meanwhile = null ;

    /**
     * What the model was given to write.
     *
     * @var list<array<mixed>>
     */
    private array $written = [] ;

    protected function setUp() :void
    {
        $this->links      = new MediaLinksModel() ;
        $this->medias     = new MediaRecordsModel() ;
        $this->shops      = new MediaResource( 'shops' , 'places' , 'models:shops' , '/shops' ) ;
        $this->catalogues = new Catalogues
        ([
            new Catalogue( 'posters' , 'Posters' , [ 'image/*' ]         , 2097152 , maxPixels : 4000000 , trashDays : 30 ) ,
            new Catalogue( 'secrets' , 'Secrets' , [ 'image/*' ]         , 2097152 , maxPixels : 4000000 ) ,
            new Catalogue( 'sheets'  , 'Sheets'  , [ 'application/pdf' ] , 2097152 ) ,
        ]) ;

        foreach
        ([
            '1' => [] , '2' => [] , '3' => [ 'contentSize' => 900000 ] , '4' => [ 'trashed' => '2026-01-02T10:00:00Z' ] , '5' => [ 'closedIn' => '81' ] ,
            '6' => [ 'catalogue' => 'sheets' , 'encodingFormat' => 'application/pdf' ] , '7' => [ 'catalogue' => 'secrets' ] ,
        ]
        as $key => $fields )
        {
            $this->medias->records[] = [ '_key' => (string) $key , 'catalogue' => 'posters' , 'encodingFormat' => 'image/webp' , 'contentSize' => 1024 , 'nature' => 'hosted' , 'trashed' => null , ...$fields ] ;
        }

        $this->properties = new MediaProperties( new MediaPropertiesModel() , new MediaResources( [ $this->shops ] ) , $this->catalogues ) ;

        foreach ( [ 'logo' => MediaOnRemove::TRASH , 'cover' => MediaOnRemove::KEEP ] as $name => $rule )
        {
            $this->properties->create( [ 'resource' => 'shops' , 'name' => $name , 'catalogues' => [ 'posters' , 'secrets' ] , 'maxBytes' => 500000 , 'onRemove' => $rule ] ) ;
        }

        $this->attacher = new MediaAttacher( $this->links , $this->medias , $this->properties , 'medias' ) ;
    }

    public function testAMediaIsChosenWithTheRestOfTheResource() :void
    {
        $response = $this->patch( [ 'color' => '#22C55E' , 'logo' => '1' ] ) ;

        $this->assertSame( 200 , $response->getStatusCode() ) ;
        $this->assertSame( [ '_key' => '12' , 'name' => 'North' , 'color' => '#22C55E' , 'logo' => '1' ] , self::shown( $response ) , 'read again with its media' ) ;
        $this->assertSame( [ '0:medias/1' ] , $this->order( 'logo' ) ) ;
        $this->assertSame( [ [ 'color' => '#22C55E' ] ] , $this->written , 'the media is not a field of the document' ) ;
        $this->assertSame( self::USER , array_column( array_map( static fn( mixed $edge ) :array => (array) $edge , $this->links->edges ) , 'author' )[ 0 ] ?? null ) ;
    }

    public function testAMediaAloneIsWritten() :void
    {
        $this->assertSame( 200 , $this->patch( [ 'logo' => 1 ] )->getStatusCode() , 'a key given as a number' ) ;
        $this->assertSame( [ '0:medias/1' ] , $this->order( 'logo' ) ) ;
        $this->assertSame( [ [] ] , $this->written , 'the resource is written : its date changes' ) ;
    }

    public function testAMediaTheRequestDoesNotNameStays() :void
    {
        $this->patch( [ 'logo' => '1' , 'cover' => '2' ] ) ;
        $this->patch( [ 'color' => '#22C55E' ] ) ;
        $this->patch( [ 'cover' => null ] ) ;

        $this->assertSame( [ '0:medias/1' ] , $this->order( 'logo' ) ) ;
        $this->assertSame( [] , $this->order( 'cover' ) ) ;
        $this->assertSame( [] , $this->written[ 2 ] ?? null , 'null is not written in the document' ) ;
    }

    public function testNullTakesTheMediaOut() :void
    {
        $this->patch( [ 'logo' => '1' ] ) ;

        $response = $this->patch( [ 'logo' => null ] ) ;

        $this->assertSame( 200 , $response->getStatusCode() ) ;
        $this->assertNull( self::shown( $response )[ 'logo' ] ?? null ) ;
        $this->assertSame( [] , $this->order( 'logo' ) ) ;
        $this->assertSame( 200 , $this->patch( [ 'logo' => null ] )->getStatusCode() , 'nothing to take out' ) ;
    }

    public function testNothingIsWrittenWhenTheMediaIsRefused() :void
    {
        $this->patch( [ 'cover' => '1' ] ) ;
        $this->attacher->replace( $this->shops , '14' , 'cover' , '1' , 'catalog' ) ;

        $this->written = [] ;
        $edges         = $this->links->edges ;

        $refused = function( int $status , ?string $reason , mixed $media , string $property = 'logo' , string $id = '12' ) :void
        {
            $response = $this->patch( [ 'color' => '#22C55E' , $property => $media ] , $id ) ;
            $json     = self::json( $response ) ;
            $case     = (string) json_encode( [ $property , $media ] ) ;

            $this->assertSame( $status   , $response->getStatusCode()   , $case ) ;
            $this->assertSame( $reason   , $json[ 'reason' ]   ?? null  , $case ) ;
            $this->assertSame( $property , $json[ 'property' ] ?? null  , $case ) ;
            $this->assertIsString( $json[ 'details' ] ?? null           , $case ) ;
        } ;

        foreach ( [ '' , true , 1.5 , [ '1' ] , [ '_key' => '1' ] ] as $value )
        {
            $refused( 422 , null , $value ) ;
        }

        $refused( 422 , MediaRejection::UNKNOWN_MEDIA     , '404' ) ;
        $refused( 422 , MediaRejection::UNKNOWN_MEDIA     , '4'   ) ;
        $refused( 422 , MediaRejection::UNKNOWN_MEDIA     , '7'   ) ;
        $refused( 422 , MediaRejection::NOT_ADMITTED      , '3'   ) ;
        $refused( 409 , MediaRejection::CLOSED            , '5'   ) ;
        $refused( 409 , MediaRejection::MANAGED_BY_SOURCE , '2'  , 'cover' , '14' ) ;
        $refused( 409 , MediaRejection::MANAGED_BY_SOURCE , null , 'cover' , '14' ) ;

        $this->properties->change( 'shops.cover' , [ 'required' => true ] ) ;
        $this->properties->change( 'shops.logo'  , [ 'active'   => false ] ) ;

        $refused( 409 , MediaRejection::REQUIRED_PROPERTY , null , 'cover' ) ;
        $refused( 422 , MediaRejection::INACTIVE_PROPERTY , '2' ) ;

        $this->assertSame( [] , $this->written ) ;
        $this->assertSame( $edges , $this->links->edges ) ;
    }

    public function testAPropertyThatIsNotInstalledIsToldToTheCaller() :void
    {
        $response = $this->patch( [ 'badge' => '1' ] , payload : [ HttpMethod::PATCH => [ 'badge' => MediaFieldType::MEDIA ] ] ) ;

        $this->assertSame( 422 , $response->getStatusCode() ) ;
        $this->assertSame( MediaRejection::UNKNOWN_PROPERTY , self::json( $response )[ 'reason' ] ?? null ) ;
    }

    /**
     * A media the caller does not read is answered word for word as one that does not exist.
     */
    public function testAMediaTheCallerDoesNotReadIsNotTold() :void
    {
        $told = fn( string $media ) :string => str_replace( $media , '?' , (string) $this->patch( [ 'logo' => $media ] )->getBody() ) ;

        $this->assertSame( $told( '404' ) , $told( '7' ) ) ;
    }

    public function testNothingIsLinkedWhenTheRestIsRefused() :void
    {
        $response = $this->patch( [ 'color' => 'far too long a color' , 'logo' => '1' ] ) ;

        $this->assertContains( $response->getStatusCode() , [ 400 , 422 ] ) ;
        $this->assertSame( [] , $this->written ) ;
        $this->assertSame( [] , $this->links->edges ) ;
    }

    public function testNothingIsLinkedToAResourceThatIsNotThere() :void
    {
        $this->assertSame( 404 , $this->patch( [ 'logo' => '1' ] , '99' )->getStatusCode() ) ;
        $this->assertSame( [] , $this->links->edges ) ;
    }

    public function testTheSameMediaIsTakenAgainWhateverTheRulesBecame() :void
    {
        $this->patch( [ 'logo' => '1' ] ) ;

        $edges = $this->links->edges ;

        $this->properties->change( 'shops.logo' , [ 'maxBytes' => 100 ] ) ;

        $this->assertSame( 200 , $this->patch( [ 'color' => '#22C55E' , 'logo' => '1' ] )->getStatusCode() ) ;
        $this->assertSame( $edges , $this->links->edges ) ;
        $this->assertSame( 422 , $this->patch( [ 'logo' => '2' ] )->getStatusCode() ) ;
    }

    public function testAMediaIsGivenToANewResource() :void
    {
        $response = $this->controller()->post( $this->request( HttpMethod::POST , [ 'name' => 'East' , 'logo' => '1' ] ) , new SlimResponse() ) ;

        $this->assertInstanceOf( Response::class , $response ) ;
        $this->assertSame( '1' , self::shown( $response )[ 'logo' ] ?? null ) ;
        $this->assertSame( [ '0:medias/1' ] , $this->links->order( 'places/20' , 'logo' ) ) ;

        $refused = $this->controller()->post( $this->request( HttpMethod::POST , [ 'name' => 'West' , 'logo' => '3' ] ) , new SlimResponse() ) ;

        $this->assertInstanceOf( Response::class , $refused ) ;
        $this->assertSame( 422 , $refused->getStatusCode() ) ;
        $this->assertCount( 1 , $this->written , 'the second shop is not created' ) ;
    }

    public function testAPutWritesTheWholeResource() :void
    {
        $this->patch( [ 'logo' => '1' , 'cover' => '2' ] ) ;

        $put = fn( array $body ) :mixed => $this->controller()->put( $this->request( HttpMethod::PUT , $body ) , new SlimResponse() , [ 'id' => '12' ] ) ;

        $this->properties->change( 'shops.cover' , [ 'required' => true ] ) ;

        $refused = $put( [ 'name' => 'North' , 'logo' => '1' ] ) ;

        $this->assertInstanceOf( Response::class , $refused ) ;
        $this->assertSame( 409 , $refused->getStatusCode() , 'the cover, not named, would be taken out' ) ;

        $put( [ 'name' => 'North' , 'cover' => '2' ] ) ;

        $this->assertSame( [] , $this->order( 'logo' ) ) ;
        $this->assertSame( [ '0:medias/2' ] , $this->order( 'cover' ) ) ;
    }

    public function testTheMediaReplacedFollowsTheRuleOfItsProperty() :void
    {
        $this->attacher->replace( $this->shops , '12' , 'logo'  , '1' , own : true ) ;
        $this->attacher->replace( $this->shops , '12' , 'cover' , '2' , own : true ) ;

        $this->patch( [ 'logo' => null , 'cover' => null ] ) ;

        $this->assertIsString( $this->medias->find( '1' )[ 'trashed' ] ?? null , 'trash' ) ;
        $this->assertSame( self::USER , $this->medias->find( '1' )[ 'trashedBy' ] ?? null ) ;
        $this->assertNull( $this->medias->find( '2' )[ 'trashed' ] ?? null , 'keep' ) ;
    }

    /**
     * The media is thrown away after its check : the rest of the resource is written, and the caller is told.
     */
    public function testAMediaThatLeavesMeanwhileIsTold() :void
    {
        $this->attacher->replace( $this->shops , '12' , 'cover' , '2' , own : true ) ;

        $this->meanwhile = function() :void
        {
            $this->medias->records[ 0 ][ 'trashed' ] = '2026-01-02T10:00:00Z' ;
        } ;

        $response = $this->patch( [ 'color' => '#22C55E' , 'cover' => '1' ] ) ;

        $this->assertSame( 422 , $response->getStatusCode() ) ;
        $this->assertSame( 'No media "1" can be linked.' , self::json( $response )[ 'details' ] ?? null ) ;
        $this->assertSame( [ '0:medias/2' ] , $this->order( 'cover' ) , 'the former media stays' ) ;
    }

    public function testTheNameOfTheFieldInTheRequestMayDiffer() :void
    {
        $payload = [ HttpMethod::ALL => [ 'logo' => [ Arango::TYPE => MediaFieldType::MEDIA , Arango::NAME => 'brand' ] ] ] ;

        $this->patch( [ 'logo' => '2' ] , payload : $payload ) ;
        $this->assertSame( [] , $this->order( 'logo' ) ) ;

        $this->patch( [ 'brand' => '1' ] , payload : $payload ) ;
        $this->assertSame( [ '0:medias/1' ] , $this->order( 'logo' ) ) ;
    }

    public function testAControllerWithoutMediaWritesAsBefore() :void
    {
        $response = $this->patch( [ 'color' => '#22C55E' , 'logo' => '1' ] , payload : [ HttpMethod::PATCH => [ 'color' => AQLType::STRING ] ] , writes : false ) ;

        $this->assertSame( 200 , $response->getStatusCode() ) ;
        $this->assertSame( [ [ 'color' => '#22C55E' ] ] , $this->written ) ;
        $this->assertSame( [] , $this->links->edges ) ;
    }

    public function testAMediaIsNeverDroppedInSilence() :void
    {
        $response = $this->patch( [ 'color' => '#22C55E' , 'logo' => '1' ] , writes : false ) ;

        $this->assertSame( 500 , $response->getStatusCode() ) ;
        $this->assertSame( [] , $this->written ) ;
    }

    public function testTheLinksAreRequired() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;
        $this->expectExceptionMessage( 'their links' ) ;

        $this->controller( options : [ MediaRelation::ATTACHER => null ] ) ;
    }

    public function testTheTypeOfTheResourceIsRequired() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;
        $this->expectExceptionMessage( 'type of resource' ) ;

        $this->controller( options : [ MediaRelation::RESOURCE => 'boats' ] ) ;
    }

    public function testTheTypeOfTheResourceIsGivenItself() :void
    {
        $controller = $this->controller( options : [ MediaRelation::RESOURCE => $this->shops , MediaRelation::RESOURCES => null , MediaRelation::RELEASER => null ] ) ;

        $controller->patch( $this->request( HttpMethod::PATCH , [ 'logo' => '1' ] ) , new SlimResponse() , [ 'id' => '12' ] ) ;

        $this->assertSame( [ '0:medias/1' ] , $this->order( 'logo' ) ) ;
    }

    // ---- helpers -----------------------------------------------------------

    /**
     * Builds the controller : `u42` reads the posters and the sheets, not the secrets.
     *
     * @param array<string, mixed>|null $payload
     * @param array<string, mixed>      $options
     */
    private function controller( ?array $payload = null , bool $writes = true , array $options = [] ) :ShopsMediaWriteController
    {
        $enforcer = $this->createStub( CapabilityEnforcerInterface::class ) ;

        $enforcer->method( 'has' )->willReturnCallback
        (
            static fn( string $userId , string $object , string $capability , string $prefix = CapabilityAction::PARAM ) :bool =>
                $userId === 'u42' && $object === '/medias' && in_array( $capability , [ 'catalogue.posters' , 'catalogue.sheets' ] , true )
        ) ;

        $purger     = new MediaPurger( $this->catalogues , new Storages( [] ) , $this->medias , attacher : $this->attacher ) ;
        $controller = new ShopsMediaWriteController
        (
            ControllerContainer::create() ,
            [
                Arango::MODEL             => $this->model() ,
                Arango::PAYLOAD           => $payload ??
                [
                    HttpMethod::ALL =>
                    [
                        'color' => AQLType::STRING ,
                        'cover' => [ Arango::TYPE => MediaFieldType::MEDIA , Arango::KEEP_NULL => true ] ,
                        'logo'  => MediaFieldType::MEDIA ,
                        'name'  => AQLType::STRING ,
                    ] ,
                    Arango::COMPRESS => true ,
                ] ,
                ControllerParam::RULES    => [ HttpMethod::ALL => [ 'color' => 'max:7' ] ] ,
                MediaRelation::ATTACHER   => $this->attacher ,
                MediaRelation::CATALOGUES => $this->catalogues ,
                MediaRelation::FIELDS     => [ 'cover' , 'logo' ] ,
                MediaRelation::OBJECT     => '/medias' ,
                MediaRelation::RELEASER   => new MediaReleaser( $this->attacher , $this->properties , $this->medias , $purger , $this->catalogues ) ,
                MediaRelation::RESOURCE   => 'shops' ,
                MediaRelation::RESOURCES  => new MediaResources( [ $this->shops ] ) ,
                ...$options ,
            ] ,
            $writes
        ) ;

        new ReflectionProperty( ShopsMediaWriteController::class , 'capabilityEnforcer' )->setValue( $controller , $enforcer ) ;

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
     * The model of the shops, in memory : a shop is read with the media its links give, the next one has the key 20.
     */
    private function model() :DocumentsModel
    {
        $model = $this->createStub( DocumentsModel::class ) ;

        $write = function( string $key , mixed $document , bool $whole ) :object
        {
            $document        = is_array( $document ) ? $document : [] ;
            $this->written[] = $document ;

            $this->records[ $key ] = [ ...( $whole ? [] : $this->records[ $key ] ?? [] ) , ...$document ] ;

            if ( $this->meanwhile !== null )
            {
                ( $this->meanwhile )() ;
            }

            return (object) [ '_key' => $key , ...$this->records[ $key ] ] ;
        } ;

        $key = static fn( array $init ) :string => is_scalar( $init[ Arango::VALUE ] ?? null ) ? (string) $init[ Arango::VALUE ] : '' ;

        $model->method( 'exist'   )->willReturnCallback( fn( array $init = [] ) :bool => isset( $this->records[ $key( $init ) ] ) ) ;
        $model->method( 'insert'  )->willReturnCallback( static fn( array $init = [] ) :object => $write( '20' , $init[ Arango::DOC ] ?? null , true ) ) ;
        $model->method( 'replace' )->willReturnCallback( static fn( array $init = [] ) :object => $write( $key( $init ) , $init[ Arango::DOC ] ?? null , true  ) ) ;
        $model->method( 'update'  )->willReturnCallback( static fn( array $init = [] ) :object => $write( $key( $init ) , $init[ Arango::DOC ] ?? null , false ) ) ;

        $model->method( 'get' )->willReturnCallback
        (
            function( array $init = [] ) use ( $key ) :object
            {
                $shop = [ '_key' => $key( $init ) , ...$this->records[ $key( $init ) ] ?? [] ] ;

                foreach ( [ 'cover' , 'logo' ] as $property )
                {
                    $first = $this->links->order( 'places/' . $key( $init ) , $property )[ 0 ] ?? null ;

                    if ( $first !== null )
                    {
                        $shop[ $property ] = (object) [ '_key' => substr( $first , strlen( '0:medias/' ) ) , 'catalogue' => 'posters' ] ;
                    }
                }

                return (object) $shop ;
            }
        ) ;

        return $model ;
    }

    /**
     * The media of a property of the shop 12, with their places.
     *
     * @return list<string>
     */
    private function order( string $property ) :array
    {
        return $this->links->order( 'places/12' , $property ) ;
    }

    /**
     * Changes a shop.
     *
     * @param array<string, mixed>      $body
     * @param array<string, mixed>|null $payload
     */
    private function patch( array $body , string $id = '12' , ?array $payload = null , bool $writes = true ) :Response
    {
        $response = $this->controller( $payload , $writes )->patch( $this->request( HttpMethod::PATCH , $body ) , new SlimResponse() , [ 'id' => $id ] ) ;

        $this->assertInstanceOf( Response::class , $response ) ;

        return $response ;
    }

    /**
     * A request of `u42`.
     *
     * @param array<mixed> $body
     */
    private function request( string $method , array $body ) :Request
    {
        return new ServerRequestFactory()->createServerRequest( $method , '/shops' )->withAttribute( RequestAttribute::USER_ID , 'u42' )->withParsedBody( $body ) ;
    }

    /**
     * The shop a response shows, each media by its key.
     *
     * @return array<mixed>
     */
    private static function shown( Response $response ) :array
    {
        $shop = self::json( $response )[ 'result' ] ?? [] ;

        return array_map( static fn( mixed $value ) :mixed => is_array( $value ) ? ( $value[ '_key' ] ?? $value ) : $value , is_array( $shop ) ? $shop : [] ) ;
    }
}
