<?php

namespace oihana\api\exceptions ;

use oihana\api\enums\ApiReason ;

use oihana\exceptions\http\Error409 ;

/**
 * A write on a text people read or accept, or an answer to it, that its state does not allow : the text was published, it is
 * retired, its draft changed, another version is in force. A route answers `409`, with the reason.
 *
 * ```php
 * try
 * {
 *     $register->publish( 'personal-data' , $modified , $userKey ) ;
 * }
 * catch( LegalRefusedException $exception )
 * {
 *     $exception->reason ; // 'legal_draft_changed'
 * }
 * ```
 *
 * @package oihana\api\exceptions
 * @author  Marc Alcaraz
 */
class LegalRefusedException extends Error409
{
    /**
     * Creates the refusal.
     *
     * @param string $reason Why : one of the `LEGAL_…` constants of {@see ApiReason}.
     */
    public function __construct( public readonly string $reason )
    {
        parent::__construct( self::DETAILS[ $reason ] ?? self::DEFAULT_MESSAGE ) ;
    }

    /**
     * The sentence of each reason.
     */
    private const array DETAILS =
    [
        ApiReason::LEGAL_DOCUMENT_EXISTS         => 'A text already has this name' ,
        ApiReason::LEGAL_DOCUMENT_PUBLISHED      => 'The text was published : it stays, and what it asks no longer changes' ,
        ApiReason::LEGAL_DOCUMENT_RETIRED        => 'The text is retired' ,
        ApiReason::LEGAL_DRAFT_CHANGED           => 'The draft changed since it was read' ,
        ApiReason::LEGAL_DRAFT_MISSING           => 'The text has no draft' ,
        ApiReason::LEGAL_VERSION_NOT_CANCELLABLE => 'Only the version in force and the one to come are cancelled' ,
        ApiReason::LEGAL_VERSION_NOT_CURRENT     => 'This version is no longer the one in force' ,
        ApiReason::LEGAL_VERSION_UPCOMING        => 'A version already waits for the date it comes into force' ,
    ] ;
}
