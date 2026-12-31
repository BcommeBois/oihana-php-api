<?php

namespace oihana\api\audience ;

/**
 * Somebody who asks to read what may be for some roles or some people only.
 *
 * Without a key and without a role — a service, or nobody —, they read only what is for everybody.
 *
 * ```php
 * new AudienceMember( '73005' , [ '2101' ] ) ; // a person, with the roles their account holds itself
 * new AudienceMember() ;                       // no account asks
 * ```
 *
 * @package oihana\api\audience
 * @author  Marc Alcaraz
 */
final readonly class AudienceMember
{
    /**
     * Creates the member.
     *
     * @param string|null  $key   The key of their account ; `null` when no account asks.
     * @param list<string> $roles The keys of the roles of their account.
     */
    public function __construct( public ?string $key = null , public array $roles = [] )
    {
    }
}
