<?php

namespace oihana\api\medias\helpers ;

use oihana\api\medias\Catalogues ;
use oihana\api\medias\enums\MediaPropertyIssue ;

/**
 * Returns what goes wrong with a property of media, from the catalogues it names : a list of
 * {@see MediaPropertyIssue}, empty when all is well.
 *
 * - {@see MediaPropertyIssue::UNKNOWN_CATALOGUE} : one of its catalogues is not declared, or cannot be read ;
 * - {@see MediaPropertyIssue::ARCHIVED_CATALOGUES} : the catalogues it names that are declared are all archived — no
 *   file can be sent through it any longer.
 *
 * ```php
 * mediaPropertyIssues( [ 'datasheets' ] , $catalogues ) ;            // [] : the catalogue is active
 * mediaPropertyIssues( [ 'drafts' ] , $catalogues ) ;                // [ 'archivedCatalogues' ]
 * mediaPropertyIssues( [ 'drafts' , 'invoices' ] , $catalogues ) ;   // [ 'archivedCatalogues' , 'unknownCatalogue' ]
 * ```
 *
 * @param array<mixed> $keys       The keys of the catalogues the property names.
 * @param Catalogues   $catalogues The register of the catalogues.
 *
 * @return list<string>
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaPropertyIssues( array $keys , Catalogues $catalogues ) :array
{
    $known   = [] ;
    $unknown = false ;

    foreach ( $keys as $key )
    {
        if ( is_string( $key ) && $catalogues->has( $key ) )
        {
            $known[] = $key ;
            continue ;
        }

        $unknown = true ;
    }

    $issues = [] ;

    if ( $known !== [] && !array_any( $known , $catalogues->isActive( ... ) ) )
    {
        $issues[] = MediaPropertyIssue::ARCHIVED_CATALOGUES ;
    }

    if ( $unknown )
    {
        $issues[] = MediaPropertyIssue::UNKNOWN_CATALOGUE ;
    }

    return $issues ;
}
