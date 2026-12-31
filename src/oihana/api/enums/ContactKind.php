<?php

namespace oihana\api\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * What a message to the administrators is about. The list is closed : a request that names another kind is refused.
 *
 * Each kind has the subject of its mail, and may have its own recipients : see {@see \oihana\api\contact\ContactMailer}.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\enums
 */
class ContactKind
{
    use ConstantsTrait ;

    /**
     * A page or an action is closed to the person, who asks for it.
     */
    public const string ACCESS = 'access' ;

    /**
     * Something the application shows is wrong : a telephone, an address.
     */
    public const string DATA = 'data' ;

    /**
     * Something does not work.
     */
    public const string PROBLEM = 'problem' ;

    /**
     * The person asks how to do something.
     */
    public const string QUESTION = 'question' ;
}
