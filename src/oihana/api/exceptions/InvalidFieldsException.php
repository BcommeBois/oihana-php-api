<?php

namespace oihana\api\exceptions ;

use oihana\exceptions\ValidationException ;

/**
 * What is missing or wrong in what a request tells, field by field. A route answers `422`, with the fields.
 *
 * ```php
 * $exception->errors ; // [ 'text.fr' => 'text.fr is required' ]
 * ```
 *
 * @package oihana\api\exceptions
 * @author  Marc Alcaraz
 */
class InvalidFieldsException extends ValidationException
{
    /**
     * Creates the refusal.
     *
     * @param array<string, string> $errors What is wrong, by field. The field of a language is written `text.fr`.
     */
    public function __construct( public readonly array $errors )
    {
        parent::__construct( implode( ', ' , $errors ) ) ;
    }
}
