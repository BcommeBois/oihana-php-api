<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * What goes wrong with a property of media, though it can be read : the values of its `issues`, worked out when it is
 * read, from the catalogues it names ({@see \oihana\api\medias\helpers\mediaPropertyIssues()}) and from its type of resource
 * ({@see \oihana\api\medias\helpers\mediaPropertyTypeIssues()}). Nothing is stored, and nothing turns the property off : an issue
 * informs, the administrator decides.
 *
 * ```json
 * { "_key" : "products.datasheet" , "catalogues" : [ "datasheets" ] , "issues" : [ "archivedCatalogues" ] }
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaPropertyIssue
{
    use ConstantsTrait ;

    /**
     * Every catalogue it names is archived : no file can be sent through it any longer.
     */
    public const string ARCHIVED_CATALOGUES = 'archivedCatalogues' ;

    /**
     * Its type of resource shows one media and it holds a list, or the other way round.
     */
    public const string SHAPE = 'shape' ;

    /**
     * A catalogue it names is not declared, or cannot be read.
     */
    public const string UNKNOWN_CATALOGUE = 'unknownCatalogue' ;

    /**
     * Its type of resource is no longer declared.
     */
    public const string UNKNOWN_RESOURCE = 'unknownResource' ;
}
