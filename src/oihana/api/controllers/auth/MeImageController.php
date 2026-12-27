<?php

namespace oihana\api\controllers\auth;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;
use ReflectionException;
use Throwable;
use oihana\api\controllers\auth\traits\AccountPhotoWriteTrait;
use oihana\api\controllers\auth\traits\CurrentUserTrait;
use oihana\api\medias\controllers\traits\MediaPortraitWriteTrait;
use oihana\controllers\Controller;
use oihana\enums\http\HttpStatusCode;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * The photo of the currently authenticated user, changed by himself.
 *
 * - **POST /me/image** — a `multipart/form-data` form with one file under `file` : it takes the place of the photo there.
 * - **DELETE /me/image** — takes the photo out. Without one, nothing changes.
 * - **PATCH /me/image** — `{ "account" : false }` leaves the photo of his Zitadel account aside, `true` takes it back.
 *
 * All answer the photo to show from now on, or null. It is read at `/users/{id}/image`, as that of anyone
 * ({@see UsersImageController}).
 *
 * No right on the catalogue of the photos is asked : the permission of the route is enough.
 *
 * @package oihana\api\controllers\auth
 * @author  Marc Alcaraz
 */
class MeImageController extends Controller
{
    /**
     * Creates a new MeImageController instance.
     *
     * @param Container            $container
     * @param array<string, mixed> $init      Accepts :
     *                                        - {@see self::USERS_MODEL}
     *                                        - {@see self::ACCOUNT_PHOTOS} (optional) : the photo of the accounts, for `PATCH`
     *                                        - {@see \oihana\api\medias\enums\MediaRelation::PORTRAITS} : what holds the photos
     *                                        - {@see self::SERVICE_CALL} (optional)
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function __construct( Container $container , array $init = [] )
    {
        parent::__construct( $container , $init ) ;

        $this->initializeAccounts( $container , $init ) ;

        $this->initializeAccountPhotos  ( $init , $container )
             ->initializeMediaPortraits ( $container , $init ) ;
    }

    use AccountPhotoWriteTrait  ,
        CurrentUserTrait        ,
        MediaPortraitWriteTrait ;

    /**
     * Handles `DELETE /me/image`.
     *
     * @param Request|null  $request  The PSR-7 request.
     * @param Response|null $response The PSR-7 response.
     *
     * @return mixed
     */
    public function delete( ?Request $request = null , ?Response $response = null ) :mixed
    {
        return $this->change( $request , $response , $this->clearPortrait( ... ) ) ;
    }

    /**
     * Handles `PATCH /me/image`.
     *
     * @param Request|null  $request  The PSR-7 request.
     * @param Response|null $response The PSR-7 response.
     *
     * @return mixed
     */
    public function patch( ?Request $request = null , ?Response $response = null ) :mixed
    {
        return $this->change( $request , $response , $this->chooseAccountPhoto( ... ) ) ;
    }

    /**
     * Handles `POST /me/image`.
     *
     * @param Request|null  $request  The PSR-7 request.
     * @param Response|null $response The PSR-7 response.
     *
     * @return mixed
     */
    public function post( ?Request $request = null , ?Response $response = null ) :mixed
    {
        return $this->change( $request , $response , $this->receivePortrait( ... ) ) ;
    }

    /**
     * Finds the caller, then changes his photo.
     *
     * @param Request|null                                  $request
     * @param Response|null                                 $response
     * @param callable( ?Request , ?Response , string ) :mixed $change What changes the photo of a person.
     *
     * @return mixed
     */
    private function change( ?Request $request , ?Response $response , callable $change ) :mixed
    {
        $identifier = $this->getCurrentUserId( $request ) ;

        if( $identifier === null )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNAUTHORIZED , 'Authentication required' ) ;
        }

        try
        {
            $userKey = $this->resolveUserKey( $identifier ) ;

            if( $userKey === null )
            {
                return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND , 'User not found' ) ;
            }

            return $change( $request , $response , $userKey ) ;
        }
        catch( Throwable $e )
        {
            $this->error( 'The photo of the caller could not be changed : ' . $e->getMessage() ) ;

            return $this->fail( $request , $response , HttpStatusCode::INTERNAL_SERVER_ERROR , 'The photo could not be changed' ) ;
        }
    }
}
