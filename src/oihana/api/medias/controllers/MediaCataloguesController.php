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
use oihana\api\medias\controllers\traits\MediaHeldTrait ;
use oihana\api\medias\controllers\traits\MediaPortraitTrait ;
use oihana\api\medias\controllers\traits\MediaPropertyWriteTrait ;
use oihana\api\medias\enums\MediaCapability ;
use oihana\api\medias\enums\MediaCatalogueCan ;
use oihana\api\medias\enums\MediaCatalogueOrder ;
use oihana\api\medias\enums\MediaCatalogueOrderRefusal ;
use oihana\api\medias\enums\MediaCatalogueRefusal ;
use oihana\api\medias\enums\MediaConfig ;
use oihana\api\medias\enums\MediaFieldType ;
use oihana\api\medias\enums\MediaRelation ;
use oihana\api\medias\exceptions\MediaCatalogueOrderRefusedException ;
use oihana\api\medias\exceptions\MediaCatalogueRefusedException ;
use oihana\api\medias\MediaCapture ;
use oihana\api\medias\MediaCatalogueRights ;
use oihana\api\medias\MediaCatalogues ;
use oihana\api\medias\MediaSecurity ;
use oihana\api\medias\MediaShareLinks ;
use oihana\arango\controllers\DocumentsController ;
use oihana\arango\controllers\enums\AQLType ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;
use oihana\auth\enums\CapabilityAction ;
use oihana\enums\Char ;
use oihana\enums\http\HttpMethod ;
use oihana\enums\http\HttpStatusCode ;
use oihana\enums\http\RequestAttribute ;
use oihana\enums\Output ;
use oihana\exceptions\BindException ;
use oihana\exceptions\http\HttpException ;

use org\schema\constants\Schema ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;
use Psr\Http\Message\ResponseInterface as Response ;
use Psr\Http\Message\ServerRequestInterface as Request ;

use xyz\oihana\schema\constants\Oihana ;
use xyz\oihana\schema\constants\Write ;
use xyz\oihana\schema\medias\MediaCatalogue ;

use function oihana\api\medias\helpers\mediaCatalogueCapability ;
use function oihana\api\medias\helpers\mediaManageCapability ;
use function oihana\api\medias\helpers\mediaPropertyField ;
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
 *   protected catalogue, nor when a property of media would no longer hold : `409`, the properties named ;
 * - {@see post()} makes a catalogue, then its capabilities ({@see MediaCatalogueRights}) — the right of the route
 *   only ; never its flags ;
 * - a catalogue of images is never made, nor left by a `PATCH`, without the sizes of its copies, unless it says it
 *   makes none (`copies` on `none`) : `422`, the reason `sizes` ({@see MediaCatalogueRefusal::SIZES}) ;
 * - {@see archive()} and {@see restore()} close it to new media and open it again — the right of the routes, and the
 *   capability `manage.<key>` ; a system catalogue is never archived ;
 * - {@see access()} reads who holds the capabilities of the catalogue ({@see MediaCatalogueRights::holders()}) — the
 *   right of the route, and the capability `manage.<key>` ; with {@see MediaRelation::HELD}, its roles and its policies
 *   have their icon ; with {@see MediaRelation::PORTRAITS}, its users have their photo.
 *
 * A caller reads a catalogue with its capability `catalogue.<key>`, checked on the object of the media controller
 * ({@see self::MEDIAS}) ; a catalogue he cannot read is never named, even to say it is there. A catalogue is served as
 * a {@see MediaCatalogue} : its display — `alternateName` always by language, its name when it gives none —, its
 * storage, its rules — `photoData` with every data of a catalogue of images —, its flags ; what its records hold
 * (`mediaCount`, `usedBytes`, the trash included), and how many of them it no longer takes (`unadmittedCount`, out of the
 * trash : their type was removed from its rules) ; `writes`, what a `PATCH` takes, the same for everyone, and `can`,
 * what the caller may do ({@see MediaCatalogueCan}).
 *
 * A catalogue may have an icon, a media of the library : with the options of {@see MediaPropertyWriteTrait}, its key is given in
 * the `PATCH` or the `POST`, `null` takes it out, and the catalogue is served with it. It belongs to its display : a protected
 * catalogue takes one. Its link is written apart : {@see MediaCatalogues} neither keeps nor exports it.
 *
 * ```php
 * new MediaCataloguesController
 * (
 *     $container ,
 *     [
 *         Arango::MODEL                          => 'medias:catalogues' ,
 *         MediaCataloguesController::CATALOGUES  => MediaCatalogues::class ,
 *         MediaCataloguesController::MEDIAS      => '/medias' ,
 *         MediaCataloguesController::RIGHTS      => MediaCatalogueRights::class ,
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
     * @param array<string,mixed> $init      The options of a documents controller, {@see self::CATALOGUES},
     *                                       {@see self::MEDIAS} and {@see self::RIGHTS}, to make a catalogue ; those of
     *                                       {@see MediaRelation}, for catalogues with an icon, and for the photo of the users
     *                                       {@see access()} lists.
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws InvalidArgumentException If the catalogues, or the object of the media controller, are missing ; or, with
     *                                  {@see MediaRelation::RESOURCE}, what writes and shows the icon.
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function __construct( Container $container , array $init = [] )
    {
        parent::__construct( $container , $init ) ;

        if ( isset( $init[ MediaRelation::RESOURCE ] ) )
        {
            $this->initializeMediaWrites( $container , $init ) ;
        }
        else
        {
            $this->initializeAccounts( $container , $init ) ;
        }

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

        $rights = resolveDependency( $init[ self::RIGHTS ] ?? null , $container ) ;

        $this->initializeMediaHeld( $container , $init ) ;
        $this->initializeMediaPortraits( $container , $init ) ;

        $this->catalogues = $catalogues ;
        $this->medias     = $medias ;
        $this->rights     = $rights instanceof MediaCatalogueRights ? $rights : null ;
    }

    use MediaHeldTrait          ,
        MediaPortraitTrait      ,
        MediaPropertyWriteTrait ;

    /**
     * The method that reads who holds the capabilities of a catalogue, the one its route calls.
     */
    public const string ACCESS = 'access' ;

    /**
     * The method that archives a catalogue, the one its route calls.
     */
    public const string ARCHIVE = 'archive' ;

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
     * The method that orders the active catalogues, the one its route calls.
     */
    public const string ORDER = 'order' ;

    /**
     * The field of the body of a `POST` : the keys of the policies that receive the capabilities of the catalogue too.
     */
    public const string POLICIES = 'policies' ;

    /**
     * The field of a refusal that names the properties of media a change of the rules would break.
     */
    public const string PROPERTIES = 'properties' ;

    /**
     * The option of the rights of a catalogue : a {@see MediaCatalogueRights} instance, or its service in the
     * container. Without it, a catalogue is not made by the routes.
     */
    public const string RIGHTS = 'rights' ;

    /**
     * The method that restores an archived catalogue, the one its route calls.
     */
    public const string RESTORE = 'restore' ;

    /**
     * The last segment of the route that reads who holds the capabilities of a catalogue, the one its right names.
     */
    public const string ROUTE_ACCESS = 'access' ;

    /**
     * The last segment of the route that archives a catalogue, the one its right names.
     */
    public const string ROUTE_ARCHIVE = 'archive' ;

    /**
     * The last segment of the route that restores a catalogue, the one its right names.
     */
    public const string ROUTE_RESTORE = 'restore' ;

    /**
     * The last part of the route that changes the security of a catalogue ({@see security()}).
     */
    public const string ROUTE_SECURITY = 'security' ;

    /**
     * The method that changes the security of a catalogue ({@see security()}), for a route.
     */
    public const string SECURITY = 'security' ;

    /**
     * What a field of a `PATCH` holds, by field : the type of its descriptor in `writes`.
     */
    public const array TYPES =
    [
        Schema::NAME                    => AQLType::STRING       ,
        Schema::ALTERNATE_NAME          => AQLType::I18N         ,
        MediaCatalogue::COLOR           => AQLType::STRING       ,
        MediaCatalogue::ICON            => MediaFieldType::MEDIA ,
        Schema::DESCRIPTION             => AQLType::I18N         ,
        MediaCatalogue::ORDER           => AQLType::INT          ,
        MediaCatalogue::STORAGE         => AQLType::STRING       ,
        MediaCatalogue::AUTO_PUBLISH    => AQLType::BOOL         ,
        MediaCatalogue::CAPTURES        => AQLType::ARRAY        ,
        MediaCatalogue::COPIES          => AQLType::STRING       ,
        MediaCatalogue::DUPLICATES      => AQLType::STRING       ,
        MediaCatalogue::EMBEDS          => AQLType::ARRAY        ,
        MediaCatalogue::FORMATS         => AQLType::ARRAY        ,
        MediaCatalogue::MAX_BYTES       => AQLType::INT          ,
        MediaCatalogue::MAX_PIXELS      => AQLType::INT          ,
        MediaCatalogue::MAX_TOTAL_BYTES => AQLType::INT          ,
        MediaCatalogue::MIME_TYPES      => AQLType::ARRAY        ,
        MediaCatalogue::PHOTO_DATA      => AQLType::OBJECT       ,
        MediaCatalogue::PUBLIC          => AQLType::BOOL         ,
        MediaCatalogue::QUALITY         => AQLType::INT          ,
        MediaCatalogue::SIZES           => AQLType::ARRAY        ,
        MediaCatalogue::TRASH_DAYS      => AQLType::INT          ,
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
     * The rights of a catalogue, given to a catalogue made ; null when the routes make none.
     */
    protected ?MediaCatalogueRights $rights = null ;

    /**
     * Reads who holds the capabilities of a catalogue : `GET /medias/catalogues/{id}/access` — the key of each
     * permission, the roles, the policies with the services that carry them, the users and the services that hold one
     * directly ({@see MediaCatalogueRights::holders()}). A role that holds one but cannot read the media library — the
     * route that lists the media, on the object of the media controller — is `blocked`.
     *
     * A catalogue that does not exist, or that the caller cannot read, answers `404`, as without the rights ; without
     * the capability `manage.<key>`, `403`. An archived catalogue is read : its rights stay.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     The arguments of the route : `id`, the key of the catalogue.
     * @param array<string,mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed The response, or the holders without a response.
     *
     * @throws CasbinException When a capability cannot be checked.
     */
    public function access( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $key       = $this->keyOf( $args ) ;
        $document  = $this->catalogues->find( $key ) ;
        $catalogue = $document === null ? null : Catalogues::fromDocuments( [ $document ] )->get( $key ) ;

        if ( $this->rights === null || $catalogue === null || !$this->holds( $request , $this->medias , mediaCatalogueCapability( $key ) ) )
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND ) ;
        }

        if ( !$this->holds( $request , $this->medias , mediaManageCapability( $key ) ) )
        {
            return $this->fail( $request , $response , HttpStatusCode::FORBIDDEN , sprintf( 'The access of the catalogue "%s" is read with the capability that manages it.' , $key ) , [ Output::REASON => MediaCatalogueRefusal::MANAGE ] ) ;
        }

        $access = $this->rights->holders( $catalogue , fn( object $role ) :bool => $this->reads( $role ) ) ;

        $this->showMediaHeld( $request , $access ) ;
        $this->showMediaPortraits( $access , Oihana::USERS ) ;

        return $this->success( $request , $response , $access ) ;
    }

    /**
     * Archives a catalogue : `POST /medias/catalogues/{id}/archive` — its media are still read, it takes no new one.
     *
     * A catalogue that does not exist, or that the caller cannot read, answers `404` ; without the capability
     * `manage.<key>`, or a system catalogue, `403`. A catalogue archived already is left as it is. The answer is the
     * catalogue.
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
    public function archive( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        return $this->state( $request , $response , $this->keyOf( $args ) , false ) ;
    }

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
        $unadmitted = $this->catalogues->unadmitted( $register ) ;
        $icons      = $this->icons( $request ) ;
        $catalogues = [] ;

        foreach ( $register->values() as $catalogue )
        {
            if ( $catalogue->active === $active && $this->holds( $request , $this->medias , mediaCatalogueCapability( $catalogue->key ) ) )
            {
                $catalogues[] = $this->present( $request , $catalogue , $documents[ $catalogue->key ] ?? [] , $usage , $unadmitted , $icons ) ;
            }
        }

        return $this->success( $request , $response , $catalogues ) ;
    }

    /**
     * Orders the active catalogues : `PUT /medias/catalogues/order`, a JSON body `{ "catalogues" : [ keys… ] }` — their
     * `order` becomes 1, 2, 3… in the order given, all of them in one writing, or none.
     *
     * 1. A caller who does not manage every active catalogue — the capability `manage.<key>` — answers `403`, the reason
     *    `manage` : it names no key, so that it shows no catalogue he does not read.
     * 2. An order that cannot be read — not a list, an empty one, a value that is not a key, a key sent twice — answers
     *    `422`, the reason `invalid`, the keys sent twice in `duplicates`.
     * 3. Keys that are not exactly those of the active catalogues answer `409`, the reason `catalogues`, and the keys at
     *    fault in `unknown` (no catalogue), `archived` (not ordered) and `missing` (an active catalogue left out).
     *
     * Nothing is written on a refusal. The answer is the active catalogues, in their new order, as the list gives them.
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
    public function order( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        foreach ( Catalogues::fromDocuments( $this->documents() )->active() as $catalogue )
        {
            if ( !$this->holds( $request , $this->medias , mediaManageCapability( $catalogue->key ) ) )
            {
                return $this->fail
                (
                    $request ,
                    $response ,
                    HttpStatusCode::FORBIDDEN ,
                    'The catalogues are ordered by who manages every active one.' ,
                    [ Output::REASON => MediaCatalogueOrderRefusal::MANAGE ]
                ) ;
            }
        }

        $body = $request?->getParsedBody() ;
        $body = is_array( $body ) ? $body : ( is_object( $body ) ? (array) $body : [] ) ;

        try
        {
            $this->catalogues->order( $body[ MediaCatalogueOrder::CATALOGUES ] ?? null ) ;
        }
        catch ( MediaCatalogueOrderRefusedException $exception )
        {
            return $this->fail
            (
                $request ,
                $response ,
                $exception->reason === MediaCatalogueOrderRefusal::CATALOGUES ? HttpStatusCode::CONFLICT : HttpStatusCode::UNPROCESSABLE_ENTITY ,
                $exception->getMessage() ,
                [ Output::REASON => $exception->reason , ...$exception->keys() ]
            ) ;
        }

        return $this->list( $request , $response ) ;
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
     * 4. A change of the rules that a property of media naming the catalogue would no longer hold answers `409`, the
     *    reason `properties` and the keys of the properties in `properties` : they change first.
     * 5. A change of its types, its sizes or its copies that leaves a catalogue of images with no size, without saying
     *    it makes none (`copies` on `none`), answers `422`, the reason `sizes`.
     * 6. A catalogue made public — not public before — receives the capability that publishes in it, given to the
     *    roles of the rights that read it, and nothing else ({@see MediaCatalogueRights::publish()}) ; one public
     *    already keeps its rights as they are. A body that says `public: false` takes it away — the permission and every
     *    role, policy, user or service it is given to ({@see MediaCatalogueRights::withdraw()}) —, each time, a
     *    catalogue not public already included : its media published keep their date, and are read without a token
     *    again once it is made public again.
     * 7. Its icon — the key of a media, or `null` — is checked before anything is written : one the caller does not read, or
     *    that the property does not take, answers the refusal of the media, and changes nothing.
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
        $key    = $this->keyOf( $args ) ;
        $before = $this->catalogues->find( $key ) ;

        if ( $before === null || !$this->holds( $request , $this->medias , mediaCatalogueCapability( $key ) ) )
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND ) ;
        }

        if ( !$this->holds( $request , $this->medias , mediaManageCapability( $key ) ) )
        {
            return $this->fail( $request , $response , HttpStatusCode::FORBIDDEN , sprintf( 'The catalogue "%s" changes with the capability that manages it.' , $key ) , [ Output::REASON => MediaCatalogueRefusal::MANAGE ] ) ;
        }

        $body    = $request?->getParsedBody() ;
        $body    = is_array( $body ) ? $body : ( is_object( $body ) ? (array) $body : [] ) ;
        $medias  = [] ;
        $refusal = null ;

        if ( !$this->takeIcon( $request , $response , HttpMethod::PATCH , $key , $body , $medias , $refusal ) )
        {
            return $refusal ;
        }

        try
        {
            $changed = $body === [] && $medias !== [] ? $before : $this->catalogues->update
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
            if ( in_array( $exception->reason , [ MediaCatalogueRefusal::EMBEDS , MediaCatalogueRefusal::MIME_TYPES ] , true ) )
            {
                return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , $exception->getMessage() , self::refusedNames( $exception ) ) ;
            }

            if ( $exception->reason === MediaCatalogueRefusal::SIZES )
            {
                return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , $exception->getMessage() , [ Output::REASON => $exception->reason ] ) ;
            }

            if ( $exception->reason === MediaCatalogueRefusal::PROPERTIES )
            {
                return $this->fail
                (
                    $request ,
                    $response ,
                    HttpStatusCode::CONFLICT ,
                    $exception->getMessage() ,
                    [ Output::REASON => $exception->reason , self::PROPERTIES => $exception->properties ]
                ) ;
            }

            return $this->fail( $request , $response , HttpStatusCode::FORBIDDEN , $exception->getMessage() , [ Output::REASON => $exception->reason ] ) ;
        }

        if ( $changed === null )
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND ) ;
        }

        $public = $body[ MediaCatalogue::PUBLIC ] ?? null ;

        if ( is_bool( $public ) )
        {
            $catalogue = Catalogues::fromDocuments( [ $changed ] )->get( $key ) ;

            if ( $catalogue !== null && $public )
            {
                if ( Catalogues::fromDocuments( [ $before ] )->get( $key )?->public !== true )
                {
                    $this->rights?->publish( $catalogue ) ;
                }
            }
            elseif ( $catalogue !== null )
            {
                $this->rights?->withdraw( $catalogue ) ;
            }
        }

        if ( !$this->linkIcon( $request , $response , $key , $medias , $refusal ) )
        {
            return $refusal ;
        }

        return $this->success( $request , $response , $this->read( $request , $key ) ) ;
    }

    /**
     * Makes a catalogue : `POST /medias/catalogues`, a JSON body — the right of the route only.
     *
     * 1. The body holds its key (`_key`), the fields of {@see MediaCatalogues::CREATE_FIELDS} — `mimeTypes` and
     *    `maxBytes` at least — and, in {@see self::POLICIES}, the keys of the policies that receive its capabilities
     *    too. Its flags are never given by a route.
     * 2. The role and every policy are found before anything is written : one missing answers `422`, as a field that
     *    cannot be read, a key that cannot be one, or a catalogue that cannot be used.
     * 3. A key taken answers `409`.
     * 4. A catalogue that takes images, names no size for their copies and does not say it makes none (`copies` on
     *    `none`) answers `422`, the reason `sizes`.
     * 5. Its icon, the key of a media, is checked before anything is written, as in a `PATCH`.
     *
     * The catalogue is made, then its capabilities, given to the role of the rights and to the policies. The
     * answer is `201` and the catalogue.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     Unused, kept for the signature of a route.
     * @param array<string,mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed The response, or the catalogue without a response.
     *
     * @throws CasbinException When a capability cannot be checked.
     */
    public function post( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        if ( $this->rights === null )
        {
            return $this->fail( $request , $response , HttpStatusCode::INTERNAL_SERVER_ERROR , 'The routes of the catalogues make a catalogue with its rights : they are not given.' ) ;
        }

        $body     = $request?->getParsedBody() ;
        $body     = is_array( $body ) ? $body : ( is_object( $body ) ? (array) $body : [] ) ;
        $key      = $body[ Schema::_KEY ] ?? null ;
        $policies = $body[ self::POLICIES ] ?? [] ;

        if ( !is_string( $key ) || $key === Char::EMPTY )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , sprintf( 'A catalogue is made with its key, "%s".' , Schema::_KEY ) ) ;
        }

        if ( !is_array( $policies ) || !array_is_list( $policies ) || array_filter( $policies , is_string( ... ) ) !== $policies )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , sprintf( 'The policies of a catalogue, "%s", are a list of keys.' , self::POLICIES ) ) ;
        }

        if ( $this->catalogues->find( $key ) !== null )
        {
            return $this->fail( $request , $response , HttpStatusCode::CONFLICT , sprintf( 'A catalogue already has the key "%s".' , $key ) , [ Output::REASON => MediaCatalogueRefusal::EXISTS ] ) ;
        }

        $fields  = [] ;
        $medias  = [] ;
        $refusal = null ;

        if ( !$this->takeIcon( $request , $response , HttpMethod::POST , null , $body , $medias , $refusal ) )
        {
            return $refusal ;
        }

        foreach ( $body as $name => $value )
        {
            if ( is_string( $name ) && $name !== Schema::_KEY && $name !== self::POLICIES )
            {
                $fields[ $name ] = $value ;
            }
        }

        try
        {
            $this->rights->check( $key , $policies ) ;

            $created = $this->catalogues->create( $key , $fields , $this->account( $request ) ) ;

            if ( $created === null )
            {
                return $this->fail( $request , $response , HttpStatusCode::CONFLICT , sprintf( 'A catalogue already has the key "%s".' , $key ) , [ Output::REASON => MediaCatalogueRefusal::EXISTS ] ) ;
            }

            $catalogue = Catalogues::fromDocuments( [ $created ] )->get( $key ) ;

            if ( $catalogue !== null )
            {
                $this->rights->grant( $catalogue , $policies ) ;
            }
        }
        catch ( InvalidArgumentException $exception )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , $exception->getMessage() ) ;
        }
        catch ( MediaCatalogueRefusedException $exception )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , $exception->getMessage() , self::refusedNames( $exception ) ) ;
        }

        if ( !$this->linkIcon( $request , $response , $key , $medias , $refusal ) )
        {
            return $refusal ;
        }

        return $this->success( $request , $response , $this->read( $request , $key , false ) , [ Output::STATUS => HttpStatusCode::CREATED ] ) ;
    }

    /**
     * Opens an archived catalogue again : `POST /medias/catalogues/{id}/restore`.
     *
     * A catalogue that does not exist, or that the caller cannot read, answers `404` ; without the capability
     * `manage.<key>`, `403`. A catalogue open already is left as it is. The answer is the catalogue.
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
    public function restore( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        return $this->state( $request , $response , $this->keyOf( $args ) , true ) ;
    }

    /**
     * Changes the security of a catalogue ({@see MediaSecurity}) : `PATCH /medias/catalogues/{id}/security`, a JSON body.
     *
     * ```json
     * { "external" : [ "code" , "closed" ] , "maxExpires" : 30 , "notifyManagers" : true , "canDownload" : false }
     * ```
     *
     * The right is that of the route : who holds it changes the security of a catalogue he reads, whether he manages it or
     * not, whether it is protected or not. A key not given is kept ; one unknown, or a value that cannot be read, answers
     * `422`. A catalogue that lets nothing out any longer pauses its share links, without removing them
     * ({@see MediaShareLinks}).
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     The arguments of the route : `id`, the key of the catalogue.
     * @param array<string,mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed The response, or the catalogue without a response ; `404` for one the caller does not read.
     */
    public function security( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $key  = $this->keyOf( $args ) ;
        $body = $request?->getParsedBody() ;

        if ( !$this->holds( $request , $this->medias , mediaCatalogueCapability( $key ) ) )
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND ) ;
        }

        try
        {
            $changed = $this->catalogues->secure( $key , is_array( $body ) ? $body : [] ) ;
        }
        catch ( InvalidArgumentException $exception )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , $exception->getMessage() ) ;
        }

        return $changed === null
             ? $this->fail( $request , $response , HttpStatusCode::NOT_FOUND )
             : $this->success( $request , $response , $this->read( $request , $key ) ) ;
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

        $archive = $manage && !$catalogue->system && is_string( $userId ) && $userId !== Char::EMPTY
            && ( $this->capabilityEnforcer?->enforceObjectAction( $userId , $this->capabilityObject . Char::SLASH . Char::COLON . Arango::ID . Char::SLASH . self::ROUTE_ARCHIVE , HttpMethod::POST ) ?? false ) ;

        $restore = $manage && !$catalogue->system && is_string( $userId ) && $userId !== Char::EMPTY
            && ( $this->capabilityEnforcer?->enforceObjectAction( $userId , $this->capabilityObject . Char::SLASH . Char::COLON . Arango::ID . Char::SLASH . self::ROUTE_RESTORE , HttpMethod::POST ) ?? false ) ;

        $access = $manage && $this->rights !== null && is_string( $userId ) && $userId !== Char::EMPTY
            && ( $this->capabilityEnforcer?->enforceObjectAction( $userId , $this->capabilityObject . Char::SLASH . Char::COLON . Arango::ID . Char::SLASH . self::ROUTE_ACCESS , HttpMethod::GET ) ?? false ) ;

        $security = is_string( $userId ) && $userId !== Char::EMPTY
            && ( $this->capabilityEnforcer?->enforceObjectAction( $userId , $this->capabilityObject . Char::SLASH . Char::COLON . Arango::ID . Char::SLASH . self::ROUTE_SECURITY , HttpMethod::PATCH ) ?? false ) ;

        $publish = $catalogue->public && $this->holds( $request , $this->medias , mediaPublishCapability( $catalogue->key ) ) ;

        return
        [
            MediaCatalogueCan::ACCESS   => $access ,
            MediaCatalogueCan::ARCHIVE  => $archive ,
            MediaCatalogueCan::RESTORE  => $restore ,
            MediaCatalogueCan::UPLOAD   => $catalogue->active && ( $publish || !$catalogue->autoPublish ) && $this->holds( $request , $this->medias , mediaUploadCapability( $catalogue->key ) ) ,
            MediaCatalogueCan::MANAGE   => $manage ,
            MediaCatalogueCan::PUBLISH  => $publish ,
            MediaCatalogueCan::UPDATE   => $update ,
            MediaCatalogueCan::RULES    => $update && !$catalogue->protected && $this->holds( $request , $this->capabilityObject , MediaCapability::RULES_UPDATE   , CapabilityAction::FIELDS ) ,
            MediaCatalogueCan::SECURITY => $security ,
            MediaCatalogueCan::STORAGE  => $update && !$catalogue->protected && $this->holds( $request , $this->capabilityObject , MediaCapability::STORAGE_UPDATE , CapabilityAction::FIELDS ) ,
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
     * Returns the icons of the catalogues, by key of catalogue, as the caller reads them : `null` for one that has none, or whose
     * icon he does not read.
     *
     * They are read apart : the documents of the catalogues are those {@see MediaCatalogues} writes again and exports.
     *
     * @param Request|null $request The request.
     *
     * @return array<string, mixed> Empty when the catalogues have no icon.
     *
     * @throws CasbinException When a capability cannot be checked.
     */
    protected function icons( ?Request $request ) :array
    {
        if ( $this->mediaResource === null )
        {
            return [] ;
        }

        $init = [ Arango::QUERY_FIELDS => mediaPropertyField( [ Schema::_KEY => Filter::DEFAULT ] , MediaCatalogue::ICON , false ) ] ;

        $this->bindMediaRelations( $request , $init ) ;

        $records = $this->model->list( $init ) ;
        $icons   = [] ;

        $this->presentMediaRelations( $records ) ;

        foreach ( $records as $record )
        {
            if ( !is_object( $record ) )
            {
                continue ;
            }

            $key = $record->{ Schema::_KEY } ?? null ;

            if ( is_string( $key ) )
            {
                $icons[ $key ] = $record->{ MediaCatalogue::ICON } ?? null ;
            }
        }

        return $icons ;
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
     * Links the icon a request names to its catalogue, just written, or takes it out ({@see takeIcon()}).
     *
     * @param Request|null            $request  The request.
     * @param Response|null           $response The response.
     * @param string                  $key      The key of the catalogue.
     * @param array<array-key, mixed> $medias   The icon to link ; empty when the request names none.
     * @param mixed                   $refusal  The answer, when the icon is refused now (by reference) : thrown away since it was
     *                                          checked. The rest of the catalogue is written.
     *
     * @return bool Whether the icon is linked, or there is none to link.
     */
    protected function linkIcon( ?Request $request , ?Response $response , string $key , array $medias , mixed &$refusal ) :bool
    {
        try
        {
            $this->writeMediaProperties( $request , [ Arango::RELATIONS => $medias ] , (object) [ Schema::_KEY => $key ] ) ;
        }
        catch ( HttpException $exception )
        {
            $refusal = $this->fail( $request , $response , $exception->getCode() , $exception->getMessage() ) ;

            return false ;
        }

        return true ;
    }

    /**
     * Builds the catalogue a caller reads.
     *
     * @param Request|null         $request    The request.
     * @param Catalogue            $catalogue  The catalogue, as the register reads it.
     * @param array<string, mixed> $document   Its document.
     * @param array<string, array{count: int, trash: int, bytes: int, trashBytes: int}> $usage
     *                             What the records hold, by catalogue : out of the trash and in it.
     * @param array<string, int>   $unadmitted The media each catalogue no longer takes, out of the trash, by catalogue.
     * @param array<string, mixed> $icons      The icons, by catalogue ({@see icons()}).
     *
     * @return MediaCatalogue
     *
     * @throws CasbinException When a capability cannot be checked.
     */
    protected function present( ?Request $request , Catalogue $catalogue , array $document , array $usage , array $unadmitted = [] , array $icons = [] ) :MediaCatalogue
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

        $fields[ MediaCatalogue::AUTO_PUBLISH ] = $catalogue->autoPublish ;
        $fields[ MediaCatalogue::CAPTURES     ] = array_map( static fn( MediaCapture $capture ) :array => $capture->toArray() , $catalogue->captures ) ;
        $fields[ MediaCatalogue::EMBEDS       ] = $catalogue->embeds ;
        $fields[ MediaConfig::SECURITY        ] = $catalogue->security->toArray() ;

        if ( $this->mediaResource !== null )
        {
            $fields[ MediaCatalogue::ICON ] = $icons[ $catalogue->key ] ?? null ;
        }

        return new MediaCatalogue
        ([
            ...$fields ,
            MediaCatalogue::MEDIA_COUNT      => $usage[ $catalogue->key ][ MediaCatalogues::COUNT       ] ?? 0 ,
            MediaCatalogue::TRASH_COUNT      => $usage[ $catalogue->key ][ MediaCatalogues::TRASH       ] ?? 0 ,
            MediaCatalogue::UNADMITTED_COUNT => $unadmitted[ $catalogue->key ] ?? 0 ,
            MediaCatalogue::USED_BYTES       => $usage[ $catalogue->key ][ MediaCatalogues::BYTES       ] ?? 0 ,
            MediaCatalogue::TRASH_BYTES      => $usage[ $catalogue->key ][ MediaCatalogues::TRASH_BYTES ] ?? 0 ,
            MediaCatalogue::WRITES           => $this->writes( $catalogue ) ,
            MediaCatalogue::CAN              => $this->can( $request , $catalogue ) ,
        ]) ;
    }

    /**
     * Reads a catalogue as the caller reads it, or null : one that does not exist, cannot be read from its document,
     * or that the caller does not read.
     *
     * @param Request|null $request The request.
     * @param string       $key     The key of the catalogue.
     * @param bool         $check   Whether the caller must read it : not for the catalogue he has just made, whose
     *                              capabilities the enforcer may not know yet.
     *
     * @return MediaCatalogue|null
     *
     * @throws CasbinException When a capability cannot be checked.
     */
    protected function read( ?Request $request , string $key , bool $check = true ) :?MediaCatalogue
    {
        $documents = $this->documents() ;
        $register  = Catalogues::fromDocuments( isset( $documents[ $key ] ) ? [ $documents[ $key ] ] : [] ) ;
        $catalogue = $register->get( $key ) ;

        if ( $catalogue === null || ( $check && !$this->holds( $request , $this->medias , mediaCatalogueCapability( $key ) ) ) )
        {
            return null ;
        }

        return $this->present( $request , $catalogue , $documents[ $key ] , $this->catalogues->usage() , $this->catalogues->unadmitted( $register ) , $this->icons( $request ) ) ;
    }

    /**
     * Whether a role reads the media library : the route that lists the media, on the object of the media controller —
     * asked of Casbin for the subject of the role, its `identifier`, or its name for a role that has none.
     *
     * @param object $role The role, as its document reads.
     *
     * @return bool False without a capability enforcer, or a subject.
     *
     * @throws CasbinException When the right cannot be checked.
     */
    protected function reads( object $role ) :bool
    {
        $subject = $role->{ Schema::IDENTIFIER } ?? $role->{ Schema::NAME } ?? null ;

        if ( !is_string( $subject ) || $subject === Char::EMPTY )
        {
            return false ;
        }

        return $this->capabilityEnforcer?->enforceObjectAction( $subject , $this->medias , HttpMethod::GET ) ?? false ;
    }

    /**
     * Returns what the body of a refused creation or change of a catalogue holds besides its message : the reason, and
     * the types of file or the sites refused when there are ({@see MediaCatalogueRefusal::MIME_TYPES},
     * {@see MediaCatalogueRefusal::EMBEDS}).
     *
     * @param MediaCatalogueRefusedException $exception The refusal.
     *
     * @return array<string, mixed>
     */
    protected static function refusedNames( MediaCatalogueRefusedException $exception ) :array
    {
        return
        [
            Output::REASON => $exception->reason ,
            ...( $exception->embeds    === [] ? [] : [ MediaCatalogue::EMBEDS     => $exception->embeds    ] ) ,
            ...( $exception->mimeTypes === [] ? [] : [ MediaCatalogue::MIME_TYPES => $exception->mimeTypes ] ) ,
        ] ;
    }

    /**
     * Archives a catalogue, or opens it again, and answers it.
     *
     * @param Request|null  $request  The request.
     * @param Response|null $response The response.
     * @param string        $key      The key of the catalogue.
     * @param bool          $active   Whether the catalogue is opened (restored), or closed (archived).
     *
     * @return mixed The response, or the catalogue without a response.
     *
     * @throws CasbinException When a capability cannot be checked.
     */
    protected function state( ?Request $request , ?Response $response , string $key , bool $active ) :mixed
    {
        $current = $this->catalogues->find( $key ) ;

        if ( $current === null || !$this->holds( $request , $this->medias , mediaCatalogueCapability( $key ) ) )
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND ) ;
        }

        if ( !$this->holds( $request , $this->medias , mediaManageCapability( $key ) ) )
        {
            return $this->fail( $request , $response , HttpStatusCode::FORBIDDEN , sprintf( 'The catalogue "%s" is archived and restored with the capability that manages it.' , $key ) , [ Output::REASON => MediaCatalogueRefusal::MANAGE ] ) ;
        }

        if ( ( $current->{ Schema::ACTIVE } ?? true ) !== $active )
        {
            try
            {
                $active ? $this->catalogues->restore( $key ) : $this->catalogues->archive( $key ) ;
            }
            catch ( MediaCatalogueRefusedException $exception )
            {
                return $this->fail( $request , $response , HttpStatusCode::FORBIDDEN , $exception->getMessage() , [ Output::REASON => $exception->reason ] ) ;
            }
        }

        return $this->success( $request , $response , $this->read( $request , $key ) ) ;
    }

    /**
     * Checks the icon a request names, and takes it out of the body : {@see MediaCatalogues} takes the other fields only. Without
     * the options of the icon, the body is left as it is, and the field is refused there as an unknown one.
     *
     * @param Request|null            $request  The request.
     * @param Response|null           $response The response.
     * @param string                  $method   The method of the request.
     * @param string|null             $key      The key of the catalogue ; null for one about to be made.
     * @param array<array-key, mixed> $body     The body of the request (by reference).
     * @param array<array-key, mixed> $medias   The icon, for {@see linkIcon()} ; left empty when the body names none (by reference).
     * @param mixed                   $refusal  The answer, when the icon is refused (by reference).
     *
     * @return bool Whether the catalogue can be written.
     *
     * @throws BindException
     * @throws CasbinException When a capability cannot be checked.
     * @throws DependencyException
     * @throws NotFoundException
     */
    protected function takeIcon( ?Request $request , ?Response $response , string $method , ?string $key , array &$body , array &$medias , mixed &$refusal ) :bool
    {
        if ( $this->mediaResource === null || !array_key_exists( MediaCatalogue::ICON , $body ) )
        {
            return true ;
        }

        $payload = null ;
        $init    =
        [
            Arango::ARGS    => [ Arango::ID => $key ] ,
            Arango::PAYLOAD => [ HttpMethod::ALL => [ MediaCatalogue::ICON => MediaFieldType::MEDIA ] ] ,
        ] ;

        unset( $body[ MediaCatalogue::ICON ] ) ;

        return $this->prepareWritePayload( $request , $response , $method , $init , $medias , $payload , $refusal ) ;
    }

    /**
     * Returns what a `PATCH` of a catalogue takes, the same for every caller : its display, its rules and its storage
     * — its display only on a protected catalogue —, and its icon when the catalogues have one, with the property whose rule it
     * must meet.
     *
     * @param Catalogue $catalogue The catalogue.
     *
     * @return array<string, array<string, array<string, mixed>>>
     */
    protected function writes( Catalogue $catalogue ) :array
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

        if ( $this->mediaResource !== null )
        {
            $fields[ MediaCatalogue::ICON ] =
            [
                Write::TYPE     => self::TYPES[ MediaCatalogue::ICON ] ,
                Write::PROPERTY => $this->mediaResource->key . Char::DOT . MediaCatalogue::ICON ,
                Write::ERASABLE => true ,
            ] ;
        }

        return [ HttpMethod::patch => $fields ] ;
    }
}
