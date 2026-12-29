<?php

namespace oihana\api\webhooks ;

use DateTimeImmutable ;
use DateTimeZone ;
use Throwable ;

/**
 * An event of Zitadel, as a Target receives it.
 *
 * ```json
 * {
 *     "aggregateID"   : "270000000000000001" ,
 *     "aggregateType" : "user" ,
 *     "resourceOwner" : "260000000000000001" ,
 *     "instanceID"    : "250000000000000001" ,
 *     "version"       : "v2" ,
 *     "sequence"      : 42 ,
 *     "event_type"    : "user.human.password.check.failed" ,
 *     "created_at"    : "2026-12-29T13:05:02.123456789Z" ,
 *     "userID"        : "240000000000000001"
 * }
 * ```
 *
 * 🔑 Zitadel gives no number to an event : {@see $id} is made of the instance, the account and the rank of the event in the
 * history of that account, which no other event shares.
 *
 * ⚠️ `userID` is who caused the event, never the account it is about : that one is `aggregateID`.
 *
 * @package oihana\api\webhooks
 * @author  Marc Alcaraz
 */
final readonly class ZitadelEvent
{
    /**
     * Creates an event.
     *
     * @param string      $aggregateId The account the event is about : its identifier in Zitadel.
     * @param string|null $type        The type of the event, `user.locked`.
     * @param string|null $id          What tells the event from any other ; `null` when nothing does.
     * @param string|null $createdAt   When it happened, as Zitadel writes it.
     */
    public function __construct
    (
        public string  $aggregateId ,
        public ?string $type      = null ,
        public ?string $id        = null ,
        public ?string $createdAt = null
    )
    {}

    /**
     * The names the account may be under : the one of Zitadel, then those a template may write.
     */
    private const array AGGREGATE_ID_KEYS = [ 'aggregateID' , 'aggregate_id' , 'aggregateId' ] ;

    /**
     * The names the date may be under : the one of Zitadel, then those a template may write.
     */
    private const array CREATED_AT_KEYS = [ 'created_at' , 'createdAt' , 'creationDate' , 'creation_date' ] ;

    /**
     * The names a number of the event may be under. Zitadel sends none ; a template may add one.
     */
    private const array ID_KEYS = [ 'id' , 'eventID' , 'event_id' , 'eventId' ] ;

    /**
     * What makes the id of an event that has no number.
     */
    private const array IDENTITY_KEYS = [ 'instanceID' , 'aggregateType' ] ;

    /**
     * The name of the rank of the event in the history of the account.
     */
    private const string SEQUENCE_KEY = 'sequence' ;

    /**
     * What stands between the parts of the id.
     */
    private const string SEPARATOR = ':' ;

    /**
     * The names the type may be under : the one of Zitadel, then those a template may write.
     */
    private const array TYPE_KEYS = [ 'event_type' , 'eventType' , 'type' ] ;

    /**
     * Reads the body a Target received.
     *
     * @param string $body The body, in JSON.
     *
     * @return self|null The event, or `null` when the body cannot be read or names no account.
     */
    public static function fromBody( string $body ) :?self
    {
        $payload = json_decode( $body , true ) ;

        if( !is_array( $payload ) )
        {
            return null ;
        }

        $aggregateId = self::first( $payload , self::AGGREGATE_ID_KEYS ) ;

        if( $aggregateId === null )
        {
            return null ;
        }

        return new self
        (
            aggregateId : $aggregateId ,
            type        : self::first( $payload , self::TYPE_KEYS ) ,
            id          : self::first( $payload , self::ID_KEYS ) ?? self::identity( $payload , $aggregateId ) ,
            createdAt   : self::first( $payload , self::CREATED_AT_KEYS )
        ) ;
    }

    /**
     * When the event happened, in the timezone of the application.
     *
     * @return DateTimeImmutable|null The date, or `null` when Zitadel gave none that can be read.
     */
    public function date() :?DateTimeImmutable
    {
        if( $this->createdAt === null )
        {
            return null ;
        }

        try
        {
            return new DateTimeImmutable( $this->createdAt )->setTimezone( new DateTimeZone( date_default_timezone_get() ) ) ;
        }
        catch( Throwable )
        {
            return null ;
        }
    }

    /**
     * The first of the fields that holds a text or a number.
     *
     * @param array<mixed> $payload The body.
     * @param list<string> $keys    The names of the fields, in their order.
     *
     * @return string|null The value, or `null`.
     */
    private static function first( array $payload , array $keys ) :?string
    {
        foreach( $keys as $key )
        {
            $value = $payload[ $key ] ?? null ;

            if( ( is_string( $value ) || is_int( $value ) ) && (string) $value !== '' )
            {
                return (string) $value ;
            }
        }

        return null ;
    }

    /**
     * What tells an event without a number from any other.
     *
     * @param array<mixed> $payload     The body.
     * @param string       $aggregateId The account.
     *
     * @return string|null The id, or `null` without the rank of the event.
     */
    private static function identity( array $payload , string $aggregateId ) :?string
    {
        $sequence = self::first( $payload , [ self::SEQUENCE_KEY ] ) ;

        if( $sequence === null )
        {
            return null ;
        }

        $parts = array_map( static fn( string $key ) :string => self::first( $payload , [ $key ] ) ?? '' , self::IDENTITY_KEYS ) ;

        return implode( self::SEPARATOR , [ ...$parts , $aggregateId , $sequence ] ) ;
    }
}
