<?php

namespace oihana\api\exceptions ;

use oihana\exceptions\ValidationException ;

/**
 * What is missing or wrong in a version of a text people read or accept, when it is published or cancelled, or in the answer of a
 * person to it. A route answers `422`, with the fields.
 *
 * ```php
 * $exception->errors ; // [ 'headline.fr' => 'headline.fr is required' ]
 * ```
 *
 * @package oihana\api\exceptions
 * @author  Marc Alcaraz
 */
class LegalInvalidException extends ValidationException
{
    /**
     * Creates the refusal.
     *
     * @param array<string, string> $errors What is wrong, by field. The field of a language is written `headline.fr`.
     */
    public function __construct( public readonly array $errors )
    {
        parent::__construct( implode( ', ' , $errors ) ) ;
    }
}
