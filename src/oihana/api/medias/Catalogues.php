<?php

namespace oihana\api\medias ;

use InvalidArgumentException ;

use oihana\api\medias\enums\MediaConfig ;
use oihana\api\medias\enums\MediaRejection ;
use oihana\api\medias\exceptions\MediaRejectedException ;

use org\schema\constants\Schema ;

use function oihana\core\objects\toAssociativeArray ;

/**
 * The register of the catalogues of the media library.
 *
 * A catalogue is a document of the base, read by {@see fromDocuments()} — written by {@see MediaCatalogues} —, or a
 * block of the configuration, read by {@see fromConfig()} — the seed of a new installation, refused whole when one
 * catalogue cannot be read, or when two share a key :
 *
 * ```php
 * $catalogues = Catalogues::fromDocuments( $model->list() ) ;
 *
 * $catalogues->has( 'posters' ) ;      // true
 * $catalogues->keys() ;                // [ 'posters' , 'datasheets' , 'drafts' ]
 * $catalogues->isActive( 'drafts' ) ;  // false : archived
 * ```
 *
 * An archived catalogue stays in the register : its media are still read, it takes no new one ({@see active()} leaves
 * it out). No catalogue declared is a valid register : every list of media is then empty.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final readonly class Catalogues
{
    /**
     * Creates the register.
     *
     * @param list<Catalogue>       $catalogues The catalogues, in their order.
     * @param array<string, string> $unreadable The documents that could not be read, by key : why.
     *
     * @throws InvalidArgumentException If two catalogues share a key.
     */
    public function __construct( array $catalogues = [] , array $unreadable = [] )
    {
        $byKey = [] ;

        foreach ( $catalogues as $catalogue )
        {
            if ( isset( $byKey[ $catalogue->key ] ) )
            {
                throw new InvalidArgumentException( sprintf( 'The catalogue "%s" is declared twice.' , $catalogue->key ) ) ;
            }

            $byKey[ $catalogue->key ] = $catalogue ;
        }

        $this->catalogues = $byKey ;
        $this->unreadable = $unreadable ;
    }

    /**
     * The name of the bind variable of the catalogues that take files by a share link, in a query
     * ({@see \oihana\api\medias\helpers\mediaShareLinkStateExpression()}).
     */
    public const string BIND_DEPOSIT = 'mediaDepositCatalogues' ;

    /**
     * The start of the name of the bind variable of the catalogues that let their media out by a way, in a query : the way
     * follows ({@see \oihana\api\medias\helpers\mediaShareLinkStateExpression()}).
     */
    public const string BIND_EXTERNAL = 'mediaExternalCatalogues' ;

    /**
     * The name of the bind variable of the catalogues that ask a password of their links, in a query
     * ({@see \oihana\api\medias\helpers\mediaShareLinkStateExpression()}).
     */
    public const string BIND_PASSWORD = 'mediaPasswordCatalogues' ;

    /**
     * The name of the bind variable of the public catalogues, in a query
     * ({@see \oihana\api\medias\helpers\mediaPublicationExpression()}).
     */
    public const string BIND_PUBLIC = 'mediaPublicCatalogues' ;

    /**
     * The catalogues, by key.
     *
     * @var array<string, Catalogue>
     */
    private array $catalogues ;

    /**
     * The documents that could not be read, by key : why.
     *
     * @var array<string, string>
     */
    private array $unreadable ;

    /**
     * Returns the active catalogues — those that take new media —, in their order.
     *
     * @return list<Catalogue>
     */
    public function active() :array
    {
        return array_values( array_filter( $this->catalogues , static fn( Catalogue $catalogue ) :bool => $catalogue->active ) ) ;
    }

    /**
     * Creates the register from the `[medias]` section of the configuration.
     *
     * @param mixed $section The section ; null, or a section without catalogues, gives an empty register.
     *
     * @return Catalogues
     *
     * @throws InvalidArgumentException If the section, or one of its catalogues, cannot be read.
     */
    public static function fromConfig( mixed $section ) :Catalogues
    {
        if ( $section === null )
        {
            return new Catalogues() ;
        }

        if ( !is_array( $section ) )
        {
            throw new InvalidArgumentException( 'The configuration of the media library must be a table.' ) ;
        }

        $definitions = $section[ MediaConfig::CATALOGUES ] ?? [] ;

        if ( !is_array( $definitions ) || !array_is_list( $definitions ) )
        {
            throw new InvalidArgumentException( 'The catalogues of the media library must be a list of tables.' ) ;
        }

        $catalogues = [] ;

        foreach ( $definitions as $index => $definition )
        {
            if ( !is_array( $definition ) )
            {
                throw new InvalidArgumentException( sprintf( 'The catalogue n° %d of the media library must be a table.' , $index + 1 ) ) ;
            }

            $catalogues[] = Catalogue::fromArray( $definition ) ;
        }

        return new Catalogues( $catalogues ) ;
    }

    /**
     * Creates the register from the documents of the base : each one a catalogue, its key in `_key`, in the order they
     * give — `order` first, a catalogue without one after the others —, then by key.
     *
     * A document that cannot be read — a rule it breaks, a field it does not know — is set apart rather than refused :
     * the other catalogues stay usable, and {@see unreadable()} tells why for the diagnosis. Its media cannot be read
     * until it is mended.
     *
     * ```php
     * $catalogues = Catalogues::fromDocuments( $model->list() ) ;
     * $catalogues->unreadable() ; // [ 'drafts' => 'The catalogue "drafts" must take at least one type of file.' ]
     * ```
     *
     * @param iterable<mixed> $documents The documents.
     *
     * @return Catalogues
     */
    public static function fromDocuments( iterable $documents ) :Catalogues
    {
        $catalogues = [] ;
        $unreadable = [] ;
        $index      = 0 ;

        foreach ( $documents as $document )
        {
            $index++ ;

            $fields = is_object( $document ) || is_array( $document ) ? toAssociativeArray( $document ) : null ;
            $key    = $fields === null ? null : ( $fields[ Schema::_KEY ] ?? null ) ;

            if ( $fields === null || !is_string( $key ) || preg_match( Catalogue::KEY_PATTERN , $key ) !== 1 )
            {
                $unreadable[ sprintf( '#%d' , $index ) ] = sprintf( 'The catalogue n° %d has no key that can be read.' , $index ) ;
                continue ;
            }

            if ( isset( $catalogues[ $key ] ) || isset( $unreadable[ $key ] ) )
            {
                $unreadable[ $key ] = sprintf( 'The catalogue "%s" is declared twice.' , $key ) ;
                unset( $catalogues[ $key ] ) ;
                continue ;
            }

            $definition = array_filter
            (
                array_intersect_key( $fields , array_flip( Catalogue::KEYS ) ) ,
                static fn( mixed $value ) :bool => $value !== null
            ) ;

            try
            {
                $catalogues[ $key ] = Catalogue::fromArray( [ ...$definition , MediaConfig::KEY => $key ] ) ;
            }
            catch ( InvalidArgumentException $exception )
            {
                $unreadable[ $key ] = $exception->getMessage() ;
            }
        }

        $catalogues = array_values( $catalogues ) ;

        usort( $catalogues , static fn( Catalogue $a , Catalogue $b ) :int => [ $a->order === null , $a->order , $a->key ] <=> [ $b->order === null , $b->order , $b->key ] ) ;

        return new Catalogues( $catalogues , $unreadable ) ;
    }

    /**
     * Returns the catalogue of a key, or null when none is declared under it.
     *
     * @param string $key The key of the catalogue.
     *
     * @return Catalogue|null
     */
    public function get( string $key ) :?Catalogue
    {
        return $this->catalogues[ $key ] ?? null ;
    }

    /**
     * Tells whether a catalogue is declared under a key.
     *
     * @param string $key The key of the catalogue.
     *
     * @return bool
     */
    public function has( string $key ) :bool
    {
        return isset( $this->catalogues[ $key ] ) ;
    }

    /**
     * Tells whether a catalogue is active : declared, and not archived.
     *
     * @param string $key The key of the catalogue.
     *
     * @return bool
     */
    public function isActive( string $key ) :bool
    {
        return ( $this->catalogues[ $key ] ?? null )?->active === true ;
    }

    /**
     * Returns the keys of the catalogues, in their order.
     *
     * @return list<string>
     */
    public function keys() :array
    {
        return array_keys( $this->catalogues ) ;
    }

    /**
     * Returns a catalogue that takes new media : what every way in asks first.
     *
     * @param string $key The key of the catalogue.
     *
     * @return Catalogue
     *
     * @throws MediaRejectedException When no catalogue is declared under the key, or when it is archived.
     */
    public function open( string $key ) :Catalogue
    {
        $catalogue = $this->get( $key ) ?? throw new MediaRejectedException
        (
            MediaRejection::UNKNOWN_CATALOGUE ,
            $key ,
            sprintf( 'No catalogue is declared under the key "%s".' , $key )
        ) ;

        if ( !$catalogue->active )
        {
            throw new MediaRejectedException
            (
                MediaRejection::ARCHIVED_CATALOGUE ,
                $key ,
                sprintf( 'The catalogue "%s" is archived : it takes no new media.' , $key )
            ) ;
        }

        return $catalogue ;
    }

    /**
     * Returns the documents that could not be read, by key — a document without a key that can be read under `#n`,
     * its rank : why.
     *
     * @return array<string, string>
     */
    public function unreadable() :array
    {
        return $this->unreadable ;
    }

    /**
     * Returns the catalogues, archived or not, in their order.
     *
     * @return list<Catalogue>
     */
    public function values() :array
    {
        return array_values( $this->catalogues ) ;
    }
}
