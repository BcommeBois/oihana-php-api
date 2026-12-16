<?php

namespace oihana\api\medias\controllers ;

use InvalidArgumentException ;
use ReflectionException ;

use DI\Container ;
use DI\DependencyException ;
use DI\NotFoundException ;

use oihana\api\medias\Catalogues ;
use oihana\api\medias\enums\MediaProp ;
use oihana\arango\controllers\DocumentsController ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Arango ;
use oihana\exceptions\BindException ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;
use Psr\Http\Message\ServerRequestInterface as Request ;

use function oihana\api\medias\helpers\mediaCatalogueCapability ;
use function oihana\arango\db\binds\aqlBind ;
use function oihana\arango\db\operators\in ;
use function oihana\core\strings\key ;

/**
 * The controller of the media library.
 *
 * Every query it sends to its model — a list, a count, the reading of one media — keeps only the media of the
 * catalogues the caller may read :
 *
 * ```aql
 * FILTER doc.catalogue IN @mediasCatalogues
 * ```
 *
 * A catalogue is read with the capability {@see mediaCatalogueCapability()} on the object of the controller
 * (`ControllerParam::CAPABILITIES`), so the rule rests on the permissions the API already has. It is closed by
 * default, and it never opens without a decision :
 *
 * - a caller with no capability, or a request without an authenticated user, reads nothing — an empty list ;
 * - a media of a catalogue the caller cannot read answers exactly as a media that does not exist — the common
 *   `get` of a documents controller —, so its existence is not given away ;
 * - a media whose catalogue is no longer declared is read by nobody ;
 * - a filter of the client on the catalogue only narrows the list : it is added to the rule, never put in its place.
 *
 * ```php
 * new MediasController
 * (
 *     $container ,
 *     [
 *         Arango::MODEL                 => 'medias' ,
 *         MediasController::CATALOGUES  => Catalogues::class ,
 *         ControllerParam::CAPABILITIES => [ Capability::OBJECT => '/medias' ] ,
 *     ]
 * ) ;
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\controllers
 */
class MediasController extends DocumentsController
{
    /**
     * Creates the controller.
     *
     * @param Container           $container The DI container.
     * @param array<string,mixed> $init      The options of a documents controller, and {@see self::CATALOGUES}.
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws InvalidArgumentException If the register of the catalogues is missing.
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function __construct( Container $container , array $init = [] )
    {
        parent::__construct( $container , $init ) ;

        $catalogues = $init[ self::CATALOGUES ] ?? null ;

        if ( is_string( $catalogues ) && $container->has( $catalogues ) )
        {
            $catalogues = $container->get( $catalogues ) ;
        }

        if ( !$catalogues instanceof Catalogues )
        {
            throw new InvalidArgumentException( 'The media controller needs the register of the catalogues, as an instance or a service of the container.' ) ;
        }

        $this->catalogues = $catalogues ;
    }

    /**
     * The name of the bind variable that holds the catalogues the caller may read.
     */
    public const string BIND = 'mediasCatalogues' ;

    /**
     * The option of the register of the catalogues : a {@see Catalogues} instance, or its service in the container.
     */
    public const string CATALOGUES = 'catalogues' ;

    /**
     * The register of the catalogues.
     */
    protected Catalogues $catalogues ;

    /**
     * Returns the keys of the catalogues the caller of a request may read.
     *
     * @param Request|null $request The current request.
     *
     * @return list<string> Empty without a request, an authenticated user or a capability enforcer.
     */
    public function readableCatalogues( ?Request $request ) :array
    {
        $authorizer = $this->buildAuthorizer( $request ) ;

        if ( $authorizer === null )
        {
            return [] ;
        }

        return array_values
        (
            array_filter
            (
                $this->catalogues->keys() ,
                fn( string $key ) :bool => $authorizer( mediaCatalogueCapability( $key ) ) === true
            )
        ) ;
    }

    /**
     * Adds the rule of the catalogues to every query of the model, after the authorizer of the projection.
     *
     * @param Request|null        $request The current request.
     * @param array<string,mixed> $init    The init array forwarded to the model (by reference).
     *
     * @return void
     *
     * @throws BindException If the bind variable of the rule is already bound to another value.
     */
    protected function beforeModelCall( ?Request $request , array &$init ) : void
    {
        parent::beforeModelCall( $request , $init ) ;

        $binds      = $init[ Arango::BINDS      ] ?? [] ;
        $conditions = $init[ Arango::CONDITIONS ] ?? [] ;

        $binds      = is_array( $binds ) ? $binds : [] ;
        $conditions = is_array( $conditions ) ? $conditions : [ $conditions ] ;

        if ( array_key_exists( self::BIND , $binds ) )
        {
            return ;
        }

        $conditions[] = in
        (
            key( MediaProp::CATALOGUE , AQL::DOC ) ,
            aqlBind( $this->readableCatalogues( $request ) , $binds , self::BIND )
        ) ;

        $init[ Arango::BINDS      ] = $binds ;
        $init[ Arango::CONDITIONS ] = $conditions ;
    }
}
