<?php

namespace oihana\api\privacy ;

/**
 * Who the data are about : the records somebody chose, and an email address.
 *
 * ```php
 * new PrivacySubject( [ 'users' => [ '42' ] , 'people' => [ '901' ] ] , 'nadia@example.com' ) ;
 * ```
 *
 * @package oihana\api\privacy
 * @author  Marc Alcaraz
 */
final readonly class PrivacySubject
{
    /**
     * Creates the subject.
     *
     * @param array<string, list<string>> $keys  The keys of the records, by kind. An empty kind is dropped, a key told twice
     *                                           counts once.
     * @param string|null                 $email The email address, to find what holds nothing else : an invitation, a personal
     *                                           link.
     */
    public function __construct( array $keys = [] , ?string $email = null )
    {
        $unique = static fn( array $list ) :array => array_values( array_unique( $list ) ) ;

        $this->keys  = array_filter( array_map( $unique , $keys ) ) ;
        $this->email = self::normalize( $email ) ;
    }

    /**
     * The email address, in lower case ; `null` without one.
     */
    public ?string $email ;

    /**
     * The keys of the records, by kind.
     *
     * @var array<string, list<string>>
     */
    public array $keys ;

    /**
     * Tells whether nothing was chosen : there is nobody to look for.
     *
     * @return bool
     */
    public function isEmpty() :bool
    {
        return $this->keys === [] && $this->email === null ;
    }

    /**
     * Writes an email address the way it is compared.
     *
     * @param string|null $email The address, as it was typed.
     *
     * @return string|null In lower case, without the spaces around ; `null` when nothing is left.
     */
    public static function normalize( ?string $email ) :?string
    {
        $email = mb_strtolower( trim( $email ?? '' ) ) ;

        return $email === '' ? null : $email ;
    }
}
