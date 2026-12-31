<?php

namespace oihana\api\legal ;

use DateMalformedStringException ;

/**
 * Who a text is for, and which answers suffice, at a given date : what {@see LegalReader::audience()} gives to those who follow a
 * text.
 *
 * @package oihana\api\legal
 * @author  Marc Alcaraz
 */
final readonly class LegalAudience
{
    /**
     * Creates the audience.
     *
     * @param string        $name       The short name of the text.
     * @param list<string>  $roles      The keys of the roles it is for.
     * @param bool          $retired    Whether the text is retired : it waits for nobody any more.
     * @param LegalTimeline $timeline   Its versions.
     * @param list<string>  $users      The keys of the accounts it is for, besides those roles.
     * @param bool          $restricted Whether it is for them only. One that names somebody is, whatever this tells ; one that names
     *                                  nobody and is restricted is for nobody.
     */
    public function __construct
    (
        public string        $name ,
        public array         $roles ,
        public bool          $retired ,
        public LegalTimeline $timeline ,
        public array         $users      = [] ,
        public bool          $restricted = false
    )
    {
    }

    /**
     * Tells whether the text waits for the answer of a person it is for.
     *
     * @param list<int> $answered The numbers of the versions the person answered to, in any order.
     *
     * @return bool Always false once the text is retired.
     *
     * @throws DateMalformedStringException When a date of a version cannot be read.
     */
    public function isPending( array $answered ) :bool
    {
        return !$this->retired && $this->timeline->isPending( $answered ) ;
    }

    /**
     * Returns the versions of which one has to be answered to : who answered to any of them is up to date.
     *
     * @return list<int> Their numbers, the first one first ; empty when the text waits for nobody.
     *
     * @throws DateMalformedStringException When a date of a version cannot be read.
     */
    public function sufficient() :array
    {
        return $this->retired ? [] : $this->timeline->sufficient() ;
    }
}
