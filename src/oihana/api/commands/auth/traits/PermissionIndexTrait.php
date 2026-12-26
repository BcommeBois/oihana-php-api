<?php

namespace oihana\api\commands\auth\traits ;

use Throwable ;

use oihana\arango\auth\traits\models\PermissionsModelTrait ;
use oihana\arango\enums\Arango ;

/**
 * Tells which permission guards a route, read from the `permissions` collection.
 *
 * A route is authorised by its path and its method, never by the subject of the permission : two permissions that carry
 * the same path and the same method give the same right. The commands that walk the routes read this index to name the
 * permission of a route, or to know that it has one already.
 *
 * @package oihana\api\commands\auth\traits
 * @author  Marc Alcaraz
 */
trait PermissionIndexTrait
{
    use PermissionsModelTrait ;

    /**
     * Builds a `"METHOD path" => subject` lookup from the `permissions`
     * collection. Walks the collection in pages so the index works even
     * on large seeds. Silent fallback to an empty index if the model is
     * not wired (e.g. running outside the API container).
     *
     * @param string|null $effect Keeps only the permissions of this effect ({@see \oihana\auth\enums\PermissionEffect}), `null` for all of them.
     *
     * @return array<string, string>
     *
     * @throws Throwable When the permissions cannot be read.
     */
    protected function buildPermissionIndex( ?string $effect = null ) :array
    {
        if( !$this->permissionsModel )
        {
            return [] ;
        }

        $index = [] ;
        $skip  = 0 ;
        $limit = 500 ;

        while( true )
        {
            $page = $this->permissionsModel->list
            ([
                Arango::OFFSET => $skip ,
                Arango::LIMIT  => $limit ,
            ]) ;

            if( !is_array( $page ) || $page === [] )
            {
                break ;
            }

            foreach( $page as $perm )
            {
                $object  = is_object( $perm ) ? ( $perm->object  ?? null ) : null ;
                $action  = is_object( $perm ) ? ( $perm->action  ?? null ) : null ;
                $subject = is_object( $perm ) ? ( $perm->subject ?? null ) : null ;

                if( $effect !== null && ( $perm->effect ?? null ) !== $effect )
                {
                    continue ;
                }

                if( is_string( $object ) && is_string( $action ) && is_string( $subject ) )
                {
                    $index[ $this->permissionIndexKey( $action , $object ) ] = $subject ;
                }
            }

            if( count( $page ) < $limit )
            {
                break ;
            }

            $skip += $limit ;
        }

        return $index ;
    }

    /**
     * Writes the key of a route in the index : its method, then its path.
     *
     * @param string $method The HTTP method, in any case.
     * @param string $path   The path, with the `:name` convention of the seeded permissions.
     *
     * @return string
     */
    protected function permissionIndexKey( string $method , string $path ) :string
    {
        return strtoupper( $method ) . ' ' . $path ;
    }
}
