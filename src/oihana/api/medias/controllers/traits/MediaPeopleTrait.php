<?php

namespace oihana\api\medias\controllers\traits ;

use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;
use oihana\enums\Char ;
use oihana\exceptions\BindException ;

use org\schema\constants\Schema ;

use Psr\Http\Message\ResponseInterface as Response ;
use Psr\Http\Message\ServerRequestInterface as Request ;

use function oihana\arango\db\binds\aqlBind ;
use function oihana\arango\db\operators\in ;
use function oihana\core\strings\key ;

/**
 * The names of the people a list counts : `?facetCounts=author,owner` groups the media by the `_key` of an account, and
 * this trait writes the names of the account beside it.
 *
 * ```json
 * "facets" : { "author" : [ { "value" : "100042" , "count" : 12 , "givenName" : "Ada" , "familyName" : "Martin" } ] }
 * ```
 *
 * Every value of these facets holds both names. They are null for a value that names no one — the media sent by a
 * service — and for an account that is no longer. Only the names are read, never the email nor the rest of the account :
 * a record already serves them to the same reader ({@see \oihana\api\medias\helpers\mediaAccountJoins()}).
 *
 * The class that uses it extends a documents controller, and uses {@see MediaAccountTrait} : the users model. Without
 * the users model, the facets are served as they were counted.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\controllers\traits
 */
trait MediaPeopleTrait
{
    /**
     * The bind of the keys of the accounts read.
     */
    public const string BIND_PEOPLE = 'mediasPeople' ;

    /**
     * The facets whose values are the `_key` of an account.
     */
    public const array PEOPLE_FACETS = [ Schema::AUTHOR , Schema::OWNER ] ;

    /**
     * The names written beside a value of these facets.
     */
    public const array PEOPLE_NAMES = [ Schema::GIVEN_NAME , Schema::FAMILY_NAME ] ;

    /**
     * Answers a list, with the names of the people its facets count ({@see withPeople()}).
     *
     * @param Request|null              $request   The request.
     * @param Response|null             $response  The response.
     * @param array<mixed>|null         $documents The records.
     * @param array<string, mixed>      $params    The parameters of the address of the list.
     * @param array<string, mixed>|null $options   The options of the answer : the total, the facets, the bounds.
     *
     * @return array<mixed>|object|null The response, or the records without a response.
     *
     * @throws BindException
     */
    protected function outputDocuments
    (
        ?Request  $request   = null ,
        ?Response $response  = null ,
        ?array    $documents = null ,
        array     $params    = [] ,
        ?array    $options   = null
    )
    :array|object|null
    {
        $facets = $options[ Arango::FACETS ] ?? null ;

        if ( $response !== null && is_array( $facets ) )
        {
            $options[ Arango::FACETS ] = $this->withPeople( $facets ) ;
        }

        return parent::outputDocuments( $request , $response , $documents , $params , $options ) ;
    }

    /**
     * Reads the names of accounts, in one query.
     *
     * @param list<string> $keys The keys of the accounts.
     *
     * @return array<string, array<string, ?string>> The names of each account found, by its key.
     *
     * @throws BindException
     */
    private function peopleOf( array $keys ) :array
    {
        $people = [] ;

        if ( $keys === [] || $this->usersModel === null )
        {
            return $people ;
        }

        $binds = [] ;
        $users = $this->usersModel->list
        ([
            Arango::CONDITIONS   => [ in( key( Schema::_KEY , AQL::DOC ) , aqlBind( $keys , $binds , self::BIND_PEOPLE ) ) ] ,
            Arango::BINDS        => $binds ,
            Arango::LIMIT        => count( $keys ) ,
            Arango::QUERY_FIELDS => array_fill_keys( [ Schema::_KEY , ...self::PEOPLE_NAMES ] , Filter::DEFAULT ) ,
        ]) ;

        foreach ( $users as $user )
        {
            $fields = is_object( $user ) ? get_object_vars( $user ) : [] ;
            $key    = $fields[ Schema::_KEY ] ?? null ;

            if ( !is_string( $key ) )
            {
                continue ;
            }

            foreach ( self::PEOPLE_NAMES as $name )
            {
                $people[ $key ][ $name ] = is_string( $fields[ $name ] ?? null ) ? $fields[ $name ] : null ;
            }
        }

        return $people ;
    }

    /**
     * Writes the names of the people in the facets that count them ({@see self::PEOPLE_FACETS}) ; the other facets, the
     * values, their counts and their order are left as they are.
     *
     * @param array<mixed> $facets The facets counted, by name : a list of `{ value , count }` for each.
     *
     * @return array<mixed>
     *
     * @throws BindException
     */
    private function withPeople( array $facets ) :array
    {
        $counted = [] ;

        foreach ( self::PEOPLE_FACETS as $facet )
        {
            if ( is_array( $facets[ $facet ] ?? null ) )
            {
                $counted[ $facet ] = array_map( static fn( mixed $line ) :array => (array) $line , $facets[ $facet ] ) ;
            }
        }

        if ( $counted === [] || $this->usersModel === null )
        {
            return $facets ;
        }

        $keys = array_column( array_merge( ...array_values( $counted ) ) , Arango::VALUE ) ;
        $keys = array_filter( $keys , static fn( mixed $key ) :bool => is_string( $key ) && $key !== Char::EMPTY ) ;

        $people = $this->peopleOf( array_values( array_unique( $keys ) ) ) ;
        $nobody = array_fill_keys( self::PEOPLE_NAMES , null ) ;

        foreach ( $counted as $facet => $lines )
        {
            $facets[ $facet ] = array_map
            (
                static function( array $line ) use ( $people , $nobody ) :array
                {
                    $key = $line[ Arango::VALUE ] ?? null ;

                    return [ ...$line , ...( is_string( $key ) ? $people[ $key ] ?? $nobody : $nobody ) ] ;
                } ,
                $lines
            ) ;
        }

        return $facets ;
    }
}
