<?php

namespace oihana\api\medias ;

use InvalidArgumentException ;
use JsonException ;

use oihana\api\medias\enums\MediaPropertyField ;
use oihana\arango\enums\Arango ;
use oihana\exceptions\BindException ;
use oihana\files\exceptions\DirectoryException ;
use oihana\files\exceptions\FileException ;
use oihana\models\interfaces\DeleteModel ;

use org\schema\constants\Schema ;

use function oihana\api\medias\helpers\mediaDocumentFields ;
use function oihana\files\writeFileAtomic ;

/**
 * The way out of a property of media that resources still use : its links are written in a file, then removed at once, and
 * the property goes.
 *
 * The route removes only a property without a link ; this one is for the command, once someone said yes. A media leaves with
 * its links when the rule of the property says so ({@see MediaReleaser}), but to the trash at most, even when that rule
 * erases : one gesture touches many resources, and it must be possible to come back on it.
 *
 * It also cleans the links of a property that is no longer there. A property the application needs is never destroyed : its
 * flag is cleared first ({@see MediaProperties::system()}).
 *
 * ```php
 * $destroyer->plan( 'shops.photos' ) ;                       // [ 'property' => true , 'links' => 12 , 'medias' => 9 , 'released' => 2 ]
 * $destroyer->destroy( 'shops.photos' , 'backup.json' ) ;    // the same, once it is done
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final readonly class MediaPropertyDestroyer
{
    /**
     * Creates the way out.
     *
     * @param MediaProperties $properties The properties.
     * @param DeleteModel     $model      The model of the properties, which removes a document.
     * @param MediaAttacher   $attacher   The links between the media and the resources.
     * @param MediaReleaser   $releaser   What becomes of the media of the links removed.
     */
    public function __construct
    (
        private MediaProperties $properties ,
        private DeleteModel     $model      ,
        private MediaAttacher   $attacher   ,
        private MediaReleaser   $releaser
    )
    {
    }

    /**
     * The options of the JSON of the file : indented, slashes and accents as they are, an error thrown.
     */
    public const int JSON = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ;

    /**
     * The name of the links, in the file ; of their count in what {@see plan()} and {@see destroy()} return.
     */
    public const string LINKS = 'links' ;

    /**
     * The name of the count of the media the links hold.
     */
    public const string MEDIAS = 'medias' ;

    /**
     * The name of the property, in the file ; of whether it was there in what {@see plan()} and {@see destroy()} return.
     */
    public const string PROPERTY = 'property' ;

    /**
     * The name of the count of the media that go to the trash.
     */
    public const string RELEASED = 'released' ;

    /**
     * Writes a property and its links in a JSON file, removes the links, sends to the trash the media that leave with them,
     * then removes the property. Nothing is removed when the file cannot be written.
     *
     * A run that stops halfway is run again : the property goes last.
     *
     * @param string $key  The key of the property : `shops.photos`.
     * @param string $file The file.
     *
     * @return array{property: bool, links: int, medias: int, released: int}|null What is removed ; null when no property has the
     *                                                                            key, nor any link.
     *
     * @throws BindException
     * @throws DirectoryException       When the directory of the file cannot be used.
     * @throws FileException            When the file cannot be written.
     * @throws InvalidArgumentException When the application needs the property.
     * @throws JsonException            When the property cannot be written as JSON.
     */
    public function destroy( string $key , string $file ) :?array
    {
        [ $document , $links ] = $this->read( $key ) ;

        if ( $document === null && $links === [] )
        {
            return null ;
        }

        writeFileAtomic
        (
            $file ,
            json_encode
            (
                [
                    self::PROPERTY => $document === null ? null : array_intersect_key( mediaDocumentFields( $document ) , MediaProperties::FIELDS ) ,
                    self::LINKS    => array_map( static fn( object $link ) :array => array_intersect_key( mediaDocumentFields( $link ) , MediaAttacher::HELD_FIELDS ) , $links ) ,
                ] ,
                self::JSON
            ) . PHP_EOL
        ) ;

        $this->attacher->discard( $links ) ;

        $released = $this->releaser->release( $links , erase : false ) ;

        if ( $document !== null )
        {
            $this->model->delete( [ Arango::VALUE => $key ] ) ;
        }

        return self::told( $document , $links , $released ) ;
    }

    /**
     * Tells what {@see destroy()} would remove, writing nothing.
     *
     * @param string $key The key of the property.
     *
     * @return array{property: bool, links: int, medias: int, released: int}|null Null when no property has the key, nor any link.
     *
     * @throws BindException
     * @throws InvalidArgumentException When the application needs the property.
     */
    public function plan( string $key ) :?array
    {
        [ $document , $links ] = $this->read( $key ) ;

        return $document === null && $links === []
             ? null
             : self::told( $document , $links , $this->releaser->releasable( $links , erase : false ) ) ;
    }

    /**
     * Reads a property and all its links.
     *
     * @return array{0: object|null, 1: list<object>}
     *
     * @throws BindException
     * @throws InvalidArgumentException When the application needs the property.
     */
    private function read( string $key ) :array
    {
        $document = $this->properties->find( $key ) ;

        if ( ( $document->{ MediaPropertyField::SYSTEM } ?? false ) === true )
        {
            throw new InvalidArgumentException( sprintf( 'The application needs the property "%s" : clear its flag first.' , $key ) ) ;
        }

        [ $resource , $name ] = [ ...explode( MediaProperty::SEPARATOR , $key , 2 ) , '' ] ;

        return [ $document , $name === '' ? [] : $this->attacher->held( $resource , $name ) ] ;
    }

    /**
     * Counts what goes.
     *
     * @param object|null              $document The property.
     * @param list<object>             $links    Its links.
     * @param array<array-key, string> $released What becomes of the media that leave, by key.
     *
     * @return array{property: bool, links: int, medias: int, released: int}
     */
    private static function told( ?object $document , array $links , array $released ) :array
    {
        $medias = array_map( static fn( object $link ) :mixed => $link->{ Schema::_TO } ?? null , $links ) ;

        return
        [
            self::PROPERTY => $document !== null ,
            self::LINKS    => count( $links ) ,
            self::MEDIAS   => count( array_unique( $medias , SORT_REGULAR ) ) ,
            self::RELEASED => count( $released ) ,
        ] ;
    }
}
