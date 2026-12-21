<?php

namespace oihana\api\medias ;

use InvalidArgumentException ;

use oihana\api\medias\enums\MediaConfig ;
use oihana\api\medias\enums\MediaShareLinkField ;
use oihana\enums\Char ;
use oihana\enums\HashAlgorithm ;

use org\schema\constants\Schema ;

use function oihana\core\encoding\base64UrlEncode ;

/**
 * The addresses of the share links of the media library, and how long the links last.
 *
 * The token of a link — the last part of its address — is its key, then a signature made with the secret of the
 * configuration and the salt kept with the link :
 *
 * ```
 * https://app.example.org/l/9001-8PqU0c5mV…
 * ```
 *
 * The address is thus made again whenever its maker asks for it, and the base holds nothing that opens a link : a copy
 * of it without the secret gives no address. Another salt gives a link another address ; another secret, to all of them.
 *
 * Once the password of a link is given — or the code of a personal one —, a **pass** proves it for the readings that
 * follow : it says when it ends, and is signed with the link, its salt and the hash of its password — it falls with any of
 * them.
 *
 * ```php
 * $signer = MediaShareLinkSigner::fromConfig( $config[ 'medias' ] ?? null ) ;
 *
 * $token = $signer->token( $link ) ;
 * $signer->keyOf( $token ) ;          // '9001'
 * $signer->opens( $token , $link ) ;  // true
 * ```
 *
 * An empty secret makes no link, and opens none ({@see enabled()}).
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final readonly class MediaShareLinkSigner
{
    /**
     * Creates the signer.
     *
     * @param string $secret     The secret of the addresses ; empty, no link is made and none opens.
     * @param string $url        The address of the page a link opens, with {@see self::PLACEHOLDER} in it.
     * @param int    $expires    The days a link lasts when its maker does not say.
     * @param int    $maxExpires The most days a link lasts.
     * @param int    $passTtl    How long a password is not asked again, in seconds.
     *
     * @throws InvalidArgumentException If the address has no place for the token, a duration is not positive, or the
     *                                  default one is longer than the longest.
     */
    public function __construct
    (
        private string $secret     = Char::EMPTY ,
        public  string $url        = self::PLACEHOLDER ,
        public  int    $expires    = self::EXPIRES ,
        public  int    $maxExpires = self::MAX_EXPIRES ,
        public  int    $passTtl    = self::PASS_TTL
    )
    {
        if ( !str_contains( $url , self::PLACEHOLDER ) )
        {
            throw new InvalidArgumentException( sprintf( 'The address of the share links must hold "%s".' , self::PLACEHOLDER ) ) ;
        }

        if ( $expires < 1 || $maxExpires < 1 || $passTtl < 1 )
        {
            throw new InvalidArgumentException( sprintf( 'The durations of the share links are positive : expires %d, maxExpires %d, passTtl %d given.' , $expires , $maxExpires , $passTtl ) ) ;
        }

        if ( $expires > $maxExpires )
        {
            throw new InvalidArgumentException( sprintf( 'A share link cannot last longer by default (%d days) than at most (%d days).' , $expires , $maxExpires ) ) ;
        }
    }

    /**
     * The days a link lasts by default.
     */
    public const int EXPIRES = 30 ;

    /**
     * The most days a link lasts by default.
     */
    public const int MAX_EXPIRES = 90 ;

    /**
     * How long a password is not asked again by default, in seconds : eight hours.
     */
    public const int PASS_TTL = 28800 ;

    /**
     * The place of the token in the address of the page.
     */
    public const string PLACEHOLDER = '{token}' ;

    /**
     * The shape of a token, and of a pass : a key or a date, then a signature.
     */
    public const string TOKEN_PATTERN = '/^([A-Za-z0-9]+)-([A-Za-z0-9_-]{43})$/D' ;

    /**
     * Creates the signer from the section `[medias]` of the configuration : its table `shares`. No section, or no table,
     * is a signer without a secret.
     *
     * ```toml
     * [medias.shares]
     * linkSecret = "…"
     * linkUrl    = "https://app.example.org/l/{token}"
     * expires    = 30
     * maxExpires = 90
     * passTtl    = 28800
     * ```
     *
     * @param mixed $section The section `[medias]`.
     *
     * @return self
     *
     * @throws InvalidArgumentException If the table or one of its values is not of its type.
     */
    public static function fromConfig( mixed $section ) :self
    {
        $shares = is_array( $section ) ? ( $section[ MediaConfig::SHARES ] ?? null ) : null ;

        if ( $shares === null )
        {
            return new self() ;
        }

        if ( !is_array( $shares ) )
        {
            throw new InvalidArgumentException( 'The shares of the media library must be a table.' ) ;
        }

        $secret     = $shares[ MediaConfig::LINK_SECRET ] ?? Char::EMPTY ;
        $url        = $shares[ MediaConfig::LINK_URL    ] ?? self::PLACEHOLDER ;
        $expires    = $shares[ MediaConfig::EXPIRES     ] ?? self::EXPIRES ;
        $maxExpires = $shares[ MediaConfig::MAX_EXPIRES ] ?? self::MAX_EXPIRES ;
        $passTtl    = $shares[ MediaConfig::PASS_TTL    ] ?? self::PASS_TTL ;

        if ( !is_string( $secret ) || !is_string( $url ) )
        {
            throw new InvalidArgumentException( 'The secret and the address of the share links must be texts.' ) ;
        }

        if ( !is_int( $expires ) || !is_int( $maxExpires ) || !is_int( $passTtl ) )
        {
            throw new InvalidArgumentException( 'The durations of the share links must be whole numbers.' ) ;
        }

        return new self( trim( $secret ) , $url , $expires , $maxExpires , $passTtl ) ;
    }

    /**
     * The address of the page a link opens.
     *
     * @param object $link The link : its key and its salt.
     *
     * @return string|null Null without a secret.
     */
    public function address( object $link ) :?string
    {
        $token = $this->token( $link ) ;

        return $token === null ? null : str_replace( self::PLACEHOLDER , $token , $this->url ) ;
    }

    /**
     * The seal of the code that opens a personal link : what is kept of it. A code is short, and would be found again from
     * a plain hash ; without the secret, nothing is found from its seal. It falls with the address of the link.
     *
     * @param object $link The link : its key and its salt.
     * @param string $code The code.
     *
     * @return string|null Null without a secret.
     */
    public function code( object $link , string $code ) :?string
    {
        return $this->enabled() ? $this->sign( MediaShareLinkField::CODE , self::text( $link , Schema::_KEY ) , self::text( $link , MediaShareLinkField::SALT ) , $code ) : null ;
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
     * The key of the link a token names. It opens nothing by itself : {@see opens()} checks the token.
     *
     * @param string $token The token.
     *
     * @return string|null Null when it has not the shape of a token.
     */
    public function keyOf( string $token ) :?string
    {
        return preg_match( self::TOKEN_PATTERN , $token , $parts ) === 1 ? $parts[ 1 ] : null ;
    }

    /**
     * Whether a token is that of a link.
     *
     * @param string $token The token.
     * @param object $link  The link : its key and its salt.
     *
     * @return bool
     */
    public function opens( string $token , object $link ) :bool
    {
        $own = $this->token( $link ) ;

        return $own !== null && hash_equals( $own , $token ) ;
    }

    /**
     * The pass of a link whose password, or whose code, was given.
     *
     * @param object $link The link : its key, its salt and the hash of its password.
     * @param int    $now  The current Unix timestamp.
     *
     * @return string|null Null without a secret.
     */
    public function pass( object $link , int $now ) :?string
    {
        return $this->enabled() ? $this->passUntil( $link , $now + $this->passTtl ) : null ;
    }

    /**
     * Whether a pass is that of a link, and still holds.
     *
     * @param string $pass The pass.
     * @param object $link The link : its key, its salt and the hash of its password.
     * @param int    $now  The current Unix timestamp.
     *
     * @return bool
     */
    public function passes( string $pass , object $link , int $now ) :bool
    {
        if ( !$this->enabled() || preg_match( self::TOKEN_PATTERN , $pass , $parts ) !== 1 || !ctype_digit( $parts[ 1 ] ) )
        {
            return false ;
        }

        $until = (int) $parts[ 1 ] ;

        return $until > $now && hash_equals( $this->passUntil( $link , $until ) , $pass ) ;
    }

    /**
     * The token of a link.
     *
     * @param object $link The link : its key and its salt.
     *
     * @return string|null Null without a secret, or for a link without its key or its salt.
     */
    public function token( object $link ) :?string
    {
        $key  = self::text( $link , Schema::_KEY ) ;
        $salt = self::text( $link , MediaShareLinkField::SALT ) ;

        if ( !$this->enabled() || $key === Char::EMPTY || $salt === Char::EMPTY )
        {
            return null ;
        }

        return $key . Char::DASH . $this->sign( MediaShareLinkField::TOKEN , $key , $salt ) ;
    }

    /**
     * The pass of a link that ends at a given time.
     *
     * @param object $link  The link.
     * @param int    $until The Unix timestamp of its end.
     *
     * @return string
     */
    private function passUntil( object $link , int $until ) :string
    {
        return $until . Char::DASH . $this->sign
        (
            MediaShareLinkField::PASS ,
            self::text( $link , Schema::_KEY ) ,
            self::text( $link , MediaShareLinkField::SALT ) ,
            self::text( $link , MediaShareLinkField::PASSWORD ) ,
            (string) $until
        ) ;
    }

    /**
     * Signs texts : what the signature is for comes first, so that a pass is never a token.
     *
     * @param string ...$parts The texts.
     *
     * @return string
     */
    private function sign( string ...$parts ) :string
    {
        return base64UrlEncode( hash_hmac( HashAlgorithm::SHA256 , implode( Char::LF , $parts ) , $this->secret , true ) ) ;
    }

    /**
     * A property of a link, as a text.
     *
     * @param object $link     The link.
     * @param string $property The property.
     *
     * @return string Empty when it is missing.
     */
    private static function text( object $link , string $property ) :string
    {
        $value = $link->{ $property } ?? null ;

        return is_string( $value ) ? $value : Char::EMPTY ;
    }
}
