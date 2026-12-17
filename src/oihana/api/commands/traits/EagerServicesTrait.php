<?php

namespace oihana\api\commands\traits ;

use DI\Container;

use function oihana\api\init\eagerLoad;

/**
 * Resolves, in a console command, the services whose factories wire listeners on the models.
 *
 * The HTTP entry point resolves them at boot through {@see eagerLoad()} : the Casbin policy sync,
 * for instance, connects its listeners to the `afterDelete` signal of the users model only when its
 * factory runs. The console resolves nothing it is not asked for, so a command that deletes through
 * a model gets none of the cascades the API runs — the Casbin rows of a deleted user, among others,
 * stay behind. A command using this trait calls {@see loadEagers()} just before such a deletion.
 *
 * @example
 * ```php
 * // The definition of the command : the DI identifier of the list the HTTP entry point loads.
 * AuthUsersForceDeleteCommand::EAGERS => Definition::EAGERS ,
 *
 * // In the command, just before the deletion :
 * $this->loadEagers( $this->container ) ;
 * $this->usersModel->delete([ Arango::KEY => Schema::_KEY , Arango::VALUE => $key ]) ;
 * ```
 *
 * @package oihana\api\commands\traits
 * @author  Marc Alcaraz
 */
trait EagerServicesTrait
{
    /**
     * Initialization key of the services to resolve : the DI identifier of their list, or the list itself.
     */
    public const string EAGERS = 'eagers' ;

    /**
     * The services to resolve before a deletion : the DI identifier of their list, or the list itself.
     * Null or empty resolves nothing.
     *
     * @var array<int,string>|string|null
     */
    public array|string|null $eagers = null ;

    /**
     * Initializes the services to resolve from the $init array.
     *
     * @param array<string,mixed> $init The initialization array.
     *
     * @return static
     */
    protected function initializeEagers( array $init = [] ) :static
    {
        $eagers = $init[ self::EAGERS ] ?? null ;

        $this->eagers = is_array( $eagers ) || is_string( $eagers ) ? $eagers : null ;

        return $this ;
    }

    /**
     * Resolves the services, so that their listeners are wired before the next write.
     *
     * A service that cannot be resolved is logged and skipped by {@see eagerLoad()} : the deletion
     * goes on, as it does on the HTTP side.
     *
     * @param Container $container The DI container to resolve the services from.
     *
     * @return void
     */
    protected function loadEagers( Container $container ) :void
    {
        if( $this->eagers === null || $this->eagers === [] || $this->eagers === '' )
        {
            return ;
        }

        eagerLoad( $container , $this->eagers ) ;
    }
}
