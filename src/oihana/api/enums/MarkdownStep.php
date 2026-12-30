<?php

namespace oihana\api\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * What a part of a text in Markdown holds, as {@see \oihana\api\helpers\markdown\getMarkdownSteps()} cuts it at its headings.
 *
 * @package oihana\api\enums
 * @author  Marc Alcaraz
 */
class MarkdownStep
{
    use ConstantsTrait ;

    /**
     * Its heading, as a plain text ; `null` before the first one.
     */
    public const string HEADING = 'heading' ;

    /**
     * What it says, as a plain text.
     */
    public const string TEXT = 'text' ;
}
