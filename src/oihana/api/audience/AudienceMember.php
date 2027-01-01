<?php

namespace oihana\api\audience ;

use oihana\api\enums\AudienceField ;

/**
 * Somebody who asks to read what may be for some roles or some people only.
 *
 * Without a key and without a role — a service, or nobody —, they read only what is for everybody.
 *
 * ```php
 * new AudienceMember( '73005' , [ '2101' ] ) ;              // a person, with the roles their account holds itself
 * new AudienceMember( '73005' , [ '2101' ] , [ '4101' ] ) ; // the same, with the profiles their account is of
 * new AudienceMember() ;                                    // no account asks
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
     * @param string|null  $key      The key of their account ; `null` when no account asks.
     * @param list<string> $roles    The keys of the roles of their account.
     * @param list<string> $profiles The keys of the profiles their account is of : {@see \oihana\api\helpers\audience\audienceProfiles()}.
     */
    public function __construct( public ?string $key = null , public array $roles = [] , public array $profiles = [] )
    {
    }

    /**
     * Whether a thing names them, one of their roles or one of their profiles. What is for everybody names nobody : see
     * {@see AudienceRegister::isRestricted()}.
     *
     * @param object $thing The thing as it is stored, with the keys of its readers.
     *
     * @return bool
     */
    public function isNamedBy( object $thing ) :bool
    {
        return array_intersect( (array) ( $thing->{ AudienceField::ROLES } ?? [] ) , $this->roles ) !== []
            || array_intersect( (array) ( $thing->{ AudienceField::PROFILES } ?? [] ) , $this->profiles ) !== []
            || ( $this->key !== null && in_array( $this->key , (array) ( $thing->{ AudienceField::USERS } ?? [] ) , true ) ) ;
    }
}
