<?php

namespace oihana\api\privacy ;

use oihana\api\exceptions\PrivacyInvalidException ;
use oihana\enums\Char ;

use org\schema\constants\Schema ;

/**
 * Checks what a request tells of the person whose data are asked for.
 *
 * It checks the shape alone : {@see PrivacyReader} tells whether the records chosen are there.
 *
 * ```php
 * PrivacyInput::search( [ 'email' => 'nadia@example.com' ] ) ;                        // [ 'email' => 'nadia@example.com' ]
 * PrivacyInput::subject( [ 'users' => [ '42' ] , 'email' => 'nadia@example.com' ] ) ; // a PrivacySubject
 * PrivacyInput::subject( [] ) ;                                                       // throws : nobody was chosen
 * ```
 *
 * @package oihana\api\privacy
 * @author  Marc Alcaraz
 */
final class PrivacyInput
{
    /**
     * What an email address looks like. It is only compared : one that no mail would reach may be what is written in the base.
     */
    public const string EMAIL_PATTERN = '/^[^\s@]+@[^\s@]+\z/u' ;

    /**
     * What the key of a record looks like.
     */
    public const string KEY_PATTERN = '~^[^\s/]{1,254}\z~u' ;

    /**
     * The most characters an email address holds.
     */
    public const int MAX_EMAIL = 254 ;

    /**
     * How many records of one kind are the same person, at most.
     */
    public const int MAX_KEYS = 50 ;

    /**
     * The most characters a name holds. Each of its words is looked for on its own.
     */
    public const int MAX_NAME = 100 ;

    /**
     * What a name holds at least : two letters or digits. Anything shorter would propose nearly everybody.
     */
    public const string NAME_PATTERN = '/[\p{L}\p{N}].*[\p{L}\p{N}]/su' ;

    /**
     * Checks what a search looks for : an email address or a name, never both.
     *
     * @param array<array-key, mixed> $body What the request tells.
     *
     * @return array<string, string> `[ 'email' => … ]` or `[ 'name' => … ]`, without the spaces around.
     *
     * @throws PrivacyInvalidException When a field is missing, refused or unknown.
     */
    public static function search( array $body ) :array
    {
        $errors = [] ;
        $email  = self::emailOf( $body , $errors ) ;
        $name   = self::nameOf( $body , $errors ) ;

        foreach( array_keys( array_diff_key( $body , [ Schema::EMAIL => true , Schema::NAME => true ] ) ) as $field )
        {
            $errors[ $field ] = sprintf( '%s is not expected here' , $field ) ;
        }

        if( $errors === [] && $email === null && $name === null )
        {
            $errors[ Schema::EMAIL ] = 'email or name is needed' ;
        }

        if( $email !== null && $name !== null )
        {
            $errors[ Schema::NAME ] = 'name is not expected with email' ;
        }

        return $errors === []
             ? array_filter( [ Schema::EMAIL => $email , Schema::NAME => $name ] , is_string( ... ) )
             : throw new PrivacyInvalidException( $errors ) ;
    }

    /**
     * Checks who was chosen : the keys of their records, by kind, and the email address that finds what holds nothing else.
     *
     * @param array<array-key, mixed> $body What the request tells.
     *
     * @return PrivacySubject Somebody : an empty request is refused.
     *
     * @throws PrivacyInvalidException When nobody was chosen, or when a field is refused.
     */
    public static function subject( array $body ) :PrivacySubject
    {
        $errors = [] ;
        $keys   = [] ;
        $email  = self::emailOf( $body , $errors ) ;

        unset( $body[ Schema::EMAIL ] ) ;

        foreach( $body as $kind => $chosen )
        {
            $chosen ??= [] ;

            if( !is_array( $chosen ) || !array_is_list( $chosen ) || count( $chosen ) > self::MAX_KEYS )
            {
                $errors[ $kind ] = sprintf( '%s must be a list of %d keys at most' , $kind , self::MAX_KEYS ) ;

                continue ;
            }

            foreach( $chosen as $index => $key )
            {
                if( !is_string( $key ) || preg_match( self::KEY_PATTERN , $key ) !== 1 )
                {
                    $path = $kind . Char::DOT . $index ;

                    $errors[ $path ] = sprintf( '%s must be the key of a record' , $path ) ;
                }
            }

            $keys[ $kind ] = $chosen ;
        }

        if( $errors !== [] )
        {
            throw new PrivacyInvalidException( $errors ) ;
        }

        $subject = new PrivacySubject( $keys , $email ) ;

        return $subject->isEmpty()
             ? throw new PrivacyInvalidException( [ Schema::EMAIL => 'nobody was chosen : a record or an email is needed' ] )
             : $subject ;
    }

    /**
     * Reads the email address of a request.
     *
     * @param array<array-key, mixed> $body   What the request tells.
     * @param array<string, string>   $errors What is refused, by field, completed.
     *
     * @return string|null `null` when there is none, or when it is refused.
     */
    private static function emailOf( array $body , array &$errors ) :?string
    {
        return self::read( $body , Schema::EMAIL , self::EMAIL_PATTERN , self::MAX_EMAIL , 'must be an email address' , $errors ) ;
    }

    /**
     * Reads the name of a request.
     *
     * @param array<array-key, mixed> $body   What the request tells.
     * @param array<string, string>   $errors What is refused, by field, completed.
     *
     * @return string|null `null` when there is none, or when it is refused.
     */
    private static function nameOf( array $body , array &$errors ) :?string
    {
        $why = sprintf( 'must hold from 2 to %d characters' , self::MAX_NAME ) ;

        return self::read( $body , Schema::NAME , self::NAME_PATTERN , self::MAX_NAME , $why , $errors ) ;
    }

    /**
     * Reads a text of a request.
     *
     * @param array<array-key, mixed> $body    What the request tells.
     * @param string                  $field   The name of the field.
     * @param string                  $pattern What the text has to look like. One that is not written in UTF-8 never does.
     * @param int                     $max     The most characters it holds.
     * @param string                  $why     What is told of a text that is refused. It never repeats the text.
     * @param array<string, string>   $errors  What is refused, by field, completed.
     *
     * @return string|null `null` when there is none, or when it is refused.
     */
    private static function read( array $body , string $field , string $pattern , int $max , string $why , array &$errors ) :?string
    {
        $value = $body[ $field ] ?? null ;

        if( $value === null )
        {
            return null ;
        }

        $text = is_string( $value ) ? trim( $value ) : '' ;

        if( preg_match( $pattern , $text ) === 1 && mb_strlen( $text ) <= $max )
        {
            return $text ;
        }

        $errors[ $field ] = $field . Char::SPACE . $why ;

        return null ;
    }
}
