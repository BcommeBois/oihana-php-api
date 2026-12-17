<?php

namespace oihana\api\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * The keys of the result a step of the change of e-mail answers.
 *
 * Every step of {@see \oihana\api\controllers\auth\traits\EmailChangeTrait}
 * — request, confirmation, cancellation — answers an array the calling
 * controller reads back : `[ OK => true , USER => object ]` when the step
 * went through, `[ OK => false , Output::STATUS , Output::REASON ,
 * Output::DETAILS ]` otherwise. The three keys of a failure are those of
 * an error response, so they stay on {@see \oihana\enums\Output}.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\enums
 */
class EmailChangeResult
{
    use ConstantsTrait ;

    /**
     * `true` when the step went through, `false` when it was refused.
     */
    public const string OK = 'ok' ;

    /**
     * The user document, read again once the step wrote it.
     */
    public const string USER = 'user' ;
}
