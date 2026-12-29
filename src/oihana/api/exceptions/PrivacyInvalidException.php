<?php

namespace oihana\api\exceptions ;

use oihana\exceptions\ValidationException ;

/**
 * Somebody chosen, to read their data, who is not there. An empty answer would tell that nothing is kept about them.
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
     * @param array<string, string> $errors What is wrong, by kind and key : `users.42`, or by kind alone : `users`.
     */
    public function __construct( public readonly array $errors )
    {
        parent::__construct( implode( ', ' , $errors ) ) ;
    }
}
