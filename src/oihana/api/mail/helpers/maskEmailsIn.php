<?php

namespace oihana\api\mail\helpers ;

use function oihana\masking\maskEmailPartially ;

/**
 * Hides every email address a text holds, but its first character and its domain ; the rest of the text does not change.
 *
 * Meant for the message of an error written in the log : a mail server that refuses a mail often repeats the address of
 * its recipient.
 *
 * @param string $text The text.
 *
 * @return string The text, its addresses partly hidden.
 *
 * @example
 * ```php
 * use function oihana\api\mail\helpers\maskEmailsIn ;
 *
 * maskEmailsIn( '550 <alice@example.com> : user unknown' ) ; // "550 <a•••@example.com> : user unknown"
 * ```
 *
 * @see maskEmailPartially()
 *
 * @package oihana\api\mail\helpers
 * @author  Marc Alcaraz (eKameleon)
 */
function maskEmailsIn( string $text ) :string
{
    return (string) preg_replace_callback
    (
        '/[^\s<>()\[\]"\',;:@]+@[^\s<>()\[\]"\',;:@]+/' ,
        static fn( array $found ) :string => maskEmailPartially( $found[ 0 ] ) ,
        $text
    ) ;
}
