<?php

namespace oihana\api\medias\controllers ;

use InvalidArgumentException ;
use ReflectionException ;

use DI\Container ;
use DI\DependencyException ;
use DI\NotFoundException ;

use oihana\api\medias\enums\MediaTypeField ;
use oihana\api\medias\MediaType ;
use oihana\api\medias\MediaTypes ;
use oihana\controllers\Controller ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;
use Psr\Http\Message\ResponseInterface as Response ;
use Psr\Http\Message\ServerRequestInterface as Request ;

use function oihana\core\container\resolveDependency ;

/**
 * The types of file a catalogue may take : `GET /medias/types`.
 *
 * The list is the one of the instance ({@see MediaTypes}) : the types the media library knows, those the instance
 * adds, narrowed to those it keeps. Each family opens with its wildcard, when it has one, and the types it covers ;
 * then come its types, each with its extensions, whether it is an image made of pixels, and whether the server reads
 * it — an image its ImageMagick cannot open is refused when it comes in.
 *
 * ```json
 * [
 *   { "mimeType" : "image/*"    , "family" : "image" , "wildcard" : true , "covers" : [ "image/avif" , "…" ] } ,
 *   { "mimeType" : "image/avif" , "family" : "image" , "extensions" : [ "avif" ] , "pixels" : true , "readable" : true } ,
 *   { "mimeType" : "application/pdf" , "family" : "document" , "extensions" : [ "pdf" ] , "pixels" : false , "readable" : true }
 * ]
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\controllers
 */
class MediaTypesController extends Controller
{
    /**
     * Creates the controller.
     *
     * @param Container           $container The DI container.
     * @param array<string,mixed> $init      The options of a controller, and {@see self::TYPES}.
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws InvalidArgumentException If the types are missing.
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function __construct( Container $container , array $init = [] )
    {
        parent::__construct( $container , $init ) ;

        $types = resolveDependency( $init[ self::TYPES ] ?? null , $container ) ;

        if ( !$types instanceof MediaTypes )
        {
            throw new InvalidArgumentException( 'The controller of the types of file needs the types, as an instance or a service of the container.' ) ;
        }

        $this->types = $types ;
    }

    /**
     * The option of the types : a {@see MediaTypes} instance, or its service in the container.
     */
    public const string TYPES = 'types' ;

    /**
     * The types of file of the instance.
     */
    protected MediaTypes $types ;

    /**
     * Lists the types of file a catalogue may take : `GET /medias/types`.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     Unused, kept for the signature of a route.
     * @param array<string,mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed The response, or the list without a response.
     */
    public function list( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        return $this->success( $request , $response , self::present( $this->types ) ) ;
    }

    /**
     * Returns the list of a {@see MediaTypes} as a route answers it : by family, each opened by its wildcard.
     *
     * @param MediaTypes $types The types of the instance.
     *
     * @return list<array<string, mixed>>
     */
    public static function present( MediaTypes $types ) :array
    {
        $all     = $types->all() ;
        $anchors = [] ;

        foreach ( $types->wildcards() as $wildcard => $covered )
        {
            $first = array_find( $all , static fn( MediaType $type ) :bool => $type->family === MediaTypes::WILDCARDS[ $wildcard ] ) ;

            $anchors[ $first instanceof MediaType ? $first->mimeType : $covered[ 0 ] ][] =
            [
                MediaTypeField::MIME_TYPE => $wildcard ,
                MediaTypeField::FAMILY    => MediaTypes::WILDCARDS[ $wildcard ] ,
                MediaTypeField::WILDCARD  => true ,
                MediaTypeField::COVERS    => $covered ,
            ] ;
        }

        $list = [] ;

        foreach ( $all as $type )
        {
            array_push( $list , ...( $anchors[ $type->mimeType ] ?? [] ) ) ;

            $list[] =
            [
                MediaTypeField::MIME_TYPE  => $type->mimeType ,
                MediaTypeField::FAMILY     => $type->family ,
                MediaTypeField::EXTENSIONS => $type->extensions ,
                MediaTypeField::PIXELS     => $type->pixels ,
                MediaTypeField::READABLE   => $types->readable( $type->mimeType ) ,
            ] ;
        }

        return $list ;
    }
}
