<?php

namespace oihana\api\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * What the application tells of the moment a message is written. Each one is optional, and holds on one line.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\enums
 */
class ContactContext
{
    use ConstantsTrait ;

    /**
     * The browser and its version.
     */
    public const string BROWSER = 'browser' ;

    /**
     * The commit the application was built from.
     */
    public const string COMMIT = 'commit' ;

    /**
     * The system and the size of the window.
     */
    public const string DEVICE = 'device' ;

    /**
     * The page the person was on : a path of the application, never the address of another site.
     */
    public const string PAGE = 'page' ;

    /**
     * The reference of an error the application showed.
     */
    public const string REFERENCE = 'reference' ;

    /**
     * The words the person was looking for.
     */
    public const string SEARCH = 'search' ;

    /**
     * The version of the application.
     */
    public const string VERSION = 'version' ;
}
