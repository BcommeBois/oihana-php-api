<?php

namespace tests\oihana\api\medias\controllers ;

use LogicException ;
use ReflectionClass ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\controllers\MediaPropertiesController ;
use oihana\api\medias\controllers\traits\MediaPropertyRuleTrait ;
use oihana\api\medias\controllers\traits\MediaResourceNameTrait ;
use oihana\api\medias\MediaProperties ;
use oihana\api\medias\MediaPropertyReview ;
use oihana\api\medias\MediaResource ;
use oihana\api\medias\MediaResources ;
use oihana\api\medias\MediaSize ;
use oihana\arango\enums\Arango ;
use oihana\auth\CapabilityEnforcerInterface ;
use oihana\enums\http\RequestAttribute ;
use oihana\models\interfaces\DocumentsModel ;
use oihana\models\interfaces\GetModel ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\CoversTrait ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use Psr\Http\Message\ResponseInterface as Response ;

use Slim\Psr7\Factory\ServerRequestFactory ;
use Slim\Psr7\Response as SlimResponse ;

use tests\oihana\api\controllers\ControllerContainer ;
use tests\oihana\api\medias\MediaLinksModel ;
use tests\oihana\api\medias\MediaPropertiesModel ;

/**
 * Tests of the rule of a property, asked rather than written ({@see MediaPropertyRuleTrait}) : what it takes, the media
 * another rule would refuse, those its rule refuses.
 *
 * The property `shops.photos` takes the images of `posters` and of `drafts`, and the sheets of `sheets`. The caller
 * `u42` reads the posters, unless a test says more.
 *
 * @package tests\oihana\api\medias\controllers
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaPropertiesController::class )]
#[CoversTrait( MediaPropertyRuleTrait::class )]
#[CoversTrait( MediaResourceNameTrait::class )]
final class MediaPropertiesControllerRulesTest extends TestCase
{
    private Catalogues $catalogues ;

    private MediaPropertiesModel $documents ;

    private MediaLinksModel $links ;

    private MediaProperties $properties ;

    private MediaResources $resources ;

    protected function setUp() :void
    {
        $this->catalogues = new Catalogues
        ([
            new Catalogue( 'posters' , 'Posters' , [ 'image/*' ]         , 2000000 , maxPixels : 1000000 , sizes : [ new MediaSize( 'small' , 320 ) ] , alternateName : [ 'en' => 'Posters' , 'fr' => 'Affiches' ] ) ,
            new Catalogue( 'drafts'  , 'Drafts'  , [ 'image/webp' ]      , 300000  , maxPixels : 1000000 , active : false ) ,
            new Catalogue( 'sheets'  , 'Sheets'  , [ 'application/pdf' ] , 9000000 ) ,
        ]) ;

        $this->documents  = new MediaPropertiesModel() ;
        $this->links      = new MediaLinksModel() ;
        $this->resources  = new MediaResources( [ new MediaResource( 'shops' , 'places' , 'models:shops' , '/shops' , 'title' , [ 'en' => 'Shops' ] ) ] ) ;
        $this->properties = new MediaProperties( $this->documents , $this->resources , $this->catalogues ) ;

        $this->properties->create( [ 'resource' => 'shops' , 'name' => 'photos' , 'max' => 3 , 'catalogues' => [ 'posters' , 'drafts' , 'sheets' ] ] ) ;
    }

    /**
     * Asks a method of the controller, and returns its status and its body.
     *
     * @param array<string, mixed>|null $body     The body of the request.
     * @param array<string, string>     $query    The parameters of the address.
     * @param list<string>              $readable The catalogues the caller reads.
     *
     * @return array{0: int, 1: array<mixed>}
     */
    private function ask( string $method , ?string $key = 'shops.photos' , ?array $body = null , array $query = [] , array $readable = [ 'posters' ] , ?string $user = 'u42' , bool $readsShops = true ) :array
    {
        $request = new ServerRequestFactory()->createServerRequest( 'GET' , '/medias/properties' )->withQueryParams( $query ) ;
        $request = $user === null ? $request : $request->withAttribute( RequestAttribute::USER_ID , $user ) ;
        $request = $body === null ? $request : $request->withParsedBody( $body ) ;

        $response = $this->controller( $readable , $readsShops )->{ $method }( $request , new SlimResponse() , [ 'id' => $key ] ) ;

        $this->assertInstanceOf( Response::class , $response ) ;

        $json = json_decode( (string) $response->getBody() , true ) ;

        return [ $response->getStatusCode() , is_array( $json ) ? $json : [] ] ;
    }

    /**
     * Builds the controller, by its constructor.
     *
     * @param list<string>         $readable   The catalogues the caller reads.
     * @param bool                 $readsShops Whether the caller reads the shops.
     * @param array<string, mixed> $options    The options that replace those of the test.
     */
    private function controller( array $readable = [ 'posters' ] , bool $readsShops = true , array $options = [] ) :MediaPropertiesController
    {
        $shops = $this->createStub( GetModel::class ) ;

        $shops->method( 'get' )->willReturnCallback( static fn( array $init = [] ) :object => (object) [ 'title' => 'Shop ' . ( is_string( $init[ Arango::VALUE ] ?? null ) ? $init[ Arango::VALUE ] : '' ) ] ) ;

        $enforcer = $this->createStub( CapabilityEnforcerInterface::class ) ;

        $enforcer->method( 'has' )->willReturnCallback
        (
            static fn( string $userId , string $object , string $capability ) :bool =>
                $userId === 'u42' && $object === '/medias' && in_array( $capability , array_map( static fn( string $key ) :string => 'catalogue.' . $key , $readable ) , true )
        ) ;

        $enforcer->method( 'enforceObjectAction' )->willReturn( $readsShops ) ;

        $controller = new MediaPropertiesController
        (
            ControllerContainer::create( [ 'catalogues' => $this->catalogues , 'resources' => $this->resources , 'models:shops' => $shops ] ) ,
            [
                Arango::MODEL                         => $this->createStub( DocumentsModel::class ) ,
                MediaPropertiesController::CATALOGUES => 'catalogues' ,
                MediaPropertiesController::MEDIAS     => '/medias' ,
                MediaPropertiesController::PROPERTIES => $this->properties ,
                MediaPropertiesController::RESOURCES  => 'resources' ,
                MediaPropertiesController::REVIEW     => new MediaPropertyReview( $this->links , 'models:medias' , $this->catalogues ) ,
                ...$options ,
            ]
        ) ;

        new ReflectionClass( MediaPropertiesController::class )->getProperty( 'capabilityEnforcer' )->setValue( $controller , $enforcer ) ;

        $controller->defaultLang = 'en' ;

        return $controller ;
    }

    /**
     * Links images to shops : three posters to the shop 12, one to the shop 14, of 100 000, 200 000, 300 000 and 400 000 bytes.
     */
    private function linkFourPosters() :void
    {
        foreach ( [ [ '12' , 0 ] , [ '12' , 1 ] , [ '12' , 2 ] , [ '14' , 0 ] ] as $index => [ $shop , $position ] )
        {
            $key  = (string) ( $index + 1 ) ;
            $edge = (string) ( 7000 + $index ) ;

            $this->links->medias[ $key ]  = [ '_key' => $key , 'name' => 'poster-' . $key . '.webp' , 'catalogue' => 'posters' , 'nature' => 'hosted' , 'encodingFormat' => 'image/webp' , 'contentSize' => ( $index + 1 ) * 100000 , 'width' => 800 , 'height' => 600 , 'contentUrl' => 'https://api.example.org/medias/' . $key . '/content' , 'closedIn' => null , 'source' => 'import' , 'expires' => null , 'trashed' => null ] ;
            $this->links->edges[ $edge ] = [ '_key' => $edge , '_from' => 'places/' . $shop , '_to' => 'medias/' . $key , 'additionalType' => 'shops' , 'property' => 'photos' , 'position' => $position ] ;
        }
    }

    /**
     * Returns a field of a result, by its path.
     *
     * @param array<mixed> $json The body of a response.
     */
    private static function at( array $json , string|int ...$path ) :mixed
    {
        $value = $json[ 'result' ] ?? null ;

        foreach ( $path as $name )
        {
            $value = is_array( $value ) ? ( $value[ $name ] ?? null ) : null ;
        }

        return $value ;
    }

    public function testTheRuleGivesWhatThePropertyAndItsCatalogueBothTake() :void
    {
        $this->properties->change( 'shops.photos' , [ 'alternateName' => [ 'en' => 'Photos' ] , 'mimeTypes' => [ 'image/webp' , 'image/png' , 'application/pdf' ] , 'maxBytes' => 500000 , 'onRemove' => 'purge' ] ) ;

        [ $status , $json ] = $this->ask( 'rule' , readable : [ 'posters' , 'drafts' , 'sheets' ] ) ;

        $this->assertSame( 200 , $status ) ;
        $this->assertSame
        (
            [
                '_key'          => 'shops.photos' ,
                'alternateName' => [ 'en' => 'Photos' ] ,
                'active'        => true ,
                'required'      => false ,
                'onRemove'      => 'purge' ,
                'max'           => 3 ,
                'minWidth'      => null ,
                'minHeight'     => null ,
                'catalogues'    =>
                [
                    [ '_key' => 'posters' , 'alternateName' => [ 'en' => 'Posters' , 'fr' => 'Affiches' ] , 'active' => true  , 'mimeTypes' => [ 'image/webp' , 'image/png' ] , 'maxBytes' => 500000 ] ,
                    [ '_key' => 'drafts'  , 'alternateName' => [ 'en' => 'Drafts' ]                        , 'active' => false , 'mimeTypes' => [ 'image/webp' ]               , 'maxBytes' => 300000 ] ,
                    [ '_key' => 'sheets'  , 'alternateName' => [ 'en' => 'Sheets' ]                        , 'active' => true  , 'mimeTypes' => [ 'application/pdf' ]          , 'maxBytes' => 500000 ] ,
                ] ,
            ] ,
            $json[ 'result' ] ?? null ,
            'and nothing else : neither its author nor its counts'
        ) ;
    }

    public function testTheRuleLeavesOutTheCataloguesTheCallerDoesNotRead() :void
    {
        $keys = fn( array $json ) :array => array_column( (array) self::at( $json , 'catalogues' ) , '_key' ) ;

        $this->assertSame( [ 'posters' ] , $keys( $this->ask( 'rule' )[ 1 ] ) ) ;
        $this->assertSame( [] , $keys( $this->ask( 'rule' , readable : [] )[ 1 ] ) , 'nothing to choose : the property is still read' ) ;
        $this->assertSame( [] , $keys( $this->ask( 'rule' , user : null )[ 1 ] ) ) ;
        $this->assertSame( [] , self::at( $this->ask( 'rule' , readable : [] )[ 1 ] , 'catalogues' ) ) ;
    }

    public function testTheRuleLeavesOutACatalogueThatSharesNoTypeWithTheProperty() :void
    {
        $this->properties->change( 'shops.photos' , [ 'mimeTypes' => [ 'application/pdf' ] ] ) ;

        $this->assertSame( [ 'sheets' ] , array_column( (array) self::at( $this->ask( 'rule' , readable : [ 'posters' , 'drafts' , 'sheets' ] )[ 1 ] , 'catalogues' ) , '_key' ) ) ;
    }

    /**
     * A file that is not an image has no size, and is refused : it is not offered, its type named by the property or not.
     */
    #[DataProvider( 'provideSmallestImages' )]
    public function testTheRuleOfASmallestImageOffersImagesAlone( array $change ) :void
    {
        $this->properties->change( 'shops.photos' , $change ) ;

        $catalogues = array_column( (array) self::at( $this->ask( 'rule' , readable : [ 'posters' , 'sheets' ] )[ 1 ] , 'catalogues' ) , 'mimeTypes' , '_key' ) ;

        $this->assertSame( [ 'posters' => [ 'image/*' ] ] , $catalogues ) ;
    }

    /**
     * @return array<string,array{0:array<string,mixed>}>
     */
    public static function provideSmallestImages() :array
    {
        return
        [
            'no type named' => [ [ 'minWidth'  => 640 ] ] ,
            'a type named'  => [ [ 'minHeight' => 480 , 'mimeTypes' => [ 'image/*' , 'application/pdf' ] ] ] ,
        ] ;
    }

    /**
     * @param mixed $label  The label of the property.
     * @param mixed $served What the rule gives of it.
     */
    #[DataProvider( 'provideLabels' )]
    public function testTheRuleGivesTheLabelOfThePropertyByLanguage( mixed $label , mixed $served ) :void
    {
        $this->documents->documents[ 'shops.photos' ][ 'alternateName' ] = $label ;

        $rule = $this->ask( 'rule' )[ 1 ][ 'result' ] ?? null ;

        $this->assertIsArray( $rule ) ;
        $this->assertArrayHasKey( 'alternateName' , $rule ) ;
        $this->assertSame( $served , $rule[ 'alternateName' ] ) ;
    }

    /**
     * @return array<string,array{0:mixed,1:mixed}>
     */
    public static function provideLabels() :array
    {
        return
        [
            'by language' => [ [ 'en' => 'Photos' , 'fr' => 'Images' ] , [ 'en' => 'Photos' , 'fr' => 'Images' ] ] ,
            'a text'      => [ 'Photos'                                , [ 'en' => 'Photos' ]                    ] ,
            'none'        => [ null                                    , null                                    ] ,
        ] ;
    }

    public function testTheRuleLeavesOutACatalogueNoLongerDeclared() :void
    {
        $this->documents->documents[ 'shops.photos' ][ 'catalogues' ] = [ 'gone' , 'posters' ] ;

        $this->assertSame( [ 'posters' ] , array_column( (array) self::at( $this->ask( 'rule' , readable : [ 'gone' , 'posters' ] )[ 1 ] , 'catalogues' ) , '_key' ) ) ;
    }

    public function testWithoutADefaultLanguageTheRuleGivesTheLabelAsItIsWritten() :void
    {
        $controller = $this->controller( [ 'posters' , 'sheets' ] ) ;

        $controller->defaultLang = null ;

        $this->documents->documents[ 'shops.photos' ][ 'alternateName' ] = 'Photos' ;

        $rule = $controller->rule( new ServerRequestFactory()->createServerRequest( 'GET' , '/' )->withAttribute( RequestAttribute::USER_ID , 'u42' ) , null , [ 'id' => 'shops.photos' ] ) ;

        $this->assertIsArray( $rule ) ;
        $this->assertSame( 'Photos' , $rule[ 'alternateName' ] ?? null ) ;
        $this->assertSame( [ [ 'en' => 'Posters' , 'fr' => 'Affiches' ] , 'Sheets' ] , array_column( (array) ( $rule[ 'catalogues' ] ?? [] ) , 'alternateName' ) ) ;
    }

    public function testACheckTellsWhatAnotherRuleWouldRefuseAndWritesNothing() :void
    {
        $this->linkFourPosters() ;

        $before = $this->documents->documents ;

        [ $status , $json ] = $this->ask( 'check' , body : [ 'maxBytes' => 250000 ] ) ;

        $this->assertSame( 200 , $status ) ;
        $this->assertSame( [ '_key' => 'shops.photos' , 'mediaCount' => 4 , 'trashCount' => 0 , 'unadmittedCount' => 2 , 'unadmittedReasons' => [ 'maxBytes' => 2 ] ] , $json[ 'result' ] ?? null ) ;
        $this->assertSame( $before , $this->documents->documents ) ;

        $this->assertSame( 0 , self::at( $this->ask( 'check' , body : [ 'maxBytes' => 400000 ] )[ 1 ] , 'unadmittedCount' ) ) ;
        $this->assertSame( [ 'max' => 1 ] , self::at( $this->ask( 'check' , body : [ 'max' => 2 ] )[ 1 ] , 'unadmittedReasons' ) ) ;
    }

    public function testACheckIsRefusedAsTheChangeWouldBe() :void
    {
        $this->documents->documents[ 'shops.photos' ][ 'system' ] = true ;

        foreach ( [ [ 'active' => false ] , [] , [ 'name' => 'gallery' ] , [ 'maxBytes' => 99999999 ] , [ 'max' => 1 ] , [ 'system' => false ] ] as $body )
        {
            [ $status , $json ] = $this->ask( 'check' , body : $body ) ;

            $this->assertSame( isset( $body[ 'active' ] ) ? 403 : 422 , $status , (string) json_encode( $body ) ) ;
            $this->assertSame( [ $status , $json ] , $this->ask( 'patch' , body : $body ) ) ;
        }

        $this->assertSame( 404 , $this->ask( 'check' , 'shops.logo' , [ 'max' => 2 ] )[ 0 ] ) ;
    }

    /**
     * What a refused writing answers besides the envelope of every error.
     *
     * @param array<mixed> $json The body of the answer.
     *
     * @return array<mixed>
     */
    private static function told( array $json ) :array
    {
        return array_diff_key( $json , array_flip( [ 'status' , 'url' , 'code' , 'message' , 'details' ] ) ) ;
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: array<string, mixed>}>
     */
    public static function provideRefusals() :array
    {
        return
        [
            'catalogues not declared' => [ [ 'catalogues' => [ 'logos' , 'posters' , 'badges' ] ]   , [ 'reason' => 'unknownCatalogue' , 'catalogues' => [ 'logos' , 'badges' ] ] ] ,
            'types no catalogue has'  => [ [ 'mimeTypes' => [ 'image/webp' , 'text/csv' ] ]         , [ 'reason' => 'mimeTypes' , 'mimeTypes' => [ 'text/csv' ] ] ] ,
            'files too large'         => [ [ 'maxBytes' => 9000001 ]                                , [ 'reason' => 'maxBytes' , 'maxBytes' => 9000001 , 'limit' => 9000000 ] ] ,
            'no catalogue of images'  => [ [ 'catalogues' => [ 'sheets' ] , 'minWidth' => 800 ]     , [ 'reason' => 'images' , 'minWidth' => 800 ] ] ,
        ] ;
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, mixed> $told
     */
    #[DataProvider( 'provideRefusals' )]
    public function testEveryWritingTellsWhyItIsRefusedWithTheValuesAtFault( array $body , array $told ) :void
    {
        $before = $this->documents->documents ;

        foreach ( [ 'patch' , 'check' ] as $method )
        {
            [ $status , $json ] = $this->ask( $method , body : $body ) ;

            $this->assertSame( 422   , $status , $method ) ;
            $this->assertSame( $told , self::told( $json ) , $method ) ;
            $this->assertStringContainsString( 'shops.photos' , (string) json_encode( $json[ 'details' ] ?? null ) , 'its message stays' ) ;
        }

        [ $status , $json ] = $this->ask( 'post' , body : [ 'resource' => 'shops' , 'name' => 'covers' , 'catalogues' => [ 'posters' , 'sheets' ] , ...$body ] ) ;

        $this->assertSame( 422   , $status ) ;
        $this->assertSame( $told , self::told( $json ) , 'post' ) ;
        $this->assertSame( $before , $this->documents->documents , 'nothing is written' ) ;
    }

    public function testAPropertyOfATypeNotDeclaredTellsItsType() :void
    {
        $told = [ 'reason' => 'unknownResource' , 'resource' => 'customers' ] ;

        $this->assertSame( $told , self::told( $this->ask( 'post' , body : [ 'resource' => 'customers' , 'name' => 'logo' , 'catalogues' => [ 'posters' ] ] )[ 1 ] ) ) ;

        $this->documents->documents[ 'shops.photos' ][ 'resource' ] = 'customers' ;

        $this->assertSame( $told , self::told( $this->ask( 'patch' , body : [ 'max' => 4 ] )[ 1 ] ) , 'the type was removed from the code since' ) ;
    }

    public function testAChangeOfShapeTellsTheMaxRefused() :void
    {
        foreach ( [ 'patch' , 'check' ] as $method )
        {
            $this->assertSame( [ 'reason' => 'shape' , 'max' => 1 ] , self::told( $this->ask( $method , body : [ 'max' => 1 ] )[ 1 ] ) , $method ) ;
        }
    }

    public function testTheValueAtFaultMayBeOneThePropertyAlreadyHas() :void
    {
        $this->assertSame( 200 , $this->ask( 'patch' , body : [ 'mimeTypes' => [ 'image/webp' , 'application/pdf' ] ] )[ 0 ] ) ;

        $this->assertSame( [ 'reason' => 'mimeTypes' , 'mimeTypes' => [ 'application/pdf' ] ] , self::told( $this->ask( 'patch' , body : [ 'catalogues' => [ 'posters' ] ] )[ 1 ] ) ) ;
    }

    public function testABodyThatCannotBeReadHasNoReason() :void
    {
        foreach ( [ [] , [ 'name' => 'Gallery' ] , [ 'author' => 'u7' ] , [ 'max' => 'four' ] , [ 'maxBytes' => 0 ] , [ 'catalogues' => [] ] , [ 'mimeTypes' => [ 'webp' ] ] , [ 'onRemove' => 'erase' ] ] as $body )
        {
            foreach ( [ 'post' , 'patch' , 'check' ] as $method )
            {
                [ $status , $json ] = $this->ask( $method , body : $method === 'post' && $body !== [] ? [ 'resource' => 'shops' , 'name' => 'covers' , 'catalogues' => [ 'posters' ] , ...$body ] : $body ) ;

                $this->assertSame( 422 , $status , $method . (string) json_encode( $body ) ) ;
                $this->assertSame( []  , self::told( $json ) ) ;
                $this->assertArrayHasKey( 'details' , $json , 'its message says what' ) ;
            }
        }
    }

    public function testListsTheMediaTheRuleRefusesPageByPage() :void
    {
        $this->linkFourPosters() ;
        $this->properties->change( 'shops.photos' , [ 'maxBytes' => 150000 ] ) ;

        [ $status , $json ] = $this->ask( 'unadmitted' ) ;

        $this->assertSame( 200 , $status ) ;
        $this->assertSame( [ '2' , '3' , '4' ] , array_column( array_column( (array) $json[ 'result' ] , 'media' ) , '_key' ) , 'by resource and position' ) ;
        $this->assertSame( [ 3 , 50 , 0 , 3 ] , [ $json[ 'count' ] ?? null , $json[ 'limit' ] ?? null , $json[ 'offset' ] ?? null , $json[ 'total' ] ?? null ] ) ;
        $this->assertSame( [ 'maxBytes' ] , self::at( $json , 0 , 'reasons' ) ) ;
        $this->assertSame( [ 'additionalType' => 'shops' , 'id' => '12' , 'name' => 'Shop 12' ] , self::at( $json , 0 , 'resource' ) ) ;
        $this->assertSame( '/shops' , self::at( $json , 0 , 'resourceType' , 'path' ) ) ;

        [ , $page ] = $this->ask( 'unadmitted' , query : [ 'limit' => '1' , 'offset' => '2' ] ) ;

        $this->assertSame( [ '4' ] , array_column( array_column( (array) $page[ 'result' ] , 'media' ) , '_key' ) ) ;
        $this->assertSame( [ 1 , 1 , 2 , 3 ] , [ $page[ 'count' ] ?? null , $page[ 'limit' ] ?? null , $page[ 'offset' ] ?? null , $page[ 'total' ] ?? null ] ) ;
        $this->assertSame( 50 , $this->ask( 'unadmitted' , query : [ 'limit' => '0' ] )[ 1 ][ 'limit' ] ?? null , 'never the whole of it' ) ;
        $this->assertNull( self::at( $this->ask( 'unadmitted' , readsShops : false )[ 1 ] , 0 , 'resource' , 'name' ) , 'the name of a shop is for who reads the shops' ) ;
    }

    /**
     * What only the rules read — the closed folder, the source, the trash, the end of the rights — is not told.
     */
    public function testAMediaIsShownAsTheMediaLibraryShowsIt() :void
    {
        $this->linkFourPosters() ;
        $this->properties->change( 'shops.photos' , [ 'maxBytes' => 350000 ] ) ;

        $media = (array) self::at( $this->ask( 'unadmitted' )[ 1 ] , 0 , 'media' ) ;

        $this->assertSame( [ '4' , 'poster-4.webp' , 400000 ] , [ $media[ '_key' ] ?? null , $media[ 'name' ] ?? null , $media[ 'contentSize' ] ?? null ] ) ;
        $this->assertSame( [ 'small' ] , array_column( (array) ( $media[ 'thumbnail' ] ?? [] ) , 'name' ) , 'with its copies' ) ;
        $this->assertSame( [] , array_values( array_intersect( [ 'closedIn' , 'source' , 'trashed' , 'expires' ] , array_keys( $media ) ) ) ) ;
    }

    public function testAMediaTheCallerCannotReadGivesItsKeyAlone() :void
    {
        $this->linkFourPosters() ;
        $this->properties->change( 'shops.photos' , [ 'maxBytes' => 150000 ] ) ;

        $this->links->medias[ '2' ][ 'closedIn' ]  = '4096' ;
        $this->links->medias[ '3' ][ 'catalogue' ] = 'sheets' ;

        [ , $json ] = $this->ask( 'unadmitted' ) ;

        $this->assertSame( [ '_key' => '2' ] , self::at( $json , 0 , 'media' ) , 'in a closed folder' ) ;
        $this->assertSame( [ '_key' => '3' ] , self::at( $json , 1 , 'media' ) , 'of a catalogue the caller does not read' ) ;
        $this->assertSame( 'poster-4.webp' , self::at( $json , 2 , 'media' , 'name' ) ) ;
        $this->assertSame( 3 , $json[ 'total' ] ?? null ) ;
    }

    public function testAPropertyThatIsNotThereIsNotFound() :void
    {
        $this->assertSame( 404 , $this->ask( 'rule'       , 'shops.logo' )[ 0 ] ) ;
        $this->assertSame( 404 , $this->ask( 'unadmitted' , 'shops.logo' )[ 0 ] ) ;
    }

    public function testARouteSaysWhichServiceItMisses() :void
    {
        $missing =
        [
            [ 'check'      , [ MediaPropertiesController::REVIEW     => null ] ] ,
            [ 'unadmitted' , [ MediaPropertiesController::REVIEW     => null ] ] ,
            [ 'unadmitted' , [ MediaPropertiesController::CATALOGUES => null ] ] ,
            [ 'rule'       , [ MediaPropertiesController::CATALOGUES => null ] ] ,
            [ 'rule'       , [ MediaPropertiesController::MEDIAS     => null ] ] ,
        ] ;

        $refused = 0 ;

        foreach ( $missing as [ $method , $options ] )
        {
            try
            {
                $this->controller( options : $options )->{ $method }( null , null , [ 'id' => 'shops.photos' ] ) ;
            }
            catch ( LogicException )
            {
                $refused++ ;
            }
        }

        $this->assertSame( count( $missing ) , $refused ) ;
    }
}
