<?php

namespace oihana\api\medias\embeds ;

use oihana\enums\Char ;

use xyz\oihana\schema\medias\VideoObject ;

/**
 * The videos of Vimeo.
 *
 * | Address read                                                                    | Page kept                      |
 * | :--                                                                             | :--                            |
 * | `vimeo.com/76979871`                                                            | `https://vimeo.com/76979871`   |
 * | `vimeo.com/channels/…/76979871`, `/groups/…/videos/…`, `/showcase/…/video/…`    | the same                       |
 * | `player.vimeo.com/video/76979871`                                               | the same                       |
 * | `vimeo.com/76979871/0a1b2c3d4e`, `player.vimeo.com/video/76979871?h=0a1b2c3d4e` | its key is kept                |
 *
 * The key opens a video its author did not list : without it, nobody can play it. It is in the page, not in the identifier.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\embeds
 */
final readonly class Vimeo extends MediaEmbedService
{
    /**
     * Creates the site.
     */
    public function __construct()
    {
        parent::__construct( self::NAME , self::LABEL , VideoObject::getSchemaType() , self::ENDPOINT ) ;
    }

    /**
     * Where Vimeo answers the title of a video.
     */
    public const string ENDPOINT = 'https://vimeo.com/api/oembed.json' ;

    /**
     * The hosts of its pages and of its player.
     */
    public const array HOSTS = [ 'vimeo.com' , 'www.vimeo.com' , 'player.vimeo.com' ] ;

    /**
     * The name of the site, as it writes it.
     */
    public const string LABEL = 'Vimeo' ;

    /**
     * The name of the site in the rules of a catalogue.
     */
    public const string NAME = 'vimeo' ;

    /**
     * The number of a video, in {@see self::PATH_PATTERN}.
     */
    private const string IDENTIFIER = 'identifier' ;

    /**
     * The key of a video that is not listed, in {@see self::PATH_PATTERN}.
     */
    private const string KEY = 'key' ;

    /**
     * The form of a key.
     */
    private const string KEY_PATTERN = '/^[\da-z]{1,64}$/iD' ;

    /**
     * The value of the query that holds the key, in the address of the player.
     */
    private const string KEY_QUERY = 'h' ;

    /**
     * The start of the page of a video.
     */
    private const string PAGE = 'https://vimeo.com/' ;

    /**
     * The path of a video, from its first segment : where it is shown, its number, its key.
     */
    private const string PATH_PATTERN = '~^(?:channels/[\w-]+/|groups/[\w-]+/videos/|(?:album|showcase)/\d+/video/|video/)?'
        . '(?<'     . self::IDENTIFIER . '>[1-9]\d{0,19})'
        . '(?:/(?<' . self::KEY        . '>[\da-z]{1,64}))?$~iD' ;

    /**
     * {@inheritDoc}
     */
    public function read( MediaEmbedAddress $address ) :?MediaEmbed
    {
        if ( !in_array( $address->host , self::HOSTS , true ) || preg_match( self::PATH_PATTERN , implode( Char::SLASH , $address->segments ) , $parts ) !== 1 )
        {
            return null ;
        }

        $identifier = $parts[ self::IDENTIFIER ] ;
        $key        = $parts[ self::KEY ] ?? $address->query( self::KEY_QUERY ) ?? Char::EMPTY ;

        return new MediaEmbed( $this , $identifier , self::PAGE . $identifier . ( preg_match( self::KEY_PATTERN , $key ) === 1 ? Char::SLASH . $key : Char::EMPTY ) ) ;
    }
}
