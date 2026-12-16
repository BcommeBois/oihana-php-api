<?php

declare( strict_types = 1 );

namespace oihana\api\helpers\payload ;

use org\schema\constants\Schema ;

/**
 * Reads the lookup pair carried by a **reference to a thing** in a request body.
 *
 * The payload convention is the bare key : a caller designates a record by its key
 * alone (`"customer": "127805669"`), never by a copy of it — the server re-reads
 * the record and freezes what it needs from it. The richer array form
 * (`{"id": "105997"}`) stays accepted for the cases where the caller only knows
 * the business identifier rather than the storage key.
 *
 * The returned pair is what a lookup keys on : the attribute to match, and the
 * value to match it against. A reference carrying neither answers a null value,
 * which the caller turns into whatever refusal fits its surface.
 *
 * ⚠️ Only the **reference** is read here, never its content. A frozen copy is
 * built server-side from the re-read record — see `oihana\core\objects\freeze()`
 * — and a frozen sub-object only survives a round trip through the properties its
 * target class declares. References therefore travel in the properties inherited
 * from `Thing` (`_key`, `id`, `identifier`, `additionalType`, `url`, `image`).
 *
 * @param mixed $reference A bare `_key` (string or int), or an array holding `_key` or `id`.
 *
 * @return array{0:string,1:string|null} The attribute to match on, and the value (null when absent).
 *
 * @example
 * ```php
 * use function oihana\api\helpers\payload\referenceKey;
 *
 * referenceKey( '127805669' ) ;          // [ '_key' , '127805669' ]
 * referenceKey( [ 'id' => '105997' ] ) ; // [ 'id'   , '105997'   ]
 * referenceKey( null ) ;                 // [ '_key' , null       ]
 * ```
 *
 * @package oihana\api\helpers\payload
 * @author  Marc Alcaraz
 */
function referenceKey( mixed $reference ) :array
{
    if ( is_string( $reference ) || is_int( $reference ) )
    {
        return [ Schema::_KEY , (string) $reference ] ;
    }

    if ( is_array( $reference ) )
    {
        foreach ( [ Schema::_KEY , Schema::ID ] as $attribute )
        {
            $value = $reference[ $attribute ] ?? null ;

            if ( is_string( $value ) || is_int( $value ) )
            {
                return [ $attribute , (string) $value ] ;
            }
        }
    }

    return [ Schema::_KEY , null ] ;
}
