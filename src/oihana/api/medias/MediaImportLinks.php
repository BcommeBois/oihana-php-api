<?php

namespace oihana\api\medias ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;

use oihana\api\medias\enums\MediaManifest ;
use oihana\api\medias\enums\MediaRejection ;
use oihana\api\medias\exceptions\MediaRejectedException ;
use oihana\enums\Char ;
use oihana\exceptions\BindException ;

use org\schema\constants\Schema ;

/**
 * The links of the media of an archive to the resources of this instance ({@see MediaImporter}).
 *
 * A resource is found by what names it in every instance ({@see MediaResourceIdentifiers}), never by its key. A property that
 * holds other media keeps them : what was chosen here goes before what comes from elsewhere. A link that is already there
 * is left as it is, so an import can be run again.
 *
 * The media are told first ({@see add()}), then the links are written together ({@see write()}) : a gallery finds its order
 * back.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final class MediaImportLinks
{
    /**
     * Creates the links of an import.
     *
     * @param MediaAttacher|null            $attacher    The links between the media and the resources ; null makes none.
     * @param MediaResources|null           $resources   The register of the types of resource.
     * @param MediaResourceIdentifiers|null $identifiers What names a resource in every instance.
     * @param bool                          $apply       Whether the links are written ; false only counts them.
     */
    public function __construct
    (
        private readonly ?MediaAttacher            $attacher ,
        private readonly ?MediaResources           $resources ,
        private readonly ?MediaResourceIdentifiers $identifiers ,
        private readonly bool                      $apply = false
    )
    {
    }

    /**
     * What is kept of a media until its links are made : its record, and the keys of those that hold the same media.
     */
    private const string KEYS  = 'keys' ;
    private const string MEDIA = 'media' ;

    /**
     * How many links are made — or would be.
     */
    public private(set) int $made = 0 ;

    /**
     * The links left aside : their property holds other media, and keeps them.
     *
     * @var list<MediaImportIssue>
     */
    public private(set) array $kept = [] ;

    /**
     * The links left aside : no resource here has their identifier.
     *
     * @var list<MediaImportIssue>
     */
    public private(set) array $lost = [] ;

    /**
     * The links left aside : their property does not take the media.
     *
     * @var list<MediaImportIssue>
     */
    public private(set) array $refused = [] ;

    /**
     * The links to make, by property of a resource.
     *
     * @var array<string, array{resource: string, identifier: int|string, property: string, medias: list<array{name: string, position: int, media: object, keys: list<string>}>}>
     */
    private array $groups = [] ;

    /**
     * Tells a media the archive holds, and where it is used.
     *
     * @param MediaExportEntry $entry What the archive tells of it.
     * @param object           $media Its record here, or the one it would have.
     * @param list<string>     $keys  The keys of the records that hold the same media here, its own among them.
     *
     * @return void
     */
    public function add( MediaExportEntry $entry , object $media , array $keys ) :void
    {
        foreach ( $entry->usages as $usage )
        {
            $resource   = $usage[ MediaManifest::RESOURCE   ] ;
            $identifier = $usage[ MediaManifest::IDENTIFIER ] ;
            $property   = $usage[ MediaManifest::PROPERTY   ] ;

            // The number 505 and the text « 505 » name two resources.

            $id = implode( PHP_EOL , [ $resource , $property , get_debug_type( $identifier ) , $identifier ] ) ;

            $this->groups[ $id ] ??=
            [
                MediaManifest::RESOURCE   => $resource ,
                MediaManifest::IDENTIFIER => $identifier ,
                MediaManifest::PROPERTY   => $property ,
                MediaManifest::MEDIAS     => [] ,
            ] ;

            $this->groups[ $id ][ MediaManifest::MEDIAS ][] =
            [
                Schema::NAME            => $entry->label() ,
                MediaManifest::POSITION => $usage[ MediaManifest::POSITION ] ,
                self::MEDIA             => $media ,
                self::KEYS              => $keys ,
            ] ;
        }
    }

    /**
     * Makes the links told, or counts them.
     *
     * @return void
     *
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function write() :void
    {
        foreach ( $this->groups as $group )
        {
            $type       = $group[ MediaManifest::RESOURCE   ] ;
            $identifier = $group[ MediaManifest::IDENTIFIER ] ;
            $property   = $group[ MediaManifest::PROPERTY   ] ;
            $medias     = $group[ MediaManifest::MEDIAS     ] ;

            usort( $medias , static fn( array $a , array $b ) :int => $a[ MediaManifest::POSITION ] <=> $b[ MediaManifest::POSITION ] ) ;

            $names    = array_column( $medias , Schema::NAME ) ;
            $resource = $this->resources?->get( $type ) ;

            if ( $this->attacher === null || $resource === null )
            {
                $this->refused = [ ...$this->refused , ...self::issues( $names , sprintf( 'The type of resource "%s" holds no media here.' , $type ) , MediaRejection::UNKNOWN_PROPERTY ) ] ;
                continue ;
            }

            $key = $this->identifiers?->keyOf( $resource , $identifier ) ;

            if ( $key === null )
            {
                $this->lost = [ ...$this->lost , ...self::issues( $names , sprintf( 'No resource "%s" is named "%s" here, or several are.' , $type , $identifier ) ) ] ;
                continue ;
            }

            $held   = array_map( self::mediaOf( ... ) , $this->attacher->links( $resource , $key , $property ) ) ;
            $others = array_diff( $held , ...array_column( $medias , self::KEYS ) ) ;

            if ( $others !== [] )
            {
                $this->kept = [ ...$this->kept , ...self::issues( $names , sprintf( 'The property "%s" of "%s" ("%s") already holds another media : it keeps it.' , $property , $type , $identifier ) ) ] ;
                continue ;
            }

            foreach ( $medias as [ Schema::NAME => $name , self::MEDIA => $media , self::KEYS => $keys ] )
            {
                if ( array_intersect( $keys , $held ) !== [] )
                {
                    continue ;
                }

                try
                {
                    $rules = $this->attacher->propertyFor( $resource , $property , $media ) ;

                    if ( count( $held ) >= $rules->max )
                    {
                        $this->refused[] = new MediaImportIssue( $name , sprintf( 'The property "%s" holds %d media at most.' , $rules->key() , $rules->max ) , MediaRejection::PROPERTY_FULL ) ;
                        continue ;
                    }

                    $own = $media->{ Schema::_KEY } ?? null ;
                    $own = is_string( $own ) ? $own : Char::EMPTY ;

                    if ( $this->apply )
                    {
                        $this->attacher->attach( $resource , $key , $property , $own ) ;
                    }

                    $held[] = $own ;
                    $this->made++ ;
                }
                catch ( MediaRejectedException $rejection )
                {
                    $this->refused[] = new MediaImportIssue( $name , $rejection->getMessage() , $rejection->reason ) ;
                }
            }
        }
    }

    /**
     * Returns the same issue for several media.
     *
     * @param list<string> $names
     *
     * @return list<MediaImportIssue>
     */
    private static function issues( array $names , string $message , string $reason = Char::EMPTY ) :array
    {
        return array_map( static fn( string $name ) :MediaImportIssue => new MediaImportIssue( $name , $message , $reason ) , $names ) ;
    }

    /**
     * Returns the key of the media of a link.
     */
    private static function mediaOf( object $link ) :string
    {
        $to = $link->{ Schema::_TO } ?? null ;

        return is_string( $to ) ? substr( $to , (int) strrpos( $to , Char::SLASH ) + 1 ) : Char::EMPTY ;
    }
}
