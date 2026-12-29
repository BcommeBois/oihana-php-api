<?php

namespace oihana\api\exceptions ;

use oihana\exceptions\ValidationException ;

/**
 * What a request tells of the person whose data are asked for, refused : nobody was chosen, or a field suits nothing.
 *
 * Somebody chosen who is not there is refused too : an empty answer would tell that nothing is kept about them.
 *
 * ```php
 * $exception->errors ; // [ 'users.42' => 'users.42 is unknown' ]
 * ```
 *
 * @package oihana\api\exceptions
 * @author  Marc Alcaraz
 */
class PrivacyInvalidException extends ValidationException
{
    /**
     * Creates the refusal.
     *
     * @param array<string, string> $errors What is wrong, by field : `email`, `users`, or `users.42` for one record. It never
     *                                      repeats the address or the name that was sent : the messages go to the log.
     */
    public function __construct( public readonly array $errors )
    {
        parent::__construct( implode( ', ' , $errors ) ) ;
    }
}
