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
use oihana\api\medias\MediaShares ;
use oihana\controllers\Controller ;
use oihana\enums\http\HttpStatusCode ;
use oihana\exceptions\BindException ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;
use Psr\Http\Message\ResponseInterface as Response ;
use Psr\Http\Message\ServerRequestInterface as Request ;

use function oihana\core\container\resolveDependency ;

/**
 * The shares of the media library the caller receives — « shared with me » : `GET /me/shares`.
 *
 * The shares made to the caller, and to each of his roles, which still hold — the most recent first, served as
 * {@see MediaShares::present()} serves them. Two filters of the query : `type` (`folder` or `media`) and `catalogue`.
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
     * Reads the shares the caller receives : `GET /me/shares[?type=folder|media][&catalogue=<key>]`.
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
        $type      = $query[ MediaShareField::TYPE ] ?? null ;
        $catalogue = $query[ MediaProp::CATALOGUE ] ?? null ;

        if ( ( $type !== null && !MediaShareObject::includes( $type , true ) ) || ( $catalogue !== null && !is_string( $catalogue ) ) )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , 'The type is folder or media ; the catalogue, a key.' ) ;
        }

        $shares = $this->shares->received
        (
            $user ,
            is_string( $type ) ? $type : null ,
            is_string( $catalogue ) && $catalogue !== '' ? $catalogue : null
        ) ;

        return $this->success( $request , $response , $this->shares->present( $shares ) ) ;
    }
}
