<?php

namespace oihana\api\medias\controllers ;

use DateInvalidTimeZoneException ;
use DateMalformedStringException ;
use InvalidArgumentException ;
use ReflectionException ;

use Casbin\Exceptions\CasbinException ;

use DI\Container ;
use DI\DependencyException ;
use DI\NotFoundException ;

use oihana\api\medias\controllers\traits\CatalogueRuleTrait ;
use oihana\api\medias\controllers\traits\MediaAccountTrait ;
use oihana\api\medias\enums\MediaCapability ;
use oihana\api\medias\enums\MediaClosedChange ;
use oihana\api\medias\enums\MediaClosedField ;
use oihana\api\medias\enums\MediaFolderCan ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\exceptions\MediaRejectedException ;
use oihana\api\medias\MediaClosedFolders ;
use oihana\api\medias\MediaClosedNotifier ;
use oihana\arango\controllers\DocumentsController ;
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
 * The administration of the closed folders, without reading them ({@see MediaClosedFolders}) :
 *
 * - {@see list()} — `GET /medias/folders/closed`, every closed folder : its name, its catalogue, its path, how much it
 *   holds and how many manage it, those nobody manages first ;
 * - {@see get()} — `GET /medias/folders/closed/{id}`, one of them ;
 * - {@see empty()} — `POST /medias/folders/closed/{id}/empty`, what it holds goes to the trash.
 *
 * All three ask for `PARAM:` {@see MediaCapability::CLOSED_ADMIN}, held by a user — a service answers `403`. None names a
 * file. Each closed folder served tells that he reads the journal of its share links (`"can" : { "events" : true }`).
 * The users of a closed folder are read and changed on the routes of its shares ({@see MediaSharesController}).
 *
 * ```php
 * new MediaClosedFoldersController
 * (
 *     $container ,
 *     [
 *         Arango::MODEL                                 => 'medias:folders' ,
 *         MediaClosedFoldersController::CATALOGUES      => Catalogues::class ,
 *         MediaClosedFoldersController::CLOSED          => MediaClosedFolders::class ,
 *         MediaClosedFoldersController::CLOSED_NOTIFIER => MediaClosedNotifier::class ,
 *         ControllerParam::CAPABILITIES                 => [ Capability::OBJECT => '/medias' ] ,
 *     ]
 * ) ;
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\controllers
 */
class MediaClosedFoldersController extends DocumentsController
{
    /**
     * Creates the controller.
     *
     * @param Container           $container The DI container.
     * @param array<string,mixed> $init      The options of a documents controller, {@see self::CATALOGUES},
     *                                       {@see self::CLOSED} and {@see self::CLOSED_NOTIFIER}.
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws InvalidArgumentException If the register of the catalogues or the closed folders are missing.
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function __construct( Container $container , array $init = [] )
    {
        parent::__construct( $container , $init ) ;

        $this->initializeAccounts( $container , $init ) ;
        $this->initializeCatalogues( $container , $init , self::CATALOGUES ) ;

        $closed   = resolveDependency( $init[ self::CLOSED ] ?? null , $container ) ;
        $notifier = resolveDependency( $init[ self::CLOSED_NOTIFIER ] ?? null , $container ) ;

        if ( !$closed instanceof MediaClosedFolders )
        {
            throw new InvalidArgumentException( 'The controller of the closed folders needs them, as an instance or a service of the container.' ) ;
        }

        $this->closed   = $closed ;
        $this->notifier = $notifier instanceof MediaClosedNotifier ? $notifier : null ;
    }

    use CatalogueRuleTrait ,
        MediaAccountTrait ;

    /**
     * The option of the register of the catalogues : an instance, or its service in the container.
     */
    public const string CATALOGUES = 'catalogues' ;

    /**
     * The option of the closed folders : a {@see MediaClosedFolders} instance, or its service in the container.
     */
    public const string CLOSED = 'closed' ;

    /**
     * The option of the mails to those who manage a closed folder : a {@see MediaClosedNotifier} instance, or its service
     * in the container. Without it, nobody is told.
     */
    public const string CLOSED_NOTIFIER = 'closedNotifier' ;

    /**
     * The reason of the refusal of a folder emptied without its name copied.
     */
    public const string CONFIRM = 'confirm' ;

    /**
     * The method that empties a closed folder ({@see empty()}), for a route.
     */
    public const string EMPTY = 'empty' ;

    /**
     * The key under which an answer tells how many media went to the trash.
     */
    public const string EMPTIED = 'emptied' ;

    /**
     * The closed folders.
     */
    protected MediaClosedFolders $closed ;

    /**
     * The mails to those who manage a closed folder ; null sends none.
     */
    protected ?MediaClosedNotifier $notifier = null ;

    /**
     * Empties a closed folder : `POST /medias/folders/closed/{id}/empty`, a JSON body that copies the name of the folder.
     *
     * ```json
     * { "name" : "Contracts" }
     * ```
     *
     * Its media, at any depth, go to the trash, where who changes them in the folder may still restore them until their
     * day of purge. The folder, the folders it holds and its shares stay ; a closed folder under it is not touched, nor
     * what the trash already holds. All the media, or none.
     *
     * Without the name, or with another, nothing is written : `422`, `reason` = `confirm`. Nor is it when a property needs one
     * of the media : `409`, `reason` = `requiredProperty`, and `count`, how many times. The answer is the folder
     * ({@see get()}), with `emptied`, the number of media put in the trash. Those who manage it are told by mail.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     The arguments of the route : `id`, the key of the folder.
     * @param array<string,mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed The response, or the folder without a response.
     *
     * @throws BindException                If a bind variable is already bound to another value.
     * @throws CasbinException              When the capability cannot be checked.
     * @throws DateInvalidTimeZoneException
     * @throws DateMalformedStringException
     */
    public function empty( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $account = $this->administersClosed( $request ) ? $this->account( $request ) : null ;

        if ( $account === null )
        {
            return $this->fail( $request , $response , HttpStatusCode::FORBIDDEN ) ;
        }

        $key    = $this->keyOf( $args ) ;
        $folder = $this->closed->find( $key ) ;

        if ( $folder === null )
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND ) ;
        }

        $body = $request?->getParsedBody() ;
        $body = is_array( $body ) ? $body : [] ;
        $name = $folder->{ Schema::NAME } ?? null ;

        if ( !is_string( $name ) || array_keys( $body ) !== [ Schema::NAME ] || $body[ Schema::NAME ] !== $name )
        {
            return $this->fail
            (
                $request ,
                $response ,
                HttpStatusCode::UNPROCESSABLE_ENTITY ,
                'Emptying a closed folder asks for its name, copied as it is, under "name".' ,
                [ Output::REASON => self::CONFIRM ]
            ) ;
        }

        $managers = $this->closed->managersOf( $key ) ;

        try
        {
            $emptied = $this->closed->sweep( $key , $account ) ;
        }
        catch ( MediaRejectedException $rejection )
        {
            return $this->fail
            (
                $request ,
                $response ,
                MediasController::REJECTION_STATUS[ $rejection->reason ] ,
                $rejection->getMessage() ,
                [ Output::REASON => $rejection->reason , ...$rejection->details ]
            ) ;
        }

        if ( $emptied > 0 )
        {
            $this->notifier?->notify( MediaClosedChange::EMPTIED , $name , $managers , $account , count : $emptied ) ;
        }

        return $this->success( $request , $response , [ ...get_object_vars( self::withCan( $this->closed->find( $key ) ?? $folder ) ) , self::EMPTIED => $emptied ] ) ;
    }

    /**
     * Returns a closed folder : `GET /medias/folders/closed/{id}`, with the counts of {@see MediaClosedField} — what
     * emptying it would put in the trash.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     The arguments of the route : `id`, the key of the folder.
     * @param array<string,mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed The response, or the folder without a response ; `404` when no closed folder has the key.
     *
     * @throws BindException   If a bind variable is already bound to another value.
     * @throws CasbinException When the capability cannot be checked.
     */
    public function get( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        if ( !$this->administersClosed( $request ) )
        {
            return $this->fail( $request , $response , HttpStatusCode::FORBIDDEN ) ;
        }

        $folder = $this->closed->find( $this->keyOf( $args ) ) ;

        return $folder === null ? $this->fail( $request , $response , HttpStatusCode::NOT_FOUND ) : $this->success( $request , $response , self::withCan( $folder ) ) ;
    }

    /**
     * Returns the closed folders of every catalogue : `GET /medias/folders/closed`, those nobody manages first, then by
     * name ({@see MediaClosedFolders::all()}). All of them : a page is not asked.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     Unused, kept for the signature of a route.
     * @param array<string,mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed The response, or the folders without a response.
     *
     * @throws BindException   If a bind variable is already bound to another value.
     * @throws CasbinException When the capability cannot be checked.
     */
    public function list( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        return $this->administersClosed( $request )
             ? $this->success( $request , $response , array_map( self::withCan( ... ) , $this->closed->all() ) )
             : $this->fail( $request , $response , HttpStatusCode::FORBIDDEN ) ;
    }

    /**
     * Tells what the administrator of the closed folders may do with one of them, its `can` map : read the journal of
     * its share links ({@see MediaFolderCan::EVENTS}).
     *
     * @param object $folder A closed folder, as {@see MediaClosedFolders} serves it.
     *
     * @return object The folder, with its `can` map.
     */
    private static function withCan( object $folder ) :object
    {
        return (object) [ ...get_object_vars( $folder ) , MediaProp::CAN => [ MediaFolderCan::EVENTS => true ] ] ;
    }
}
