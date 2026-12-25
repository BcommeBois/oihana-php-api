<?php

namespace oihana\api\medias\embeds ;

use oihana\enums\Char ;
use oihana\enums\http\UrlComponent ;

use function oihana\http\helpers\url\parseQueryString ;

/**
 * The address of a media of another site, as someone pastes it, cut into what a {@see MediaEmbedService} reads : its host,
 * the segments of its path, its query.
 *
 * 🚨 **The address is read, never called.** It is `https`, and names a host and nothing else before its path : no user, no
 * password, no port, no address of a network between brackets. Anything else gives no address at all.
 *
 * ```php
 * $address = MediaEmbedAddress::from( 'https://www.youtube.com/watch?v=jNQXAC9IVRw&t=12' ) ;
 *
 * $address->host         ; // 'www.youtube.com'
 * $address->segments     ; // [ 'watch' ]
 * $address->query( 'v' ) ; // 'jNQXAC9IVRw'
 *
 * MediaEmbedAddress::from( 'https://youtube.com@example.org/' ) ; // null
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\embeds
 */
final readonly class MediaEmbedAddress
{
    /**
     * Creates an address : {@see self::from()} reads one.
     *
     * @param string                      $host     Its host, in lowercase.
     * @param list<string>                $segments The segments of its path, without the empty ones.
     * @param array<string, list<string>> $query    The values of its query, by name.
     */
    private function __construct
    (
        public  string $host     ,
        public  array  $segments ,
        private array  $query
    ) {}

    /**
     * The longest address read, in bytes.
     */
    public const int MAX_LENGTH = 2048 ;

    /**
     * The form of an address : `https`, a host, then a path, a query and a fragment, each optional. The parts read are
     * named as in {@see UrlComponent}.
     */
    private const string PATTERN = '~^https://'
        . '(?<'       . UrlComponent::HOST  . '>[a-z\d.-]+)'
        . '(?<'       . UrlComponent::PATH  . '>/[^?#\s\\\\]*)?'
        . '(?:\?(?<' . UrlComponent::QUERY . '>[^#\s]*))?'
        . '(?:#\S*)?$~iD' ;

    /**
     * Reads an address. The blanks around it are left out.
     *
     * @param string $address The address, as it was pasted.
     *
     * @return MediaEmbedAddress|null Null when it is not one.
     */
    public static function from( string $address ) :?MediaEmbedAddress
    {
        $address = trim( $address ) ;

        if ( strlen( $address ) > self::MAX_LENGTH || preg_match( self::PATTERN , $address , $parts ) !== 1 )
        {
            return null ;
        }

        $segments = array_filter( explode( Char::SLASH , $parts[ UrlComponent::PATH ] ?? Char::EMPTY ) , static fn( string $segment ) :bool => $segment !== Char::EMPTY ) ;

        return new self( strtolower( $parts[ UrlComponent::HOST ] ) , array_values( $segments ) , parseQueryString( $parts[ UrlComponent::QUERY ] ?? Char::EMPTY ) ) ;
    }

    /**
     * Returns a value of the query : the first one, when its name is there more than once.
     *
     * @param string $name The name.
     *
     * @return string|null Null when the name is not there.
     */
    public function query( string $name ) :?string
    {
        return $this->query[ $name ][ 0 ] ?? null ;
    }
}
