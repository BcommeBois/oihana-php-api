<?php

namespace oihana\api\medias\controllers ;

use InvalidArgumentException ;
use ReflectionException ;

use Casbin\Exceptions\CasbinException ;

use DI\Container ;
use DI\DependencyException ;
use DI\NotFoundException ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\enums\MediaCapability ;
use oihana\api\medias\enums\MediaCatalogueCan ;
use oihana\api\medias\exceptions\MediaCatalogueRefusedException ;
use oihana\api\medias\MediaCatalogues ;
use oihana\arango\controllers\DocumentsController ;
use oihana\arango\controllers\enums\AQLType ;
use oihana\arango\enums\Arango ;
use oihana\auth\enums\CapabilityAction ;
use oihana\enums\Char ;
use oihana\enums\http\HttpMethod ;
use oihana\enums\http\HttpStatusCode ;
use oihana\enums\http\RequestAttribute ;

use org\schema\constants\Schema ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;
use Psr\Http\Message\ResponseInterface as Response ;
use Psr\Http\Message\ServerRequestInterface as Request ;

use xyz\oihana\schema\constants\Write ;
use xyz\oihana\schema\medias\MediaCatalogue ;

use function oihana\api\medias\helpers\mediaCatalogueCapability ;
use function oihana\api\medias\helpers\mediaManageCapability ;
use function oihana\api\medias\helpers\mediaPublishCapability ;
use function oihana\api\medias\helpers\mediaUploadCapability ;
use function oihana\core\container\resolveDependency ;

/**
 * The controller of the catalogues of the media library, as an interface reads them : `/medias/catalogues`.
 *
 * - {@see list()} lists the active catalogues the caller reads — the archived ones with `?active=false` — in their
 *   order ;
 * - {@see get()} reads one catalogue ;
 * - {@see patch()} changes it, with the capability `manage.<key>` : its display ; its rules with the capability
 *   {@see MediaCapability::RULES_UPDATE}, its storage with {@see MediaCapability::STORAGE_UPDATE} — neither on a
 *   protected catalogue.
 *
 * A caller reads a catalogue with its capability `catalogue.<key>`, checked on the object of the media controller
 * ({@see self::MEDIAS}) ; a catalogue he cannot read is never named, even to say it is there. A catalogue is served as
 * a {@see MediaCatalogue} : its display — `alternateName` always by language, its name when it gives none —, its
 * storage, its rules — `photoData` with every data of a catalogue of images —, its flags ; what its records hold
 * (`mediaCount`, `usedBytes`, the trash included) ; `writes`, what a `PATCH` takes, the same for everyone, and `can`,
 * what the caller may do ({@see MediaCatalogueCan}).
 *
 * ```php
 * new MediaCataloguesController
 * (
 *     $container ,
 *     [
 *         Arango::MODEL                          => 'medias:catalogues' ,
 *         MediaCataloguesController::CATALOGUES  => MediaCatalogues::class ,
 *         MediaCataloguesController::MEDIAS      => '/medias' ,
 *         ControllerParam::CAPABILITIES          => [ Capability::OBJECT => '/medias/catalogues' ] ,
 *     ]
 * ) ;
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\controllers
 */
class MediaCataloguesController extends DocumentsController
{
    /**
     * Creates the controller.
     *
     * @param Container           $container The DI container.
     * @param array<string,mixed> $init      The options of a documents controller, {@see self::CATALOGUES} and
     *                                       {@see self::MEDIAS}.
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws InvalidArgumentException If the catalogues, or the object of the media controller, are missing.
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function __construct( Container $container , array $init = [] )
    {
        parent::__construct( $container , $init ) ;

        $catalogues = resolveDependency( $init[ self::CATALOGUES ] ?? null , $container ) ;

        if ( !$catalogues instanceof MediaCatalogues )
        {
            throw new InvalidArgumentException( 'The controller of the catalogues needs the catalogues, as an instance or a service of the container.' ) ;
        }

        $medias = $init[ self::MEDIAS ] ?? null ;

        if ( !is_string( $medias ) || $medias === Char::EMPTY )
        {
            throw new InvalidArgumentException( 'The controller of the catalogues needs the object of the media controller, where the capabilities of a catalogue are checked.' ) ;
        }

        $this->catalogues = $catalogues ;
        $this->medias     = $medias ;
    }

    /**
     * The values of `?active=` that list the archived catalogues.
     */
    public const array ARCHIVED = [ 'false' , '0' ] ;

    /**
     * The option of the catalogues : a {@see MediaCatalogues} instance, or its service in the container.
     */
    public const string CATALOGUES = 'catalogues' ;

    /**
     * The option of the object of the media controller (`/medias`) : where the capabilities of a catalogue are checked.
     */
    public const string MEDIAS = 'medias' ;

    /**
     * What a field of a `PATCH` holds, by field : the type of its descriptor in `writes`.
     */
    public const array TYPES =
    [
        Schema::NAME                    => AQLType::STRING ,
        Schema::ALTERNATE_NAME          => AQLType::I18N   ,
        Schema::DESCRIPTION             => AQLType::I18N   ,
        MediaCatalogue::ORDER           => AQLType::INT    ,
        MediaCatalogue::STORAGE         => AQLType::STRING ,
        MediaCatalogue::COPIES          => AQLType::STRING ,
        MediaCatalogue::DUPLICATES      => AQLType::STRING ,
        MediaCatalogue::FORMATS         => AQLType::ARRAY  ,
        MediaCatalogue::MAX_BYTES       => AQLType::INT    ,
        MediaCatalogue::MAX_PIXELS      => AQLType::INT    ,
        MediaCatalogue::MAX_TOTAL_BYTES => AQLType::INT    ,
        MediaCatalogue::MIME_TYPES      => AQLType::ARRAY  ,
        MediaCatalogue::PHOTO_DATA      => AQLType::OBJECT ,
        MediaCatalogue::PUBLIC          => AQLType::BOOL   ,
        MediaCatalogue::QUALITY         => AQLType::INT    ,
        MediaCatalogue::SIZES           => AQLType::ARRAY  ,
        MediaCatalogue::TRASH_DAYS      => AQLType::INT    ,
    ] ;

    /**
     * The catalogues.
     */
    protected MediaCatalogues $catalogues ;

    /**
     * The object of the media controller, where the capabilities of a catalogue are checked.
     */
    protected string $medias ;

    /**
     * Reads a catalogue : `GET /medias/catalogues/{id}`, archived or not. A catalogue that does not exist, or that the
     * caller cannot read, answers `404`.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     The arguments of the route : `id`, the key of the catalogue.
     * @param array<string,mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed The response, or the catalogue without a response.
     *
     * @throws CasbinException When a capability cannot be checked.
     */
    public function get( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $catalogue = $this->read( $request , $this->keyOf( $args ) ) ;

        return $catalogue === null ? $this->fail( $request , $response , HttpStatusCode::NOT_FOUND ) : $this->success( $request , $response , $catalogue ) ;
    }

    /**
     * Lists the catalogues the caller reads : `GET /medias/catalogues` — the active ones, the archived ones with
     * `?active=false` —, by their `order`, then by key.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     Unused, kept for the signature of a route.
     * @param array<string,mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed The response, or the catalogues without a response.
     *
     * @throws CasbinException When a capability cannot be checked.
     */
    public function list( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $active     = $request?->getQueryParams()[ Schema::ACTIVE ] ?? null ;
        $active     = !in_array( $active , self::ARCHIVED , true ) ;
        $documents  = $this->documents() ;
        $register   = Catalogues::fromDocuments( $documents ) ;
        $usage      = $this->catalogues->usage() ;
        $catalogues = [] ;

        foreach ( $register->values() as $catalogue )
        {
            if ( $catalogue->active === $active && $this->holds( $request , $this->medias , mediaCatalogueCapability( $catalogue->key ) ) )
            {
                $catalogues[] = $this->present( $request , $catalogue , $documents[ $catalogue->key ] ?? [] , $usage ) ;
            }
        }

        return $this->success( $request , $response , $catalogues ) ;
    }

    /**
     * Changes a catalogue : `PATCH /medias/catalogues/{id}`, a JSON body.
     *
     * 1. A catalogue that does not exist, or that the caller cannot read, answers `404` ; one he does not manage —
     *    without the capability `manage.<key>` — `403`.
     * 2. The body holds only the fields of {@see MediaCatalogues::UPDATE_FIELDS} ; anything else — its key, its flags —
     *    answers `422`, as a field that cannot be read, or a rule the catalogue cannot keep.
     * 3. Its rules change with the capability `FIELDS:` {@see MediaCapability::RULES_UPDATE}, its storage with `FIELDS:`
     *    {@see MediaCapability::STORAGE_UPDATE}, neither on a protected catalogue : else `403`.
     *
     * The answer is the catalogue, changed.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     The arguments of the route : `id`, the key of the catalogue.
     * @param array<string,mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed The response, or the catalogue without a response.
     *
     * @throws CasbinException When a capability cannot be checked.
     */
    public function patch( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $key = $this->keyOf( $args ) ;

        if ( $this->catalogues->find( $key ) === null || !$this->holds( $request , $this->medias , mediaCatalogueCapability( $key ) ) )
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND ) ;
        }

        if ( !$this->holds( $request , $this->medias , mediaManageCapability( $key ) ) )
        {
            return $this->fail( $request , $response , HttpStatusCode::FORBIDDEN , sprintf( 'The catalogue "%s" changes with the capability that manages it.' , $key ) ) ;
        }

        $body = $request?->getParsedBody() ;
        $body = is_array( $body ) ? $body : ( is_object( $body ) ? (array) $body : [] ) ;

        try
        {
            $changed = $this->catalogues->update
            (
                $key ,
                $body ,
                $this->holds( $request , $this->capabilityObject , MediaCapability::RULES_UPDATE   , CapabilityAction::FIELDS ) ,
                $this->holds( $request , $this->capabilityObject , MediaCapability::STORAGE_UPDATE , CapabilityAction::FIELDS )
            ) ;
        }
        catch ( InvalidArgumentException $exception )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , $exception->getMessage() ) ;
        }
        catch ( MediaCatalogueRefusedException $exception )
        {
            return $this->fail( $request , $response , HttpStatusCode::FORBIDDEN , $exception->getMessage() ) ;
        }

        if ( $changed === null )
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND ) ;
        }

        return $this->success( $request , $response , $this->read( $request , $key ) ) ;
    }

    /**
     * Returns what the caller may do with a catalogue.
     *
     * @param Request|null $request   The request.
     * @param Catalogue    $catalogue The catalogue.
     *
     * @return array<string, bool>
     *
     * @throws CasbinException When a capability cannot be checked.
     */
    protected function can( ?Request $request , Catalogue $catalogue ) :array
    {
        $userId = $request?->getAttribute( RequestAttribute::USER_ID ) ;
        $manage = $this->holds( $request , $this->medias , mediaManageCapability( $catalogue->key ) ) ;
        $update = $manage && is_string( $userId ) && $userId !== Char::EMPTY
            && ( $this->capabilityEnforcer?->enforceObjectAction( $userId , $this->capabilityObject . Char::SLASH . Char::COLON . Arango::ID , HttpMethod::PATCH ) ?? false ) ;

        return
        [
            MediaCatalogueCan::UPLOAD  => $catalogue->active && $this->holds( $request , $this->medias , mediaUploadCapability( $catalogue->key ) ) ,
            MediaCatalogueCan::MANAGE  => $manage ,
            MediaCatalogueCan::PUBLISH => $catalogue->public && $this->holds( $request , $this->medias , mediaPublishCapability( $catalogue->key ) ) ,
            MediaCatalogueCan::UPDATE  => $update ,
            MediaCatalogueCan::RULES   => $update && !$catalogue->protected && $this->holds( $request , $this->capabilityObject , MediaCapability::RULES_UPDATE   , CapabilityAction::FIELDS ) ,
            MediaCatalogueCan::STORAGE => $update && !$catalogue->protected && $this->holds( $request , $this->capabilityObject , MediaCapability::STORAGE_UPDATE , CapabilityAction::FIELDS ) ,
        ] ;
    }

    /**
     * Returns the documents of the catalogues, by key.
     *
     * @return array<string, array<string, mixed>>
     */
    protected function documents() :array
    {
        $documents = [] ;

        foreach ( $this->catalogues->all() as $document )
        {
            $key = $document[ Schema::_KEY ] ?? null ;

            if ( is_string( $key ) )
            {
                $documents[ $key ] = $document ;
            }
        }

        return $documents ;
    }

    /**
     * Whether the caller of a request holds a capability on an object.
     *
     * @param Request|null $request    The request.
     * @param string       $object     The object the capability is checked on.
     * @param string       $capability The capability, without its prefix.
     * @param string       $prefix     The prefix of the action, one of {@see CapabilityAction}.
     *
     * @return bool False without a request, an authenticated user or a capability enforcer.
     *
     * @throws CasbinException When the capability cannot be checked.
     */
    protected function holds( ?Request $request , string $object , string $capability , string $prefix = CapabilityAction::PARAM ) :bool
    {
        $userId = $request?->getAttribute( RequestAttribute::USER_ID ) ;

        if ( $this->capabilityEnforcer === null || !is_string( $userId ) || $userId === Char::EMPTY )
        {
            return false ;
        }

        return $this->capabilityEnforcer->has( $userId , $object , $capability , $prefix ) ;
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
     * Builds the catalogue a caller reads.
     *
     * @param Request|null                                  $request   The request.
     * @param Catalogue                                     $catalogue The catalogue, as the register reads it.
     * @param array<string, mixed>                          $document  Its document.
     * @param array<string, array{count: int, bytes: int}> $usage     What the records hold, by catalogue.
     *
     * @return MediaCatalogue
     *
     * @throws CasbinException When a capability cannot be checked.
     */
    protected function present( ?Request $request , Catalogue $catalogue , array $document , array $usage ) :MediaCatalogue
    {
        $fields = $document ;

        if ( $this->defaultLang !== null )
        {
            $fields[ Schema::ALTERNATE_NAME ] = $catalogue->labels( $this->defaultLang ) ;
        }

        if ( $catalogue->takesImages() )
        {
            $photoData = [] ;

            foreach ( array_keys( Catalogue::PHOTO_DATA ) as $data )
            {
                $photoData[ $data ] = $catalogue->photoRule( $data ) ;
            }

            $fields[ MediaCatalogue::PHOTO_DATA ] = $photoData ;
        }

        return new MediaCatalogue
        ([
            ...$fields ,
            MediaCatalogue::MEDIA_COUNT => $usage[ $catalogue->key ][ MediaCatalogues::COUNT ] ?? 0 ,
            MediaCatalogue::USED_BYTES  => $usage[ $catalogue->key ][ MediaCatalogues::BYTES ] ?? 0 ,
            MediaCatalogue::WRITES      => self::writes( $catalogue ) ,
            MediaCatalogue::CAN         => $this->can( $request , $catalogue ) ,
        ]) ;
    }

    /**
     * Reads a catalogue as the caller reads it, or null : one that does not exist, cannot be read from its document,
     * or that the caller does not read.
     *
     * @param Request|null $request The request.
     * @param string       $key     The key of the catalogue.
     *
     * @return MediaCatalogue|null
     *
     * @throws CasbinException When a capability cannot be checked.
     */
    protected function read( ?Request $request , string $key ) :?MediaCatalogue
    {
        $documents = $this->documents() ;
        $catalogue = isset( $documents[ $key ] ) ? Catalogues::fromDocuments( [ $documents[ $key ] ] )->get( $key ) : null ;

        if ( $catalogue === null || !$this->holds( $request , $this->medias , mediaCatalogueCapability( $key ) ) )
        {
            return null ;
        }

        return $this->present( $request , $catalogue , $documents[ $key ] , $this->catalogues->usage() ) ;
    }

    /**
     * Returns what a `PATCH` of a catalogue takes, the same for every caller : its display, its rules and its storage
     * — its display only on a protected catalogue.
     *
     * @param Catalogue $catalogue The catalogue.
     *
     * @return array<string, array<string, array<string, mixed>>>
     */
    protected static function writes( Catalogue $catalogue ) :array
    {
        $fields = [] ;

        foreach ( MediaCatalogues::UPDATE_FIELDS as $field )
        {
            if ( $catalogue->protected && !in_array( $field , MediaCatalogues::DISPLAY , true ) )
            {
                continue ;
            }

            $fields[ $field ] = in_array( $field , MediaCatalogues::NULLABLE , true )
                ? [ Write::TYPE => self::TYPES[ $field ] , Write::ERASABLE => true ]
                : [ Write::TYPE => self::TYPES[ $field ] ] ;
        }

        return [ HttpMethod::patch => $fields ] ;
    }
}
