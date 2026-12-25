<?php

namespace oihana\api\medias\controllers ;

use InvalidArgumentException ;
use ReflectionException ;

use DI\Container ;
use DI\DependencyException ;
use DI\NotFoundException ;

use oihana\api\medias\embeds\MediaEmbeds ;
use oihana\api\medias\embeds\MediaEmbedService ;
use oihana\controllers\Controller ;

use org\schema\constants\Schema ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;
use Psr\Http\Message\ResponseInterface as Response ;
use Psr\Http\Message\ServerRequestInterface as Request ;

use function oihana\core\container\resolveDependency ;

/**
 * The sites whose media a catalogue may take without their file : `GET /medias/embeds`.
 *
 * The list is the one of the instance ({@see MediaEmbeds}) : the sites the media library reads, narrowed to those it
 * keeps. Each gives its `name`, the one a catalogue writes in `embeds` and a media in its `source` ; its `alternateName`,
 * the one a reader sees ; and the `additionalType` of its media.
 *
 * ```json
 * [
 *   { "name" : "youtube"    , "alternateName" : "YouTube"    , "additionalType" : "https://schema.oihana.xyz/VideoObject" } ,
 *   { "name" : "soundcloud" , "alternateName" : "SoundCloud" , "additionalType" : "https://schema.oihana.xyz/AudioObject" }
 * ]
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\controllers
 */
class MediaEmbedsController extends Controller
{
    /**
     * Creates the controller.
     *
     * @param Container           $container The DI container.
     * @param array<string,mixed> $init      The options of a controller, and {@see self::EMBEDS}.
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws InvalidArgumentException If the sites are missing.
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function __construct( Container $container , array $init = [] )
    {
        parent::__construct( $container , $init ) ;

        $embeds = resolveDependency( $init[ self::EMBEDS ] ?? null , $container ) ;

        if ( !$embeds instanceof MediaEmbeds )
        {
            throw new InvalidArgumentException( 'The controller of the sites needs the sites, as an instance or a service of the container.' ) ;
        }

        $this->embeds = $embeds ;
    }

    /**
     * The option of the sites : a {@see MediaEmbeds} instance, or its service in the container.
     */
    public const string EMBEDS = 'embeds' ;

    /**
     * The sites of the instance.
     */
    protected MediaEmbeds $embeds ;

    /**
     * Lists the sites whose media a catalogue may take : `GET /medias/embeds`.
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
        return $this->success( $request , $response , self::present( $this->embeds ) ) ;
    }

    /**
     * Returns the list of a {@see MediaEmbeds} as a route answers it.
     *
     * @param MediaEmbeds $embeds The sites of the instance.
     *
     * @return list<array<string, string>>
     */
    public static function present( MediaEmbeds $embeds ) :array
    {
        return array_map
        (
            static fn( MediaEmbedService $service ) :array =>
            [
                Schema::NAME            => $service->name ,
                Schema::ALTERNATE_NAME  => $service->label ,
                Schema::ADDITIONAL_TYPE => $service->additionalType ,
            ] ,
            array_values( $embeds->services )
        ) ;
    }
}
