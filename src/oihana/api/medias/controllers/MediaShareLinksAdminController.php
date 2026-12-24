<?php

namespace oihana\api\medias\controllers ;

use InvalidArgumentException ;
use ReflectionException ;

use Casbin\Exceptions\CasbinException ;

use DI\Container ;
use DI\DependencyException ;
use DI\NotFoundException ;

use oihana\api\medias\controllers\traits\CatalogueRuleTrait ;
use oihana\api\medias\controllers\traits\MediaAccountTrait ;
use oihana\api\medias\controllers\traits\MediaPeopleTrait ;
use oihana\api\medias\enums\MediaCapability ;
use oihana\api\medias\MediaShareLinks ;
use oihana\arango\clients\exceptions\ArangoException ;
use oihana\arango\controllers\DocumentsController ;
use oihana\arango\enums\Arango ;
use oihana\controllers\enums\ControllerParam ;
use oihana\enums\http\HttpStatusCode ;
use oihana\exceptions\BindException ;
use oihana\exceptions\ValidationException ;

use org\schema\constants\Schema ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;
use Psr\Http\Message\ResponseInterface as Response ;
use Psr\Http\Message\ServerRequestInterface as Request ;

use xyz\oihana\schema\Pagination ;

use function oihana\core\container\resolveDependency ;

/**
 * The controller of all the share links of the media library, whoever made them and whatever they open :
 * {@see list()}, `GET /medias/shares/links`. Only a user who administers the links reads them
 * ({@see MediaCapability::LINKS_ADMIN}).
 *
 * It is a list of the model : its filters, its facets and its sorts are those the model declares, `limit` is
 * {@see self::LIMIT} by default and {@see self::MAX_LIMIT} at most, and the most recent come first. The state of a link is
 * worked out, not kept : a model filters and counts it with
 * {@see \oihana\api\medias\helpers\mediaShareLinkStateCondition()} and
 * {@see \oihana\api\medias\helpers\mediaShareLinkStateExpression()}.
 *
 * A link is served as to its author ({@see MediaShareLinks::present()}), but for :
 *
 * - its address, `url` : null, unless the caller made the link himself ;
 * - the name of its object, when it lies in a closed folder : null, unless the caller manages that folder. Who administers
 *   the closed folders ({@see MediaCapability::CLOSED_ADMIN}) is told the name of the folder itself, never that of what it
 *   holds.
 *
 * `?facetCounts=author` gives the names of the people with the counts ({@see MediaPeopleTrait}).
 *
 * To remove one, {@see MediaShareLinksController::delete()} takes the same capability.
 *
 * ```php
 * new MediaShareLinksAdminController
 * (
 *     $container ,
 *     [
 *         Arango::MODEL                               => 'medias:shares:links' ,
 *         ControllerParam::CAPABILITIES               => [ Capability::OBJECT => '/medias' ] ,
 *         MediaShareLinksAdminController::LINKS       => MediaShareLinks::class ,
 *         MediaShareLinksAdminController::USERS_MODEL => 'users' ,
 *     ]
 * ) ;
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\controllers
 */
class MediaShareLinksAdminController extends DocumentsController
{
    /**
     * Creates the controller.
     *
     * @param Container           $container The DI container.
     * @param array<string,mixed> $init      The options of a documents controller, those of {@see MediaAccountTrait} and
     *                                       {@see self::LINKS}.
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws InvalidArgumentException If the links are missing.
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function __construct( Container $container , array $init = [] )
    {
        parent::__construct( $container , [ ...self::DEFAULTS , ...$init ] ) ;

        $this->initializeAccounts( $container , $init ) ;

        $links = resolveDependency( $init[ self::LINKS ] ?? null , $container ) ;

        if ( !$links instanceof MediaShareLinks )
        {
            throw new InvalidArgumentException( 'The controller of all the share links needs the links, as an instance or a service of the container.' ) ;
        }

        $this->links = $links ;
    }

    use CatalogueRuleTrait ,
        MediaAccountTrait ,
        MediaPeopleTrait ;

    /**
     * How the links are listed, unless the options say otherwise. Never all at once : each link is read with its object.
     */
    public const array DEFAULTS =
    [
        ControllerParam::SORT_DEFAULT => '-' . Schema::CREATED ,
        Pagination::LIMIT             => self::LIMIT ,
        Pagination::MAX_LIMIT         => self::MAX_LIMIT ,
        Pagination::MIN_LIMIT         => 1 ,
    ] ;

    /**
     * How many links a page holds by default.
     */
    public const int LIMIT = 25 ;

    /**
     * The option of the links : a {@see MediaShareLinks} instance, or its service in the container.
     */
    public const string LINKS = 'links' ;

    /**
     * The most links a page holds.
     */
    public const int MAX_LIMIT = 100 ;

    /**
     * The links.
     */
    protected MediaShareLinks $links ;

    /**
     * Reads the links of the library : `GET /medias/shares/links`, the ended and the paused ones too.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     The arguments of the route, unused.
     * @param array<string,mixed> $init     The options of the list.
     *
     * @return mixed The response, or the links without a response ; `403` for who does not administer the links, and for
     *               a service.
     *
     * @throws ArangoException
     * @throws BindException               If a bind variable is already bound to another value.
     * @throws CasbinException             When the capability cannot be checked.
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws ValidationException
     */
    public function list( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        return $this->administersLinks( $request )
             ? parent::list( $request , $response , $args , $init )
             : $this->fail( $request , $response , HttpStatusCode::FORBIDDEN , 'Only a user who administers the share links reads them all.' ) ;
    }

    /**
     * Serves the links read : neither the hash of a password, nor the salt of an address, leaves.
     *
     * @param Request|null        $request The current request.
     * @param array<mixed>        $init    The init array forwarded to the model (by reference).
     * @param mixed               $result  The links, as the model reads them (by reference).
     *
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws CasbinException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws ValidationException
     */
    protected function afterModelCall( ?Request $request , array &$init , mixed &$result ) :void
    {
        parent::afterModelCall( $request , $init , $result ) ;

        [ $account ] = $this->callerOf( $request ) ;

        $links  = array_values( array_filter( is_array( $result ) ? $result : [ $result ] , is_object( ... ) ) ) ;
        $result = $this->links->present( $links , $account , false , $this->granted( $request , MediaCapability::CLOSED_ADMIN ) ) ;
    }

    /**
     * Reads the links with the fields {@see MediaShareLinks} works on, whatever the model declares.
     *
     * @param Request|null        $request The current request.
     * @param array<string,mixed> $init    The init array forwarded to the model (by reference).
     *
     * @return void
     */
    protected function beforeModelCall( ?Request $request , array &$init ) :void
    {
        parent::beforeModelCall( $request , $init ) ;

        $init[ Arango::QUERY_FIELDS ] = MediaShareLinks::FIELDS ;
    }
}
