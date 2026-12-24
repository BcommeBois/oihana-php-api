<?php

namespace oihana\api\medias\controllers ;

use InvalidArgumentException ;
use ReflectionException ;

use DI\Container ;
use DI\DependencyException ;
use DI\NotFoundException ;

use oihana\api\medias\controllers\traits\MediaAccountTrait ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaShareField ;
use oihana\api\medias\enums\MediaShareObject ;
use oihana\api\medias\enums\MediaShareRefusal ;
use oihana\api\medias\enums\MediaShareStatus ;
use oihana\api\medias\MediaShares ;
use oihana\arango\enums\Arango ;
use oihana\controllers\Controller ;
use oihana\enums\http\HttpStatusCode ;
use oihana\enums\Output ;
use oihana\exceptions\BindException ;

use org\schema\constants\Schema ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;
use Psr\Http\Message\ResponseInterface as Response ;
use Psr\Http\Message\ServerRequestInterface as Request ;

use function oihana\core\container\resolveDependency ;

/**
 * The shares of the media library the caller receives — « shared with me » : `GET /me/shares`, and one of them,
 * `GET /me/shares/{id}` — the page a mail of a share opens.
 *
 * The shares made to the caller, and to each of his roles, which still hold — the most recent first, served as
 * {@see MediaShares::present()} serves them. Two filters of the query : `additionalType` (`folder` or `media`) and
 * `catalogue`.
 *
 * ```php
 * new MeMediaSharesController
 * (
 *     $container ,
 *     [
 *         MeMediaSharesController::SHARES      => MediaShares::class ,
 *         MeMediaSharesController::USERS_MODEL => 'users' ,
 *     ]
 * ) ;
 * ```
 *
 * A caller who is no user — a service — receives nothing : `401`.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\controllers
 */
class MeMediaSharesController extends Controller
{
    /**
     * Creates the controller.
     *
     * @param Container           $container The DI container.
     * @param array<string,mixed> $init      The options of a controller, {@see self::SHARES}, the users model and the
     *                                       service that calls.
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws InvalidArgumentException If the shares are missing.
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function __construct( Container $container , array $init = [] )
    {
        parent::__construct( $container , $init ) ;

        $this->initializeAccounts( $container , $init ) ;

        $shares = resolveDependency( $init[ self::SHARES ] ?? null , $container ) ;

        if ( !$shares instanceof MediaShares )
        {
            throw new InvalidArgumentException( 'The shares of the caller need the shares, as an instance or a service of the container.' ) ;
        }

        $this->shares = $shares ;
    }

    use MediaAccountTrait ;

    /**
     * The option of the shares : a {@see MediaShares} instance, or its service in the container.
     */
    public const string SHARES = 'shares' ;

    /**
     * The shares.
     */
    protected MediaShares $shares ;

    /**
     * Reads a share the caller receives : `GET /me/shares/{id}` — the page a mail of a share opens.
     *
     * | Case                                                     | Answer                                         |
     * |:---------------------------------------------------------|:-----------------------------------------------|
     * | a share to the caller or to one of his roles, holding    | `200`, the share served, `status` : `active`   |
     * | the same, ended but still kept                           | `200`, `status` : `expired`                    |
     * | no share has the key (removed, purged, its object gone)  | `404`                                          |
     * | a share to the caller a closed folder pauses             | `404`                                          |
     * | a share to someone else                                  | `403`, `reason` : `notRecipient`, nothing more |
     * | a caller who is no user                                  | `401`                                          |
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     The arguments of the route : `id`, the key of the share.
     * @param array<string,mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed The response, or the share without a response.
     *
     * @throws BindException If a bind variable is already bound to another value.
     */
    public function get( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $user = $this->account( $request ) ;

        if ( $user === null )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNAUTHORIZED , 'Only a user receives shares.' ) ;
        }

        $key   = $args[ Arango::ID ] ?? null ;
        $key   = is_string( $key ) || is_int( $key ) ? (string) $key : '' ;
        $share = $key !== '' ? $this->shares->get( $key ) : null ;

        if ( $share === null )
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND ) ;
        }

        if ( !$this->shares->isFor( $share , $user ) )
        {
            return $this->fail
            (
                $request ,
                $response ,
                HttpStatusCode::FORBIDDEN ,
                'The share is not made to this account.' ,
                [ Output::REASON => MediaShareRefusal::NOT_RECIPIENT ]
            ) ;
        }

        $served = $this->shares->present( [ $share ] )[ 0 ] ?? null ;

        if ( ( $served[ MediaShareField::STATUS ] ?? null ) === MediaShareStatus::PAUSED )
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND ) ;
        }

        return $this->success( $request , $response , $served ) ;
    }

    /**
     * Reads the shares the caller receives : `GET /me/shares[?additionalType=folder|media][&catalogue=<key>]` — without
     * those a closed folder pauses.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     Unused, kept for the signature of a route.
     * @param array<string,mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed The response, or the shares without a response.
     *
     * @throws BindException If a bind variable is already bound to another value.
     */
    public function list( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $user = $this->account( $request ) ;

        if ( $user === null )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNAUTHORIZED , 'Only a user receives shares.' ) ;
        }

        $query     = $request?->getQueryParams() ?? [] ;
        $type      = $query[ Schema::ADDITIONAL_TYPE ] ?? null ;
        $catalogue = $query[ MediaProp::CATALOGUE ] ?? null ;

        if ( ( $type !== null && !MediaShareObject::includes( $type , true ) ) || ( $catalogue !== null && !is_string( $catalogue ) ) )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , 'The additionalType is folder or media ; the catalogue, a key.' ) ;
        }

        $shares = $this->shares->received
        (
            $user ,
            is_string( $type ) ? $type : null ,
            is_string( $catalogue ) && $catalogue !== '' ? $catalogue : null
        ) ;

        $served = array_values
        (
            array_filter
            (
                $this->shares->present( $shares ) ,
                static fn( array $share ) :bool => ( $share[ MediaShareField::STATUS ] ?? null ) !== MediaShareStatus::PAUSED
            )
        ) ;

        return $this->success( $request , $response , $served ) ;
    }
}
