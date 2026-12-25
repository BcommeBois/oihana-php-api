<?php

namespace oihana\api\medias\embeds ;

use oihana\enums\Char ;

use xyz\oihana\schema\medias\AudioObject ;

/**
 * The sounds of SoundCloud.
 *
 * | Address read                                  | Page kept                                          |
 * | :--                                           | :--                                                |
 * | `soundcloud.com/forss/flickermood`            | `https://soundcloud.com/forss/flickermood`         |
 * | `m.soundcloud.com/Forss/Flickermood`          | the same : SoundCloud does not tell the case apart |
 * | `soundcloud.com/forss/flickermood/s-0A1b2C3d` | its key is kept                                    |
 *
 * The key opens a sound its author did not list : without it, nobody can play it. It is in the page, not in the identifier.
 *
 * SoundCloud answers for a profile and for an album as it does for a sound : only the address tells them apart, and they are
 * not read. Neither are the short addresses (`on.soundcloud.com`), that only a call would open, nor the address of its
 * player, that names a sound by a number its page does not tell.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\embeds
 */
final readonly class SoundCloud extends MediaEmbedService
{
    /**
     * Creates the site.
     */
    public function __construct()
    {
        parent::__construct( self::NAME , self::LABEL , AudioObject::getSchemaType() , self::ENDPOINT ) ;
    }

    /**
     * Where SoundCloud answers the title of a sound.
     */
    public const string ENDPOINT = 'https://soundcloud.com/oembed' ;

    /**
     * The hosts of its pages.
     */
    public const array HOSTS = [ 'soundcloud.com' , 'www.soundcloud.com' , 'm.soundcloud.com' ] ;

    /**
     * The name of the site, as it writes it.
     */
    public const string LABEL = 'SoundCloud' ;

    /**
     * The name of the site in the rules of a catalogue.
     */
    public const string NAME = 'soundcloud' ;

    /**
     * The second segments that are pages of a profile, not sounds.
     */
    public const array PROFILE_PAGES =
    [
        'albums' , 'comments' , 'followers' , 'following' , 'likes' , 'popular-tracks' , 'reposts' , 'sets' , 'spotlight' , 'toptracks' , 'tracks' ,
    ] ;

    /**
     * The first segments that are pages of the site, not authors.
     */
    public const array SITE_PAGES =
    [
        'charts' , 'discover' , 'feed' , 'imprint' , 'pages' , 'search' , 'settings' , 'stations' , 'stream' , 'tags' , 'terms-of-use' , 'upload' , 'you' ,
    ] ;

    /**
     * The key of a sound that is not listed : the only part whose case is kept.
     */
    private const string KEY = '/^s-[\w-]+$/D' ;

    /**
     * The start of the page of a sound.
     */
    private const string PAGE = 'https://soundcloud.com/' ;

    /**
     * An author, a sound.
     */
    private const string SLUG = '/^[\w-]+$/D' ;

    /**
     * {@inheritDoc}
     */
    public function read( MediaEmbedAddress $address ) :?MediaEmbed
    {
        $count = count( $address->segments ) ;

        if ( !in_array( $address->host , self::HOSTS , true ) || $count < 2 || $count > 3 )
        {
            return null ;
        }

        [ $author , $sound ] = array_map( strtolower( ... ) , $address->segments ) ;

        $key = $address->segments[ 2 ] ?? null ;

        if
        (
            preg_match( self::SLUG , $author ) !== 1 || in_array( $author , self::SITE_PAGES    , true ) ||
            preg_match( self::SLUG , $sound  ) !== 1 || in_array( $sound  , self::PROFILE_PAGES , true ) ||
            ( $key !== null && preg_match( self::KEY , $key ) !== 1 )
        )
        {
            return null ;
        }

        $identifier = $author . Char::SLASH . $sound ;

        return new MediaEmbed( $this , $identifier , self::PAGE . $identifier . ( $key === null ? Char::EMPTY : Char::SLASH . $key ) ) ;
    }
}
