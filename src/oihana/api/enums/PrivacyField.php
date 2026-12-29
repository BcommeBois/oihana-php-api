<?php

namespace oihana\api\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * The names of what is told about the data of a person : by {@see \oihana\api\privacy\PrivacyReader}, then by the routes.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\enums
 */
class PrivacyField
{
    use ConstantsTrait ;

    /**
     * What is never read here, in words, by language : the backups, another software.
     */
    public const string EXCLUDED = 'excluded' ;

    /**
     * The first date of what a place holds about the person.
     */
    public const string FROM = 'from' ;

    /**
     * Whether an export gives the rows of a place. When it does not, only their number and their dates are told.
     */
    public const string LISTED = 'listed' ;

    /**
     * Whether a search found more than it gives.
     */
    public const string MORE = 'more' ;

    /**
     * The short name of a place.
     */
    public const string NAME = 'name' ;

    /**
     * The places that may hold something about the person.
     */
    public const string PLACES = 'places' ;

    /**
     * How long a place keeps its rows, in words, by language.
     */
    public const string RETENTION = 'retention' ;

    /**
     * How many rows of a place hold a free text somebody has to read : it may speak of other people.
     */
    public const string REVIEW = 'review' ;

    /**
     * The keys of the rows that hold a free text to read.
     */
    public const string REVIEW_KEYS = 'reviewKeys' ;

    /**
     * What was found.
     */
    public const string ROWS = 'rows' ;

    /**
     * The title of a place, by language.
     */
    public const string TITLE = 'title' ;

    /**
     * The last date of what a place holds about the person.
     */
    public const string TO = 'to' ;

    /**
     * How many rows a place holds about the person, those an export leaves out included.
     */
    public const string TOTAL = 'total' ;
}
