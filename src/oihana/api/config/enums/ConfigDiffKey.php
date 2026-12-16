<?php

namespace oihana\api\config\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * Keys of the structural diff produced by {@see \oihana\api\config\ConfigDiff::compare()}.
 *
 * @package oihana\api\config\enums
 * @author  Marc Alcaraz
 */
class ConfigDiffKey
{
    use ConstantsTrait ;

    /**
     * Key paths present in the reference but absent from the candidate.
     */
    public const string MISSING = 'missing' ;

    /**
     * Key paths present in the candidate but absent from the reference.
     */
    public const string EXTRA = 'extra' ;
}
