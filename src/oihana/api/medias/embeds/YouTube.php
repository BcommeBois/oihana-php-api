<?php

namespace oihana\api\medias\embeds ;

use xyz\oihana\schema\medias\VideoObject ;

/**
 * The videos of YouTube.
 *
 * | Address read                                        | Page kept                                     |
 * | :--                                                 | :--                                           |
 * | `youtube.com/watch?v=…`, with or without a playlist | `https://www.youtube.com/watch?v=…`           |
 * | `youtu.be/…`                                        | the same                                      |
 * | `youtube.com/embed/…`, `/live/…`, `/v/…`            | the same                                      |
 * | `youtube.com/shorts/…`                              | `https://www.youtube.com/shorts/…`            |
 *
 * A short keeps its form : nothing else tells that the video is taller than wide. The start of a video (`t`) is not kept.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\embeds
 */
final readonly class YouTube extends MediaEmbedService
{
    /**
     * Creates the site.
     */
    public function __construct()
    {
        parent::__construct( self::NAME , self::LABEL , VideoObject::getSchemaType() , self::ENDPOINT ) ;
    }

    /**
     * Where YouTube answers the title of a video.
     */
    public const string ENDPOINT = 'https://www.youtube.com/oembed' ;

    /**
     * The hosts of its pages and of its player.
     */
    public const array HOSTS =
    [
        'youtube.com'              ,
        'www.youtube.com'          ,
        'm.youtube.com'            ,
        'music.youtube.com'        ,
        'youtube-nocookie.com'     ,
        'www.youtube-nocookie.com' ,
    ] ;

    /**
     * The name of the site, as it writes it.
     */
    public const string LABEL = 'YouTube' ;

    /**
     * The name of the site in the rules of a catalogue.
     */
    public const string NAME = 'youtube' ;

    /**
     * The hosts of its short addresses.
     */
    public const array SHORT_HOSTS = [ 'youtu.be' , 'www.youtu.be' ] ;

    /**
     * The first segment of the address of the player.
     */
    private const string EMBED = 'embed' ;

    /**
     * The first segment of the address of the former player.
     */
    private const string FORMER_EMBED = 'v' ;

    /**
     * The identifier of a video.
     */
    private const string IDENTIFIER = '/^[\w-]{11}$/D' ;

    /**
     * The player of a playlist : it stands where the identifier of a video does, and has its length.
     */
    private const string LIST_PLAYER = 'videoseries' ;

    /**
     * The first segment of a video broadcast live.
     */
    private const string LIVE = 'live' ;

    /**
     * The first segment of a short.
     */
    private const string SHORTS = 'shorts' ;

    /**
     * The start of the page of a short.
     */
    private const string SHORTS_PAGE = 'https://www.youtube.com/shorts/' ;

    /**
     * The value of the query that holds the identifier, on the page of a video.
     */
    private const string VIDEO = 'v' ;

    /**
     * The first segments followed by the identifier of a video.
     */
    private const array VIDEO_SEGMENTS = [ self::EMBED , self::FORMER_EMBED , self::LIVE , self::SHORTS ] ;

    /**
     * The first segment of the page of a video.
     */
    private const string WATCH = 'watch' ;

    /**
     * The start of the page of a video.
     */
    private const string WATCH_PAGE = 'https://www.youtube.com/watch?v=' ;

    /**
     * {@inheritDoc}
     */
    public function read( MediaEmbedAddress $address ) :?MediaEmbed
    {
        $first = $address->segments[ 0 ] ?? null ;
        $count = count( $address->segments ) ;

        $identifier = match ( true )
        {
            in_array( $address->host , self::SHORT_HOSTS , true )              => $count === 1 ? $first : null ,
            !in_array( $address->host , self::HOSTS , true )                   => null ,
            $count === 1 && $first === self::WATCH                             => $address->query( self::VIDEO ) ,
            $count === 2 && in_array( $first , self::VIDEO_SEGMENTS , true )   => $address->segments[ 1 ] ,
            default                                                            => null ,
        } ;

        if ( $identifier === null || $identifier === self::LIST_PLAYER || preg_match( self::IDENTIFIER , $identifier ) !== 1 )
        {
            return null ;
        }

        return new MediaEmbed( $this , $identifier , ( $first === self::SHORTS ? self::SHORTS_PAGE : self::WATCH_PAGE ) . $identifier ) ;
    }
}
