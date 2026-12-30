<?php

namespace oihana\api\exceptions ;

use oihana\api\enums\ApiReason ;

/**
 * A write on a help guide that its state does not allow : its draft changed, it is not online, its name is taken. A route answers
 * `409`, with the reason.
 *
 * ```php
 * try
 * {
 *     $register->publish( 'from-basket-to-quote' , $modified , $userKey ) ;
 * }
 * catch( HelpRefusedException $exception )
 * {
 *     $exception->reason ; // 'help_draft_changed'
 * }
 * ```
 *
 * @package oihana\api\exceptions
 * @author  Marc Alcaraz
 */
class HelpRefusedException extends RefusedException
{
    /**
     * Creates the refusal.
     *
     * @param string $reason Why : one of the `HELP_…` constants of {@see ApiReason}.
     */
    public function __construct( string $reason )
    {
        parent::__construct( $reason , self::DETAILS[ $reason ] ?? null ) ;
    }

    /**
     * The sentence of each reason.
     */
    private const array DETAILS =
    [
        ApiReason::HELP_DRAFT_CHANGED    => 'The draft changed since it was read' ,
        ApiReason::HELP_DRAFT_MISSING    => 'The guide has nothing to publish' ,
        ApiReason::HELP_GUIDE_EXISTS     => 'A guide already has this name' ,
        ApiReason::HELP_GUIDE_NOT_ONLINE => 'The guide is not online' ,
        ApiReason::HELP_ORDER_MISMATCH   => 'The guides are not exactly those of the subject' ,
    ] ;
}
