<?php

namespace oihana\api\controllers\help ;

use InvalidArgumentException ;
use LogicException ;
use ReflectionException ;
use Throwable ;

use DI\Container ;
use DI\DependencyException ;
use DI\NotFoundException ;

use oihana\api\enums\RouteArgument ;
use oihana\enums\http\HttpStatusCode ;
use oihana\medias\controllers\traits\MediaFileTrait ;
use oihana\medias\enums\MediaProp ;
use oihana\medias\enums\MediaQuery ;
use oihana\medias\MediaCopier ;
use oihana\medias\Storages ;

use org\schema\constants\Schema ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;
use Psr\Http\Message\ResponseInterface as Response ;
use Psr\Http\Message\ServerRequestInterface as Request ;

use function oihana\core\container\resolveDependency ;
use function oihana\medias\helpers\mediaIsShownByItself ;
use function oihana\medias\helpers\mediaLargestSize ;

/**
 * The file of a media a help guide shows : `GET /help/{id}/medias/{media}`.
 *
 * `?size=<name>` gives one of its copies ; without it, the largest one : the file sent, which may hold where a photo was taken, is
 * never served when its catalogue makes copies. A drawing (SVG) has no copy, and is sent as it is. The field `medias` of a guide
 * gives all these addresses.
 *
 * No right on the catalogue of the media is asked. **The guide decides** : a reader is given the media of what is online, and nothing
 * else. Whoever holds the permission {@see self::PERMISSION} names is also given those of the draft and of the former contents.
 *
 * Any other media answers `404`, without telling why : that a guide is being written is not to be known.
 *
 * @package oihana\api\controllers\help
 * @author  Marc Alcaraz
 */
class HelpMediasController extends HelpController
{
    /**
     * Creates the controller.
     *
     * @param Container            $container The DI container.
     * @param array<string, mixed> $init      The options of {@see HelpController}, with {@see self::COPIER} and {@see self::STORAGES}.
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws InvalidArgumentException When an option is missing, or when the reader has no media.
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function __construct( Container $container , array $init = [] )
    {
        parent::__construct( $container , $init ) ;

        $copier   = resolveDependency( $init[ self::COPIER   ] ?? null , $container ) ;
        $storages = resolveDependency( $init[ self::STORAGES ] ?? null , $container ) ;

        if( !$copier instanceof MediaCopier || !$storages instanceof Storages || $this->reader->medias === null )
        {
            throw new InvalidArgumentException( static::class . ' needs the copier, the storages, and a reader that has the media.' ) ;
        }

        $this->copier   = $copier   ;
        $this->storages = $storages ;
    }

    use MediaFileTrait ;

    /**
     * The option of what makes and reads the copies : a {@see MediaCopier}, or its service in the container.
     */
    public const string COPIER = 'copier' ;

    /**
     * The option of the storages : a {@see Storages}, or its service in the container.
     */
    public const string STORAGES = 'storages' ;

    /**
     * Sends the file of a media a guide shows : `GET /help/{id}/medias/{media}`.
     *
     * @param Request|null         $request  The request.
     * @param Response|null        $response The response.
     * @param array<string, mixed> $args     The arguments of the route : `id`, the short name of the guide, and `media`, the key of the
     *                                       media.
     *
     * @return Response|null Null without a response.
     *
     * @throws Throwable When the base or the file cannot be read.
     */
    public function get( ?Request $request = null , ?Response $response = null , array $args = [] ) :?Response
    {
        if( $response === null )
        {
            return null ;
        }

        $medias   = $this->reader->medias ?? throw new LogicException( 'The reader of the guides has no media.' ) ;
        $storages = $this->storages       ?? throw new LogicException( 'The controller of the media of the guides needs the storages.' ) ;
        $key      = (string) ( $args[ RouteArgument::MEDIA ] ?? '' ) ;
        $manage   = $this->mayManage( $request ) ;
        $shown    = $this->reader->shows( $this->nameOf( $args ) , $key , $manage , $this->memberOf( $request , $manage ) ) ;
        $media    = $shown ? $medias->find( $key ) : null ;

        if( $media === null )
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND ) ;
        }

        $rules  = $medias->catalogues->get( self::text( $media , MediaProp::CATALOGUE ) ) ;
        $itself = mediaIsShownByItself( $rules , self::text( $media , Schema::ENCODING_FORMAT ) ) ;
        $size   = $request?->getQueryParams()[ MediaQuery::SIZE ] ?? ( $rules === null || $itself ? null : mediaLargestSize( $rules , $media )?->name ) ;

        if( $size !== null )
        {
            return $this->copy( $request , $response , $rules , $media , $size ) ;
        }

        $cacheControl = $itself ? self::fileCacheControl( $request , self::text( $media , Schema::SHA256 ) ) : self::CACHE_CONTROL_READ ;

        return $this->original( $request , $response , $storages , $media , $cacheControl ) ;
    }
}
