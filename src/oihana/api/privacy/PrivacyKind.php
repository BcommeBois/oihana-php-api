<?php

namespace oihana\api\privacy ;

use oihana\arango\enums\Filter ;
use oihana\arango\models\Documents ;

use org\schema\constants\Schema ;

/**
 * A kind of record one looks for a person in : the accounts, the contacts, the customers.
 *
 * A person is often in several of them, and nothing tells it for sure : a search proposes, somebody chooses.
 *
 * ```php
 * new PrivacyKind
 * (
 *     model  : $people ,
 *     fields : [ Schema::_KEY => Filter::DEFAULT , Schema::NAME => Filter::DEFAULT ] ,
 *     emails : [ 'email' , 'contactPoint[*].email' ] ,
 *     sort   : [ Schema::NAME ] ,
 * ) ;
 * ```
 *
 * @package oihana\api\privacy
 * @author  Marc Alcaraz
 */
final readonly class PrivacyKind
{
    /**
     * Creates the kind.
     *
     * @param Documents                 $model      The model of the records.
     * @param array<string, mixed>      $fields     What a search shows of each one, to tell two people apart.
     * @param list<string>              $emails     The paths of their email addresses ; one that goes through a list is written
     *                                              `contactPoint[*].email`. Empty : no address finds them.
     * @param array<string, mixed>|null $searchable The fields a name is looked for in ; `null` for those of the model. Without any,
     *                                              no name finds them.
     * @param list<string>              $conditions What else a record has to be, in AQL : `doc.additionalType == 'Customer'`.
     * @param list<string>              $sort       The attributes the records are sorted on, before their key.
     */
    public function __construct
    (
        public Documents $model ,
        public array     $fields     = [ Schema::_KEY => Filter::DEFAULT , Schema::NAME => Filter::DEFAULT ] ,
        public array     $emails     = [] ,
        public ?array    $searchable = null ,
        public array     $conditions = [] ,
        public array     $sort       = []
    )
    {
    }
}
