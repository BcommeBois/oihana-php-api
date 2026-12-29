<?php

namespace oihana\api\controllers\auth\traits ;

use Throwable ;

use oihana\arango\auth\traits\models\UsersModelTrait ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;

use org\schema\constants\Schema ;

use xyz\oihana\schema\auth\Service ;
use xyz\oihana\schema\auth\User ;

use function oihana\api\helpers\auth\serviceOwnerStatus ;
use function oihana\arango\db\binds\aqlBind ;
use function oihana\arango\db\operators\in ;
use function oihana\core\strings\key ;

/**
 * Tells, beside each service, the state of the account that owns it.
 *
 * The calls of a service are refused while the account of its owner is disabled, and the service itself still says it is active :
 * whoever reads a list of services could not tell why one of them does not work.
 *
 * The accounts of a page are read in one go, and nothing but their state is.
 *
 * The class calls {@see UsersModelTrait::initializeUsersModel()}. Without that model, a service is shown as it is.
 *
 * @package oihana\api\controllers\auth\traits
 * @author  Marc Alcaraz
 */
trait ServiceOwnerStatusTrait
{
    use UsersModelTrait ;

    /**
     * The bind variable of the keys of the owners.
     */
    protected const string BIND_OWNERS = 'owners' ;

    /**
     * Writes {@see Service::$ownerStatus} on the services of an answer.
     *
     * A service without an owner has a null state. One whose owner was not read, or whose account cannot be read, is left as it
     * is : the answer never says a state it does not know, and is never refused for it.
     *
     * @param mixed $result A service, or a list of services. Anything else is left as it is.
     *
     * @return void
     */
    protected function showOwnerStatus( mixed $result ) :void
    {
        if( !$this->usersModel )
        {
            return ;
        }

        $services = array_filter
        (
            is_array( $result ) ? $result : [ $result ] ,
            static fn( mixed $service ) :bool => is_object( $service ) && array_key_exists( Schema::OWNER , get_object_vars( $service ) )
        ) ;

        $owners = array_values( array_unique( array_filter
        (
            array_map( static fn( object $service ) :mixed => $service->{ Schema::OWNER } , $services ) ,
            static fn( mixed $owner ) :bool => is_string( $owner ) && $owner !== ''
        ))) ;

        try
        {
            $states = $owners === [] ? [] : $this->ownerStates( $owners ) ;
        }
        catch( Throwable $exception )
        {
            $this->logger?->warning( 'The state of the owners of the services cannot be read : ' . $exception->getMessage() ) ;
            return ;
        }

        foreach( $services as $service )
        {
            $owner = $service->{ Schema::OWNER } ;

            if( $owner === null || $owner === '' )
            {
                $service->{ Service::OWNER_STATUS } = null ;
            }
            else if( is_string( $owner ) )
            {
                $service->{ Service::OWNER_STATUS } = serviceOwnerStatus( $states[ $owner ] ?? null ) ;
            }
        }
    }

    /**
     * Reads the accounts that own the services of an answer.
     *
     * @param non-empty-list<string> $owners The keys of the accounts.
     *
     * @return array<array-key, object> The accounts that exist, by their key, with their state alone.
     *
     * @throws Throwable When they cannot be read.
     */
    private function ownerStates( array $owners ) :array
    {
        $binds    = [] ;
        $accounts = $this->usersModel?->list
        ([
            Arango::CONDITIONS   => [ in( key( Schema::_KEY , AQL::DOC ) , aqlBind( $owners , $binds , self::BIND_OWNERS ) ) ] ,
            Arango::BINDS        => $binds ,
            Arango::LIMIT        => count( $owners ) ,
            Arango::QUERY_FIELDS =>
            [
                Schema::_KEY => Filter::DEFAULT ,
                User::STATUS => Filter::DEFAULT ,
            ] ,
        ]) ?? [] ;

        $states = [] ;

        foreach( $accounts as $account )
        {
            $key = is_object( $account ) ? ( $account->{ Schema::_KEY } ?? null ) : null ;

            if( is_string( $key ) )
            {
                $states[ $key ] = $account ;
            }
        }

        return $states ;
    }
}
