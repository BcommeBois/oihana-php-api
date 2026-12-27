<?php

namespace oihana\api\medias\controllers ;

use InvalidArgumentException ;
use ReflectionException ;

use Casbin\Exceptions\CasbinException ;

use DI\Container ;
use DI\DependencyException ;
use DI\NotFoundException ;

use oihana\api\medias\enums\MediaCapability ;
use oihana\api\medias\enums\MediaStorageCan ;
use oihana\api\medias\exceptions\MediaStorageRefusedException ;
use oihana\api\medias\MediaStorages ;
use oihana\api\medias\Storages ;
use oihana\arango\controllers\DocumentsController ;
use oihana\arango\controllers\enums\AQLType ;
use oihana\arango\enums\Arango ;
use oihana\auth\enums\CapabilityAction ;
use oihana\enums\Char ;
use oihana\enums\http\HttpMethod ;
use oihana\enums\http\HttpStatusCode ;
use oihana\enums\http\RequestAttribute ;
use oihana\enums\Output ;
use oihana\files\storage\StorageInventory ;

use org\schema\constants\Schema ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;
use Psr\Http\Message\ResponseInterface as Response ;
use Psr\Http\Message\ServerRequestInterface as Request ;

use xyz\oihana\schema\constants\Write ;
use xyz\oihana\schema\medias\MediaStorage ;

use function oihana\core\container\resolveDependency ;

/**
 * The controller of the storages of the media library, as an interface reads them : `/medias/storages`.
 *
 * - {@see list()} lists the active storages — the archived ones with `?active=false` ;
 * - {@see get()} reads one storage ;
 * - {@see patch()} changes its labels, and its room with the capability {@see MediaCapability::RULES_UPDATE} — never
 *   on a protected storage.
 *
 * A storage is served as a {@see MediaStorage} : its labels, its driver, its room and its flags ; its room as measured
 * (`freeBytes`, `totalBytes`), what its records keep (`mediaCount`, `usedBytes`) and the catalogues that keep their
 * files in it ; `writes`, what a `PATCH` takes, the same for everyone, and `can`, what the caller may do
 * ({@see MediaStorageCan}). Its directories and the name of its credentials — `root`, `cache`, `secret` — never leave
 * the server ({@see MediaStorages::HIDDEN}).
 *
 * No route makes nor destroys a storage : the command of the server does ({@see \oihana\api\commands\medias\MediasStoragesCommand}).
 *
 * ```php
 * new MediaStoragesController
 * (
 *     $container ,
 *     [
 *         Arango::MODEL                         => 'medias:storages' ,
 *         MediaStoragesController::STORAGES     => MediaStorages::class ,
 *         ControllerParam::CAPABILITIES         => [ Capability::OBJECT => '/medias/storages' ] ,
 *     ]
 * ) ;
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\controllers
 */
class MediaStoragesController extends DocumentsController
{
    /**
     * Creates the controller.
     *
     * @param Container           $container The DI container.
     * @param array<string,mixed> $init      The options of a documents controller, and {@see self::STORAGES}.
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws InvalidArgumentException If the storages are missing.
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function __construct( Container $container , array $init = [] )
    {
        parent::__construct( $container , $init ) ;

        $storages = resolveDependency( $init[ self::STORAGES ] ?? null , $container ) ;

        if ( !$storages instanceof MediaStorages )
        {
            throw new InvalidArgumentException( 'The controller of the storages needs the storages, as an instance or a service of the container.' ) ;
        }

        $this->storages = $storages ;
    }

    /**
     * The values of `?active=` that list the archived storages.
     */
    public const array ARCHIVED = [ 'false' , '0' ] ;

    /**
     * The option of the storages : a {@see MediaStorages} instance, or its service in the container.
     */
    public const string STORAGES = 'storages' ;

    /**
     * What a field of a `PATCH` holds, by field : the type of its descriptor in `writes`.
     */
    public const array TYPES =
    [
        Schema::NAME                   => AQLType::STRING ,
        Schema::ALTERNATE_NAME         => AQLType::I18N   ,
        MediaStorage::COLOR            => AQLType::STRING ,
        Schema::DESCRIPTION            => AQLType::I18N   ,
        MediaStorage::MIN_FREE_BYTES   => AQLType::INT    ,
        MediaStorage::ALERT_FREE_BYTES => AQLType::INT    ,
    ] ;

    /**
     * The storages.
     */
    protected MediaStorages $storages ;

    /**
     * Reads a storage : `GET /medias/storages/{id}`. A storage that does not exist answers `404`.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     The arguments of the route : `id`, the key of the storage.
     * @param array<string,mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed The response, or the storage without a response.
     *
     * @throws CasbinException When a capability cannot be checked.
     */
    public function get( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $storage = $this->read( $request , $this->keyOf( $args ) ) ;

        return $storage === null ? $this->fail( $request , $response , HttpStatusCode::NOT_FOUND ) : $this->success( $request , $response , $storage ) ;
    }

    /**
     * Lists the storages : `GET /medias/storages` — the active ones, the archived ones with `?active=false` —, in the
     * order of their keys.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     Unused, kept for the signature of a route.
     * @param array<string,mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed The response, or the storages without a response.
     *
     * @throws CasbinException When a capability cannot be checked.
     */
    public function list( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $active    = $request?->getQueryParams()[ Schema::ACTIVE ] ?? null ;
        $active    = !in_array( $active , self::ARCHIVED , true ) ;
        $documents = $this->storages->all() ;
        $register  = Storages::fromDocuments( $documents ) ;
        $usage     = $this->storages->usage() ;
        $storages  = [] ;

        foreach ( $documents as $document )
        {
            if ( ( ( $document[ Schema::ACTIVE ] ?? true ) !== false ) === $active )
            {
                $storages[] = $this->present( $request , $document , $register , $usage ) ;
            }
        }

        return $this->success( $request , $response , $storages ) ;
    }

    /**
     * Changes a storage : `PATCH /medias/storages/{id}`, a JSON body.
     *
     * 1. The body holds only the fields of {@see MediaStorages::UPDATE_FIELDS} — its labels and its room ; anything
     *    else, its directories, its driver, its flags, answers `422`, as a field that cannot be read.
     * 2. Its room changes with the capability `FIELDS:` {@see MediaCapability::RULES_UPDATE}, on a storage that is not
     *    protected : else `403`.
     * 3. A storage that does not exist answers `404`.
     *
     * The answer is the storage, changed.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     The arguments of the route : `id`, the key of the storage.
     * @param array<string,mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed The response, or the storage without a response.
     *
     * @throws CasbinException When a capability cannot be checked.
     */
    public function patch( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $key  = $this->keyOf( $args ) ;
        $body = $request?->getParsedBody() ;
        $body = is_array( $body ) ? $body : ( is_object( $body ) ? (array) $body : [] ) ;

        try
        {
            $changed = $this->storages->update( $key , $body , $this->mayChangeRules( $request ) ) ;
        }
        catch ( InvalidArgumentException $exception )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , $exception->getMessage() ) ;
        }
        catch ( MediaStorageRefusedException $exception )
        {
            return $this->fail( $request , $response , HttpStatusCode::FORBIDDEN , $exception->getMessage() , [ Output::REASON => $exception->reason ] ) ;
        }

        if ( $changed === null )
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND ) ;
        }

        return $this->success( $request , $response , $this->read( $request , $key ) ) ;
    }

    /**
     * Returns what the caller may do with a storage.
     *
     * @param Request|null         $request  The request.
     * @param array<string, mixed> $document The document of the storage.
     *
     * @return array<string, bool>
     *
     * @throws CasbinException When a capability cannot be checked.
     */
    protected function can( ?Request $request , array $document ) :array
    {
        $userId = $request?->getAttribute( RequestAttribute::USER_ID ) ;
        $update = is_string( $userId ) && $userId !== Char::EMPTY
            && ( $this->capabilityEnforcer?->enforceObjectAction( $userId , $this->capabilityObject . Char::SLASH . Char::COLON . Arango::ID , HttpMethod::PATCH ) ?? false ) ;

        return
        [
            MediaStorageCan::UPDATE => $update ,
            MediaStorageCan::RULES  => $update && ( $document[ MediaStorage::PROTECTED ] ?? false ) !== true && $this->mayChangeRules( $request ) ,
        ] ;
    }

    /**
     * Returns the key a route names.
     *
     * @param array<string,mixed> $args The arguments of the route : `id`, the key.
     *
     * @return string
     */
    protected function keyOf( array $args ) :string
    {
        $key = $args[ Arango::ID ] ?? null ;

        return is_string( $key ) ? $key : Char::EMPTY ;
    }

    /**
     * Whether the caller holds the capability that changes the room of a storage.
     *
     * @param Request|null $request The request.
     *
     * @return bool
     *
     * @throws CasbinException When the capability cannot be checked.
     */
    protected function mayChangeRules( ?Request $request ) :bool
    {
        $userId = $request?->getAttribute( RequestAttribute::USER_ID ) ;

        if ( $this->capabilityEnforcer === null || !is_string( $userId ) || $userId === Char::EMPTY )
        {
            return false ;
        }

        return $this->capabilityEnforcer->has( $userId , $this->capabilityObject , MediaCapability::RULES_UPDATE , CapabilityAction::FIELDS ) ;
    }

    /**
     * Builds the storage a caller reads, from its document : its directories and its secret left out.
     *
     * @param Request|null         $request  The request.
     * @param array<string, mixed> $document The document of the storage.
     * @param Storages             $register The register of the storages, to measure its room.
     * @param array<string, array{count: int, trash: int, bytes: int, trashBytes: int}> $usage
     *                             What the records keep, by storage : out of the trash and in it.
     *
     * @return MediaStorage
     *
     * @throws CasbinException When a capability cannot be checked.
     */
    protected function present( ?Request $request , array $document , Storages $register , array $usage ) :MediaStorage
    {
        $key     = is_string( $document[ Schema::_KEY ] ?? null ) ? $document[ Schema::_KEY ] : Char::EMPTY ;
        $storage = $register->get( $key ) ;
        $fields  = array_diff_key( $document , array_flip( MediaStorages::HIDDEN ) ) ;
        $name    = $fields[ Schema::NAME ] ?? null ;

        if ( ( $fields[ Schema::ALTERNATE_NAME ] ?? null ) === null && is_string( $name ) && $this->defaultLang !== null )
        {
            $fields[ Schema::ALTERNATE_NAME ] = [ $this->defaultLang => $name ] ;
        }

        return new MediaStorage
        ([
            ...$fields ,
            MediaStorage::FREE_BYTES  => $storage instanceof StorageInventory ? $storage->freeBytes()  : null ,
            MediaStorage::TOTAL_BYTES => $storage instanceof StorageInventory ? $storage->totalBytes() : null ,
            MediaStorage::MEDIA_COUNT => $usage[ $key ][ MediaStorages::COUNT       ] ?? 0 ,
            MediaStorage::TRASH_COUNT => $usage[ $key ][ MediaStorages::TRASH       ] ?? 0 ,
            MediaStorage::USED_BYTES  => $usage[ $key ][ MediaStorages::BYTES       ] ?? 0 ,
            MediaStorage::TRASH_BYTES => $usage[ $key ][ MediaStorages::TRASH_BYTES ] ?? 0 ,
            MediaStorage::CATALOGUES  => $this->storages->cataloguesOf( $key ) ,
            MediaStorage::WRITES      => self::writes( $document ) ,
            MediaStorage::CAN         => $this->can( $request , $document ) ,
        ]) ;
    }

    /**
     * Reads a storage as the caller reads it, or null.
     *
     * @param Request|null $request The request.
     * @param string       $key     The key of the storage.
     *
     * @return MediaStorage|null
     *
     * @throws CasbinException When a capability cannot be checked.
     */
    protected function read( ?Request $request , string $key ) :?MediaStorage
    {
        $documents = $this->storages->all() ;

        foreach ( $documents as $document )
        {
            if ( ( $document[ Schema::_KEY ] ?? null ) === $key )
            {
                return $this->present( $request , $document , Storages::fromDocuments( $documents ) , $this->storages->usage() ) ;
            }
        }

        return null ;
    }

    /**
     * Returns what a `PATCH` of a storage takes, the same for every caller : its labels, and its room — but on a
     * protected storage.
     *
     * @param array<string, mixed> $document The document of the storage.
     *
     * @return array<string, array<string, array<string, mixed>>>
     */
    protected static function writes( array $document ) :array
    {
        $protected = ( $document[ MediaStorage::PROTECTED ] ?? false ) === true ;
        $fields    = [] ;

        foreach ( MediaStorages::UPDATE_FIELDS as $field )
        {
            if ( $protected && in_array( $field , MediaStorages::RULES , true ) )
            {
                continue ;
            }

            $fields[ $field ] = in_array( $field , MediaStorages::NULLABLE , true )
                ? [ Write::TYPE => self::TYPES[ $field ] , Write::ERASABLE => true ]
                : [ Write::TYPE => self::TYPES[ $field ] ] ;
        }

        return [ HttpMethod::patch => $fields ] ;
    }
}
