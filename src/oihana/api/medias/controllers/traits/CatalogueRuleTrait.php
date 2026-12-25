<?php

namespace oihana\api\medias\controllers\traits ;

use Closure ;
use InvalidArgumentException ;
use ReflectionException ;
use WeakMap ;

use Casbin\Exceptions\CasbinException ;

use DI\Container ;
use DI\DependencyException ;
use DI\NotFoundException ;

use oihana\api\medias\Catalogues ;
use oihana\api\medias\MediaAccess ;
use oihana\api\medias\MediaFolders ;
use oihana\api\medias\MediaShareGrant ;
use oihana\api\medias\MediaShareRights ;
use oihana\api\medias\MediaShares ;
use oihana\api\medias\enums\MediaCan ;
use oihana\api\medias\enums\MediaCapability ;
use oihana\api\medias\enums\MediaExternal ;
use oihana\api\medias\enums\MediaFolderCan ;
use oihana\api\medias\enums\MediaNature ;
use oihana\api\medias\enums\MediaShareObject ;
use oihana\api\medias\enums\MediaProp ;
use oihana\arango\clients\exceptions\ArangoException ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\db\enums\Logic ;
use oihana\arango\db\enums\Operator ;
use oihana\arango\enums\Arango ;
use oihana\auth\enums\CapabilityAction ;
use oihana\enums\http\HttpStatusCode ;
use oihana\enums\http\RequestAttribute ;
use oihana\exceptions\BindException ;
use oihana\exceptions\ValidationException ;

use org\schema\constants\Schema ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;
use Psr\Http\Message\ServerRequestInterface as Request ;

use function oihana\api\medias\helpers\mediaCatalogueCapability ;
use function oihana\api\medias\helpers\mediaManageCapability ;
use function oihana\api\medias\helpers\mediaPublishCapability ;
use function oihana\api\medias\helpers\mediaTrashCondition ;
use function oihana\api\medias\helpers\mediaUploadCapability ;
use function oihana\arango\db\binds\aqlBind ;
use function oihana\arango\db\operators\equal ;
use function oihana\arango\db\operators\in ;
use function oihana\core\container\resolveDependency ;
use function oihana\core\strings\key ;
use function oihana\core\strings\predicates ;

/**
 * The rule of the catalogues, shared by the controllers of the media library : a caller reads only what belongs to the
 * catalogues whose capability {@see mediaCatalogueCapability()} he holds, on the object of the controller.
 *
 * ```aql
 * FILTER doc.catalogue IN @<bind>
 * ```
 *
 * With the shares ({@see initializeReadShares()}), a caller who does not read every catalogue reads too what is shared
 * with him, or with one of his roles, and still holds — a folder and all it holds, at any depth, or a media — and, for
 * the media, those he owns, wrote or contributed to. The rule is written one branch per folder shared, so that every
 * branch reads an index :
 *
 * ```aql
 * FILTER ( doc.catalogue IN @<bind> OR doc._key IN @<bind>Media
 *       OR @<bind>Folder0 IN doc.ancestors[*] OR @<bind>Folder1 IN doc.ancestors[*]
 *       OR doc.owner == @<bind>Me OR doc.author == @<bind>Me OR @<bind>Me IN doc.contributor[*] )
 * ```
 *
 * What lies in a closed folder is out of all of it : only the shares made on that folder, to the caller himself, open it —
 * whatever catalogue, role, share above or account he has. A caller who enters none reads the first line only :
 *
 * ```aql
 * FILTER doc.closedIn == null
 * FILTER ( ( doc.closedIn == null && <the rule above> ) || doc.closedIn IN @<bind>Closed )
 * ```
 *
 * The shares and the accounts of a media open the writing too : {@see accessOf()} says what a caller may do with a record,
 * from the capability of its catalogue, the shares that cover it and his accounts ({@see MediaAccess}). The gate of the
 * writing ({@see readManaged()}) and the `can` map of the records served ({@see addCan()}) both read it.
 *
 * Such a reader sees the path of a record from the folder shared downwards ({@see cutAncestors()}). The class that
 * uses it names the account of the caller (`account()`, as {@see MediaAccountTrait} does).
 *
 * The class that uses it builds an authorizer (`buildAuthorizer()`) and holds a capability enforcer
 * (`$capabilityEnforcer`, `$capabilityObject`), as every controller with capabilities does ; {@see readManaged()}
 * asks it to be a documents controller too : a model (`$model`), and `beforeModelCall()` that adds the rule.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\controllers\traits
 */
trait CatalogueRuleTrait
{
    /**
     * The end of the name of the bind of the closed folders the caller may enter.
     */
    public const string BIND_CLOSED = 'Closed' ;

    /**
     * The end of the name of the bind of the folders shared : one per folder, numbered from 0.
     */
    public const string BIND_SHARED_FOLDER = 'Folder' ;

    /**
     * The end of the name of the bind of the folders shared themselves, in a query of the folders.
     */
    public const string BIND_SHARED_FOLDERS = 'Folders' ;

    /**
     * The end of the name of the bind of the media shared.
     */
    public const string BIND_SHARED_MEDIA = 'Media' ;

    /**
     * The end of the name of the bind of the caller, for the media he owns, wrote or contributed to.
     */
    public const string BIND_SHARED_ME = 'Me' ;

    /**
     * What a sending answers in a catalogue that publishes its files as soon as they enter, to a caller who does not
     * publish there.
     */
    public const string PUBLISHES_AT_ONCE = 'The catalogue "%s" publishes its files as soon as they enter : publishing there is not allowed.' ;

    /**
     * The register of the catalogues.
     */
    protected Catalogues $catalogues ;

    /**
     * The shares, read for the rule ; null reads none.
     */
    protected ?MediaShares $readShares = null ;

    /**
     * The account of the caller and what the shares open to him, by request : read once for each.
     *
     * @var WeakMap<Request, array{0: string|null, 1: MediaShareRights|null}>|null
     */
    private ?WeakMap $callers = null ;

    /**
     * Returns the keys of the catalogues the caller of a request may read.
     *
     * @param Request|null $request The current request.
     *
     * @return list<string> Empty without a request, an authenticated user or a capability enforcer.
     */
    public function readableCatalogues( ?Request $request ) :array
    {
        $authorizer = $this->buildAuthorizer( $request ) ;

        if ( $authorizer === null )
        {
            return [] ;
        }

        return array_values
        (
            array_filter
            (
                $this->catalogues->keys() ,
                fn( string $key ) :bool => $authorizer( mediaCatalogueCapability( $key ) ) === true
            )
        ) ;
    }

    /**
     * Returns what the caller may do with a record he reads.
     *
     * @param Request|null $request The current request.
     * @param object       $record  The record : its key, its catalogue, its path and its accounts.
     * @param string       $type    The type of the record, one of {@see MediaShareObject}.
     * @param bool|null    $manages Whether he holds the capability that manages its catalogue ; null checks it.
     *
     * @return MediaAccess
     *
     * @throws ArangoException
     * @throws BindException
     * @throws CasbinException When the capability cannot be checked.
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws ValidationException
     */
    protected function accessOf( ?Request $request , object $record , string $type , ?bool $manages = null ) :MediaAccess
    {
        $catalogue = $record->{ MediaProp::CATALOGUE } ?? null ;

        $manages ??= is_string( $catalogue ) && $this->granted( $request , mediaManageCapability( $catalogue ) ) ;
        $closedIn  = MediaShareRights::keyOf( $record->{ MediaProp::CLOSED_IN } ?? null ) ;

        [ $account , $rights ] = $manages && $closedIn === '' ? [ null , null ] : $this->callerOf( $request ) ;

        return MediaAccess::of( $type , $record , $manages , $account , $rights ) ;
    }

    /**
     * Sets on each record what the caller may do with it, its `can` map : {@see MediaCan} for a media,
     * {@see MediaFolderCan} for a folder — by the rule of the writing ({@see accessOf()}). The capabilities are read
     * once per catalogue.
     *
     * A closed folder he may make a share link to also tells whether the others who manage it would be told by mail
     * ({@see MediaProp::NOTIFIES_MANAGERS}). A folder or a media he may make a link to, ordinary or personal, tells the
     * rules its catalogue sets on the links ({@see MediaProp::LINK_RULES}).
     *
     * @param Request|null $request The current request.
     * @param mixed        $result  A record, a list of records, or anything else (left as it is).
     * @param string       $type    The type of the records, one of {@see MediaShareObject}.
     *
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws CasbinException When a capability cannot be checked.
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws ValidationException
     */
    protected function addCan( ?Request $request , mixed $result , string $type ) :void
    {
        $capabilities = [] ;
        $user         = null ;

        foreach ( is_array( $result ) ? $result : [ $result ] as $record )
        {
            $catalogue = is_object( $record ) ? ( $record->{ MediaProp::CATALOGUE } ?? null ) : null ;

            if ( !is_object( $record ) || !is_string( $catalogue ) )
            {
                continue ;
            }

            $capabilities[ $catalogue ] ??=
            [
                MediaCapability::MANAGE  => $this->granted( $request , mediaManageCapability( $catalogue ) ) ,
                MediaCapability::PUBLISH => $this->publishesInto( $request , $catalogue ) ,
                MediaCapability::UPLOAD  => $this->granted( $request , mediaUploadCapability( $catalogue ) ) ,
            ] ;

            [ MediaCapability::MANAGE => $manages , MediaCapability::PUBLISH => $publishes , MediaCapability::UPLOAD => $uploads ] = $capabilities[ $catalogue ] ;

            $user    ??= $this->account( $request ) ?? '' ;
            $access    = $this->accessOf( $request , $record , $type , $manages ) ;
            $linkable  = $user !== '' && $access->ceiling() !== null ;
            $security  = $this->catalogues->get( $catalogue )?->security ;
            $codes     = $linkable && $security?->allows( $access->closed ? MediaExternal::CLOSED : MediaExternal::CODE ) === true ;
            $links     = $linkable && !$access->closed && $security?->allows( MediaExternal::LINK ) === true ;
            $sends     = $this->sends( $access , $catalogue , $uploads ) ;

            if ( $type === MediaShareObject::FOLDER )
            {
                $closes = $access->manages && $user !== '' ;

                $record->{ MediaProp::CAN } =
                [
                    MediaFolderCan::UPLOAD        => $sends && ( $publishes || $access->closed ) ,
                    MediaFolderCan::CREATE        => ( $manages && !$access->closed ) || $access->receives() ,
                    MediaFolderCan::CREATE_CLOSED => $closes && $security?->closedFolders !== false ,
                    MediaFolderCan::UPDATE        => $access->updates() ,
                    MediaFolderCan::DELETE        => $access->leaves() ,
                    MediaFolderCan::DEPOSITS      => $access->transfers() && $this->takesDeposits() ,
                    MediaFolderCan::EVENTS        => $access->transfers() ,
                    MediaFolderCan::SHARE         => $access->ceiling() !== null ,
                    MediaFolderCan::SHARE_CODE    => $codes ,
                    MediaFolderCan::SHARE_DEPOSIT => $sends && $linkable && ( !$access->closed || $codes ) && $security?->deposit === true && $this->takesDeposits() ,
                    MediaFolderCan::SHARE_LINK    => $links ,
                    MediaFolderCan::CLOSE         => $closes && ( ( $record->{ MediaProp::CLOSED } ?? false ) === true || $security?->closedFolders !== false ) ,
                ] ;

                if ( $access->closed && $codes )
                {
                    $record->{ MediaProp::NOTIFIES_MANAGERS } = $security->notifyManagers ;
                }

                if ( $links || $codes )
                {
                    $record->{ MediaProp::LINK_RULES } = $security->linkRules() ;
                }

                continue ;
            }

            $hosted  = ( $record->{ MediaProp::NATURE  } ?? null ) === MediaNature::HOSTED ;
            $trashed = ( $record->{ MediaProp::TRASHED } ?? null ) !== null ;

            $record->{ MediaProp::CAN } =
            [
                MediaCan::UPDATE     => !$trashed && $access->updates() ,
                MediaCan::TRASH      => !$trashed && $access->leaves() ,
                MediaCan::RESTORE    => $trashed && $access->leaves() ,
                MediaCan::PURGE      => $trashed && $access->purges() ,
                MediaCan::SHARE      => !$trashed && $access->ceiling() !== null ,
                MediaCan::SHARE_CODE => !$trashed && $hosted && $codes ,
                MediaCan::SHARE_LINK => !$trashed && $hosted && $links ,
                MediaCan::LINK       => !$trashed && $hosted ,
            ] ;

            if ( !$trashed && $hosted && ( $links || $codes ) )
            {
                $record->{ MediaProp::LINK_RULES } = $security->linkRules() ;
            }
        }
    }

    /**
     * Returns the key of the user who calls ; null for a service, or without a user.
     *
     * @param Request|null $request The current request.
     *
     * @return string|null
     */
    abstract protected function account( ?Request $request ) :?string ;

    /**
     * Adds the rule of the catalogues to the init array of a query, once : nothing is added when its bind variable is
     * already there.
     *
     * @param Request|null        $request The current request.
     * @param array<string,mixed> $init    The init array forwarded to the model (by reference).
     * @param string              $bind    The name of the bind variable that holds the catalogues.
     * @param string              $type    The type of the records read, one of {@see MediaShareObject}.
     *
     * @return bool True when the rule was added, false when it was already there.
     *
     * @throws ArangoException
     * @throws BindException If the bind variable is already bound to another value.
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws ValidationException
     */
    protected function addCatalogueRule( ?Request $request , array &$init , string $bind , string $type = MediaShareObject::FOLDER ) :bool
    {
        $binds      = $init[ Arango::BINDS      ] ?? [] ;
        $conditions = $init[ Arango::CONDITIONS ] ?? [] ;

        $binds      = is_array( $binds ) ? $binds : [] ;
        $conditions = is_array( $conditions ) ? $conditions : [ $conditions ] ;

        if ( array_key_exists( $bind , $binds ) )
        {
            return false ;
        }

        $readable = $this->readableCatalogues( $request ) ;
        $rule     = in( key( MediaProp::CATALOGUE , AQL::DOC ) , aqlBind( $readable , $binds , $bind ) ) ;

        if ( count( $readable ) < count( $this->catalogues->keys() ) )
        {
            $branches = $this->sharedBranches( $request , $binds , $bind , $type ) ;

            if ( $branches !== [] )
            {
                $rule = predicates( [ $rule , ...$branches ] , Logic::OR , true ) ?? $rule ;
            }
        }

        $open    = equal( key( MediaProp::CLOSED_IN , AQL::DOC ) , AQL::NULL ) ;
        $entered = $this->grants( $request )?->personal() ?? [] ;

        if ( $entered === [] )
        {
            $conditions[] = $rule ;
            $conditions[] = $open ;
        }
        else
        {
            $conditions[] = predicates
            (
                [
                    predicates( [ $open , $rule ] , Logic::AND , true ) ?? $open ,
                    in( key( MediaProp::CLOSED_IN , AQL::DOC ) , aqlBind( $entered , $binds , $bind . self::BIND_CLOSED ) ) ,
                ] ,
                Logic::OR ,
                true
            ) ;
        }

        $init[ Arango::BINDS      ] = $binds ;
        $init[ Arango::CONDITIONS ] = $conditions ;

        return true ;
    }

    /**
     * Adds the rule of a query of the records of the media, once : the rule of the catalogues
     * ({@see addCatalogueRule()}), and the media of the trash kept out — unless the query asks for the trash.
     *
     * ```aql
     * FILTER doc.catalogue IN @<bind> && doc.trashed == null
     * ```
     *
     * @param Request|null        $request The current request.
     * @param array<string,mixed> $init    The init array forwarded to the model (by reference).
     * @param string              $bind    The name of the bind variable that holds the catalogues.
     *
     * @return void
     *
     * @throws ArangoException
     * @throws BindException If the bind variable is already bound to another value.
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws ValidationException
     */
    protected function addMediaRule( ?Request $request , array &$init , string $bind ) :void
    {
        if ( !$this->addCatalogueRule( $request , $init , $bind , MediaShareObject::MEDIA ) )
        {
            return ;
        }

        $conditions = $init[ Arango::CONDITIONS ] ?? [] ;
        $conditions = is_array( $conditions ) ? $conditions : [ $conditions ] ;

        if ( !in_array( mediaTrashCondition( true ) , $conditions , true ) )
        {
            $conditions[] = mediaTrashCondition() ;
        }

        $init[ Arango::CONDITIONS ] = $conditions ;
    }

    /**
     * Returns the account of the caller, and what the shares open to him — read once per request.
     *
     * @param Request|null $request The current request.
     *
     * @return array{0: string|null, 1: MediaShareRights|null} Null for the account of a service, or without a user ;
     *                                                         null for the shares without an account, or without them.
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws ValidationException
     */
    protected function callerOf( ?Request $request ) :array
    {
        if ( $request === null )
        {
            return [ null , null ] ;
        }

        $this->callers ??= new WeakMap() ;

        if ( !isset( $this->callers[ $request ] ) )
        {
            $account = $this->account( $request ) ;

            $this->callers[ $request ] = [ $account , $account === null ? null : $this->readShares?->grants( $account ) ] ;
        }

        return $this->callers[ $request ] ;
    }

    /**
     * Cuts the path of the records a caller reads through the shares only : from the first folder shared downwards,
     * with `ancestorsTruncated` set when folders are hidden. A record of a catalogue he reads keeps its whole path — in a
     * closed folder, from the last folder he does not enter downwards.
     *
     * @param Request|null $request The current request.
     * @param mixed        $result  A record, a list of records, or anything else (left as it is).
     *
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws CasbinException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws ValidationException
     */
    protected function cutAncestors( ?Request $request , mixed $result ) :void
    {
        $records = array_filter
        (
            is_array( $result ) ? $result : [ $result ] ,
            static fn( mixed $record ) :bool => is_object( $record ) && is_array( $record->{ MediaProp::ANCESTORS } ?? null )
        ) ;

        if ( $records === [] )
        {
            return ;
        }

        $readable = $this->readableCatalogues( $request ) ;
        $grants   = null ;

        foreach ( $records as $record )
        {
            $ancestors = $record->{ MediaProp::ANCESTORS } ?? null ;
            $closedIn  = MediaShareRights::keyOf( $record->{ MediaProp::CLOSED_IN } ?? null ) ;
            $reads     = in_array( $record->{ MediaProp::CATALOGUE } ?? null , $readable , true ) ;

            if ( !is_array( $ancestors ) || ( $reads && $closedIn === '' ) )
            {
                continue ;
            }

            $grants ??= $this->grants( $request ) ?? new MediaShareRights() ;
            $cut      = $grants->cut( array_values( $ancestors ) , $closedIn , $reads ) ;

            if ( count( $cut ) < count( $ancestors ) )
            {
                $record->{ MediaProp::ANCESTORS           } = $cut ;
                $record->{ MediaProp::ANCESTORS_TRUNCATED } = true ;
            }
        }
    }

    /**
     * Returns why a caller does not put something in a folder ; null when he may. Without the capability of the
     * catalogue, a share must let him ({@see MediaAccess::receives()}) ; in a closed folder, whatever he holds.
     *
     * @param Request|null $request The current request.
     * @param MediaFolders $folders The tree of the folders.
     * @param string|null  $key     The key of the folder ; null for the root of the catalogue, which no share opens.
     * @param bool         $capable Whether he holds the capability that puts it anywhere in the catalogue.
     *
     * @return int|null `404` for a folder he does not read, or that does not exist ; `403` for one he only reads, and
     *                  for the root ; null when he may. With the capability, `422` for a closed folder he does not enter
     *                  — the answer of a folder that does not exist — ; null for any that is not there : the folder is
     *                  checked after.
     *
     * @throws ArangoException
     * @throws BindException
     * @throws CasbinException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws ValidationException
     */
    protected function folderDenial( ?Request $request , MediaFolders $folders , ?string $key , bool $capable = false ) :?int
    {
        if ( $key === null )
        {
            return $capable ? null : HttpStatusCode::FORBIDDEN ;
        }

        $folder = $folders->find( $key ) ;

        if ( $capable && ( $folder === null || MediaShareRights::keyOf( $folder->{ MediaProp::CLOSED_IN } ?? null ) === '' ) )
        {
            return null ;
        }

        if ( $folder === null )
        {
            return HttpStatusCode::NOT_FOUND ;
        }

        if ( $this->accessOf( $request , $folder , MediaShareObject::FOLDER , false )->receives() )
        {
            return null ;
        }

        if ( $this->reads( $request , $folder , MediaShareObject::FOLDER ) )
        {
            return HttpStatusCode::FORBIDDEN ;
        }

        return $capable ? HttpStatusCode::UNPROCESSABLE_ENTITY : HttpStatusCode::NOT_FOUND ;
    }

    /**
     * Forgets what the shares open to the caller of a request : read again when asked, once the request made a share.
     *
     * @param Request|null $request The current request.
     *
     * @return void
     */
    protected function forgetCaller( ?Request $request ) :void
    {
        if ( $request !== null && $this->callers !== null )
        {
            unset( $this->callers[ $request ] ) ;
        }
    }

    /**
     * Whether the caller administers the closed folders without reading them : a user who holds
     * {@see MediaCapability::CLOSED_ADMIN} — never a service, nobody would be named.
     *
     * @param Request|null $request The request.
     *
     * @return bool
     *
     * @throws ArangoException
     * @throws BindException
     * @throws CasbinException When the capability cannot be checked.
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws ValidationException
     */
    protected function administersClosed( ?Request $request ) :bool
    {
        return $this->granted( $request , MediaCapability::CLOSED_ADMIN ) && $this->account( $request ) !== null ;
    }

    /**
     * Whether the caller administers the share links of the whole library : a user who holds
     * {@see MediaCapability::LINKS_ADMIN} — never a service, nobody would be named.
     *
     * @param Request|null $request The request.
     *
     * @return bool
     *
     * @throws ArangoException
     * @throws BindException
     * @throws CasbinException When the capability cannot be checked.
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws ValidationException
     */
    protected function administersLinks( ?Request $request ) :bool
    {
        return $this->granted( $request , MediaCapability::LINKS_ADMIN ) && $this->callerOf( $request )[ 0 ] !== null ;
    }

    /**
     * Whether the caller of a request holds a capability, on the object of the controller.
     *
     * @param Request|null $request    The request.
     * @param string       $capability The capability, without its prefix.
     * @param string       $prefix     The prefix of the action, one of {@see CapabilityAction}.
     *
     * @return bool False without a request, an authenticated user or a capability enforcer.
     *
     * @throws CasbinException When the capability cannot be checked.
     */
    protected function granted( ?Request $request , string $capability , string $prefix = CapabilityAction::PARAM ) :bool
    {
        $userId = $request?->getAttribute( RequestAttribute::USER_ID ) ;

        if ( $this->capabilityEnforcer === null || !is_string( $userId ) || $userId === '' )
        {
            return false ;
        }

        return $this->capabilityEnforcer->has( $userId , $this->capabilityObject , $capability , $prefix ) ;
    }

    /**
     * Returns what the shares open to the caller ; null without the shares, or when the caller is no user.
     *
     * @param Request|null $request The current request.
     *
     * @return MediaShareRights|null
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws ValidationException
     */
    protected function grants( ?Request $request ) :?MediaShareRights
    {
        return $this->readShares === null ? null : $this->callerOf( $request )[ 1 ] ;
    }

    /**
     * Sets the register of the catalogues from the options of the controller.
     *
     * @param Container $container The DI container.
     * @param array<string,mixed> $init The options of the controller.
     * @param string $option The option that holds the register : an instance, or its service.
     *
     * @return void
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    protected function initializeCatalogues( Container $container , array $init , string $option ) :void
    {
        $catalogues = resolveDependency( $init[ $option ] ?? null , $container ) ;

        if ( !$catalogues instanceof Catalogues )
        {
            throw new InvalidArgumentException( sprintf( 'The controller %s needs the register of the catalogues, as an instance or a service of the container.' , static::class ) ) ;
        }

        $this->catalogues = $catalogues ;
    }

    /**
     * Sets the shares the rule reads, when the option gives them ; without them, the rule reads the catalogues only.
     *
     * @param Container           $container The DI container.
     * @param array<string,mixed> $init      The options of the controller.
     * @param string              $option    The option that holds the shares, an instance or a service.
     *
     * @return void
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     */
    protected function initializeReadShares( Container $container , array $init , string $option ) :void
    {
        $shares = resolveDependency( $init[ $option ] ?? null , $container ) ;

        $this->readShares = $shares instanceof MediaShares ? $shares : null ;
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

        return is_string( $key ) || is_int( $key ) ? (string) $key : '' ;
    }

    /**
     * Whether the journal of the shares keeps the reading of a media by the caller : one that lies in a closed folder,
     * whoever reads it ; any other, when the caller reads it through the shares alone — neither by its catalogue, nor as
     * its owner, its author or one of its contributors.
     *
     * @param Request|null $request The current request.
     * @param object       $media   The media, with its catalogue, its closed folder, owner, author and contributors.
     *
     * @return bool
     *
     * @throws ArangoException
     * @throws BindException
     * @throws CasbinException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws ValidationException
     */
    protected function readJournaled( ?Request $request , object $media ) :bool
    {
        return MediaShareRights::keyOf( $media->{ MediaProp::CLOSED_IN } ?? null ) !== ''
            || !$this->readsWithoutShares( $request , $media ) ;
    }

    /**
     * Returns the document a caller asks to change — read under the rule of reading — when he may do what he asks with it
     * ({@see accessOf()}).
     *
     * ```php
     * $media = $this->readManaged
     * (
     *     $request ,
     *     [ Arango::KEY => Schema::_KEY , Arango::VALUE => $key ] ,
     *     MediaShareObject::MEDIA ,
     *     static fn( MediaAccess $access ) :bool => $access->leaves() ,
     *     $denial
     * ) ;
     * ```
     *
     * @param Request|null              $request The request.
     * @param array<string,mixed>       $init    The options of the reading, given to `beforeModelCall()` then to the
     *                                           model. The fields hold the key, the catalogue, the path and the
     *                                           accounts of the document.
     * @param string                    $type    The type of the document, one of {@see MediaShareObject}.
     * @param Closure(MediaAccess):bool $allowed Whether what he may do covers what he asks.
     * @param int|null                  $denial  Set to `403` when he reads the document but may not do it.
     * @param MediaAccess|null          $access  Set to what he may do with it.
     *
     * @return object|null The document ; null when it is not found — or not read by the caller —, or not his to change.
     *
     * @throws ArangoException
     * @throws BindException   If the bind variable of the rule is already bound to another value.
     * @throws CasbinException When the capability cannot be checked.
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws ValidationException
     */
    protected function readManaged
    (
        ?Request      $request ,
        array         $init ,
        string        $type ,
        Closure       $allowed ,
        ?int         &$denial = null ,
        ?MediaAccess &$access = null
    )
    :?object
    {
        $access = null ;
        $denial = null ;

        $this->beforeModelCall( $request , $init ) ;

        $document  = $this->model->get( $init ) ;
        $catalogue = is_object( $document ) ? ( $document->{ MediaProp::CATALOGUE } ?? null ) : null ;

        if ( !is_object( $document ) || !is_string( $catalogue ) )
        {
            return null ;
        }

        $access = $this->accessOf( $request , $document , $type ) ;

        if ( !$allowed( $access ) )
        {
            $denial = HttpStatusCode::FORBIDDEN ;
            return null ;
        }

        return $document ;
    }

    /**
     * Whether a caller reads a record : its catalogue, a share that covers it, or — a media — as its owner, its author or
     * one of its contributors.
     *
     * @param Request|null $request The current request.
     * @param object       $record  The record : its key, its catalogue, its path and its accounts.
     * @param string       $type    The type of the record, one of {@see MediaShareObject}.
     *
     * @return bool
     *
     * @throws ArangoException
     * @throws BindException
     * @throws CasbinException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws ValidationException
     */
    protected function reads( ?Request $request , object $record , string $type ) :bool
    {
        $open = MediaShareRights::keyOf( $record->{ MediaProp::CLOSED_IN } ?? null ) === '' ;

        return ( $open && in_array( $record->{ MediaProp::CATALOGUE } ?? null , $this->readableCatalogues( $request ) , true ) )
            || $this->accessOf( $request , $record , $type , false )->reads() ;
    }

    /**
     * Whether a caller lets something in a catalogue, as far as publishing goes : one that publishes its files as soon as
     * they enter (`autoPublish`) asks for the capability that publishes its media, whatever lets him send there. In a closed
     * folder nothing is published, and nothing more is asked.
     *
     * @param Request|null $request   The current request.
     * @param string       $catalogue The key of the catalogue.
     * @param bool         $closed    Whether it goes to a closed folder.
     *
     * @return bool
     *
     * @throws CasbinException When the capability cannot be checked.
     */
    protected function publishesInto( ?Request $request , string $catalogue , bool $closed = false ) :bool
    {
        return $closed
            || $this->catalogues->get( $catalogue )?->autoPublish !== true
            || $this->granted( $request , mediaPublishCapability( $catalogue ) ) ;
    }

    /**
     * Whether a caller sends files into a folder : its catalogue is active, and he holds the capability that sends into it,
     * or a share that lets him — in a closed folder, the share alone.
     *
     * @param MediaAccess $access    What he may do with the folder.
     * @param string      $catalogue The key of its catalogue.
     * @param bool        $uploads   Whether he holds the capability that sends into the catalogue.
     *
     * @return bool
     */
    protected function sends( MediaAccess $access , string $catalogue , bool $uploads ) :bool
    {
        return $this->catalogues->get( $catalogue )?->active === true && ( ( $uploads && !$access->closed ) || $access->receives() ) ;
    }

    /**
     * Whether the library takes files by a share link ({@see \oihana\api\medias\MediaShareLinks::takesDeposits()}) : false
     * for a controller that does not hold the links.
     *
     * @return bool
     */
    protected function takesDeposits() :bool
    {
        return false ;
    }

    /**
     * Returns the moment a media read through the shares alone stops being read : the latest end of the shares that
     * cover it. Null when it is read otherwise — by its catalogue, as its owner, author or contributor — or through a
     * share without an end. In a closed folder, only the shares made on it to the caller count.
     *
     * @param Request|null $request The current request.
     * @param object       $media   The media, with its key, catalogue, path, owner, author and contributors.
     *
     * @return int|null A timestamp ; null when nothing bounds it.
     *
     * @throws ArangoException
     * @throws BindException
     * @throws CasbinException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws ValidationException
     */
    protected function shareEnd( ?Request $request , object $media ) :?int
    {
        $closedIn = MediaShareRights::keyOf( $media->{ MediaProp::CLOSED_IN } ?? null ) ;

        if ( $closedIn !== '' )
        {
            return self::latest( array_map( static fn( MediaShareGrant $grant ) :?string => $grant->expires , $this->grants( $request )?->closed( $closedIn ) ?? [] ) ) ;
        }

        if ( $this->readsWithoutShares( $request , $media ) )
        {
            return null ;
        }

        $key       = $media->{ Schema::_KEY } ?? null ;
        $ancestors = $media->{ MediaProp::ANCESTORS } ?? [] ;
        $ends      = $this->grants( $request )?->ends
        (
            MediaShareObject::MEDIA ,
            is_string( $key ) || is_int( $key ) ? (string) $key : '' ,
            is_array( $ancestors ) ? array_values( $ancestors ) : []
        ) ?? [] ;

        return self::latest( $ends ) ;
    }

    /**
     * Returns the latest of the ends of shares.
     *
     * @param list<?string> $ends The ends ; null for a share without one.
     *
     * @return int|null A timestamp ; null without a share, or when one of them has no end.
     */
    private static function latest( array $ends ) :?int
    {
        if ( $ends === [] || in_array( null , $ends , true ) )
        {
            return null ;
        }

        $times = array_filter( array_map( static fn( ?string $end ) :int|false => strtotime( (string) $end ) , $ends ) , is_int( ... ) ) ;

        return $times === [] ? null : max( $times ) ;
    }

    /**
     * Whether the caller reads a media out of a closed folder without a share : by its catalogue, or as its owner, its
     * author or one of its contributors.
     *
     * @param Request|null $request The current request.
     * @param object       $media   The media, with its catalogue, owner, author and contributors.
     *
     * @return bool
     *
     * @throws ArangoException
     * @throws BindException
     * @throws CasbinException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws ValidationException
     */
    private function readsWithoutShares( ?Request $request , object $media ) :bool
    {
        if ( in_array( $media->{ MediaProp::CATALOGUE } ?? null , $this->readableCatalogues( $request ) , true ) )
        {
            return true ;
        }

        $account = $this->callerOf( $request )[ 0 ] ;

        if ( $account === null )
        {
            return false ;
        }

        $contributors = $media->{ Schema::CONTRIBUTOR } ?? [] ;

        return ( $media->{ Schema::OWNER  } ?? null ) === $account
            || ( $media->{ Schema::AUTHOR } ?? null ) === $account
            || ( is_array( $contributors ) && in_array( $account , $contributors , true ) ) ;
    }

    /**
     * Returns the branches the shares add to the rule of a caller : the media shared, or the folders shared themselves,
     * one branch per folder shared on the path, and the media he owns, wrote or contributed to.
     *
     * @param Request|null         $request The current request.
     * @param array<mixed>         $binds   The binds of the query (by reference).
     * @param string               $bind    The name of the bind of the catalogues, the start of the others.
     * @param string               $type    The type of the records read, one of {@see MediaShareObject}.
     *
     * @return list<string> The branches ; empty when the shares open nothing.
     *
     * @throws BindException
     */
    private function sharedBranches( ?Request $request , array &$binds , string $bind , string $type ) :array
    {
        $grants   = $this->grants( $request ) ;
        $branches = [] ;

        if ( $grants !== null && !$grants->isEmpty() )
        {
            $own = $type === MediaShareObject::MEDIA ? $grants->media() : $grants->folders() ;

            if ( $own !== [] )
            {
                $branches[] = in( key( Schema::_KEY , AQL::DOC ) , aqlBind( $own , $binds , $bind . ( $type === MediaShareObject::MEDIA ? self::BIND_SHARED_MEDIA : self::BIND_SHARED_FOLDERS ) ) ) ;
            }

            foreach ( $grants->folders() as $index => $folder )
            {
                $branches[] = in( aqlBind( $folder , $binds , $bind . self::BIND_SHARED_FOLDER . $index ) , key( MediaProp::ANCESTORS . Operator::ARRAY_EXPANSION , AQL::DOC ) ) ;
            }
        }

        $account = $type === MediaShareObject::MEDIA && $this->readShares !== null ? $this->callerOf( $request )[ 0 ] : null ;

        if ( $account !== null )
        {
            $me = aqlBind( $account , $binds , $bind . self::BIND_SHARED_ME ) ;

            $branches[] = equal( key( Schema::OWNER  , AQL::DOC ) , $me ) ;
            $branches[] = equal( key( Schema::AUTHOR , AQL::DOC ) , $me ) ;
            $branches[] = in( $me , key( Schema::CONTRIBUTOR . Operator::ARRAY_EXPANSION , AQL::DOC ) ) ;
        }

        return $branches ;
    }
}
