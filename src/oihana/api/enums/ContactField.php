<?php

namespace oihana\api\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * The fields of a message to the administrators, as a request tells them.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\enums
 */
class ContactField
{
    use ConstantsTrait ;

    /**
     * Where the person was, and with what : see {@see ContactContext}.
     */
    public const string CONTEXT = 'context' ;

    /**
     * The image joined, in a `multipart/form-data` form.
     */
    public const string FILE = 'file' ;

    /**
     * What the message is about : one of {@see ContactKind}.
     */
    public const string KIND = 'kind' ;

    /**
     * The language the person reads the application in.
     */
    public const string LANG = 'lang' ;

    /**
     * What the person writes.
     */
    public const string MESSAGE = 'message' ;
}
