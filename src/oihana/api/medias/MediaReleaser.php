<?php

namespace oihana\api\medias ;

use DateInvalidTimeZoneException ;
use DateMalformedStringException ;
use InvalidArgumentException ;
use Throwable ;

use oihana\api\medias\enums\MediaLinkField ;
use oihana\api\medias\enums\MediaOnRemove ;
use oihana\api\medias\enums\MediaProp ;
use oihana\arango\enums\Arango ;
use oihana\enums\Char ;
use oihana\exceptions\BindException ;
use oihana\files\exceptions\StorageException ;
use oihana\models\interfaces\GetModel ;
use oihana\models\interfaces\UpdateModel ;
use oihana\signals\notices\Payload ;

use org\schema\constants\Schema ;

use Psr\Log\LoggerInterface ;

use function oihana\api\medias\helpers\mediaTrashFields ;
use function oihana\core\date\now ;

/**
 * What becomes of the media a property lets go : its resource is removed, or the media is taken out or replaced.
 *
 * The rule is that of the property, `onRemove` ({@see MediaOnRemove}) : the media stays, goes to the trash, or is erased.
 * It leaves the media library only when all of this holds :
 *
 * 1. the property says `trash` or `purge` ;
 * 2. the file was sent for the resource ({@see MediaLinkField::OWN}), not chosen in the media library ;
 * 3. no other resource, or no other property, uses it any more ({@see MediaAttacher::uses()}).
 *
 * When in doubt, it stays : one file too many is better than a file lost.
 *
 * It is asked once the links are removed. The media library acts here, not the caller : who may remove a resource needs no
 * right on the catalogue of its media.
 *
 * **It never throws** : a media that cannot leave is told to the logger, and stays. A resource is removed whatever becomes
 * of its media.
 *
 * ```php
 * $shops->afterDelete?->connect( fn( Payload $payload ) => $releaser->forget( $shopsType , $payload ) ) ;
 *
 * $attacher->detach( $shopsType , '12' , 'photos' , '7001' , removed : $removed ) ;
 * $releaser->release( $removed , 'u42' ) ; // [ '1048576' => 'trash' ]
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final readonly class MediaReleaser
{
    /**
     * Creates the service.
     *
     * @param MediaAttacher        $attacher   The links between the media and the resources.
     * @param MediaProperties      $properties The properties, which say what becomes of their media.
     * @param GetModel&UpdateModel $medias     The model of the records of the media.
     * @param MediaPurger          $purger     The way out, for a media to erase.
     * @param Catalogues           $catalogues The register of the catalogues, which say how long their trash keeps a media.
     * @param LoggerInterface|null $logger     Where a failure is told.
     */
    public function __construct
    (
        private MediaAttacher        $attacher ,
        private MediaProperties      $properties ,
        private GetModel&UpdateModel $medias ,
        private MediaPurger          $purger ,
        private Catalogues           $catalogues ,
        private ?LoggerInterface     $logger = null
    )
    {
    }

    /**
     * Removes the links of the resources a model has just deleted, then lets their media go : what to connect to the
     * `afterDelete` signal of the model of a type of resource.
     *
     * @param MediaResource $resource The type of the resources.
     * @param Payload       $payload  The document deleted, or the list of them, in `data`.
     *
     * @return int How many links were removed.
     */
    public function forget( MediaResource $resource , Payload $payload ) :int
    {
        /**
         * @var mixed $data
         */
        $data = $payload->data ;
        $keys = [] ;

        foreach ( is_array( $data ) ? $data : [ $data ] as $document )
        {
            $key = is_object( $document ) ? ( $document->{ Schema::_KEY } ?? null ) : null ;

            if ( is_string( $key ) && $key !== Char::EMPTY )
            {
                $keys[] = $key ;
            }
        }

        return $this->forgetKeys( $resource , $keys ) ;
    }

    /**
     * Removes the links of resources that are gone, given by their keys, then lets their media go : what {@see forget()} does, for
     * who deletes a resource without its signal.
     *
     * A link that cannot be removed stays, broken : the diagnosis of the media library finds it ({@see MediaDoctor}).
     *
     * @param MediaResource $resource The type of the resources.
     * @param list<string>  $keys     The keys of the resources.
     *
     * @return int How many links were removed.
     */
    public function forgetKeys( MediaResource $resource , array $keys ) :int
    {
        $removed = [] ;

        foreach ( $keys as $key )
        {
            try
            {
                $removed = [ ...$removed , ...$this->attacher->detachResource( $resource , $key ) ] ;
            }
            catch ( Throwable $exception )
            {
                $this->logger?->error( sprintf( 'The links of the resource "%s/%s" to its media cannot be removed : %s' , $resource->key , $key , $exception->getMessage() ) ) ;
            }
        }

        $this->release( $removed ) ;

        return count( $removed ) ;
    }

    /**
     * Tells which media would leave the media library, and how, writing nothing. The links given are no use of a media : they
     * are removed, about to be, or those of a resource that is gone.
     *
     * @param list<object> $links The links, with the fields of {@see MediaAttacher::FIELDS}.
     * @param bool         $erase Whether a media may be erased ; false sends to the trash the one its property would erase.
     *
     * @return array<array-key, string> {@see MediaOnRemove::TRASH} or {@see MediaOnRemove::PURGE}, by key of media ; a media
     *                                  that stays is not named, nor one already in the trash that would go there.
     *
     * @throws BindException
     */
    public function releasable( array $links , bool $erase = true ) :array
    {
        $given = [] ;
        $rules = [] ;

        foreach ( $links as $link )
        {
            $media = self::mediaOf( $link ) ;
            $rule  = ( $link->{ MediaLinkField::OWN } ?? null ) === true ? $this->ruleOf( $link ) : MediaOnRemove::KEEP ;
            $rule  = $rule === MediaOnRemove::PURGE && !$erase ? MediaOnRemove::TRASH : $rule ;

            $given[] = $link->{ Schema::_KEY } ?? null ;

            if ( $media !== null && $rule !== MediaOnRemove::KEEP && ( $rules[ $media ] ?? null ) !== MediaOnRemove::TRASH )
            {
                $rules[ $media ] = $rule ;
            }
        }

        foreach ( $this->attacher->uses( array_map( strval( ... ) , array_keys( $rules ) ) ) as $use )
        {
            if ( !in_array( $use->{ Schema::_KEY } ?? null , $given , true ) )
            {
                unset( $rules[ self::mediaOf( $use ) ?? Char::EMPTY ] ) ;
            }
        }

        foreach ( $rules as $media => $rule )
        {
            $record = $this->read( (string) $media ) ;

            if ( $record === null || ( $rule === MediaOnRemove::TRASH && ( $record->{ MediaProp::TRASHED } ?? null ) !== null ) )
            {
                unset( $rules[ $media ] ) ;
            }
        }

        return $rules ;
    }

    /**
     * Lets go the media of links removed.
     *
     * @param list<object> $links   The links removed, with the fields of {@see MediaAttacher::FIELDS}.
     * @param string|null  $account The key of the user who removed them, written on a media that goes to the trash ; null when
     *                              nobody is known.
     * @param bool         $erase   Whether a media may be erased ({@see releasable()}).
     *
     * @return array<array-key, string> What became of each media that left, by key : {@see MediaOnRemove::TRASH} or
     *                                  {@see MediaOnRemove::PURGE}.
     */
    public function release( array $links , ?string $account = null , bool $erase = true ) :array
    {
        try
        {
            $rules = $this->releasable( $links , $erase ) ;
        }
        catch ( Throwable $exception )
        {
            $this->logger?->error( sprintf( 'What becomes of the media of %d links removed cannot be read, they stay : %s' , count( $links ) , $exception->getMessage() ) ) ;
            return [] ;
        }

        $released = [] ;

        foreach ( $rules as $media => $rule )
        {
            try
            {
                $this->leave( (string) $media , $rule , $account ) ;

                $released[ $media ] = $rule ;
            }
            catch ( Throwable $exception )
            {
                $this->logger?->error( sprintf( 'The media "%s" cannot leave with its resource (%s) : %s' , $media , $rule , $exception->getMessage() ) ) ;
            }
        }

        return $released ;
    }

    /**
     * Sends a media to the trash, or erases it.
     *
     * @throws BindException
     * @throws DateInvalidTimeZoneException
     * @throws DateMalformedStringException
     * @throws StorageException When its file cannot be erased.
     */
    private function leave( string $media , string $rule , ?string $account ) :void
    {
        $record = $this->read( $media ) ;

        if ( $record === null )
        {
            return ;
        }

        if ( $rule === MediaOnRemove::PURGE )
        {
            $this->purger->purge( $record ) ;
            return ;
        }

        $catalogue = $record->{ MediaProp::CATALOGUE } ?? null ;
        $rules     = is_string( $catalogue ) ? $this->catalogues->get( $catalogue ) : null ;

        $this->medias->update( [ Arango::DOC => mediaTrashFields( now() , $account , $rules ) , Arango::VALUE => $media ] ) ;
    }

    /**
     * Returns the key of the media of a link, or null.
     */
    private static function mediaOf( object $link ) :?string
    {
        $to    = $link->{ Schema::_TO } ?? null ;
        $slash = is_string( $to ) ? strrpos( $to , Char::SLASH ) : false ;
        $key   = is_string( $to ) && $slash !== false ? substr( $to , $slash + 1 ) : Char::EMPTY ;

        return $key === Char::EMPTY ? null : $key ;
    }

    /**
     * Reads the record of a media, with what its purge needs ({@see MediaPurger::FIELDS}).
     */
    private function read( string $media ) :?object
    {
        $record = $this->medias->get
        ([
            Arango::KEY          => Schema::_KEY ,
            Arango::QUERY_FIELDS => MediaPurger::FIELDS ,
            Arango::VALUE        => $media ,
        ]) ;

        return is_object( $record ) ? $record : null ;
    }

    /**
     * Returns what the property of a link says of its media ; {@see MediaOnRemove::KEEP} for a property that is no longer
     * there, or that cannot be read.
     */
    private function ruleOf( object $link ) :string
    {
        $type     = $link->{ Schema::ADDITIONAL_TYPE  } ?? null ;
        $property = $link->{ MediaLinkField::PROPERTY } ?? null ;

        if ( !is_string( $type ) || !is_string( $property ) )
        {
            return MediaOnRemove::KEEP ;
        }

        try
        {
            return $this->properties->get( $type , $property )->onRemove ?? MediaOnRemove::KEEP ;
        }
        catch ( InvalidArgumentException )
        {
            return MediaOnRemove::KEEP ;
        }
    }
}
