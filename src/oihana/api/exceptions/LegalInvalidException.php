<?php

namespace oihana\api\exceptions ;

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
class LegalInvalidException extends InvalidFieldsException
{
}
