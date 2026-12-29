<?php

namespace oihana\api\legal ;

use DateMalformedStringException ;
use DateTimeImmutable ;
use DateTimeInterface ;

use org\schema\constants\Schema ;

use xyz\oihana\schema\constants\LegalStrategy ;
use xyz\oihana\schema\enumerations\LegalDocumentStatus ;
use xyz\oihana\schema\legal\LegalDocumentVersion ;

use function oihana\core\accessors\getKeyValue ;

/**
 * The versions of a text people read or accept, as they stood at a given date : the one in force, the one to come, and the state
 * of each.
 *
 * Nothing of it is stored. Only what somebody did is — a version was published, a version was cancelled — and the rest follows
 * from the dates : no task runs at midnight to put a version in force, and two versions are never in force at once.
 *
 * The version in force is the last one published, not cancelled, whose `validFrom` has come. When its `validThrough` has passed,
 * nothing is in force : the version before does not come back. It does when a version is cancelled.
 *
 * It tells also whether the text waits for somebody, from the versions they answered to : {@see self::isPending()}.
 *
 * What was not done yet at the date does not count : a version published later is still a draft, a version cancelled later is
 * still in force. The class tells so what the text said on any past day.
 *
 * ```php
 * // Version 1 since the 5th of January, version 2 from the 16th of March, cancelled on the 18th.
 * new LegalTimeline( $versions , new DateTimeImmutable( '2030-03-10' ) )->current() ; // version 1
 * new LegalTimeline( $versions , new DateTimeImmutable( '2030-03-17' ) )->current() ; // version 2
 * new LegalTimeline( $versions , new DateTimeImmutable( '2030-03-19' ) )->current() ; // version 1 again
 * ```
 *
 * @package oihana\api\legal
 * @author  Marc Alcaraz
 */
class LegalTimeline
{
    /**
     * Reads the versions of a text.
     *
     * @param iterable<array<string, mixed>|object> $versions Every version of the text, in any order. The draft may be among them.
     * @param DateTimeInterface                     $at       The date to stand at.
     *
     * @throws DateMalformedStringException When a date of a version cannot be read.
     */
    public function __construct( iterable $versions , private readonly DateTimeInterface $at )
    {
        $started  = [] ;
        $upcoming = [] ;

        foreach( $versions as $version )
        {
            if( !$this->isPublished( $version ) || $this->isCancelled( $version ) )
            {
                continue ;
            }

            if( $this->hasCome( $version , LegalDocumentVersion::VALID_FROM ) )
            {
                $started[ $this->numberOf( $version ) ] = $version ;
            }
            else
            {
                $upcoming[ $this->numberOf( $version ) ] = $version ;
            }
        }

        ksort( $started  ) ;
        ksort( $upcoming ) ;

        $this->started  = $started  ;
        $this->upcoming = $upcoming ;
    }

    /**
     * The versions that came into force and were not cancelled, by number, the first one first.
     *
     * @var array<int, array<string, mixed>|object>
     */
    private readonly array $started ;

    /**
     * The versions published for a later date and not cancelled, by number, the first one first.
     *
     * @var array<int, array<string, mixed>|object>
     */
    private readonly array $upcoming ;

    /**
     * Returns the version in force.
     *
     * @return array<string, mixed>|object|null The version, as it was given ; null when none is in force.
     *
     * @throws DateMalformedStringException When a date of the version cannot be read.
     */
    public function current() :array|object|null
    {
        $last = array_key_last( $this->started ) ;

        if( $last === null || $this->hasCome( $this->started[ $last ] , LegalDocumentVersion::VALID_THROUGH ) )
        {
            return null ;
        }

        return $this->started[ $last ] ;
    }

    /**
     * Returns the date a version stopped being in force, or the end it was given.
     *
     * It is the first of three dates : the end given when it was published, the start of the version that replaced it, the date it
     * was cancelled. A version still to come does not count : its date is not for every reader.
     *
     * @param array<string, mixed>|object $version The version.
     *
     * @return string|null The date, as it was stored ; null while there is none, and for a version that never came into force.
     *
     * @throws DateMalformedStringException When a date of the version cannot be read.
     */
    public function endOf( array|object $version ) :?string
    {
        $start = $this->dateOf( $version , LegalDocumentVersion::VALID_FROM ) ;

        if( !$this->isPublished( $version ) || $start === null )
        {
            return null ;
        }

        $ends = [ getKeyValue( $version , LegalDocumentVersion::VALID_THROUGH ) ] ;

        if( $this->isCancelled( $version ) )
        {
            if( $this->dateOf( $version , LegalDocumentVersion::CANCELLED_AT ) <= $start )
            {
                return null ;
            }

            $ends[] = getKeyValue( $version , LegalDocumentVersion::CANCELLED_AT ) ;
        }

        foreach( $this->started as $number => $next )
        {
            if( $number > $this->numberOf( $version ) )
            {
                $ends[] = getKeyValue( $next , LegalDocumentVersion::VALID_FROM ) ;
            }
        }

        $ends = array_filter( $ends , static fn( mixed $end ) :bool => is_string( $end ) && trim( $end ) !== '' ) ;

        usort( $ends , static fn( string $a , string $b ) :int => new DateTimeImmutable( $a ) <=> new DateTimeImmutable( $b ) ) ;

        return $ends[ 0 ] ?? null ;
    }

    /**
     * Tells whether the application must not be used before a person answers.
     *
     * It is so when the text waits for them, and its version in force is `immediate`, or `deadline` once its date has passed.
     *
     * @param list<int> $answered The numbers of the versions the person answered to, in any order.
     *
     * @return bool
     *
     * @throws DateMalformedStringException When a date of the version cannot be read.
     */
    public function isBlocking( array $answered ) :bool
    {
        if( !$this->isPending( $answered ) )
        {
            return false ;
        }

        return match( $this->strategyOf( $this->current() ) )
        {
            LegalStrategy::DEADLINE  => $this->hasCome( $this->current() ?? [] , LegalDocumentVersion::DEADLINE ) ,
            LegalStrategy::IMMEDIATE => true ,
            default                  => false ,
        } ;
    }

    /**
     * Tells whether the text waits for the answer of a person.
     *
     * It does until they answer to one of its versions. It does again as soon as a version that came into force since asks to be
     * read again : its `reviewRequired` is not `false`. The one they missed may not be the last one : a correction of a mistake
     * that comes after it does not hide it.
     *
     * An answer to a version cancelled since no longer counts. A text whose version in force is only `available` waits for nobody.
     *
     * ```php
     * // Version 1, version 2 to read again, version 3 that corrects a mistake.
     * $timeline->isPending( []    ) ; // true
     * $timeline->isPending( [ 1 ] ) ; // true : version 2 was missed
     * $timeline->isPending( [ 2 ] ) ; // false
     * ```
     *
     * @param list<int> $answered The numbers of the versions the person answered to, in any order.
     *
     * @return bool
     *
     * @throws DateMalformedStringException When a date of a version cannot be read.
     */
    public function isPending( array $answered ) :bool
    {
        $sufficient = $this->sufficient() ;

        return $sufficient !== [] && array_intersect( $answered , $sufficient ) === [] ;
    }

    /**
     * Returns the last version a person answered to, among those that count : it came into force, and was not cancelled since.
     *
     * @param list<int> $answered The numbers of the versions the person answered to, in any order.
     *
     * @return int|null Its number ; null when no answer counts.
     */
    public function lastAnswered( array $answered ) :?int
    {
        $counted = array_intersect( $answered , array_keys( $this->started ) ) ;

        return $counted === [] ? null : max( $counted ) ;
    }

    /**
     * Tells the state of a version.
     *
     * A version whose `validThrough` has passed stays published : nothing replaced it.
     *
     * @param array<string, mixed>|object $version The version.
     *
     * @return string One of {@see LegalDocumentStatus}, never `RETIRED` : a text is withdrawn, not a version.
     *
     * @throws DateMalformedStringException When a date of the version cannot be read.
     */
    public function statusOf( array|object $version ) :string
    {
        return match( true )
        {
            !$this->isPublished( $version )                                         => LegalDocumentStatus::DRAFT ,
            $this->isCancelled( $version )                                          => LegalDocumentStatus::CANCELLED ,
            $this->numberOf( $version ) < ( array_key_last( $this->started ) ?? 0 ) => LegalDocumentStatus::REPLACED ,
            default                                                                 => LegalDocumentStatus::PUBLISHED ,
        } ;
    }

    /**
     * Returns the versions of which one has to be answered to : who answered to any of them is up to date.
     *
     * They are the last one that asks to be read again, and those that came after it, which only correct a mistake. It is what
     * {@see self::isPending()} looks at for one person, and what the base is asked for all of them at once.
     *
     * ```php
     * // Version 1, version 2 to read again, version 3 that corrects a mistake.
     * $timeline->sufficient() ; // [ 2 , 3 ]
     * ```
     *
     * @return list<int> Their numbers, the first one first ; empty when the text waits for nobody.
     *
     * @throws DateMalformedStringException When a date of a version cannot be read.
     */
    public function sufficient() :array
    {
        $current = $this->current() ;

        if( $current === null || $this->strategyOf( $current ) === LegalStrategy::AVAILABLE )
        {
            return [] ;
        }

        $sufficient = [] ;

        foreach( array_reverse( $this->started , true ) as $number => $version )
        {
            array_unshift( $sufficient , $number ) ;

            if( getKeyValue( $version , LegalDocumentVersion::REVIEW_REQUIRED ) !== false )
            {
                break ;
            }
        }

        return $sufficient ;
    }

    /**
     * Returns the version published for a later date.
     *
     * @return array<string, mixed>|object|null The version, as it was given ; null when none is to come. The first one, if there
     *                                          were several.
     */
    public function upcoming() :array|object|null
    {
        $first = array_key_first( $this->upcoming ) ;

        return $first === null ? null : $this->upcoming[ $first ] ;
    }

    /**
     * Returns a date of a version.
     *
     * @param array<string, mixed>|object $version  The version.
     * @param string                      $property The name of the date.
     *
     * @return DateTimeImmutable|null The date ; null when the version has none.
     *
     * @throws DateMalformedStringException When the date cannot be read.
     */
    private function dateOf( array|object $version , string $property ) :?DateTimeImmutable
    {
        $date = getKeyValue( $version , $property ) ;

        // An empty text would be read as now.
        return is_string( $date ) && trim( $date ) !== '' ? new DateTimeImmutable( $date ) : null ;
    }

    /**
     * Tells whether a date of a version has come.
     *
     * @param array<string, mixed>|object $version  The version.
     * @param string                      $property The name of the date.
     *
     * @return bool False when the version has no such date.
     *
     * @throws DateMalformedStringException When the date cannot be read.
     */
    private function hasCome( array|object $version , string $property ) :bool
    {
        $date = $this->dateOf( $version , $property ) ;

        return $date !== null && $date <= $this->at ;
    }

    /**
     * Tells whether a version was cancelled.
     *
     * @param array<string, mixed>|object $version The version.
     *
     * @return bool
     *
     * @throws DateMalformedStringException When the date cannot be read.
     */
    private function isCancelled( array|object $version ) :bool
    {
        return $this->hasCome( $version , LegalDocumentVersion::CANCELLED_AT ) ;
    }

    /**
     * Tells whether a version was published.
     *
     * @param array<string, mixed>|object $version The version.
     *
     * @return bool
     *
     * @throws DateMalformedStringException When the date cannot be read.
     */
    private function isPublished( array|object $version ) :bool
    {
        return $this->hasCome( $version , Schema::DATE_PUBLISHED ) ;
    }

    /**
     * Returns the number of a version.
     *
     * @param array<string, mixed>|object $version The version.
     *
     * @return int The number, `0` for a draft.
     */
    private function numberOf( array|object $version ) :int
    {
        return (int) getKeyValue( $version , Schema::VERSION , 0 ) ;
    }

    /**
     * Returns how a version is put before its readers.
     *
     * @param array<string, mixed>|object|null $version The version, if any.
     *
     * @return mixed One of {@see LegalStrategy} ; null when nothing tells it.
     */
    private function strategyOf( array|object|null $version ) :mixed
    {
        return $version === null ? null : getKeyValue( $version , LegalDocumentVersion::STRATEGY ) ;
    }
}
