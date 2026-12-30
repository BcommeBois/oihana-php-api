<?php

namespace oihana\api\privacy ;

use Closure ;

use oihana\arango\models\Documents ;

use org\schema\constants\Schema ;

/**
 * A place that holds data about people : how to find those of one of them, and what to show.
 *
 * Only the fields it names are shown. A field added to the model later stays hidden until it is named here, and a secret has no
 * reason to be.
 *
 * A path is looked for in a source :
 *
 * - `users` : the keys of the accounts chosen ;
 * - `users._id` : their identifiers in the base, `users/42`, as an edge holds them ;
 * - `users.identifier` : another attribute of theirs. `users.email` is compared whatever its case, when the kind declares it among
 *   its addresses ;
 * - {@see self::EMAIL} : the email address given. An address may be shared : a place names it only when it holds nothing better.
 *
 * ```php
 * new PrivacyPlace
 * (
 *     name      : 'appointments' ,
 *     model     : $appointments ,
 *     match     : [ 'attendee[*].id' => [ 'users' , 'people' ] , 'organizer.id' => 'users' ] ,
 *     fields    : [ Schema::_KEY => Filter::DEFAULT , Schema::START_DATE => Filter::DEFAULT ] ,
 *     date      : Schema::START_DATE ,
 *     review    : [ 'report' ] ,
 *     title     : [ 'en' => 'Appointments' ] ,
 *     retention : [ 'en' => 'Three years.' ] ,
 * ) ;
 * ```
 *
 * @package oihana\api\privacy
 * @author  Marc Alcaraz
 */
final readonly class PrivacyPlace
{
    /**
     * Creates the place.
     *
     * @param string                             $name       Its short name, the only one of its kind.
     * @param Documents                          $model      The model that reads it.
     * @param array<string, string|list<string>> $match      Where the person is : a path, and the source or the sources it is
     *                                                       looked for in. One path is enough. A path that goes through a list is
     *                                                       written `attendee[*].id`.
     * @param array<string, mixed>               $fields     What is shown of each row ; empty : the rows are counted and dated,
     *                                                       never shown.
     * @param array<string, string|list<string>> $except     Where the person must not be, written as `$match`.
     * @param list<string>                       $conditions What else a row has to be, in AQL.
     * @param string|null                        $date       The attribute that dates a row, a date or a year ; `null` when none
     *                                                       does.
     * @param list<string>                       $review     The paths of the free texts. They are never shown : the rows that hold
     *                                                       one are told.
     * @param array<string, string>              $title      Its title, by language.
     * @param array<string, string>              $retention  How long its rows are kept, in words, by language.
     * @param Closure|null                       $shape      Changes a row before it is shown : it takes the other people out. It
     *                                                       receives the row, and the values of each source, by name.
     */
    public function __construct
    (
        public string    $name ,
        public Documents $model ,
        public array     $match ,
        public array     $fields     = [] ,
        public array     $except     = [] ,
        public array     $conditions = [] ,
        public ?string   $date       = Schema::CREATED ,
        public array     $review     = [] ,
        public array     $title      = [] ,
        public array     $retention  = [] ,
        public ?Closure  $shape      = null
    )
    {
    }

    /**
     * The source of the email address given.
     */
    public const string EMAIL = 'email' ;

    /**
     * Tells whether the rows are shown.
     *
     * @return bool False when they are only counted and dated.
     */
    public function isListed() :bool
    {
        return $this->fields !== [] ;
    }

    /**
     * Returns the sources it is looked for in.
     *
     * @return list<string> Each one once.
     */
    public function sources() :array
    {
        $sources = [] ;

        foreach( [ ...array_values( $this->match ) , ...array_values( $this->except ) ] as $names )
        {
            array_push( $sources , ...(array) $names ) ;
        }

        return array_values( array_unique( $sources ) ) ;
    }
}
