<?php

namespace oihana\api\medias\traits ;

use Closure ;
use IntlDateFormatter ;

use oihana\api\medias\interfaces\MediaDeferrer ;
use oihana\enums\Char ;

use org\schema\constants\Schema ;

/**
 * What the mails of the media library write for their reader — a day, the name of an account —, and when they leave.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\traits
 */
trait MediaMailTrait
{
    /**
     * Writes the end of a share for the reader : `31 mars 2027`.
     *
     * @param string      $end      The end, in UTC ; empty for none.
     * @param string      $locale   The locale it is written in.
     * @param string|null $timezone The timezone it is written in ; that of PHP when null.
     *
     * @return string Empty without an end ; the end as it came when it cannot be read.
     */
    private static function dayOf( string $end , string $locale , ?string $timezone ) :string
    {
        $timestamp = $end === Char::EMPTY ? false : strtotime( $end ) ;

        if ( $timestamp === false )
        {
            return $end ;
        }

        $day = new IntlDateFormatter( $locale , IntlDateFormatter::LONG , IntlDateFormatter::NONE , $timezone )->format( $timestamp ) ;

        return is_string( $day ) ? $day : $end ;
    }

    /**
     * Sends mails after the response when they can wait, else at once.
     *
     * @param Closure():void     $send          Sends them.
     * @param MediaDeferrer|null $afterResponse The tasks left for after the response.
     *
     * @return void
     */
    private static function later( Closure $send , ?MediaDeferrer $afterResponse ) :void
    {
        if ( $afterResponse?->isAvailable() === true )
        {
            $afterResponse->defer( $send ) ;
            return ;
        }

        $send() ;
    }

    /**
     * Keeps an array served.
     *
     * @param mixed $value The value.
     *
     * @return array<mixed>
     */
    private static function map( mixed $value ) :array
    {
        return is_array( $value ) ? $value : [] ;
    }

    /**
     * Names an account served : its given and its family names, or its name.
     *
     * @param mixed $account The account, as a join serves it.
     *
     * @return string
     */
    private static function nameOf( mixed $account ) :string
    {
        $account = is_object( $account ) ? (array) $account : self::map( $account ) ;
        $name    = trim( self::string( $account[ Schema::GIVEN_NAME ] ?? null ) . Char::SPACE . self::string( $account[ Schema::FAMILY_NAME ] ?? null ) ) ;

        return $name !== Char::EMPTY ? $name : self::string( $account[ Schema::NAME ] ?? null ) ;
    }

    /**
     * Keeps a text.
     *
     * @param mixed $value The value.
     *
     * @return string Empty when it is not a text.
     */
    private static function string( mixed $value ) :string
    {
        return is_string( $value ) ? $value : Char::EMPTY ;
    }
}
