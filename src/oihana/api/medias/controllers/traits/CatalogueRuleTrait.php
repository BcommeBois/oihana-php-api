<?php

namespace oihana\api\medias\controllers\traits ;

use InvalidArgumentException ;
use stdClass ;

use Casbin\Exceptions\CasbinException ;

use DI\Container ;
use DI\DependencyException ;
use DI\NotFoundException ;

use oihana\api\medias\Catalogues ;
use oihana\api\medias\MediaShareRights ;
use oihana\api\medias\MediaShares ;
use oihana\api\medias\enums\MediaCan ;
use oihana\api\medias\enums\MediaCapability ;
use oihana\api\medias\enums\MediaFolderCan ;
use oihana\api\medias\enums\MediaNature ;
use oihana\api\medias\enums\MediaShareObject ;
use oihana\api\medias\enums\MediaProp ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\db\enums\Logic ;
use oihana\arango\db\enums\Operator ;
use oihana\arango\enums\Arango ;
use oihana\auth\enums\CapabilityAction ;
use oihana\enums\http\HttpStatusCode ;
use oihana\enums\http\RequestAttribute ;
use oihana\exceptions\BindException ;

use org\schema\constants\Schema ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;
use Psr\Http\Message\ServerRequestInterface as Request ;

use function oihana\api\medias\helpers\mediaCatalogueCapability ;
use function oihana\api\medias\helpers\mediaManageCapability ;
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
     * The register of the catalogues.
     */
    protected Catalogues $catalogues ;

    /**
     * The shares, read for the rule ; null reads none.
     */
    protected ?MediaShares $readShares = null ;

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
     * Sets on each record what the caller may do with it, its `can` map : {@see MediaCan} for a media,
     * {@see MediaFolderCan} for a folder — from the capabilities of its catalogue, read once per catalogue.
     *
     * @param Request|null $request The current request.
     * @param mixed        $result  A record, a list of records, or anything else (left as it is).
     * @param string       $type    The type of the records, one of {@see MediaShareObject}.
     *
     * @return void
     */
    protected function addCan( ?Request $request , mixed $result , string $type ) :void
    {
        $account  = false ;
        $readable = null ;
        $rights   = [] ;

        foreach ( is_array( $result ) ? $result : [ $result ] as $record )
        {
            $catalogue = $record instanceof stdClass ? ( $record->{ MediaProp::CATALOGUE } ?? null ) : null ;

            if ( !$record instanceof stdClass || !is_string( $catalogue ) )
            {
                continue ;
            }

            $rights[ $catalogue ] ??=
            [
                MediaCapability::MANAGE => $this->granted( $request , mediaManageCapability( $catalogue ) ) ,
                MediaCapability::UPLOAD => $this->catalogues->get( $catalogue )?->active === true && $this->granted( $request , mediaUploadCapability( $catalogue ) ) ,
            ] ;

            [ MediaCapability::MANAGE => $manage , MediaCapability::UPLOAD => $upload ] = $rights[ $catalogue ] ;

            if ( $type === MediaShareObject::FOLDER )
            {
                $record->{ MediaProp::CAN } =
                [
                    MediaFolderCan::UPLOAD => $upload ,
                    MediaFolderCan::CREATE => $manage ,
                    MediaFolderCan::UPDATE => $manage ,
                    MediaFolderCan::DELETE => $manage ,
                    MediaFolderCan::SHARE  => $manage ,
                ] ;

                continue ;
            }

            $trashed = ( $record->{ MediaProp::TRASHED } ?? null ) !== null ;
            $account = $account === false ? $this->account( $request ) : $account ;
            $owner   = $account !== null && ( $record->{ Schema::OWNER } ?? null ) === $account ;

            $readable ??= $this->readableCatalogues( $request ) ;

            $record->{ MediaProp::CAN } =
            [
                MediaCan::UPDATE  => $manage && !$trashed ,
                MediaCan::TRASH   => $manage && !$trashed ,
                MediaCan::RESTORE => $manage && $trashed ,
                MediaCan::PURGE   => $manage && $trashed ,
                MediaCan::SHARE   => !$trashed && ( $manage || $owner ) && in_array( $catalogue , $readable , true ) ,
                MediaCan::LINK    => !$trashed && ( $record->{ MediaProp::NATURE } ?? null ) === MediaNature::HOSTED ,
            ] ;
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
     *
     * @return bool True when the rule was added, false when it was already there.
     *
     * @throws BindException If the bind variable is already bound to another value.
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
                $rule = predicates( [ $rule , ...$branches ] , Logic::OR , true ) ;
            }
        }

        $conditions[] = $rule ;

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
     * @throws BindException If the bind variable is already bound to another value.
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
     * Cuts the path of the records a caller reads through the shares only : from the first folder shared downwards,
     * with `ancestorsTruncated` set when folders are hidden. A record of a catalogue he reads keeps its whole path.
     *
     * @param Request|null $request The current request.
     * @param mixed        $result  A record, a list of records, or anything else (left as it is).
     *
     * @return void
     *
     * @throws BindException
     * @throws CasbinException
     */
    protected function cutAncestors( ?Request $request , mixed $result ) :void
    {
        $records = array_filter
        (
            is_array( $result ) ? $result : [ $result ] ,
            static fn( mixed $record ) :bool => $record instanceof stdClass && is_array( $record->{ MediaProp::ANCESTORS } ?? null )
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

            if ( !is_array( $ancestors ) || in_array( $record->{ MediaProp::CATALOGUE } ?? null , $readable , true ) )
            {
                continue ;
            }

            $grants ??= $this->grants( $request ) ?? new MediaShareRights() ;
            $cut      = $grants->cut( array_values( $ancestors ) ) ;

            if ( count( $cut ) < count( $ancestors ) )
            {
                $record->{ MediaProp::ANCESTORS           } = $cut ;
                $record->{ MediaProp::ANCESTORS_TRUNCATED } = true ;
            }
        }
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
     * @throws BindException
     */
    protected function grants( ?Request $request ) :?MediaShareRights
    {
        $shares  = $this->readShares ;
        $account = $shares === null ? null : $this->account( $request ) ;

        return $shares === null || $account === null ? null : $shares->grants( $account ) ;
    }

    /**
     * Sets the register of the catalogues from the options of the controller.
     *
     * @param Container           $container The DI container.
     * @param array<string,mixed> $init      The options of the controller.
     * @param string              $option    The option that holds the register : an instance, or its service.
     *
     * @return void
     *
     * @throws DependencyException
     * @throws InvalidArgumentException If the register of the catalogues is missing.
     * @throws NotFoundException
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
     * Returns the document a caller asks to manage — read under the rule of the catalogues — when the caller holds the
     * capability {@see mediaManageCapability()} of its catalogue.
     *
     * ```php
     * $media = $this->readManaged( $request , [ Arango::KEY => Schema::_KEY , Arango::VALUE => $key ] , $denial ) ;
     * ```
     *
     * @param Request|null        $request The request.
     * @param array<string,mixed> $init    The options of the reading, given to `beforeModelCall()` then to the model.
     * @param int|null            $denial  Set to `403` when the document exists but the capability is missing.
     *
     * @return object|null The document ; null when it is not found — or of a catalogue the caller cannot read —, or
     *                     not managed.
     *
     * @throws BindException   If the bind variable of the rule is already bound to another value.
     * @throws CasbinException When the capability cannot be checked.
     */
    protected function readManaged( ?Request $request , array $init , ?int &$denial = null ) :?object
    {
        $denial = null ;

        $this->beforeModelCall( $request , $init ) ;

        $document  = $this->model->get( $init ) ;
        $catalogue = is_object( $document ) ? ( $document->{ MediaProp::CATALOGUE } ?? null ) : null ;

        if ( !is_object( $document ) || !is_string( $catalogue ) )
        {
            return null ;
        }

        if ( !$this->granted( $request , mediaManageCapability( $catalogue ) ) )
        {
            $denial = HttpStatusCode::FORBIDDEN ;
            return null ;
        }

        return $document ;
    }

    /**
     * Returns the moment a media read through the shares alone stops being read : the latest end of the shares that
     * cover it. Null when it is read otherwise — by its catalogue, as its owner, author or contributor — or through a
     * share without an end.
     *
     * @param Request|null $request The current request.
     * @param object       $media   The media, with its key, catalogue, path, owner, author and contributors.
     *
     * @return int|null A timestamp ; null when nothing bounds it.
     *
     * @throws BindException
     * @throws CasbinException
     */
    protected function shareEnd( ?Request $request , object $media ) :?int
    {
        if ( in_array( $media->{ MediaProp::CATALOGUE } ?? null , $this->readableCatalogues( $request ) , true ) )
        {
            return null ;
        }

        $account = $this->account( $request ) ;

        if ( $account !== null )
        {
            $contributors = $media->{ Schema::CONTRIBUTOR } ?? [] ;

            if
            (
                ( $media->{ Schema::OWNER  } ?? null ) === $account ||
                ( $media->{ Schema::AUTHOR } ?? null ) === $account ||
                ( is_array( $contributors ) && in_array( $account , $contributors , true ) )
            )
            {
                return null ;
            }
        }

        $key       = $media->{ Schema::_KEY } ?? null ;
        $ancestors = $media->{ MediaProp::ANCESTORS } ?? [] ;
        $ends      = $this->grants( $request )?->ends
        (
            MediaShareObject::MEDIA ,
            is_string( $key ) || is_int( $key ) ? (string) $key : '' ,
            is_array( $ancestors ) ? array_values( $ancestors ) : []
        ) ?? [] ;

        if ( $ends === [] || in_array( null , $ends , true ) )
        {
            return null ;
        }

        $times = array_filter( array_map( static fn( ?string $end ) :int|false => strtotime( (string) $end ) , $ends ) , is_int( ... ) ) ;

        return $times === [] ? null : max( $times ) ;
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

        $account = $type === MediaShareObject::MEDIA && $this->readShares !== null ? $this->account( $request ) : null ;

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
