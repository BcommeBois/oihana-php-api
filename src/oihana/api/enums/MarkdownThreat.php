<?php

namespace oihana\api\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * What a text in Markdown must not hold ({@see \oihana\api\helpers\markdown\getMarkdownThreats()}).
 *
 * @package oihana\api\enums
 * @author  Marc Alcaraz
 */
class MarkdownThreat
{
    use ConstantsTrait ;

    /**
     * HTML : a tag, a comment, a declaration.
     */
    public const string HTML = 'html' ;

    /**
     * An image : it is loaded from elsewhere, and tells its server who reads the text.
     */
    public const string IMAGE = 'image' ;

    /**
     * A link to an address that is not taken, such as `javascript:` or `http:`.
     */
    public const string LINK = 'link' ;
}
