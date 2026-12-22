<?php

namespace oihana\api\medias\controllers\traits ;

use InvalidArgumentException ;

use DI\Container ;

use oihana\api\medias\enums\MediaShareEventField ;
use oihana\api\medias\enums\MediaShareEventType ;
use oihana\api\medias\enums\MediaShareLinkField ;
use oihana\api\medias\exceptions\MediaShareCodesUnavailableException ;
use oihana\api\medias\MediaShareLinkAttempts ;
use oihana\api\medias\MediaShareLinkCodes ;
use oihana\api\medias\MediaShareLinkNotifier ;
use oihana\api\medias\MediaShareLinks ;
use oihana\enums\Char ;
use oihana\enums\http\HttpHeader ;
use oihana\enums\http\HttpStatusCode ;

use org\schema\constants\Schema ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;
use Psr\Http\Message\ResponseInterface as Response ;
use Psr\Http\Message\ServerRequestInterface as Request ;

use Random\RandomException ;

use function oihana\core\container\resolveDependency ;
use function oihana\masking\maskEmailPartially ;

/**
 * The entry of a share link that asks for something : {@see open()}, `POST /links/{token}/open`, takes the password
 * or the code and gives a pass ; {@see code()}, `POST /links/{token}/code`, sends a code to the recipient of a personal
 * link. The tries are counted ({@see MediaShareLinkAttempts}).
 *
 * The class that uses it calls {@see initializeOpen()} from its constructor.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\controllers\traits
 */
trait MediaShareOpenTrait
{
    /**
     * The option of the counter of the attempts : a {@see MediaShareLinkAttempts} instance, or its service in the container.
     */
    public const string ATTEMPTS = 'attempts' ;

    /**
     * The method that sends a code ({@see code()}), for a route.
     */
    public const string CODE = 'code' ;

    /**
     * The option of the codes of the personal links : a {@see MediaShareLinkCodes} instance, or its service in the
     * container.
     */
    public const string CODES = 'codes' ;

    /**
     * The option of what writes to the recipient of a personal link : a {@see MediaShareLinkNotifier} instance, or its
     * service in the container.
     */
    public const string NOTIFIER = 'notifier' ;

    /**
     * The method that takes a password, or a code ({@see open()}), for a route.
     */
    public const string OPEN = 'open' ;

    /**
     * The counter of the attempts.
     */
    protected MediaShareLinkAttempts $attempts ;

    /**
     * The codes of the personal links ; null opens none.
     */
    protected ?MediaShareLinkCodes $codes = null ;

    /**
     * What writes to the recipient of a personal link ; null sends no code.
     */
    protected ?MediaShareLinkNotifier $notifier = null ;

    /**
     * Sends a code to the recipient of a personal link : `POST /links/{token}/code`, without a body. The page of the visitor
     * asks for it when he clicks, never by itself.
     *
     * ```json
     * { "email" : "j•••@example.org" , "ttl" : 900 , "retryAfter" : 60 }
     * ```
     *
     * `ttl` is the life of the code, `retryAfter` the wait before another one, in seconds. A new code replaces the former
     * one. The mail is sent before the answer, which tells the truth : `502` when it did not leave, and another code may be
     * asked for at once.
     *
     * A code a minute at most, and {@see MediaShareLinkCodes::SENDS} an hour : `429` with `Retry-After`. A link that is not
     * personal has no code : `404`.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     The arguments of the route : `token`.
     *
     * @return mixed The response, or the record without a response.
     *
     * @throws RandomException When no code can be drawn.
     */
    public function code( ?Request $request = null , ?Response $response = null , array $args = [] ) :mixed
    {
        $response = $response === null ? null : self::guarded( $response ) ;
        $visit    = $this->links->visit( self::argument( $args , MediaShareLinkField::TOKEN ) ) ;
        $link     = $visit[ 0 ] ?? null ;
        $email    = $link === null ? null : MediaShareLinks::recipientOf( $link ) ;

        if ( $link === null || $email === null )
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND ) ;
        }

        if ( $this->codes === null || $this->notifier === null )
        {
            return $this->unavailable( $request , $response ) ;
        }

        $key  = self::text( $link , Schema::_KEY ) ;
        $code = MediaShareLinkCodes::draw() ;

        try
        {
            $wait = $this->codes->ask( $key ) ;

            if ( $wait > 0 )
            {
                return $this->fail
                (
                    $request ,
                    $response?->withHeader( HttpHeader::RETRY_AFTER , (string) $wait ) ,
                    HttpStatusCode::TOO_MANY_REQUESTS ,
                    'Too many codes sent for this link : try again later.'
                ) ;
            }

            $this->codes->keep( $key , $this->links->sealOf( $link , $code ) ?? throw new MediaShareCodesUnavailableException( 'No secret seals the codes of the share links.' ) ) ;
        }
        catch ( MediaShareCodesUnavailableException $error )
        {
            return $this->unavailable( $request , $response , $error ) ;
        }

        if ( !$this->notifier->sendCode( $link , $code , $this->codes->ttl ) )
        {
            $this->codes->forget( $key ) ;

            return $this->fail( $request , $response , HttpStatusCode::BAD_GATEWAY , 'The mail of the code did not leave.' ) ;
        }

        $ttl = $this->codes->ttl ;

        $this->journal( $request , MediaShareEventType::CODE_SENT , $link , $visit[ 1 ] ?? null ) ;

        return $this->success
        (
            $request ,
            $response ,
            [
                MediaShareLinkField::EMAIL       => maskEmailPartially( $email ) ,
                MediaShareLinkField::TTL         => $ttl ,
                MediaShareLinkField::RETRY_AFTER => MediaShareLinkCodes::PAUSE ,
            ]
        ) ;
    }

    /**
     * Takes the password of a link, or the code of a personal one : `POST /links/{token}/open`, a JSON body. Counts an opening.
     *
     * ```json
     * { "password" : "oak-and-pine" }
     * ```
     * ```json
     * { "code" : "482913" }
     * ```
     *
     * The answer is what {@see get()} serves, with `pass` : the proof to send in {@see self::PASS_HEADER}, good until
     * the password, the address or the link changes — a few hours at most ({@see MediaShareLinkSigner}).
     *
     * A wrong password answers `401`, one that is no text `422`. After too many wrong ones on the same link, wherever they
     * come from, `429` with `Retry-After` — the password is not even read ({@see MediaShareLinkAttempts}). A link without
     * either is opened by any.
     *
     * A wrong code is answered as a wrong password. It falls after {@see MediaShareLinkCodes::TRIES} wrong tries, once used,
     * and at its end : the answer, `401`, does not tell which. Without the cache that keeps the codes, `503`.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     The arguments of the route : `token`.
     *
     * @return mixed The response, or the record without a response.
     */
    public function open( ?Request $request = null , ?Response $response = null , array $args = [] ) :mixed
    {
        $response = $response === null ? null : self::guarded( $response ) ;
        $token    = self::argument( $args , MediaShareLinkField::TOKEN ) ;
        $visit    = $this->links->visit( $token ) ;

        if ( $visit === null )
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND ) ;
        }

        [ $link , $object ] = $visit ;

        if ( MediaShareLinks::isLocked( $link ) )
        {
            $body     = $request?->getParsedBody() ;
            $body     = is_array( $body ) ? $body : [] ;
            $key      = self::text( $link , Schema::_KEY ) ;
            $personal = MediaShareLinks::recipientOf( $link ) !== null ;
            $secret   = $personal ? MediaShareLinkCodes::read( $body[ MediaShareLinkField::CODE ] ?? null ) : ( $body[ MediaShareLinkField::PASSWORD ] ?? null ) ;

            if ( !is_string( $secret ) || $secret === Char::EMPTY )
            {
                return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , self::askedFor( $link ) ) ;
            }

            $tries = $this->attempts->attempt( $key ) ;

            if ( $tries > $this->attempts->limit )
            {
                if ( $tries === $this->attempts->limit + 1 )
                {
                    $this->journal( $request , MediaShareEventType::VISITOR_BLOCKED , $link , $object , null , [ MediaShareEventField::ATTEMPTS => $this->attempts->limit ] ) ;
                }

                return $this->fail
                (
                    $request ,
                    $response?->withHeader( HttpHeader::RETRY_AFTER , (string) $this->attempts->retryAfter() ) ,
                    HttpStatusCode::TOO_MANY_REQUESTS ,
                    'Too many wrong tries on this link : try again later.'
                ) ;
            }

            try
            {
                $right = $personal ? $this->usesCode( $link , $secret ) : $this->links->unlocks( $link , $secret ) ;
            }
            catch ( MediaShareCodesUnavailableException $error )
            {
                return $this->unavailable( $request , $response , $error ) ;
            }

            if ( !$right )
            {
                $this->journal( $request , $personal ? MediaShareEventType::CODE_REFUSED : MediaShareEventType::PASSWORD_REFUSED , $link , $object ) ;

                return $this->locked( $request , $response , $link ) ;
            }

            $this->attempts->giveBack( $key ) ;
        }

        $this->links->opened( $link ) ;
        $this->journal( $request , MediaShareEventType::LINK_OPENED , $link , $object ) ;

        return $this->success
        (
            $request ,
            $response ,
            [ ...$this->record( $link , $object , $token ) , MediaShareLinkField::PASS => $this->links->pass( $link ) ]
        ) ;
    }

    /**
     * Reads the counter of the attempts, the codes and what writes them from the options of the controller :
     * {@see self::ATTEMPTS}, {@see self::CODES} and {@see self::NOTIFIER}.
     *
     * @param Container            $container The container.
     * @param array<string, mixed> $init      The options of the controller.
     *
     * @return static
     *
     * @throws ContainerExceptionInterface
     * @throws InvalidArgumentException Without the counter of the attempts : a password could be tried without end.
     * @throws NotFoundExceptionInterface
     */
    protected function initializeOpen( Container $container , array $init ) :static
    {
        $attempts = resolveDependency( $init[ self::ATTEMPTS ] ?? null , $container ) ;
        $codes    = resolveDependency( $init[ self::CODES    ] ?? null , $container ) ;
        $notifier = resolveDependency( $init[ self::NOTIFIER ] ?? null , $container ) ;

        if ( !$attempts instanceof MediaShareLinkAttempts )
        {
            throw new InvalidArgumentException( 'The controller of a visitor needs the counter of the attempts.' ) ;
        }

        $this->attempts = $attempts ;
        $this->codes    = $codes    instanceof MediaShareLinkCodes    ? $codes    : null ;
        $this->notifier = $notifier instanceof MediaShareLinkNotifier ? $notifier : null ;

        return $this ;
    }

    /**
     * Answers that no code is sent nor checked for now ; the log says why.
     *
     * @param Request|null                             $request  The request.
     * @param Response|null                            $response The response.
     * @param MediaShareCodesUnavailableException|null $error    The error ; null when the controller has no codes.
     *
     * @return mixed
     */
    private function unavailable( ?Request $request , ?Response $response , ?MediaShareCodesUnavailableException $error = null ) :mixed
    {
        $this->logger?->error( $error?->getMessage() ?? 'The personal share links open nothing : the controller of a visitor has neither codes nor a notifier.' ) ;

        return $this->fail( $request , $response , HttpStatusCode::SERVICE_UNAVAILABLE , 'No code is sent nor checked for now.' ) ;
    }

    /**
     * Uses the code of a personal link.
     *
     * @param object $link The link.
     * @param string $code The code given.
     *
     * @return bool Whether it was the code.
     *
     * @throws MediaShareCodesUnavailableException When the codes cannot be checked.
     */
    private function usesCode( object $link , string $code ) :bool
    {
        $seal = $this->links->sealOf( $link , $code ) ;

        if ( $this->codes === null || $seal === null )
        {
            throw new MediaShareCodesUnavailableException( 'The controller of a visitor has no codes, or no secret seals them.' ) ;
        }

        return $this->codes->uses( self::text( $link , Schema::_KEY ) , $seal ) ;
    }
}
