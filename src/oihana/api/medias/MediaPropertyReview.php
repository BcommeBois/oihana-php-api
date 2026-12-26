<?php

namespace oihana\api\medias ;

use Generator ;

use oihana\api\medias\enums\MediaLinkField ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaPropertyField ;
use oihana\api\medias\enums\MediaUnadmittedReason ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;
use oihana\enums\Char ;
use oihana\exceptions\BindException ;
use oihana\models\interfaces\StreamModel ;

use org\schema\constants\Schema ;

use function oihana\api\medias\helpers\mediaUnadmittedReasons ;
use function oihana\arango\db\binds\aqlBind ;
use function oihana\arango\db\functions\document ;
use function oihana\arango\db\operators\in ;
use function oihana\arango\db\operators\notEqual ;
use function oihana\core\strings\key ;

/**
 * What the properties hold, and which of their media they no longer take.
 *
 * The rules of a property, or those of a catalogue, may change while resources use it : the media already linked stay. This
 * says how many there are, and which ones the rules of today refuse :
 *
 * - {@see holders()} returns the resources that show a media of a property ;
 * - {@see measure()} counts, for several properties in one reading ;
 * - {@see unadmitted()} returns the links of a property to the media it no longer takes, each with its reasons.
 *
 * A property given is not the one stored : the rules it would have can be tried before they are written.
 *
 * ```php
 * $review->measure( [ $photos ] )[ 'products.photos' ] ;
 * // [ 'mediaCount' => 12 , 'trashCount' => 0 , 'unadmittedCount' => 2 , 'unadmittedReasons' => [ 'maxBytes' => 2 ] ]
 * ```
 *
 * The rules are those of {@see mediaUnadmittedReasons()}, asked again when a media is linked, and the place of the media : on a
 * resource that holds more media than `max`, the last ones are refused. A media of the trash is counted apart, and never refused :
 * no resource shows it. A link whose resource or whose media is gone counts for nothing ({@see MediaAttacher::broken()}).
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final readonly class MediaPropertyReview
{
    /**
     * Creates the review.
     *
     * @param StreamModel     $links      The model of the edges of the links.
     * @param string          $medias     The service of the model of the records of the media : each link is read with its media.
     * @param Catalogues|null $catalogues The register of the catalogues ; null leaves the media to the rules of the properties.
     */
    public function __construct
    (
        private StreamModel $links ,
        private string      $medias ,
        private ?Catalogues $catalogues = null
    )
    {
    }

    /**
     * The fields of a link reviewed ; its media holds those of {@see MediaAttacher::MEDIA_FIELDS}.
     */
    public const array FIELDS =
    [
        Schema::_KEY             => Filter::DEFAULT ,
        Schema::_FROM            => Filter::DEFAULT ,
        Schema::_TO              => Filter::DEFAULT ,
        Schema::ADDITIONAL_TYPE  => Filter::DEFAULT ,
        MediaLinkField::PROPERTY => Filter::DEFAULT ,
        MediaLinkField::POSITION => Filter::NUMBER  ,
        MediaLinkField::OWN      => Filter::DEFAULT ,
        MediaLinkField::MEDIA    => Filter::JOIN    ,
    ] ;

    /**
     * Returns the resources that show a media in a property : one of the trash, or one of a closed folder, is shown by none.
     *
     * @param MediaProperty $property The property.
     *
     * @return list<string> The ids of the resources, each once.
     *
     * @throws BindException
     */
    public function holders( MediaProperty $property ) :array
    {
        $holders = [] ;

        foreach ( $this->read( [ $property ] ) as [ , $link , $media ] )
        {
            if ( ( $media->{ MediaProp::TRASHED } ?? null ) === null && ( $media->{ MediaProp::CLOSED_IN } ?? null ) === null )
            {
                $holders[ self::text( $link->{ Schema::_FROM } ?? null ) ] = true ;
            }
        }

        return array_keys( $holders ) ;
    }

    /**
     * Counts the media of several properties, those of the trash, and those the properties no longer take.
     *
     * @param list<MediaProperty> $properties The properties, with the rules to ask.
     *
     * @return array<string, array{mediaCount: int, trashCount: int, unadmittedCount: int, unadmittedReasons: array<string, int>}>
     *         By key of property, in the order given ; a media refused for two reasons counts in both, once in `unadmittedCount`.
     *
     * @throws BindException
     */
    public function measure( array $properties ) :array
    {
        $places = [] ;
        $trash  = [] ;

        foreach ( $this->read( $properties ) as [ $property , $link , $media ] )
        {
            $key = $property->key() ;

            if ( ( $media->{ MediaProp::TRASHED } ?? null ) !== null )
            {
                $trash[ $key ] = ( $trash[ $key ] ?? 0 ) + 1 ;
                continue ;
            }

            $places[ $key ][ self::text( $link->{ Schema::_FROM } ?? null ) ][] =
            [
                self::position( $link ) ,
                self::text( $link->{ Schema::_KEY } ?? null ) ,
                mediaUnadmittedReasons( $property , $media , $this->catalogues ) ,
            ] ;
        }

        $measures = [] ;

        foreach ( $properties as $property )
        {
            $key        = $property->key() ;
            $medias     = 0 ;
            $unadmitted = 0 ;
            $byReason   = [] ;

            foreach ( $places[ $key ] ?? [] as $links )
            {
                sort( $links ) ;

                foreach ( $links as $rank => [ , , $reasons ] )
                {
                    $reasons = self::ranked( $reasons , $rank , $property ) ;

                    $medias++ ;

                    $unadmitted += $reasons === [] ? 0 : 1 ;

                    foreach ( $reasons as $reason )
                    {
                        $byReason[ $reason ] = ( $byReason[ $reason ] ?? 0 ) + 1 ;
                    }
                }
            }

            ksort( $byReason ) ;

            $measures[ $key ] =
            [
                MediaPropertyField::MEDIA_COUNT        => $medias ,
                MediaPropertyField::TRASH_COUNT        => $trash[ $key ] ?? 0 ,
                MediaPropertyField::UNADMITTED_COUNT   => $unadmitted ,
                MediaPropertyField::UNADMITTED_REASONS => $byReason ,
            ] ;
        }

        return $measures ;
    }

    /**
     * Returns the links of a property to the media it no longer takes.
     *
     * @param MediaProperty        $property The property, with the rules to ask.
     * @param array<string, mixed> $fields   The fields of the media to read besides those the rules ask, by name.
     *
     * @return list<object> The links, with the fields of {@see self::FIELDS} and their {@see MediaLinkField::REASONS}, by resource
     *                      and position.
     *
     * @throws BindException
     */
    public function unadmitted( MediaProperty $property , array $fields = [] ) :array
    {
        $places = [] ;

        foreach ( $this->read( [ $property ] , $fields ) as [ , $link , $media ] )
        {
            if ( ( $media->{ MediaProp::TRASHED } ?? null ) === null )
            {
                $places[ self::text( $link->{ Schema::_FROM } ?? null ) ][] = [ $link , mediaUnadmittedReasons( $property , $media , $this->catalogues ) ] ;
            }
        }

        ksort( $places , SORT_NATURAL ) ;

        $unadmitted = [] ;

        foreach ( $places as $links )
        {
            usort
            (
                $links ,
                static fn( array $a , array $b ) :int =>
                    [ self::position( $a[ 0 ] ) , self::text( $a[ 0 ]->{ Schema::_KEY } ?? null ) ]
                    <=>
                    [ self::position( $b[ 0 ] ) , self::text( $b[ 0 ]->{ Schema::_KEY } ?? null ) ]
            ) ;

            foreach ( $links as $rank => [ $link , $reasons ] )
            {
                $reasons = self::ranked( $reasons , $rank , $property ) ;

                if ( $reasons !== [] )
                {
                    $refused = (object) get_object_vars( $link ) ;

                    $refused->{ MediaLinkField::REASONS } = $reasons ;

                    $unadmitted[] = $refused ;
                }
            }
        }

        return $unadmitted ;
    }

    /**
     * Returns the position of a link in its property.
     *
     * @param object $link The link.
     */
    private static function position( object $link ) :int
    {
        $position = $link->{ MediaLinkField::POSITION } ?? null ;

        return is_int( $position ) || is_float( $position ) ? (int) $position : 0 ;
    }

    /**
     * Adds to the reasons of a media the one of its place, when it comes after the most media the property holds.
     *
     * @param list<string>  $reasons  The reasons of the media itself.
     * @param int           $rank     Its place among the media of the resource, out of the trash, from 0.
     * @param MediaProperty $property The property.
     *
     * @return list<string>
     */
    private static function ranked( array $reasons , int $rank , MediaProperty $property ) :array
    {
        if ( $rank >= $property->max )
        {
            $reasons[] = MediaUnadmittedReason::MAX ;

            sort( $reasons ) ;
        }

        return $reasons ;
    }

    /**
     * Reads the links of several properties, one at a time, each with its property and its media.
     *
     * @param list<MediaProperty>  $properties The properties.
     * @param array<string, mixed> $fields     The fields of the media to read besides {@see MediaAttacher::MEDIA_FIELDS}.
     *
     * @return Generator<int, array{MediaProperty, object, object}>
     *
     * @throws BindException
     */
    private function read( array $properties , array $fields = [] ) :Generator
    {
        if ( $properties === [] )
        {
            return ;
        }

        $byKey = array_combine( array_map( static fn( MediaProperty $property ) :string => $property->key() , $properties ) , $properties ) ;
        $types = array_values( array_unique( array_map( static fn( MediaProperty $property ) :string => $property->resource , $properties ) ) ) ;
        $names = array_values( array_unique( array_map( static fn( MediaProperty $property ) :string => $property->name     , $properties ) ) ) ;
        $binds = [] ;

        $links = $this->links->stream
        ([
            Arango::CONDITIONS =>
            [
                in( key( Schema::ADDITIONAL_TYPE  , AQL::DOC ) , aqlBind( $types , $binds , MediaAttacher::BIND_TYPE     ) ) ,
                in( key( MediaLinkField::PROPERTY , AQL::DOC ) , aqlBind( $names , $binds , MediaAttacher::BIND_PROPERTY ) ) ,
                notEqual( document( key( Schema::_FROM , AQL::DOC ) ) , AQL::NULL ) ,
            ] ,
            Arango::BINDS        => $binds ,
            Arango::QUERY_FIELDS => self::FIELDS ,
            Arango::JOINS        =>
            [
                MediaLinkField::MEDIA =>
                [
                    AQL::MODEL     => $this->medias ,
                    AQL::KEY       => Schema::_ID ,
                    Arango::SOURCE => Schema::_TO ,
                    AQL::FIELDS    => [ ...$fields , ...MediaAttacher::MEDIA_FIELDS ] ,
                ] ,
            ] ,
        ]) ;

        foreach ( $links as $link )
        {
            if ( !is_object( $link ) )
            {
                continue ;
            }

            $media    = $link->{ MediaLinkField::MEDIA } ?? null ;
            $property = $byKey[ self::text( $link->{ Schema::ADDITIONAL_TYPE } ?? null ) . MediaProperty::SEPARATOR . self::text( $link->{ MediaLinkField::PROPERTY } ?? null ) ] ?? null ;

            if ( $property !== null && ( is_array( $media ) || is_object( $media ) ) )
            {
                yield [ $property , $link , (object) $media ] ;
            }
        }
    }

    /**
     * Returns a value as a text, empty when it is none.
     *
     * @param mixed $value The value.
     */
    private static function text( mixed $value ) :string
    {
        return is_string( $value ) ? $value : Char::EMPTY ;
    }
}
