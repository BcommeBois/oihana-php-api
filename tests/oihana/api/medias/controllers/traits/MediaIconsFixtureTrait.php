<?php

namespace tests\oihana\api\medias\controllers\traits ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\MediaAttacher ;
use oihana\api\medias\MediaProperties ;
use oihana\api\medias\MediaResource ;
use oihana\api\medias\MediaResources ;
use oihana\api\medias\controllers\MediaDocumentsController ;
use oihana\api\medias\enums\MediaFieldType ;
use oihana\api\medias\enums\MediaRelation ;
use oihana\arango\controllers\enums\AQLType ;
use oihana\arango\enums\Arango ;
use oihana\arango\models\Documents ;
use oihana\auth\CapabilityEnforcerInterface ;
use oihana\enums\http\HttpMethod ;
use oihana\enums\http\RequestAttribute ;

use org\schema\constants\Schema ;

use Psr\Http\Message\ResponseInterface as Response ;
use Psr\Http\Message\ServerRequestInterface as Request ;

use ReflectionProperty ;

use Slim\Psr7\Factory\ServerRequestFactory ;

use tests\oihana\api\medias\MediaLinksModel ;
use tests\oihana\api\medias\MediaPropertiesModel ;
use tests\oihana\api\medias\MediaRecordsModel ;

use xyz\oihana\schema\auth\Role ;
use xyz\oihana\schema\auth\User ;
use xyz\oihana\schema\constants\Oihana ;

/**
 * A collection of the tests, `badges`, whose documents have a `name`, a `color` and an `icon`.
 *
 * The media 1 and 2 are icons ; 3 is too heavy to be one. The user `u42`, whose `_key` is `73005`, reads the catalogue of
 * the icons.
 *
 * @package tests\oihana\api\medias\controllers\traits
 * @author  Marc Alcaraz
 */
trait MediaIconsFixtureTrait
{
    /**
     * The links between the documents and the media.
     */
    private MediaLinksModel $links ;

    /**
     * The media.
     */
    private MediaRecordsModel $medias ;

    /**
     * What the model of the documents was asked, in order : the operation, and what it was given.
     *
     * @var list<array{ string , array<mixed> }>
     */
    private array $calls = [] ;

    /**
     * What happens between the check of the icon and the end of the write.
     *
     * @var ( callable() :void )|null
     */
    private mixed $meanwhile = null ;

    /**
     * The document `12`, and the one a creation adds, `20`.
     *
     * @var array<int|string, array<string, mixed>>
     */
    private array $records = [] ;

    /**
     * The media linked to a document.
     *
     * @return list<string>
     */
    private function icons( string $id = '12' ) :array
    {
        return $this->links->order( 'badges/' . $id , Oihana::ICON ) ;
    }

    /**
     * Decodes the body of a response.
     *
     * @return array<mixed>
     */
    private static function json( mixed $response ) :array
    {
        self::assertInstanceOf( Response::class , $response ) ;

        $json = json_decode( (string) $response->getBody() , true ) ;

        return is_array( $json ) ? $json : [] ;
    }

    /**
     * Returns the options of a controller of the badges, with those of their icon.
     *
     * @return array<string, mixed>
     */
    private function options() :array
    {
        $badges     = new MediaResource( 'badges' , 'badges' , 'models:badges' , '/badges' ) ;
        $resources  = new MediaResources( [ $badges ] ) ;
        $catalogues = new Catalogues( [ new Catalogue( 'icons' , 'Icons' , [ 'image/*' ] , 2097152 , maxPixels : 4000000 ) ] ) ;
        $properties = new MediaProperties( new MediaPropertiesModel() , $resources , $catalogues ) ;

        $properties->create( [ 'resource' => 'badges' , 'name' => Oihana::ICON , 'catalogues' => [ 'icons' ] , 'maxBytes' => 500000 ] ) ;

        $this->links  = new MediaLinksModel() ;
        $this->medias = new MediaRecordsModel() ;

        foreach ( [ '1' => 1024 , '2' => 1024 , '3' => 900000 ] as $key => $size )
        {
            $this->medias->records[] = [ '_key' => (string) $key , 'catalogue' => 'icons' , 'encodingFormat' => 'image/webp' , 'contentSize' => $size , 'nature' => 'hosted' , 'trashed' => null ] ;
        }

        return
        [
            Arango::MODEL   => $this->model() ,
            Arango::PAYLOAD =>
            [
                Arango::COMPRESS => true ,
                HttpMethod::ALL  =>
                [
                    Oihana::COLOR => AQLType::STRING       ,
                    Oihana::ICON  => MediaFieldType::MEDIA ,
                    Schema::NAME  => AQLType::STRING       ,
                ] ,
            ] ,
            MediaDocumentsController::USERS_MODEL => $this->users( 100 ) ,
            MediaRelation::ATTACHER               => new MediaAttacher( $this->links , $this->medias , $properties , 'medias' ) ,
            MediaRelation::CATALOGUES             => $catalogues ,
            MediaRelation::FIELDS                 => [ Oihana::ICON ] ,
            MediaRelation::OBJECT                 => '/medias' ,
            MediaRelation::RESOURCE               => 'badges' ,
            MediaRelation::RESOURCES              => $resources ,
        ] ;
    }

    /**
     * The names of the calls the model received.
     *
     * @return list<string>
     */
    private function operations() :array
    {
        return array_column( $this->calls , 0 ) ;
    }

    /**
     * Lets `u42` read the catalogue of the icons.
     *
     * @template T of MediaDocumentsController
     *
     * @param T $controller
     *
     * @return T
     */
    private function reading( MediaDocumentsController $controller ) :MediaDocumentsController
    {
        $enforcer = $this->createStub( CapabilityEnforcerInterface::class ) ;

        $enforcer->method( 'has' )->willReturnCallback
        (
            static fn( string $userId , string $object , string $capability ) :bool => [ $userId , $object , $capability ] === [ 'u42' , '/medias' , 'catalogue.icons' ]
        ) ;

        new ReflectionProperty( MediaDocumentsController::class , 'capabilityEnforcer' )->setValue( $controller , $enforcer ) ;

        return $controller ;
    }

    /**
     * A request of `u42`.
     *
     * @param array<mixed> $body
     */
    private function request( string $method , array $body = [] ) :Request
    {
        return new ServerRequestFactory()->createServerRequest( $method , '/badges' )->withAttribute( RequestAttribute::USER_ID , 'u42' )->withParsedBody( $body ) ;
    }

    /**
     * The users model : `u42` holds a role of the given level.
     */
    private function users( int $level ) :Documents
    {
        $users = $this->createStub( Documents::class ) ;

        $users->method( 'get' )->willReturn( (object) [ Schema::_KEY => '73005' , User::ROLES => [ (object) [ Role::LEVEL => $level ] ] ] ) ;

        return $users ;
    }

    /**
     * The model of the badges, in memory : a badge is read with the icon its link gives.
     */
    private function model() :Documents
    {
        $value = static fn( array $init ) :string => is_scalar( $init[ Arango::VALUE ] ?? null ) ? (string) $init[ Arango::VALUE ] : '' ;
        $model = $this->createStub( Documents::class ) ;

        $write = function( string $operation , string $key , array $init ) :object
        {
            $this->calls[]         = [ $operation , $init ] ;
            $this->records[ $key ] = [ ...$this->records[ $key ] ?? [] , ...(array) ( $init[ Arango::DOC ] ?? [] ) ] ;

            if ( $this->meanwhile !== null )
            {
                ( $this->meanwhile )() ;
            }

            return (object) [ Schema::_KEY => $key , ...$this->records[ $key ] ] ;
        } ;

        $model->method( 'exist'  )->willReturnCallback( fn( array $init = [] ) :bool => isset( $this->records[ $value( $init ) ] ) ) ;
        $model->method( 'insert' )->willReturnCallback( static fn( array $init = [] ) :object => $write( 'insert' , '20' , $init ) ) ;
        $model->method( 'update' )->willReturnCallback( static fn( array $init = [] ) :object => $write( 'update' , $value( $init ) , $init ) ) ;

        $model->method( 'get' )->willReturnCallback
        (
            function( array $init = [] ) use ( $value ) :?object
            {
                $this->calls[] = [ 'get' , $init ] ;

                $key = $value( $init ) ;

                if ( !isset( $this->records[ $key ] ) )
                {
                    return null ;
                }

                $link = $this->icons( $key )[ 0 ] ?? null ;
                $icon = $link === null ? null : (object) [ Schema::_KEY => substr( $link , strlen( '0:medias/' ) ) , 'catalogue' => 'icons' , Schema::EXPIRES => '2040-01-01T00:00:00Z' ] ;

                return (object) [ Schema::_KEY => $key , ...$this->records[ $key ] , Oihana::ICON => $icon ] ;
            }
        ) ;

        return $model ;
    }
}
