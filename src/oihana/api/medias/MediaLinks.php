<?php

namespace oihana\api\medias ;

use InvalidArgumentException ;

use oihana\api\medias\enums\MediaConfig ;
use oihana\enums\Char ;
use oihana\http\enums\SignedUrlField ;

use function oihana\http\helpers\signatures\signUrl ;
use function oihana\http\helpers\signatures\verifySignedUrl ;

/**
 * The signed links of the media library : an address that opens one file, without a token, until it expires.
 *
 * A link signs the path of the route that reads a file without a token and its query — never the host, so the address
 * holds behind a proxy or a prefix —, with an expiry (`exp`) and a signature (`sig`, an HMAC keyed by the secret) :
 *
 * ```php
 * $links = MediaLinks::fromConfig( $config[ 'medias' ] ?? null ) ;
 *
 * $path = $links->sign( '/files/42?size=medium' , 600 ) ; // /files/42?exp=…&sig=…&size=medium
 * $links->verify( $path ) ;                               // true, for ten minutes
 * ```
 *
 * No link is stored : changing the secret revokes them all. An empty secret makes none ({@see enabled()}), and opens
 * none.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final readonly class MediaLinks
{
    /**
     * Creates the signer of the links.
     *
     * @param string $secret The secret that signs the links ; empty, no link is made and none opens.
     * @param int    $ttl    How long a link lives when its maker does not say, in seconds.
     * @param int    $maxTtl The longest a link lives, in seconds.
     *
     * @throws InvalidArgumentException If a duration is not positive, or the default one is longer than the longest.
     */
    public function __construct
    (
        public string $secret = Char::EMPTY ,
        public int    $ttl    = self::TTL ,
        public int    $maxTtl = self::MAX_TTL ,
    )
    {
        if ( $ttl < 1 || $maxTtl < 1 )
        {
            throw new InvalidArgumentException( sprintf( 'A link must live at least one second : ttl %d, maxTtl %d given.' , $ttl , $maxTtl ) ) ;
        }

        if ( $ttl > $maxTtl )
        {
            throw new InvalidArgumentException( sprintf( 'A link cannot live longer by default (%d s) than at most (%d s).' , $ttl , $maxTtl ) ) ;
        }
    }

    /**
     * The longest a link lives by default, in seconds : a week.
     */
    public const int MAX_TTL = 604800 ;

    /**
     * The algorithm of the secret of a scope.
     */
    private const string SCOPE_ALGORITHM = 'sha256' ;

    /**
     * How long a link lives by default, in seconds : an hour.
     */
    public const int TTL = 3600 ;

    /**
     * Creates the signer from the section `[medias]` of the configuration : its table `links`. No section, or no table,
     * is a signer without a secret.
     *
     * ```toml
     * [medias.links]
     * secret = "…"
     * ttl    = 3600
     * maxTtl = 604800
     * ```
     *
     * @param mixed $section The section `[medias]`.
     *
     * @return MediaLinks
     *
     * @throws InvalidArgumentException If the table, the secret or a duration is not of its type.
     */
    public static function fromConfig( mixed $section ) :MediaLinks
    {
        $links = is_array( $section ) ? ( $section[ MediaConfig::LINKS ] ?? null ) : null ;

        if ( $links === null )
        {
            return new MediaLinks() ;
        }

        if ( !is_array( $links ) )
        {
            throw new InvalidArgumentException( 'The links of the media library must be a table.' ) ;
        }

        $secret = $links[ MediaConfig::SECRET  ] ?? Char::EMPTY ;
        $ttl    = $links[ MediaConfig::TTL     ] ?? self::TTL ;
        $maxTtl = $links[ MediaConfig::MAX_TTL ] ?? self::MAX_TTL ;

        if ( !is_string( $secret ) || !is_int( $ttl ) || !is_int( $maxTtl ) )
        {
            throw new InvalidArgumentException( 'The secret of the links must be a text, and their durations numbers of seconds.' ) ;
        }

        return new MediaLinks( trim( $secret ) , $ttl , $maxTtl ) ;
    }

    /**
     * Whether links are made : a secret is set.
     *
     * @return bool
     */
    public function enabled() :bool
    {
        return $this->secret !== Char::EMPTY ;
    }

    /**
     * The moment a link expires, read from its address : null when it carries none.
     *
     * @param string $path The address of a link, its path and its query.
     *
     * @return int|null A Unix timestamp.
     */
    public function expiry( string $path ) :?int
    {
        parse_str( (string) parse_url( $path , PHP_URL_QUERY ) , $query ) ;

        $expiry = $query[ SignedUrlField::EXPIRY ] ?? null ;

        return is_string( $expiry ) && ctype_digit( $expiry ) ? (int) $expiry : null ;
    }

    /**
     * Signs a path and its query : the address of a link, alive for `$ttl` seconds.
     *
     * @param string $path The path of the route and its query, without the host.
     * @param int    $ttl  How long the link lives, in seconds — between one and {@see $maxTtl}.
     * @param string $scope What the link is bound to : the closed folder of the media. It opens only while
     *                      {@see verify()} is given the same.
     *
     * @return string The path and its query, with `exp` and `sig`.
     *
     * @throws InvalidArgumentException If no secret is set, or the duration is out of its bounds.
     */
    public function sign( string $path , int $ttl , string $scope = Char::EMPTY ) :string
    {
        if ( !$this->enabled() )
        {
            throw new InvalidArgumentException( 'No link is made without a secret.' ) ;
        }

        if ( $ttl < 1 || $ttl > $this->maxTtl )
        {
            throw new InvalidArgumentException( sprintf( 'A link lives between one second and %d seconds, %d given.' , $this->maxTtl , $ttl ) ) ;
        }

        return signUrl( $path , $this->secretOf( $scope ) , $ttl ) ;
    }

    /**
     * Whether the address of a link opens : signed with the secret, and not expired. A link without an expiry never
     * opens — every link this class makes has one.
     *
     * @param string $path  The path of the route and its query, without the host.
     * @param string $scope What the link must be bound to ({@see sign()}).
     *
     * @return bool
     */
    public function verify( string $path , string $scope = Char::EMPTY ) :bool
    {
        return $this->enabled() && $this->expiry( $path ) !== null && verifySignedUrl( $path , $this->secretOf( $scope ) ) ;
    }

    /**
     * The secret that signs the links of a scope : the secret itself without one, else a secret made of both.
     *
     * @param string $scope The scope.
     *
     * @return string
     */
    private function secretOf( string $scope ) :string
    {
        return $scope === Char::EMPTY ? $this->secret : hash_hmac( self::SCOPE_ALGORITHM , $scope , $this->secret ) ;
    }
}
