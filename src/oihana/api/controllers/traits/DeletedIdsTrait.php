<?php

namespace oihana\api\controllers\traits;

use oihana\arango\enums\Arango;
use oihana\enums\Char;

use Psr\Http\Message\ServerRequestInterface as Request;

use function oihana\controllers\helpers\getQueryParam;
use function oihana\core\arrays\toArray;

/**
 * Reads the ids a `DELETE` removes, the way the generic delete of the documents
 * controllers reads them.
 *
 * The id of the route comes first ; without it, the `id` query parameter holds a
 * comma-separated list (`DELETE /roles?id=1,2`, mounted with
 * `RouteFlag::DELETE_MULTIPLE`). A guard run before `parent::delete()` must read
 * both, or the query string walks around it.
 *
 * @package oihana\api\controllers\traits
 * @author  Marc Alcaraz
 */
trait DeletedIdsTrait
{
    /**
     * The ids a `DELETE` removes : the id of the route, otherwise those of the `id`
     * query parameter — empty values dropped, each id once.
     *
     * @param Request|null         $request The PSR-7 request.
     * @param array<string, mixed> $args    The route arguments.
     *
     * @return array<int, mixed> The ids, empty when the request names none.
     */
    protected function deletedIds( ?Request $request , array $args ) :array
    {
        $id = $args[ Arango::ID ] ?? null ;

        if( !empty( $id ) )
        {
            return toArray( $id ) ;
        }

        $query = getQueryParam( $request , Arango::ID ) ;

        if( !is_string( $query ) || $query === '' )
        {
            return [] ;
        }

        return array_values( array_unique( array_filter( explode( Char::COMMA , $query ) ) ) ) ;
    }
}
