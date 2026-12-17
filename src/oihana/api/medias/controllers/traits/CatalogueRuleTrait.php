<?php

namespace oihana\api\medias\controllers\traits ;

use InvalidArgumentException ;

use Casbin\Exceptions\CasbinException ;

use DI\Container ;
use DI\DependencyException ;
use DI\NotFoundException ;

use oihana\api\medias\Catalogues ;
use oihana\api\medias\enums\MediaProp ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Arango ;
use oihana\auth\enums\CapabilityAction ;
use oihana\enums\http\HttpStatusCode ;
use oihana\enums\http\RequestAttribute ;
use oihana\exceptions\BindException ;

use Psr\Http\Message\ServerRequestInterface as Request ;

use function oihana\api\medias\helpers\mediaCatalogueCapability ;
use function oihana\api\medias\helpers\mediaManageCapability ;
use function oihana\api\medias\helpers\mediaTrashCondition ;
use function oihana\arango\db\binds\aqlBind ;
use function oihana\arango\db\operators\in ;
use function oihana\core\strings\key ;

/**
 * The rule of the catalogues, shared by the controllers of the media library : a caller reads only what belongs to the
 * catalogues whose capability {@see mediaCatalogueCapability()} he holds, on the object of the controller.
 *
 * ```aql
 * FILTER doc.catalogue IN @<bind>
 * ```
 *
 * The class that uses it builds an authorizer (`buildAuthorizer()`) and holds a capability enforcer
 * (`$capabilityEnforcer`, `$capabilityObject`), as every controller with capabilities does ; {@see readManaged()}
 * asks it to be a documents controller too : a model (`$model`), and `beforeModelCall()` that adds the rule.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\controllers\traits
 */
trait CatalogueRuleTrait
{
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
     * Adds the rule of the catalogues to the init array of a query, once : nothing is added when its bind variable is
     * already there.
     *
     * @param Request|null        $request The current request.
     * @param array<string,mixed> $init    The init array forwarded to the model (by reference).
     * @param string              $bind    The name of the bind variable that holds the catalogues.
     *
     * @return bool True when the rule was added, false when it was already there.
     *
     * @throws BindException If the bind variable is already bound to another value.
     */
    protected function addCatalogueRule( ?Request $request , array &$init , string $bind ) :bool
    {
        $binds      = $init[ Arango::BINDS      ] ?? [] ;
        $conditions = $init[ Arango::CONDITIONS ] ?? [] ;

        $binds      = is_array( $binds ) ? $binds : [] ;
        $conditions = is_array( $conditions ) ? $conditions : [ $conditions ] ;

        if ( array_key_exists( $bind , $binds ) )
        {
            return false ;
        }

        $conditions[] = in
        (
            key( MediaProp::CATALOGUE , AQL::DOC ) ,
            aqlBind( $this->readableCatalogues( $request ) , $binds , $bind )
        ) ;

        $init[ Arango::BINDS      ] = $binds ;
        $init[ Arango::CONDITIONS ] = $conditions ;

        return true ;
    }

    /**
     * Adds the rule of a query of the records of the media, once : the rule of the catalogues
     * ({@see addCatalogueRule()}), and the media of the trash kept out — unless the query asks for the trash.
     *
     * ```aql
     * FILTER doc.catalogue IN @<bind> && doc.trashed == null
     * ```
     *
     * @param Request|null        $request The current request.
     * @param array<string,mixed> $init    The init array forwarded to the model (by reference).
     * @param string              $bind    The name of the bind variable that holds the catalogues.
     *
     * @return void
     *
     * @throws BindException If the bind variable is already bound to another value.
     */
    protected function addMediaRule( ?Request $request , array &$init , string $bind ) :void
    {
        if ( !$this->addCatalogueRule( $request , $init , $bind ) )
        {
            return ;
        }

        $conditions = $init[ Arango::CONDITIONS ] ?? [] ;
        $conditions = is_array( $conditions ) ? $conditions : [ $conditions ] ;

        if ( !in_array( mediaTrashCondition( true ) , $conditions , true ) )
        {
            $conditions[] = mediaTrashCondition() ;
        }

        $init[ Arango::CONDITIONS ] = $conditions ;
    }

    /**
     * Whether the caller of a request holds a capability, on the object of the controller.
     *
     * @param Request|null $request    The request.
     * @param string       $capability The capability, without its prefix.
     * @param string       $prefix     The prefix of the action, one of {@see CapabilityAction}.
     *
     * @return bool False without a request, an authenticated user or a capability enforcer.
     *
     * @throws CasbinException When the capability cannot be checked.
     */
    protected function granted( ?Request $request , string $capability , string $prefix = CapabilityAction::PARAM ) :bool
    {
        $userId = $request?->getAttribute( RequestAttribute::USER_ID ) ;

        if ( $this->capabilityEnforcer === null || !is_string( $userId ) || $userId === '' )
        {
            return false ;
        }

        return $this->capabilityEnforcer->has( $userId , $this->capabilityObject , $capability , $prefix ) ;
    }

    /**
     * Sets the register of the catalogues from the options of the controller.
     *
     * @param Container           $container The DI container.
     * @param array<string,mixed> $init      The options of the controller.
     * @param string              $option    The option that holds the register : an instance, or its service.
     *
     * @return void
     *
     * @throws DependencyException
     * @throws InvalidArgumentException If the register of the catalogues is missing.
     * @throws NotFoundException
     */
    protected function initializeCatalogues( Container $container , array $init , string $option ) :void
    {
        $catalogues = $init[ $option ] ?? null ;

        if ( is_string( $catalogues ) && $container->has( $catalogues ) )
        {
            $catalogues = $container->get( $catalogues ) ;
        }

        if ( !$catalogues instanceof Catalogues )
        {
            throw new InvalidArgumentException( sprintf( 'The controller %s needs the register of the catalogues, as an instance or a service of the container.' , static::class ) ) ;
        }

        $this->catalogues = $catalogues ;
    }

    /**
     * Returns the key a route names.
     *
     * @param array<string,mixed> $args The arguments of the route : `id`, the key.
     *
     * @return string
     */
    protected function keyOf( array $args ) :string
    {
        $key = $args[ Arango::ID ] ?? null ;

        return is_string( $key ) || is_int( $key ) ? (string) $key : '' ;
    }

    /**
     * Returns the document a caller asks to manage — read under the rule of the catalogues — when the caller holds the
     * capability {@see mediaManageCapability()} of its catalogue.
     *
     * ```php
     * $media = $this->readManaged( $request , [ Arango::KEY => Schema::_KEY , Arango::VALUE => $key ] , $denial ) ;
     * ```
     *
     * @param Request|null        $request The request.
     * @param array<string,mixed> $init    The options of the reading, given to `beforeModelCall()` then to the model.
     * @param int|null            $denial  Set to `403` when the document exists but the capability is missing.
     *
     * @return object|null The document ; null when it is not found — or of a catalogue the caller cannot read —, or
     *                     not managed.
     *
     * @throws BindException   If the bind variable of the rule is already bound to another value.
     * @throws CasbinException When the capability cannot be checked.
     */
    protected function readManaged( ?Request $request , array $init , ?int &$denial = null ) :?object
    {
        $denial = null ;

        $this->beforeModelCall( $request , $init ) ;

        $document  = $this->model->get( $init ) ;
        $catalogue = is_object( $document ) ? ( $document->{ MediaProp::CATALOGUE } ?? null ) : null ;

        if ( !is_object( $document ) || !is_string( $catalogue ) )
        {
            return null ;
        }

        if ( !$this->granted( $request , mediaManageCapability( $catalogue ) ) )
        {
            $denial = HttpStatusCode::FORBIDDEN ;
            return null ;
        }

        return $document ;
    }
}
