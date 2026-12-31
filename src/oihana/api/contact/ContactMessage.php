<?php

namespace oihana\api\contact ;

/**
 * A message to the administrators, once {@see ContactInput} checked it.
 *
 * It does not tell who writes : the account does, never the request.
 *
 * @package oihana\api\contact
 * @author  Marc Alcaraz
 */
final readonly class ContactMessage
{
    /**
     * Creates the message.
     *
     * @param string                $kind    What it is about : one of {@see \oihana\api\enums\ContactKind}.
     * @param string                $message What the person writes, its line breaks kept.
     * @param array<string, string> $context What the application tells, by the names of {@see \oihana\api\enums\ContactContext} :
     *                                       those that say something alone.
     * @param string|null           $lang    The language the person reads the application in, when it is told.
     */
    public function __construct
    (
        public string  $kind ,
        public string  $message ,
        public array   $context = [] ,
        public ?string $lang    = null
    )
    {
    }
}
