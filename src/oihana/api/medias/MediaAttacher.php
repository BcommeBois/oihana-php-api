<?php

namespace oihana\api\medias ;

use InvalidArgumentException ;

use oihana\api\medias\enums\MediaLinkField ;
use oihana\api\medias\enums\MediaOrigin ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaRejection ;
use oihana\api\medias\exceptions\MediaRejectedException ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;
use oihana\enums\Char ;
use oihana\enums\Output ;
use oihana\exceptions\BindException ;
use oihana\models\interfaces\CountModel ;
use oihana\models\interfaces\DeleteModel ;
use oihana\models\interfaces\GetModel ;
use oihana\models\interfaces\InsertModel ;
use oihana\models\interfaces\ListModel ;
use oihana\models\interfaces\UpdateModel ;

use org\schema\constants\Schema ;

use function oihana\api\medias\helpers\mediaBrokenLinkCondition ;
use function oihana\api\medias\helpers\mediaFormat ;
use function oihana\arango\db\binds\aqlBind ;
use function oihana\arango\db\functions\document ;
use function oihana\arango\db\functions\length ;
use function oihana\arango\db\operators\equal ;
use function oihana\arango\db\operators\in ;
use function oihana\arango\db\operators\notEqual ;
use function oihana\core\strings\key ;

/**
 * The links between the media and the resources : a media is put in a property of a resource — the `photos` of a
 * shop — by an edge from the resource to the media, which holds the property, the position and who set it.
 *
 * - {@see attach()} links a media, {@see replace()} replaces the media of a property of one media, {@see clear()} empties a
 *   property ; {@see assertReplaceable()} tells first whether these two would be refused ;
 * - {@see move()} changes the place of a link, {@see detach()} removes it — the media stays in the media library ;
 * - {@see links()} reads the links of a resource, {@see usages()} those of a media, {@see count()} those of a property ;
 * - {@see medias()} reads the media of a property of one media on several resources ;
 * - {@see uses()} reads the links of several media to the resources still there, {@see assertReleasable()} refuses to take
 *   away media a resource uses ;
 * - {@see sync()} sets the links of a source — a connector —, {@see detachMedia()} removes those of a media purged ;
 * - {@see broken()} reads the links whose resource or media is gone, {@see detachBroken()} removes them ;
 * - {@see held()} reads every link of a property, {@see discard()} removes them at once, {@see counts()} counts those of each
 *   property, even one that is no longer there.
 *
 * Every link names who set it (`origin`) : {@see MediaOrigin::MANUAL} through the routes, or the name of a source. A
 * link is moved or removed only by its own origin : else {@see MediaRejection::MANAGED_BY_SOURCE}. The positions of a
 * property run from 0, without a gap.
 *
 * ```php
 * $attacher = new MediaAttacher( $links , $medias , $properties , 'medias' ) ;
 *
 * $attacher->attach( $shops , '12' , 'photos' , '1048576' , author : 'u42' ) ;
 * $attacher->links( $shops , '12' , 'photos' ) ; // the links of the gallery, in their order
 * ```
 *
 * A refusal throws a {@see MediaRejectedException}, whose reason says why : {@see MediaRejection::UNKNOWN_PROPERTY},
 * {@see MediaRejection::INACTIVE_PROPERTY}, {@see MediaRejection::UNKNOWN_MEDIA}, {@see MediaRejection::NOT_ADMITTED},
 * {@see MediaRejection::ALREADY_ATTACHED}, {@see MediaRejection::PROPERTY_FULL}, {@see MediaRejection::MANAGED_BY_SOURCE}.
 *
 * A media its catalogue no longer takes ({@see Catalogue::takes()}) keeps the links it has, but is not linked
 * again : {@see MediaRejection::NOT_ADMITTED}, before the rules of the property. A rule only decides what comes after it : the
 * media a property already holds is given to {@see replace()} again without being checked.
 *
 * Whether the resource exists, and whether the caller may read the media, are asked before : a link holds only keys.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final readonly class MediaAttacher
{
    /**
     * Creates the links.
     *
     * @param CountModel&DeleteModel&InsertModel&ListModel&UpdateModel $links      The model of the edges of the links.
     * @param GetModel                                                   $medias     The model of the records of the media.
     * @param MediaProperties                                            $properties The properties of the types of resource.
     * @param string                                                     $collection The collection of the records, for the end of an edge.
     * @param Catalogues|null                                            $catalogues The register of the catalogues : a media
     *                                                                               whose type its catalogue no longer takes
     *                                                                               is not linked again ; null leaves it to
     *                                                                               the rules of the property.
     */
    public function __construct
    (
        private CountModel&DeleteModel&InsertModel&ListModel&UpdateModel $links ,
        private GetModel                                                 $medias ,
        private MediaProperties                                          $properties ,
        private string                                                   $collection ,
        private ?Catalogues                                              $catalogues = null
    )
    {
    }

    /**
     * The bind variable of the start of the edges : the resource.
     */
    public const string BIND_FROM = 'mediaLinksFrom' ;

    /**
     * The bind variable of the ends of the edges, when several media are read at once.
     */
    public const string BIND_MEDIAS = 'mediaLinksMedias' ;

    /**
     * The bind variable of the name of a property.
     */
    public const string BIND_PROPERTY = 'mediaLinksProperty' ;

    /**
     * The bind variable of the end of the edges : the media.
     */
    public const string BIND_TO = 'mediaLinksTo' ;

    /**
     * The bind variable of the type of resource.
     */
    public const string BIND_TYPE = 'mediaLinksType' ;

    /**
     * The variable of the count of the links, in what {@see counts()} reads.
     */
    public const string COUNT = 'count' ;

    /**
     * The fields of a link read. Its `author` is a join : the model of the links spreads
     * {@see \oihana\api\medias\helpers\mediaAccountJoins()} in its `AQL::JOINS`.
     */
    public const array FIELDS =
    [
        Schema::_KEY             => Filter::DEFAULT  ,
        Schema::_FROM            => Filter::DEFAULT  ,
        Schema::_TO              => Filter::DEFAULT  ,
        Schema::ADDITIONAL_TYPE  => Filter::DEFAULT  ,
        MediaLinkField::PROPERTY => Filter::DEFAULT  ,
        MediaLinkField::POSITION => Filter::NUMBER   ,
        MediaLinkField::ORIGIN   => Filter::DEFAULT  ,
        MediaLinkField::OWN      => Filter::DEFAULT  ,
        Schema::AUTHOR           => Filter::JOIN     ,
        Schema::CREATED          => Filter::DATETIME ,
        Schema::MODIFIED         => Filter::DATETIME ,
    ] ;

    /**
     * The fields of a link as it is written, to keep it in a file : those of {@see self::FIELDS}, its `author` the key of a user.
     */
    public const array HELD_FIELDS =
    [
        ...self::FIELDS ,
        Schema::AUTHOR => Filter::DEFAULT ,
    ] ;

    /**
     * The fields of a record read before it is linked.
     */
    public const array MEDIA_FIELDS =
    [
        Schema::_KEY            => Filter::DEFAULT  ,
        Schema::ADDITIONAL_TYPE => Filter::DEFAULT  ,
        Schema::CONTENT_SIZE    => Filter::NUMBER   ,
        Schema::ENCODING_FORMAT => Filter::DEFAULT  ,
        Schema::HEIGHT          => Filter::NUMBER   ,
        Schema::WIDTH           => Filter::NUMBER   ,
        MediaProp::CATALOGUE    => Filter::DEFAULT  ,
        MediaProp::CLOSED_IN    => Filter::DEFAULT  ,
        MediaProp::NATURE       => Filter::DEFAULT  ,
        MediaProp::SOURCE       => Filter::DEFAULT  ,
        MediaProp::TRASHED      => Filter::DATETIME ,
    ] ;

    /**
     * The fields of a record that tell who sent it ({@see assertOwnable()}).
     */
    public const array SENDER_FIELDS =
    [
        Schema::_KEY   => Filter::DEFAULT ,
        Schema::AUTHOR => Filter::DEFAULT ,
        Schema::OWNER  => Filter::DEFAULT ,
    ] ;

    /**
     * The fields of a link that tell a use ({@see uses()}).
     */
    public const array USE_FIELDS =
    [
        Schema::_KEY             => Filter::DEFAULT ,
        Schema::_FROM            => Filter::DEFAULT ,
        Schema::_TO              => Filter::DEFAULT ,
        Schema::ADDITIONAL_TYPE  => Filter::DEFAULT ,
        MediaLinkField::POSITION => Filter::NUMBER  ,
        MediaLinkField::PROPERTY => Filter::DEFAULT ,
    ] ;

    /**
     * Refuses to say that a media of the media library was sent for a resource ({@see MediaLinkField::OWN}) : such a media may
     * leave the media library with its resource, whoever removes the resource. So it is one the caller sent — its author and
     * its owner —, and nothing else uses it : else {@see MediaRejection::NOT_OWN}. What the property of the resource already
     * holds does not count.
     *
     * @param MediaResource $resource The type of the resource.
     * @param string        $id       The key of the resource.
     * @param string        $property The name of the property.
     * @param string        $media    The key of the media.
     * @param string|null   $account  The key of the user who says so ; null for a service, which never may.
     *
     * @return void
     *
     * @throws BindException
     * @throws InvalidArgumentException When the key of the resource cannot be read.
     * @throws MediaRejectedException   When the media is not one the caller sent, or is used elsewhere.
     */
    public function assertOwnable( MediaResource $resource , string $id , string $property , string $media , ?string $account ) :void
    {
        $from   = $this->from( $resource , $id ) ;
        $record = $account === null || $media === Char::EMPTY ? null : $this->medias->get
        ([
            Arango::KEY          => Schema::_KEY ,
            Arango::QUERY_FIELDS => self::SENDER_FIELDS ,
            Arango::VALUE        => $media ,
        ]) ;

        if ( !is_object( $record ) || ( $record->{ Schema::AUTHOR } ?? null ) !== $account || ( $record->{ Schema::OWNER } ?? null ) !== $account )
        {
            throw self::reject( MediaRejection::NOT_OWN , sprintf( 'The media "%s" was not sent by the caller : it is linked as one of the media library.' , $media ) ) ;
        }

        $elsewhere = static fn( object $use ) :bool => ( $use->{ Schema::_FROM } ?? null ) !== $from || ( $use->{ MediaLinkField::PROPERTY } ?? null ) !== $property ;

        if ( array_any( $this->uses( [ $media ] ) , $elsewhere ) )
        {
            throw self::reject( MediaRejection::NOT_OWN , sprintf( 'The media "%s" is used elsewhere : it is linked as one of the media library.' , $media ) ) ;
        }
    }

    /**
     * Refuses to take away media the resources use ({@see uses()}) : what puts them in the trash, or stops them from being
     * shown, asks it first.
     *
     * - A media in a property that needs it ({@see MediaProperty::$required}) is never taken away :
     *   {@see MediaRejection::REQUIRED_PROPERTY}, whether the caller confirms or not.
     * - Any other media used is taken away when the caller confirms it : else {@see MediaRejection::USED}.
     *
     * Each refusal tells how many links it comes from, in the detail `count` : those of the properties that need their
     * media, or all of them.
     *
     * ```php
     * $attacher->assertReleasable( [ '1048576' ] ) ;                    // throws : used, count 2
     * $attacher->assertReleasable( [ '1048576' ] , confirmed : true ) ; // nothing, unless a property needs it
     * ```
     *
     * @param list<string> $medias    The keys of the media.
     * @param bool         $confirmed Whether the caller confirms it.
     *
     * @return void
     *
     * @throws BindException
     * @throws InvalidArgumentException When the document of a property cannot be read.
     * @throws MediaRejectedException   When a media is used, or needed.
     */
    public function assertReleasable( array $medias , bool $confirmed = false ) :void
    {
        $uses     = $this->uses( $medias ) ;
        $needed   = [] ;
        $required = [] ;

        foreach ( $uses as $use )
        {
            $type = self::text( $use->{ Schema::ADDITIONAL_TYPE  } ?? null ) ;
            $name = self::text( $use->{ MediaLinkField::PROPERTY } ?? null ) ;
            $key  = $type . MediaProperty::SEPARATOR . $name ;

            $required[ $key ] ??= $this->requires( $type , $name ) ;

            if ( $required[ $key ] )
            {
                $needed[] = $use ;
            }
        }

        if ( $needed !== [] )
        {
            throw new MediaRejectedException
            (
                MediaRejection::REQUIRED_PROPERTY ,
                Char::EMPTY ,
                sprintf( 'Used %d time(s) by a property that needs its media (%s) : replace it there first.' , count( $needed ) , implode( ', ' , array_keys( array_filter( $required ) ) ) ) ,
                details : [ Output::COUNT => count( $needed ) ]
            ) ;
        }

        if ( $uses !== [] && !$confirmed )
        {
            throw new MediaRejectedException
            (
                MediaRejection::USED ,
                Char::EMPTY ,
                sprintf( 'Used %d time(s), and no longer shown there : confirm it with ?force=true.' , count( $uses ) ) ,
                details : [ Output::COUNT => count( $uses ) ]
            ) ;
        }
    }

    /**
     * Refuses what {@see replace()}, or {@see clear()}, would refuse, writing nothing : a resource written with one of its media
     * asks it first, so that a media refused leaves the whole resource as it was.
     *
     * ```php
     * $attacher->assertReplaceable( $shops , '12' , 'logo' , '1048576' ) ; // before the shop is written
     * $attacher->replace( $shops , '12' , 'logo' , '1048576' ) ;           // after
     * ```
     *
     * @param MediaResource     $resource   The type of the resource.
     * @param string|null       $id         The key of the resource ; null when it is about to be created : it holds no media yet.
     * @param string            $property   The name of the property, of one media.
     * @param string|null       $media      The key of the media ; null to empty the property.
     * @param string            $origin     Who replaces it.
     * @param list<string>|null $catalogues The catalogues the caller reads ; null for all. A new media of another one is refused
     *                                      as one that does not exist.
     *
     * @return void
     *
     * @throws BindException
     * @throws InvalidArgumentException When the key of the resource, or the document of the property, cannot be read.
     * @throws MediaRejectedException   When the media would be refused.
     */
    public function assertReplaceable
    (
        MediaResource $resource ,
        ?string       $id ,
        string        $property ,
        ?string       $media ,
        string        $origin     = MediaOrigin::MANUAL ,
        ?array        $catalogues = null
    )
    :void
    {
        if ( $media === null )
        {
            $this->clearable( $resource , $id , $property , $origin ) ;
        }
        else
        {
            $this->replacement( $resource , $id , $property , $media , $origin , $catalogues ) ;
        }
    }

    /**
     * Links a media to a property of a resource.
     *
     * The property is one of the type, and takes new media ; the media is there, out of the trash, and the property
     * takes it ({@see MediaProperty::refusal()}) ; it is not linked to the property already, and the property is not
     * full. The link goes at `position` — at the end when null, and never beyond it —, the links after it move down.
     *
     * @param MediaResource $resource The type of the resource.
     * @param string        $id       The key of the resource.
     * @param string        $property The name of the property.
     * @param string        $media    The key of the media.
     * @param int|null      $position Its place, from 0 ; null at the end.
     * @param string        $origin   Who sets it : {@see MediaOrigin::MANUAL}, or the name of a source.
     * @param string|null   $author   The account that sets it.
     * @param bool          $own      Whether the file was sent for the resource ({@see MediaLinkField::OWN}). It is asked before,
     *                                for a media of the media library ({@see assertOwnable()}).
     *
     * @return object The link.
     *
     * @throws BindException
     * @throws InvalidArgumentException When the key of the resource cannot be read.
     * @throws MediaRejectedException   When the link is refused.
     */
    public function attach
    (
        MediaResource $resource ,
        string        $id ,
        string        $property ,
        string        $media ,
        ?int          $position = null ,
        string        $origin   = MediaOrigin::MANUAL ,
        ?string       $author   = null ,
        bool          $own      = false
    )
    :object
    {
        $from  = $this->from( $resource , $id ) ;
        $rules = $this->admitted( $resource , $property , $media ) ;
        $links = $this->ordered( $from , $property ) ;
        $to    = $this->to( $media ) ;

        if ( array_any( $links , static fn( object $link ) :bool => ( $link->{ Schema::_TO } ?? null ) === $to ) )
        {
            throw self::reject( MediaRejection::ALREADY_ATTACHED , sprintf( 'The media "%s" is already in the property "%s".' , $media , $rules->key() ) ) ;
        }

        if ( count( $links ) >= $rules->max )
        {
            throw self::reject( MediaRejection::PROPERTY_FULL , sprintf( 'The property "%s" holds %d media at most.' , $rules->key() , $rules->max ) ) ;
        }

        $place = max( 0 , min( $position ?? count( $links ) , count( $links ) ) ) ;

        $link = $this->links->insert
        ([
            Arango::DOC =>
            [
                Schema::_FROM            => $from ,
                Schema::_TO              => $to ,
                Schema::ADDITIONAL_TYPE  => $resource->key ,
                MediaLinkField::PROPERTY => $property ,
                MediaLinkField::POSITION => $place ,
                MediaLinkField::ORIGIN   => $origin ,
                MediaLinkField::OWN      => $own ,
                Schema::AUTHOR           => $author ,
            ] ,
        ]) ;

        if ( !is_object( $link ) )
        {
            throw self::reject( MediaRejection::UNKNOWN_MEDIA , sprintf( 'The media "%s" could not be linked.' , $media ) ) ;
        }

        array_splice( $links , $place , 0 , [ $link ] ) ;

        $this->renumber( $links ) ;

        return $link ;
    }

    /**
     * Returns the broken links : those whose resource, or whose media, is no longer there — a resource removed without
     * its model, a record removed without the way out ({@see mediaBrokenLinkCondition()}).
     *
     * @param string|null $type The key of a type of resource ; null for every type.
     *
     * @return list<object> The links, with the fields of {@see self::FIELDS}.
     *
     * @throws BindException
     */
    public function broken( ?string $type = null ) :array
    {
        $binds      = [] ;
        $conditions = [ mediaBrokenLinkCondition() ] ;

        if ( $type !== null )
        {
            $conditions[] = equal( key( Schema::ADDITIONAL_TYPE , AQL::DOC ) , aqlBind( $type , $binds , self::BIND_TYPE ) ) ;
        }

        return $this->read
        ([
            Arango::CONDITIONS   => $conditions ,
            Arango::BINDS        => $binds ,
            Arango::QUERY_FIELDS => self::FIELDS ,
        ]) ;
    }

    /**
     * Empties a property of a resource. The media stay in the media library : what becomes of them is asked after, with the
     * links removed ({@see MediaReleaser::release()}).
     *
     * A property that is empty already is left as it is, whatever its rules.
     *
     * @param MediaResource $resource The type of the resource.
     * @param string        $id       The key of the resource.
     * @param string        $property The name of the property.
     * @param string        $origin   Who empties it : only the origin of the links may.
     *
     * @return list<object> The links removed, with the fields of {@see self::FIELDS}.
     *
     * @throws BindException
     * @throws InvalidArgumentException When the key of the resource, or the document of the property, cannot be read.
     * @throws MediaRejectedException   When a link was set by another origin, or the property needs its media.
     */
    public function clear( MediaResource $resource , string $id , string $property , string $origin = MediaOrigin::MANUAL ) :array
    {
        $links = $this->clearable( $resource , $id , $property , $origin ) ;

        $this->delete( $links ) ;

        return $links ;
    }

    /**
     * Counts the links of a property, on every resource of its type.
     *
     * @param MediaProperty $property The property.
     *
     * @return int
     *
     * @throws BindException
     */
    public function count( MediaProperty $property ) :int
    {
        $binds = [] ;

        return $this->links->count
        ([
            Arango::CONDITIONS =>
            [
                equal( key( Schema::ADDITIONAL_TYPE  , AQL::DOC ) , aqlBind( $property->resource , $binds , self::BIND_TYPE     ) ) ,
                equal( key( MediaLinkField::PROPERTY , AQL::DOC ) , aqlBind( $property->name     , $binds , self::BIND_PROPERTY ) ) ,
            ] ,
            Arango::BINDS => $binds ,
        ]) ;
    }

    /**
     * Counts the links of each property, on every resource of its type — a property that is no longer there too, when it has
     * links left.
     *
     * @return array<string, int> The links, by key of property ; a property without a link is not named.
     */
    public function counts() :array
    {
        $rows = $this->links->list
        ([
            Arango::COLLECT =>
            [
                AQL::ASSIGN =>
                [
                    Schema::ADDITIONAL_TYPE  => key( Schema::ADDITIONAL_TYPE  , AQL::DOC ) ,
                    MediaLinkField::PROPERTY => key( MediaLinkField::PROPERTY , AQL::DOC ) ,
                ] ,
                AQL::AGGREGATE => [ self::COUNT => length( 1 ) ] ,
            ] ,
        ]) ;

        $counts = [] ;

        foreach ( $rows as $row )
        {
            if ( is_object( $row ) )
            {
                $key = self::text( $row->{ Schema::ADDITIONAL_TYPE } ?? null ) . MediaProperty::SEPARATOR . self::text( $row->{ MediaLinkField::PROPERTY } ?? null ) ;

                $counts[ $key ] = self::integer( $row->{ self::COUNT } ?? null ) ?? 0 ;
            }
        }

        ksort( $counts ) ;

        return $counts ;
    }

    /**
     * Removes a link of a property of a resource, the links after it move up. The media stays in the media library : what
     * becomes of it is asked after, with the link removed ({@see MediaReleaser::release()}).
     *
     * @param MediaResource $resource The type of the resource.
     * @param string        $id       The key of the resource.
     * @param string        $property The name of the property.
     * @param string        $link     The key of the link.
     * @param string        $origin   Who removes it : only the origin of the link may.
     * @param list<object>  $removed  Set to the links removed.
     *
     * @param-out list<object> $removed
     *
     * @return bool False when the property of the resource has no link of this key.
     *
     * @throws BindException
     * @throws InvalidArgumentException When the key of the resource, or the document of the property, cannot be read.
     * @throws MediaRejectedException   When the link was set by another origin, or is the last one of a property that needs
     *                                  its media.
     */
    public function detach( MediaResource $resource , string $id , string $property , string $link , string $origin = MediaOrigin::MANUAL , array &$removed = [] ) :bool
    {
        $removed = [] ;

        $links = $this->ordered( $this->from( $resource , $id ) , $property ) ;
        $index = $this->indexOf( $links , $link , $origin ) ;

        if ( $index === null )
        {
            return false ;
        }

        if ( count( $links ) === 1 )
        {
            $this->assertEmptiable( $resource , $property , 1 ) ;
        }

        $this->links->delete( [ Arango::VALUE => $link ] ) ;

        $removed = array_splice( $links , $index , 1 ) ;

        $this->renumber( $links ) ;

        return true ;
    }

    /**
     * Removes the broken links ({@see broken()}) ; the links after them, in a property whose resource is still there,
     * move up.
     *
     * @param string|null  $type    The key of a type of resource ; null for every type.
     * @param list<object> $removed Set to the links removed.
     *
     * @param-out list<object> $removed
     *
     * @return int How many links were removed.
     *
     * @throws BindException
     */
    public function detachBroken( ?string $type = null , array &$removed = [] ) :int
    {
        $removed = $this->broken( $type ) ;

        return $this->remove( $removed ) ;
    }

    /**
     * Removes every link of a media — before the media is purged —, whatever set them ; the links after them move up.
     *
     * @param string $media The key of the media.
     *
     * @return int How many links were removed.
     *
     * @throws BindException
     */
    public function detachMedia( string $media ) :int
    {
        return $this->remove( $this->usages( $media ) ) ;
    }

    /**
     * Removes every link of a resource — it is gone —, whatever set them, those of the properties that need their media too.
     *
     * @param MediaResource $resource The type of the resource.
     * @param string        $id       The key of the resource.
     *
     * @return list<object> The links removed, with the fields of {@see self::FIELDS}.
     *
     * @throws BindException
     * @throws InvalidArgumentException When the key of the resource cannot be read.
     */
    public function detachResource( MediaResource $resource , string $id ) :array
    {
        $links = $this->links( $resource , $id ) ;

        $this->remove( $links ) ;

        return $links ;
    }

    /**
     * Removes links at once, whatever set them, those of a property that needs its media too : the whole of a property that
     * goes ({@see held()}). The links that stay are not counted again.
     *
     * @param list<object> $links The links.
     *
     * @return void
     */
    public function discard( array $links ) :void
    {
        $this->delete( $links ) ;
    }

    /**
     * Returns every link of a property, on every resource of its type, by resource then by position. The property may be gone.
     *
     * @param string $resource The key of the type of resource.
     * @param string $property The name of the property.
     *
     * @return list<object> The links, with the fields of {@see self::HELD_FIELDS}.
     *
     * @throws BindException
     */
    public function held( string $resource , string $property ) :array
    {
        $binds = [] ;

        $links = $this->read
        ([
            Arango::CONDITIONS =>
            [
                equal( key( Schema::ADDITIONAL_TYPE  , AQL::DOC ) , aqlBind( $resource , $binds , self::BIND_TYPE     ) ) ,
                equal( key( MediaLinkField::PROPERTY , AQL::DOC ) , aqlBind( $property , $binds , self::BIND_PROPERTY ) ) ,
            ] ,
            Arango::BINDS        => $binds ,
            Arango::QUERY_FIELDS => self::HELD_FIELDS ,
        ]) ;

        usort
        (
            $links ,
            static fn( object $a , object $b ) :int =>
                strnatcmp( self::text( $a->{ Schema::_FROM } ?? null ) , self::text( $b->{ Schema::_FROM } ?? null ) )
                ?: self::number( $a->{ MediaLinkField::POSITION } ?? null ) <=> self::number( $b->{ MediaLinkField::POSITION } ?? null )
        ) ;

        return $links ;
    }

    /**
     * Returns the links of a resource, by property then by position : those of one property, when it is named.
     *
     * @param MediaResource $resource The type of the resource.
     * @param string        $id       The key of the resource.
     * @param string|null   $property The name of a property ; null for all.
     *
     * @return list<object> The links, with the fields of {@see self::FIELDS}.
     *
     * @throws BindException
     * @throws InvalidArgumentException When the key of the resource cannot be read.
     */
    public function links( MediaResource $resource , string $id , ?string $property = null ) :array
    {
        return $this->ordered( $this->from( $resource , $id ) , $property ) ;
    }

    /**
     * Returns the media a property of one media holds, on several resources of a type, in one reading.
     *
     * ```php
     * $attacher->medias( $shops , [ '12' , '13' , '14' ] , 'logo' ) ; // [ '12' => '1048576' , '14' => '1048580' ]
     * ```
     *
     * @param MediaResource $resource The type of the resources.
     * @param list<string>  $ids      The keys of the resources.
     * @param string        $property The name of the property.
     *
     * @return array<array-key, string> The keys of the media, by the key of the resource ; a resource without one is left out.
     *
     * @throws BindException
     * @throws InvalidArgumentException When the key of a resource cannot be read.
     */
    public function medias( MediaResource $resource , array $ids , string $property ) :array
    {
        if ( $ids === [] )
        {
            return [] ;
        }

        $binds = [] ;
        $froms = array_map( fn( string $id ) :string => $this->from( $resource , $id ) , $ids ) ;
        $links = $this->read
        ([
            Arango::CONDITIONS   =>
            [
                in   ( key( Schema::_FROM            , AQL::DOC ) , aqlBind( $froms    , $binds , self::BIND_FROM     ) ) ,
                equal( key( MediaLinkField::PROPERTY , AQL::DOC ) , aqlBind( $property , $binds , self::BIND_PROPERTY ) ) ,
            ] ,
            Arango::BINDS        => $binds ,
            Arango::QUERY_FIELDS => self::USE_FIELDS ,
        ]) ;

        $medias = [] ;

        foreach ( $links as $link )
        {
            $id    = self::keyIn( $link->{ Schema::_FROM } ?? null ) ;
            $media = self::keyIn( $link->{ Schema::_TO   } ?? null ) ;

            if ( $id !== null && $media !== null )
            {
                $medias[ $id ] = $media ;
            }
        }

        return $medias ;
    }

    /**
     * Moves a link of a property of a resource to another place ; the links between move up or down.
     *
     * @param MediaResource $resource The type of the resource.
     * @param string        $id       The key of the resource.
     * @param string        $property The name of the property.
     * @param string        $link     The key of the link.
     * @param int           $position Its new place, from 0 ; beyond the end, at the end.
     * @param string        $origin   Who moves it : only the origin of the link may.
     *
     * @return object|null The link moved ; null when the property of the resource has no link of this key.
     *
     * @throws BindException
     * @throws InvalidArgumentException When the key of the resource cannot be read.
     * @throws MediaRejectedException   When the link was set by another origin.
     */
    public function move( MediaResource $resource , string $id , string $property , string $link , int $position , string $origin = MediaOrigin::MANUAL ) :?object
    {
        $links = $this->ordered( $this->from( $resource , $id ) , $property ) ;
        $index = $this->indexOf( $links , $link , $origin ) ;

        if ( $index === null )
        {
            return null ;
        }

        $moved = array_splice( $links , $index , 1 ) ;

        array_splice( $links , max( 0 , min( $position , count( $links ) ) ) , 0 , $moved ) ;

        $this->renumber( $links ) ;

        return $moved[ 0 ] ;
    }

    /**
     * Returns a property of a type of resource that takes new media — before a file is sent through it.
     *
     * @param MediaResource $resource The type of resource.
     * @param string        $property The name of the property.
     *
     * @return MediaProperty
     *
     * @throws MediaRejectedException When the type has no such property, or the property takes no new media.
     */
    public function property( MediaResource $resource , string $property ) :MediaProperty
    {
        $rules = $this->known( $resource , $property ) ;

        self::assertActive( $rules ) ;

        return $rules ;
    }

    /**
     * Returns a property of a type, once it takes new media and takes this one : what {@see attach()} checks of a media,
     * asked of its record. The media may not be there yet.
     *
     * @param MediaResource $resource The type of the resource.
     * @param string        $property The name of the property.
     * @param object        $media    The record of the media, with the fields of {@see self::MEDIA_FIELDS}.
     *
     * @return MediaProperty
     *
     * @throws MediaRejectedException When the property is unknown or takes no new media, or the media lies in a closed folder or
     *                                is refused.
     */
    public function propertyFor( MediaResource $resource , string $property , object $media ) :MediaProperty
    {
        $rules = $this->property( $resource , $property ) ;

        $this->assertTaken( $rules , $media ) ;

        return $rules ;
    }

    /**
     * Replaces the media of a property of one media : the link there goes — when its origin is the one that replaces —,
     * a link to the media comes. The same media there already is left as it is, even if the rules would no longer take it.
     *
     * Nothing is removed before the whole is checked.
     *
     * @param MediaResource $resource The type of the resource.
     * @param string        $id       The key of the resource.
     * @param string        $property The name of the property, of one media.
     * @param string        $media    The key of the media.
     * @param string        $origin   Who replaces it.
     * @param string|null   $author   The account that replaces it.
     * @param bool          $own      Whether the file was sent for the resource ({@see attach()}).
     * @param list<object>  $removed  Set to the links removed, for what becomes of their media ({@see MediaReleaser::release()}).
     *
     * @param-out list<object> $removed
     *
     * @return object The link.
     *
     * @throws BindException
     * @throws InvalidArgumentException When the key of the resource cannot be read.
     * @throws MediaRejectedException   When the property holds a list, the media is refused, or the link there was set
     *                                  by another origin.
     */
    public function replace
    (
        MediaResource $resource ,
        string        $id ,
        string        $property ,
        string        $media ,
        string        $origin   = MediaOrigin::MANUAL ,
        ?string       $author   = null ,
        bool          $own      = false ,
        array         &$removed = []
    )
    :object
    {
        $removed = [] ;

        [ $kept , $leaving ] = $this->replacement( $resource , $id , $property , $media , $origin ) ;

        $this->delete( $leaving ) ;

        $removed = $leaving ;

        if ( $kept !== null )
        {
            $this->renumber( [ $kept ] ) ;

            return $kept ;
        }

        return $this->attach( $resource , $id , $property , $media , 0 , $origin , $author , $own ) ;
    }

    /**
     * Sets the links a source holds on a resource : for each property named, the media of the list, in its order.
     *
     * The links of the source that the list does not name go ; the media it names and the property does not hold yet
     * come — a media already there, set by hand, stays as it is. The links of the source then go first, in the order
     * of the list, and the others after them, in their order. A media the property refuses is reported and left out ;
     * the others go on. A property that needs its media is never emptied : its links stay as they are, and it is reported.
     *
     * ```php
     * $attacher->sync( $shops , '12' , 'catalog' , [ 'image' => [ '1048576' ] , 'photos' => [ '1048577' , '1048578' ] ] ) ;
     * ```
     *
     * @param MediaResource                      $resource The type of the resource.
     * @param string                             $id       The key of the resource.
     * @param string                             $origin   The name of the source.
     * @param array<string, list<string>>        $wanted   The keys of the media, by name of property.
     *
     * @return array{ attached: int , detached: int , failures: list<string> }
     *
     * @throws BindException
     * @throws InvalidArgumentException When the key of the resource cannot be read, or the source is a person.
     */
    public function sync( MediaResource $resource , string $id , string $origin , array $wanted ) :array
    {
        if ( $origin === MediaOrigin::MANUAL )
        {
            throw new InvalidArgumentException( sprintf( 'A source never names itself "%s".' , MediaOrigin::MANUAL ) ) ;
        }

        $from     = $this->from( $resource , $id ) ;
        $attached = 0 ;
        $detached = 0 ;
        $failures = [] ;

        foreach ( $wanted as $property => $medias )
        {
            $targets = array_map( $this->to( ... ) , $medias ) ;
            $current = $this->ordered( $from , $property ) ;
            $leaving = array_filter
            (
                $current ,
                static fn( object $link ) :bool => ( $link->{ MediaLinkField::ORIGIN } ?? null ) === $origin && !in_array( $link->{ Schema::_TO } ?? null , $targets , true )
            ) ;

            if ( $leaving !== [] && count( $leaving ) === count( $current ) && $this->requires( $resource->key , $property ) && !array_any( $medias , fn( string $media ) :bool => $this->admits( $resource , $property , $media ) ) )
            {
                $failures[] = sprintf( '%s · the property needs its media : its links stay' , $property ) ;
                continue ;
            }

            foreach ( $leaving as $link )
            {
                $key = $link->{ Schema::_KEY } ?? null ;

                if ( is_string( $key ) )
                {
                    $this->links->delete( [ Arango::VALUE => $key ] ) ;
                    $detached++ ;
                }
            }

            $present = array_map( static fn( object $link ) :mixed => $link->{ Schema::_TO } ?? null , $this->ordered( $from , $property ) ) ;

            foreach ( $medias as $media )
            {
                if ( in_array( $this->to( $media ) , $present , true ) )
                {
                    continue ;
                }

                try
                {
                    $this->attach( $resource , $id , $property , $media , null , $origin ) ;
                    $attached++ ;
                }
                catch ( MediaRejectedException $rejection )
                {
                    $failures[] = sprintf( '%s · %s · %s' , $property , $media , $rejection->getMessage() ) ;
                }
            }

            $links = $this->ordered( $from , $property ) ;
            $rank  = array_flip( $targets ) ;

            $own    = array_filter( $links , static fn( object $link ) :bool => ( $link->{ MediaLinkField::ORIGIN } ?? null ) === $origin ) ;
            $others = array_filter( $links , static fn( object $link ) :bool => ( $link->{ MediaLinkField::ORIGIN } ?? null ) !== $origin ) ;

            usort( $own , static fn( object $a , object $b ) :int => ( $rank[ self::text( $a->{ Schema::_TO } ?? null ) ] ?? 0 ) <=> ( $rank[ self::text( $b->{ Schema::_TO } ?? null ) ] ?? 0 ) ) ;

            $this->renumber( [ ...$own , ...array_values( $others ) ] ) ;
        }

        return [ 'attached' => $attached , 'detached' => $detached , 'failures' => $failures ] ;
    }

    /**
     * Returns the links of a media : where it is used.
     *
     * @param string $media The key of the media.
     *
     * @return list<object> The links, with the fields of {@see self::FIELDS}, by type, resource, property and position.
     *
     * @throws BindException
     */
    public function usages( string $media ) :array
    {
        $binds = [] ;

        $links = $this->read
        ([
            Arango::CONDITIONS   => [ equal( key( Schema::_TO , AQL::DOC ) , aqlBind( $this->to( $media ) , $binds , self::BIND_TO ) ) ] ,
            Arango::BINDS        => $binds ,
            Arango::QUERY_FIELDS => self::FIELDS ,
        ]) ;

        usort
        (
            $links ,
            static fn( object $a , object $b ) :int =>
                [ self::text( $a->{ Schema::_FROM } ?? null ) , self::text( $a->{ MediaLinkField::PROPERTY } ?? null ) , self::number( $a->{ MediaLinkField::POSITION } ?? null ) ]
                <=>
                [ self::text( $b->{ Schema::_FROM } ?? null ) , self::text( $b->{ MediaLinkField::PROPERTY } ?? null ) , self::number( $b->{ MediaLinkField::POSITION } ?? null ) ]
        ) ;

        return $links ;
    }

    /**
     * Returns how many of several media the resources use ({@see uses()}).
     *
     * @param list<string> $medias The keys of the media.
     *
     * @return int
     *
     * @throws BindException
     */
    public function used( array $medias ) :int
    {
        return count( array_unique( array_map( static fn( object $use ) :string => self::text( $use->{ Schema::_TO } ?? null ) , $this->uses( $medias ) ) ) ) ;
    }

    /**
     * Returns the links of several media to the resources still there, in one reading. A link whose resource is gone is no
     * use : nothing shows the media there ({@see broken()} reads it).
     *
     * @param list<string> $medias The keys of the media.
     *
     * @return list<object> The links, with the fields of {@see self::USE_FIELDS}.
     *
     * @throws BindException
     */
    public function uses( array $medias ) :array
    {
        if ( $medias === [] )
        {
            return [] ;
        }

        $binds = [] ;

        return $this->read
        ([
            Arango::CONDITIONS   =>
            [
                in( key( Schema::_TO , AQL::DOC ) , aqlBind( array_map( $this->to( ... ) , $medias ) , $binds , self::BIND_MEDIAS ) ) ,
                notEqual( document( key( Schema::_FROM , AQL::DOC ) ) , AQL::NULL ) ,
            ] ,
            Arango::BINDS        => $binds ,
            Arango::QUERY_FIELDS => self::USE_FIELDS ,
        ]) ;
    }

    /**
     * Returns the property a media is linked to, once the property and the media are checked.
     *
     * @throws BindException
     * @throws MediaRejectedException When the property is unknown or takes no new media, or the media is not there or
     *                                refused.
     */
    private function admitted( MediaResource $resource , string $property , string $media ) :MediaProperty
    {
        $rules = $this->known( $resource , $property ) ;

        $this->assertAdmitted( $rules , $media ) ;

        return $rules ;
    }

    /**
     * Whether a property takes a media ({@see admitted()}).
     *
     * @throws BindException
     */
    private function admits( MediaResource $resource , string $property , string $media ) :bool
    {
        try
        {
            $this->admitted( $resource , $property , $media ) ;
        }
        catch ( MediaRejectedException )
        {
            return false ;
        }

        return true ;
    }

    /**
     * Refuses a property that takes no new media.
     *
     * @throws MediaRejectedException
     */
    private static function assertActive( MediaProperty $rules ) :void
    {
        if ( !$rules->active )
        {
            throw self::reject( MediaRejection::INACTIVE_PROPERTY , sprintf( 'The property "%s" takes no new media.' , $rules->key() ) ) ;
        }
    }

    /**
     * Refuses a media a property does not take : the property takes no new media, the media is not there, its catalogue or the
     * property refuses it.
     *
     * @param list<string>|null $catalogues The catalogues the caller reads ; null for all.
     *
     * @throws BindException
     * @throws MediaRejectedException
     */
    private function assertAdmitted( MediaProperty $rules , string $media , ?array $catalogues = null ) :void
    {
        self::assertActive( $rules ) ;

        $record = $media === '' ? null : $this->medias->get
        ([
            Arango::KEY          => Schema::_KEY ,
            Arango::QUERY_FIELDS => self::MEDIA_FIELDS ,
            Arango::VALUE        => $media ,
        ]) ;

        $catalogue = self::text( is_object( $record ) ? ( $record->{ MediaProp::CATALOGUE } ?? null ) : null ) ;

        if
        (
            !is_object( $record )
            || ( $record->{ MediaProp::TRASHED } ?? null ) !== null
            || ( $catalogues !== null && !in_array( $catalogue , $catalogues , true ) )
        )
        {
            throw self::reject( MediaRejection::UNKNOWN_MEDIA , sprintf( 'No media "%s" can be linked.' , $media ) ) ;
        }

        $this->assertTaken( $rules , $record ) ;
    }

    /**
     * Refuses a media its closed folder, its catalogue or a property keeps from being linked.
     *
     * @param MediaProperty $rules  The property.
     * @param object        $record The record of the media, with the fields of {@see self::MEDIA_FIELDS}.
     *
     * @return void
     *
     * @throws MediaRejectedException
     */
    private function assertTaken( MediaProperty $rules , object $record ) :void
    {
        $catalogue = self::text( $record->{ MediaProp::CATALOGUE } ?? null ) ;
        $media     = self::text( $record->{ Schema::_KEY         } ?? null ) ;

        if ( ( $record->{ MediaProp::CLOSED_IN } ?? null ) !== null )
        {
            throw self::reject( MediaRejection::CLOSED , sprintf( 'The media "%s" lies in a closed folder : it is not linked to a resource.' , $media ) ) ;
        }

        $mimeType = mediaFormat( $record ) ;

        if ( $this->catalogues?->get( $catalogue )?->takes( $record ) === false )
        {
            throw self::reject
            (
                MediaRejection::NOT_ADMITTED ,
                sprintf( 'The catalogue "%s" no longer takes the media "%s", of the type "%s" : it is not linked again.' , $catalogue , $media , $mimeType ) ,
                $catalogue
            ) ;
        }

        $refusal = $rules->refusal
        (
            $catalogue ,
            $mimeType ,
            self::integer( $record->{ Schema::CONTENT_SIZE } ?? null ) ,
            self::integer( $record->{ Schema::WIDTH } ?? null ) ,
            self::integer( $record->{ Schema::HEIGHT } ?? null )
        ) ;

        if ( $refusal !== null )
        {
            throw self::reject( MediaRejection::NOT_ADMITTED , $refusal , $catalogue ) ;
        }
    }

    /**
     * Refuses to empty a property that needs its media.
     *
     * @param int $count How many media it would lose, told in the detail `count`.
     *
     * @throws InvalidArgumentException When the document of the property cannot be read.
     * @throws MediaRejectedException
     */
    private function assertEmptiable( MediaResource $resource , string $property , int $count ) :void
    {
        if ( $this->requires( $resource->key , $property ) )
        {
            throw new MediaRejectedException
            (
                MediaRejection::REQUIRED_PROPERTY ,
                Char::EMPTY ,
                sprintf( 'The property "%s" needs its media : the last one is replaced, not taken out.' , $resource->key . MediaProperty::SEPARATOR . $property ) ,
                details : [ Output::COUNT => $count ]
            ) ;
        }
    }

    /**
     * Refuses to remove links of a property set by another origin.
     *
     * @param list<object> $links The links.
     *
     * @throws MediaRejectedException
     */
    private static function assertOrigin( MediaResource $resource , string $property , array $links , string $origin ) :void
    {
        foreach ( $links as $link )
        {
            $set = $link->{ MediaLinkField::ORIGIN } ?? null ;

            if ( $set !== $origin )
            {
                throw self::reject( MediaRejection::MANAGED_BY_SOURCE , sprintf( 'The media of the property "%s" was set by "%s" : it is changed there.' , $resource->key . MediaProperty::SEPARATOR . $property , self::text( $set ) ) ) ;
            }
        }
    }

    /**
     * Returns the links that go when a property is emptied, once checked.
     *
     * @return list<object>
     *
     * @throws BindException
     * @throws InvalidArgumentException When the key of the resource, or the document of the property, cannot be read.
     * @throws MediaRejectedException   When a link was set by another origin, or the property needs its media.
     */
    private function clearable( MediaResource $resource , ?string $id , string $property , string $origin ) :array
    {
        $links = $id === null ? [] : $this->ordered( $this->from( $resource , $id ) , $property ) ;

        if ( $links !== [] )
        {
            self::assertOrigin( $resource , $property , $links , $origin ) ;

            $this->assertEmptiable( $resource , $property , count( $links ) ) ;
        }

        return $links ;
    }

    /**
     * Deletes links, and nothing else : the places they leave stay empty.
     *
     * @param list<object> $links The links.
     */
    private function delete( array $links ) :void
    {
        foreach ( $links as $link )
        {
            $key = $link->{ Schema::_KEY } ?? null ;

            if ( is_string( $key ) )
            {
                $this->links->delete( [ Arango::VALUE => $key ] ) ;
            }
        }
    }

    /**
     * Returns the start of the edges of a resource : its collection and its key.
     *
     * @throws InvalidArgumentException When the key cannot be read.
     */
    private function from( MediaResource $resource , string $id ) :string
    {
        if ( $id === '' || str_contains( $id , Char::SLASH ) )
        {
            throw new InvalidArgumentException( sprintf( 'The key of a resource cannot be "%s".' , $id ) ) ;
        }

        return $resource->collection . Char::SLASH . $id ;
    }

    /**
     * Returns the place of a link in a list, when its origin may change it.
     *
     * @param list<object> $links  The links of a property.
     * @param string       $link   The key of the link.
     * @param string       $origin Who asks.
     *
     * @return int|null Null when the list holds no link of this key.
     *
     * @throws MediaRejectedException When the link was set by another origin.
     */
    private function indexOf( array $links , string $link , string $origin ) :?int
    {
        foreach ( $links as $index => $current )
        {
            if ( ( $current->{ Schema::_KEY } ?? null ) !== $link )
            {
                continue ;
            }

            $set = $current->{ MediaLinkField::ORIGIN } ?? null ;

            if ( $set !== $origin )
            {
                throw self::reject( MediaRejection::MANAGED_BY_SOURCE , sprintf( 'The link "%s" was set by "%s" : it is changed there.' , $link , self::text( $set ) ) ) ;
            }

            return $index ;
        }

        return null ;
    }

    /**
     * Returns a value as an integer, or null.
     */
    private static function integer( mixed $value ) :?int
    {
        return is_int( $value ) ? $value : ( is_float( $value ) ? (int) $value : null ) ;
    }

    /**
     * Returns a value as a number to sort by : itself when it is one, else the largest.
     */
    private static function number( mixed $value ) :int
    {
        return self::integer( $value ) ?? PHP_INT_MAX ;
    }

    /**
     * Returns the key an end of a link holds, `medias/42`.
     */
    private static function keyIn( mixed $end ) :?string
    {
        $key = is_string( $end ) ? strrchr( $end , Char::SLASH ) : false ;

        return $key === false ? null : substr( $key , 1 ) ;
    }

    /**
     * Returns a property of a type of resource, whether it takes new media or not.
     *
     * @throws MediaRejectedException When the type has no such property.
     */
    private function known( MediaResource $resource , string $property ) :MediaProperty
    {
        try
        {
            $rules = $this->properties->get( $resource->key , $property ) ;
        }
        catch ( InvalidArgumentException $exception )
        {
            throw self::reject( MediaRejection::UNKNOWN_PROPERTY , $exception->getMessage() ) ;
        }

        return $rules ?? throw self::reject( MediaRejection::UNKNOWN_PROPERTY , sprintf( 'The type "%s" has no property "%s".' , $resource->key , $property ) ) ;
    }

    /**
     * Returns the links of a resource — of one property, when it is named —, by property, position and key.
     *
     * @return list<object>
     *
     * @throws BindException
     */
    private function ordered( string $from , ?string $property = null ) :array
    {
        $binds      = [] ;
        $conditions = [ equal( key( Schema::_FROM , AQL::DOC ) , aqlBind( $from , $binds , self::BIND_FROM ) ) ] ;

        if ( $property !== null )
        {
            $conditions[] = equal( key( MediaLinkField::PROPERTY , AQL::DOC ) , aqlBind( $property , $binds , self::BIND_PROPERTY ) ) ;
        }

        $links = $this->read
        ([
            Arango::CONDITIONS   => $conditions ,
            Arango::BINDS        => $binds ,
            Arango::QUERY_FIELDS => self::FIELDS ,
        ]) ;

        usort
        (
            $links ,
            static fn( object $a , object $b ) :int =>
                [ self::text( $a->{ MediaLinkField::PROPERTY } ?? null ) , self::number( $a->{ MediaLinkField::POSITION } ?? null ) , self::text( $a->{ Schema::_KEY } ?? null ) ]
                <=>
                [ self::text( $b->{ MediaLinkField::PROPERTY } ?? null ) , self::number( $b->{ MediaLinkField::POSITION } ?? null ) , self::text( $b->{ Schema::_KEY } ?? null ) ]
        ) ;

        return $links ;
    }

    /**
     * Returns the links a query reads, as objects.
     *
     * @param array<string, mixed> $init The query.
     *
     * @return list<object>
     */
    private function read( array $init ) :array
    {
        return array_values( array_filter( $this->links->list( $init ) , is_object( ... ) ) ) ;
    }

    /**
     * Returns the refusal of a link.
     */
    private static function reject( string $reason , string $message , string $catalogue = '' ) :MediaRejectedException
    {
        return new MediaRejectedException( $reason , $catalogue , $message ) ;
    }

    /**
     * Removes links, whatever set them ; the links after them, in each property they leave, move up.
     *
     * @param list<object> $links The links.
     *
     * @return int How many links were removed.
     *
     * @throws BindException
     */
    private function remove( array $links ) :int
    {
        $this->delete( $links ) ;

        $done = [] ;

        foreach ( $links as $link )
        {
            $from     = $link->{ Schema::_FROM } ?? null ;
            $property = $link->{ MediaLinkField::PROPERTY } ?? null ;

            if ( !is_string( $from ) || !is_string( $property ) || isset( $done[ $from ][ $property ] ) )
            {
                continue ;
            }

            $done[ $from ][ $property ] = true ;

            $this->renumber( $this->ordered( $from , $property ) ) ;
        }

        return count( $links ) ;
    }

    /**
     * Writes the positions of a list of links, from 0 : only those that change.
     *
     * @param array<object> $links The links, in their order.
     */
    private function renumber( array $links ) :void
    {
        foreach ( array_values( $links ) as $position => $link )
        {
            $key = $link->{ Schema::_KEY } ?? null ;

            if ( !is_string( $key ) || ( $link->{ MediaLinkField::POSITION } ?? null ) === $position )
            {
                continue ;
            }

            $this->links->update( [ Arango::DOC => [ MediaLinkField::POSITION => $position ] , Arango::VALUE => $key ] ) ;

            $link->{ MediaLinkField::POSITION } = $position ;
        }
    }

    /**
     * Returns the link that stays and those that go when the media of a property of one media is replaced, once checked.
     *
     * The property holds one link at most, but for two replacements that crossed : every other link goes, so that the media
     * asked is the one shown.
     *
     * @param list<string>|null $catalogues The catalogues the caller reads ; null for all.
     *
     * @return array{ object|null , list<object> } The link of the media, null when it is still to come ; the links that go.
     *
     * @throws BindException
     * @throws InvalidArgumentException When the key of the resource cannot be read.
     * @throws MediaRejectedException   When the property is unknown or holds a list, the media is refused, or a link that goes
     *                                  was set by another origin.
     */
    private function replacement( MediaResource $resource , ?string $id , string $property , string $media , string $origin , ?array $catalogues = null ) :array
    {
        $rules = $this->known( $resource , $property ) ;

        if ( $rules->isList() )
        {
            throw self::reject( MediaRejection::NOT_ADMITTED , sprintf( 'The property "%s" holds a list : a media is added to it, or removed from it.' , $rules->key() ) ) ;
        }

        $links = $id === null ? [] : $this->ordered( $this->from( $resource , $id ) , $property ) ;
        $to    = $this->to( $media ) ;
        $kept  = array_find( $links , static fn( object $link ) :bool => ( $link->{ Schema::_TO } ?? null ) === $to ) ;

        if ( $kept === null )
        {
            $this->assertAdmitted( $rules , $media , $catalogues ) ;
        }

        $leaving = array_values( array_filter( $links , static fn( object $link ) :bool => $link !== $kept ) ) ;

        self::assertOrigin( $resource , $property , $leaving , $origin ) ;

        return [ $kept , $leaving ] ;
    }

    /**
     * Whether a property needs its media ({@see MediaProperty::$required}) ; false for a property that is not there.
     *
     * @throws InvalidArgumentException When the document of the property cannot be read.
     */
    private function requires( string $type , string $property ) :bool
    {
        return $this->properties->get( $type , $property )?->required === true ;
    }

    /**
     * Returns a value as a text : itself when it is a string or a number, else an empty text.
     */
    private static function text( mixed $value ) :string
    {
        return is_string( $value ) || is_int( $value ) ? (string) $value : '' ;
    }

    /**
     * Returns the end of the edge of a media : its collection and its key.
     */
    private function to( string $media ) :string
    {
        return $this->collection . Char::SLASH . $media ;
    }
}
