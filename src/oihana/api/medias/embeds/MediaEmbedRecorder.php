<?php

namespace oihana\api\medias\embeds ;

use Closure ;
use ImagickException ;
use InvalidArgumentException ;
use LogicException ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\MediaFacts ;
use oihana\api\medias\MediaRecorder ;
use oihana\api\medias\MediaThumbnailer ;
use oihana\api\medias\enums\MediaDuplicates ;
use oihana\api\medias\enums\MediaNature ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaRejection ;
use oihana\api\medias\enums\MediaSource ;
use oihana\api\medias\exceptions\MediaEmbedNotFoundException ;
use oihana\api\medias\exceptions\MediaRejectedException ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Arango ;
use oihana\exceptions\BindException ;
use oihana\files\exceptions\FileException ;
use oihana\files\exceptions\StorageException ;
use oihana\models\interfaces\InsertModel ;
use oihana\models\interfaces\ListModel ;

use org\schema\constants\Schema ;

use function oihana\api\medias\helpers\mediaExisting ;
use function oihana\api\medias\helpers\mediaFormat ;
use function oihana\arango\db\binds\aqlBind ;
use function oihana\arango\db\helpers\aqlValue ;
use function oihana\arango\db\operators\equal ;
use function oihana\core\date\now ;
use function oihana\core\strings\key ;

/**
 * The only way in of a media of another site : a video of YouTube, a sound of SoundCloud. Its record is one of the media
 * library as any other — a name, a folder, rights — ; the media stays on its site, and no file of it is kept here.
 *
 * The checks go in this order, and the first that fails refuses the media with a {@see MediaRejectedException} :
 *
 * 1. the catalogue exists, and takes new media ;
 * 2. the address is the one of one media of a site the instance keeps ({@see MediaEmbeds::read()}). 🚨 It is read, never
 *    called ;
 * 3. the catalogue takes the media of this site (`embeds`) ;
 * 4. the `duplicates` rule of the catalogue : the same media, whatever the address that led to it, has the same `source` ;
 * 5. the site is asked its title, its author and its length, once ({@see MediaEmbedReader}). A media it does not have, or
 *    does not let another site play, is refused ; a site that does not answer refuses nothing ;
 * 6. the picture sent with it, if any, can be kept ({@see MediaThumbnailer}). It goes last : a media refused leaves no file.
 *
 * The record tells what the site told : its title in `name`, unless the caller gives one — the site and its identifier when
 * nobody tells it —, its author in `creditText`, its length in `duration`. A title changed later on the site does not
 * change the record. `embedUrl` is the address of its page, written again, not the one of a player ; `source` holds the
 * name of the site and the identifier of the media there. It has no type of file, no size and no hash. With a picture, the
 * record names it in `companions`, and its storage — the one of the catalogue — in `storage` ; without one, neither.
 *
 * ```php
 * $media = $recorder->record
 * (
 *     catalogue  : 'videos' ,
 *     address    : 'https://youtu.be/jNQXAC9IVRw?si=abc' ,
 *     provenance : MediaProvenance::UPLOADED ,
 * ) ;
 *
 * $media->name     ; // 'Me at the zoo'
 * $media->embedUrl ; // 'https://www.youtube.com/watch?v=jNQXAC9IVRw'
 * $media->source   ; // [ 'name' => 'youtube' , 'identifier' => 'jNQXAC9IVRw' ]
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\embeds
 */
final class MediaEmbedRecorder
{
    /**
     * Creates the way in.
     *
     * @param Catalogues             $catalogues  The catalogues.
     * @param InsertModel&ListModel  $model       The model of the collection of the records.
     * @param MediaEmbeds            $embeds      The sites the instance keeps.
     * @param MediaEmbedReader       $reader      Asks a site what it tells of a media.
     * @param callable():string|null $clock       Returns the current date, as `now()` writes it ; `now()` when null.
     * @param MediaThumbnailer|null  $thumbnailer Keeps the picture sent with an address ; null : none may be sent.
     */
    public function __construct
    (
        private readonly Catalogues            $catalogues  ,
        private readonly InsertModel&ListModel $model       ,
        private readonly MediaEmbeds           $embeds      = new MediaEmbeds() ,
        private readonly MediaEmbedReader      $reader      = new MediaEmbedReader() ,
        ?callable                              $clock       = null ,
        private readonly ?MediaThumbnailer     $thumbnailer = null
    )
    {
        $this->clock = $clock ;
    }

    /**
     * The bind variable of the catalogue, when a duplicate is looked for.
     */
    public const string BIND_CATALOGUE = 'mediaEmbedCatalogue' ;

    /**
     * The bind variable of the closed folder the media enters, when a duplicate is looked for.
     */
    public const string BIND_CLOSED_IN = 'mediaEmbedClosedIn' ;

    /**
     * The bind variable of the identifier of the media on its site.
     */
    public const string BIND_IDENTIFIER = 'mediaEmbedIdentifier' ;

    /**
     * The bind variable of the name of the site.
     */
    public const string BIND_SITE = 'mediaEmbedSite' ;

    /**
     * The properties the way in writes itself : the fields given by the caller can never write them.
     */
    public const array COMPUTED = [ ...MediaRecorder::COMPUTED , Schema::EMBED_URL ] ;

    /**
     * The injected clock, if any.
     *
     * @var callable():string|null
     */
    private $clock ;

    /**
     * Tells whether a media of another site may enter a catalogue : the checks of {@see record()}, in the same order, its
     * site asked too. No record is written, and no picture is stored.
     *
     * @param string      $catalogue The key of the catalogue it would enter.
     * @param string      $address   The address of the media.
     * @param string|null $closedIn  The key of the closed folder it would enter ; null for none.
     * @param string|null $thumbnail The path of the picture that shows it ; null for none.
     *
     * @return MediaEmbed The media.
     *
     * @throws BindException
     * @throws FileException            When the picture does not exist, or cannot be read.
     * @throws InvalidArgumentException When a picture is given and the catalogue has no storage.
     * @throws LogicException           When a picture is given and nothing keeps it.
     * @throws MediaRejectedException   When the media breaks a rule of its catalogue, its site does not have it, or its picture cannot be used.
     */
    public function check( string $catalogue , string $address , ?string $closedIn = null , ?string $thumbnail = null ) :MediaEmbed
    {
        $rules = $this->catalogues->open( $catalogue ) ;

        [ $embed , , $existing ] = $this->inspect( $rules , $address , $closedIn ) ;

        if ( $existing === null && $thumbnail !== null )
        {
            $thumbnailer = $this->thumbnailer() ;

            $thumbnailer->storageOf( $rules ) ;
            $thumbnailer->check( $catalogue , $thumbnail ) ;
        }

        return $embed ;
    }

    /**
     * Lets a media of another site enter the media library, and returns its record.
     *
     * @param string                    $catalogue  The key of the catalogue it enters.
     * @param string                    $address    The address of the media, as it was pasted.
     * @param string                    $provenance How it came, one of {@see \oihana\api\medias\enums\MediaProvenance}.
     * @param array<string, mixed>      $fields     The properties the caller gives (`name`, `caption`…) ; none of {@see COMPUTED}.
     * @param bool                      $reused     Set to `true` when the rule `reuse` returns the record of the media, to `false` when a record is written.
     * @param Closure(string):bool|null $reusable   Whether the rule `reuse` may return the record of a key ; null for any.
     * @param MediaFacts|null           $facts      What the sender tells of the media : it goes before what the site tells.
     * @param string|null               $thumbnail  The path of the picture that shows it, neither moved nor removed ; null for none.
     *
     * @return mixed The record written — or, with the rule `reuse`, the one of the media.
     *
     * @throws BindException
     * @throws FileException            When the picture does not exist, or cannot be written again.
     * @throws ImagickException         When the picture cannot be written again.
     * @throws InvalidArgumentException When the provenance or the fields cannot be read, or a picture is sent and the catalogue has no storage.
     * @throws LogicException           When a picture is sent and nothing keeps it, or no temporary file can be made.
     * @throws MediaRejectedException   When the media breaks a rule of its catalogue, its site does not have it, or its picture cannot be used : no record is written.
     * @throws StorageException         When the picture cannot be stored.
     */
    public function record
    (
        string      $catalogue ,
        string      $address ,
        string      $provenance ,
        array       $fields     = [] ,
        bool        &$reused    = false ,
        ?Closure    $reusable   = null ,
        ?MediaFacts $facts      = null ,
        ?string     $thumbnail  = null
    )
    :mixed
    {
        $reused = false ;

        MediaRecorder::assertEntry( $provenance , $fields , self::COMPUTED ) ;

        $rules = $this->catalogues->open( $catalogue ) ;

        [ $embed , $told , $existing ] = $this->inspect( $rules , $address , $fields[ MediaProp::CLOSED_IN ] ?? null , $reusable ) ;

        if ( $existing !== null )
        {
            $reused = true ;

            return $existing ;
        }

        $kind  = [ Schema::ADDITIONAL_TYPE => $embed->service->additionalType ] ;
        $shown = $thumbnail === null ? [] : $this->keep( $rules , $thumbnail ) ;

        return $this->model->insert
        ([
            Arango::DOC =>
            [
                Schema::NAME => $told->title ?? $embed->label() ,
                ...( $told->author   === null ? [] : [ Schema::CREDIT_TEXT => $told->author   ] ) ,
                ...( $told->duration === null ? [] : [ Schema::DURATION    => $told->duration ] ) ,
                ...$fields ,
                ...( $facts?->of( mediaFormat( (object) $kind ) ) ?? [] ) ,
                ...$kind ,
                ...$shown ,
                MediaProp::CATALOGUE  => $catalogue ,
                MediaProp::NATURE     => MediaNature::EMBEDDED ,
                MediaProp::PROVENANCE => $provenance ,
                MediaProp::SOURCE     => [ MediaSource::NAME => $embed->service->name , MediaSource::IDENTIFIER => $embed->identifier ] ,
                Schema::EMBED_URL     => $embed->page ,
                Schema::UPLOAD_DATE   => $this->clock !== null ? ( $this->clock )() : now() ,
            ] ,
        ]) ;
    }

    /**
     * Returns the conditions of the records of a media of another site : what a duplicate is known by. A file brought in from
     * the same site is not one.
     *
     * @param string       $site       The name of the site.
     * @param string       $identifier The identifier of the media on the site.
     * @param array<mixed> $binds      The bind variables of the query, by reference.
     *
     * @return list<string>
     *
     * @throws BindException
     */
    public static function conditions( string $site , string $identifier , array &$binds ) :array
    {
        return
        [
            equal( key( MediaProp::NATURE , AQL::DOC ) , aqlValue( MediaNature::EMBEDDED ) ) ,
            equal( key( [ MediaProp::SOURCE , MediaSource::NAME       ] , AQL::DOC ) , aqlBind( $site       , $binds , self::BIND_SITE       ) ) ,
            equal( key( [ MediaProp::SOURCE , MediaSource::IDENTIFIER ] , AQL::DOC ) , aqlBind( $identifier , $binds , self::BIND_IDENTIFIER ) ) ,
        ] ;
    }

    /**
     * Reads the address of a media, of a site the catalogue takes.
     *
     * 🚨 No refusal repeats the address : it may hold the key of a media its author did not list.
     *
     * @param Catalogue $rules   The catalogue.
     * @param string    $address The address.
     *
     * @return MediaEmbed
     *
     * @throws MediaRejectedException When the address cannot be read, or the catalogue does not take the site.
     */
    private function embedOf( Catalogue $rules , string $address ) :MediaEmbed
    {
        $embed = $this->embeds->read( $address ) ?? throw new MediaRejectedException
        (
            MediaRejection::UNREADABLE_EMBED ,
            $rules->key ,
            'The address is not the one of a single media of a site the media library takes.'
        ) ;

        if ( !in_array( $embed->service->name , $rules->embeds , true ) )
        {
            throw new MediaRejectedException
            (
                MediaRejection::EMBED_NOT_ALLOWED ,
                $rules->key ,
                sprintf( 'The catalogue "%s" does not take the media of %s.' , $rules->key , $embed->service->label )
            ) ;
        }

        return $embed ;
    }

    /**
     * Returns the record of the catalogue that already holds a media, or null ({@see mediaExisting()}). A record of a closed
     * folder is not one : a media sent elsewhere says nothing of it ; in a closed folder, only its own records count.
     *
     * @param string                    $catalogue The key of the catalogue.
     * @param MediaEmbed                $embed     The media.
     * @param mixed                     $closedIn  The key of the closed folder the media enters ; null for none.
     * @param Closure(string):bool|null $reusable  Whether the record of a key may be returned ; null for any.
     *
     * @return object|null
     *
     * @throws BindException
     */
    private function existing( string $catalogue , MediaEmbed $embed , mixed $closedIn , ?Closure $reusable ) :?object
    {
        $binds = [] ;

        $conditions =
        [
            equal( key( MediaProp::CATALOGUE , AQL::DOC ) , aqlBind( $catalogue , $binds , self::BIND_CATALOGUE ) ) ,
            ...self::conditions( $embed->service->name , $embed->identifier , $binds ) ,
            equal( key( MediaProp::CLOSED_IN , AQL::DOC ) , $closedIn === null ? AQL::NULL : aqlBind( $closedIn , $binds , self::BIND_CLOSED_IN ) ) ,
        ] ;

        return mediaExisting( $this->model , $conditions , $binds , $reusable ) ;
    }

    /**
     * Runs the checks of the way in, but those of the picture, and asks the site what it tells of the media. Nothing is
     * written.
     *
     * @param Catalogue                 $rules    The catalogue.
     * @param string                    $address  The address of the media.
     * @param mixed                     $closedIn The key of the closed folder the media enters ; null for none.
     * @param Closure(string):bool|null $reusable Whether the rule `reuse` may return the record of a key ; null for any.
     *
     * @return array{0: MediaEmbed, 1: MediaEmbedFacts, 2: object|null} The media, what its site tells — nothing when it is
     *                                                                   not asked —, and the record the rule `reuse` returns.
     *
     * @throws BindException
     * @throws MediaRejectedException When the media breaks a rule of its catalogue, or its site does not have it.
     */
    private function inspect( Catalogue $rules , string $address , mixed $closedIn = null , ?Closure $reusable = null ) :array
    {
        $embed = $this->embedOf( $rules , $address ) ;

        if ( $rules->duplicates !== MediaDuplicates::ALLOW )
        {
            $existing = $this->existing( $rules->key , $embed , $closedIn , $rules->duplicates === MediaDuplicates::REUSE ? $reusable : null ) ;

            if ( $existing !== null )
            {
                if ( $rules->duplicates === MediaDuplicates::REFUSE )
                {
                    throw new MediaRejectedException
                    (
                        MediaRejection::DUPLICATE ,
                        $rules->key ,
                        sprintf( 'The catalogue "%s" already holds the media %s.' , $rules->key , $embed->label() )
                    ) ;
                }

                return [ $embed , new MediaEmbedFacts() , $existing ] ;
            }
        }

        try
        {
            return [ $embed , $this->reader->read( $embed ) , null ] ;
        }
        catch ( MediaEmbedNotFoundException $exception )
        {
            throw new MediaRejectedException( MediaRejection::EMBED_NOT_FOUND , $rules->key , $exception->getMessage() , $exception ) ;
        }
    }

    /**
     * Keeps the picture of a media in the storage of its catalogue, and returns what its record tells of it.
     *
     * @param Catalogue $rules     The catalogue.
     * @param string    $thumbnail The path of the picture.
     *
     * @return array<string, mixed>
     *
     * @throws FileException
     * @throws ImagickException
     * @throws InvalidArgumentException When the catalogue has no storage.
     * @throws LogicException           When nothing keeps the pictures.
     * @throws MediaRejectedException   When the picture cannot be used.
     * @throws StorageException
     */
    private function keep( Catalogue $rules , string $thumbnail ) :array
    {
        $thumbnailer = $this->thumbnailer() ;
        $storage     = $thumbnailer->storageOf( $rules ) ;

        return
        [
            MediaProp::COMPANIONS => [ $thumbnailer->keep( $rules->key , $storage , $thumbnail )->toArray() ] ,
            MediaProp::STORAGE    => $storage ,
        ] ;
    }

    /**
     * Returns the keeper of the pictures.
     *
     * @return MediaThumbnailer
     *
     * @throws LogicException When there is none.
     */
    private function thumbnailer() :MediaThumbnailer
    {
        return $this->thumbnailer ?? throw new LogicException( 'The way in of the media of the other sites needs the keeper of the pictures to take a thumbnail.' ) ;
    }
}
