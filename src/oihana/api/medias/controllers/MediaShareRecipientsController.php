<?php

namespace oihana\api\medias\controllers ;

use InvalidArgumentException ;
use ReflectionException ;

use Casbin\Exceptions\CasbinException ;

use DI\Container ;
use DI\DependencyException ;
use DI\NotFoundException ;

use oihana\api\medias\Catalogues ;
use oihana\api\medias\controllers\traits\CatalogueRuleTrait ;
use oihana\api\medias\controllers\traits\MediaAccountTrait ;
use oihana\api\medias\controllers\traits\MediaRecipientTrait ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaRelation ;
use oihana\api\medias\enums\MediaShareRecipient ;
use oihana\api\medias\MediaShareRights ;
use oihana\api\medias\MediaShares ;
use oihana\arango\controllers\DocumentsController ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;
use oihana\enums\http\HttpStatusCode ;
use oihana\exceptions\BindException ;
use oihana\models\interfaces\ListModel ;

use org\schema\constants\Schema ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;
use Psr\Http\Message\ResponseInterface as Response ;
use Psr\Http\Message\ServerRequestInterface as Request ;

use xyz\oihana\schema\constants\UserStatus ;

use function oihana\api\medias\helpers\mediaManageCapability ;
use function oihana\api\medias\helpers\mediaUploadCapability ;
use function oihana\core\container\resolveDependency ;
use function oihana\core\strings\latinize ;
use function oihana\core\strings\lower ;

/**
 * The directory of the recipients of a share : the users and the roles a caller may share with, found by their names —
 * `GET /medias/shares/recipients?search=<text>[&additionalType=user|role][&limit=<n>]`.
 *
 * It serves what names them and nothing else : a user, `{ "additionalType" : "user" , "_key" , "givenName" , "familyName" }` ;
 * a role, `{ "additionalType" : "role" , "_key" , "name" , "alternateName" , "color" }` — no address, no right, no state. Left
 * out : the caller, the disabled users, and the roles named in {@see self::HIDDEN_ROLES}. With {@see MediaRelation::PORTRAITS},
 * a user has his photo too, under `image` ; with {@see MediaRelation::HELD}, a role has its `icon` ({@see MediaRecipientTrait}) :
 * only those of the recipients served are read.
 *
 * Only whoever may share something reads it : a capability to send into a catalogue or to manage one
 * ({@see mediaUploadCapability()}, {@see mediaManageCapability()}), a share that lets him share in turn, or a media he
 * owns — with the option {@see self::SHARES} — ; else `403`. A caller who is no user, `401`.
 *
 * The search ignores the case and the accents (« lea » finds « Léa »), on the given and the family names of a user, on
 * the name and the alternate names of a role. It reads at most {@see self::SCAN_LIMIT} users and as many roles.
 *
 * ```php
 * new MediaShareRecipientsController
 * (
 *     $container ,
 *     [
 *         Arango::MODEL                                    => 'users' ,
 *         MediaShareRecipientsController::CATALOGUES       => Catalogues::class ,
 *         MediaShareRecipientsController::ROLES            => 'roles' ,
 *         MediaShareRecipientsController::SHARES           => MediaShares::class ,
 *         MediaShareRecipientsController::HIDDEN_ROLES     => [ 'superadmin' , 'guest' ] ,
 *         ControllerParam::CAPABILITIES                    => [ Capability::OBJECT => '/medias' ] ,
 *     ]
 * ) ;
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\controllers
 */
class MediaShareRecipientsController extends DocumentsController
{
    /**
     * Creates the controller.
     *
     * @param Container           $container The DI container.
     * @param array<string,mixed> $init      The options of a documents controller — its model, the users —,
     *                                       {@see self::CATALOGUES}, {@see self::ROLES}, {@see self::HIDDEN_ROLES}
     *                                       and {@see self::SHARES} ; {@see MediaRelation::PORTRAITS} and
     *                                       {@see MediaRelation::HELD} for the photo of the users, and the icon of the roles.
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws InvalidArgumentException If the register of the catalogues or the model of the roles are missing.
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function __construct( Container $container , array $init = [] )
    {
        parent::__construct( $container , $init ) ;

        $this->initializeAccounts( $container , $init ) ;
        $this->initializeCatalogues( $container , $init , self::CATALOGUES ) ;
        $this->initializeMediaRecipients( $container , $init ) ;
        $this->initializeReadShares( $container , $init , self::SHARES ) ;

        $roles = resolveDependency( $init[ self::ROLES ] ?? null , $container ) ;

        if ( !$roles instanceof ListModel )
        {
            throw new InvalidArgumentException( 'The directory of the recipients needs the model of the roles, as an instance or a service of the container.' ) ;
        }

        $hidden = $init[ self::HIDDEN_ROLES ] ?? [] ;

        $this->hiddenRoles = is_array( $hidden ) ? array_values( array_filter( $hidden , is_string( ... ) ) ) : [] ;
        $this->roles       = $roles ;
    }

    use CatalogueRuleTrait ,
        MediaAccountTrait ,
        MediaRecipientTrait ;

    /**
     * The option of the register of the catalogues : a {@see Catalogues} instance, or its service in the container.
     */
    public const string CATALOGUES = 'catalogues' ;

    /**
     * The option of the roles left out of the directory : a list of names.
     */
    public const string HIDDEN_ROLES = 'hiddenRoles' ;

    /**
     * The parameter of the query that bounds the recipients served.
     */
    public const string LIMIT = 'limit' ;

    /**
     * The number of recipients served by default.
     */
    public const int LIMIT_DEFAULT = 20 ;

    /**
     * The most recipients served.
     */
    public const int LIMIT_MAX = 50 ;

    /**
     * The option of the model of the roles : a {@see ListModel} instance, or its service in the container.
     */
    public const string ROLES = 'roles' ;

    /**
     * The fields of a role read.
     */
    public const array ROLE_FIELDS =
    [
        Schema::_KEY           => Filter::DEFAULT ,
        Schema::NAME           => Filter::DEFAULT ,
        Schema::ALTERNATE_NAME => Filter::DEFAULT ,
        MediaProp::COLOR       => Filter::DEFAULT ,
    ] ;

    /**
     * The most users, and the most roles, read for one search.
     */
    public const int SCAN_LIMIT = 2000 ;

    /**
     * The parameter of the query that holds the text searched.
     */
    public const string SEARCH = 'search' ;

    /**
     * The fewest characters a search holds.
     */
    public const int SEARCH_MIN_LENGTH = 2 ;

    /**
     * The option of the shares : a {@see MediaShares} instance, or its service in the container. With them, whoever
     * shares through a share, or owns a media, reads the directory too ; without them, the capabilities only.
     */
    public const string SHARES = 'shares' ;

    /**
     * The fields of a user read.
     */
    public const array USER_FIELDS =
    [
        Schema::_KEY        => Filter::DEFAULT ,
        Schema::GIVEN_NAME  => Filter::DEFAULT ,
        Schema::FAMILY_NAME => Filter::DEFAULT ,
        Schema::STATUS      => Filter::DEFAULT ,
    ] ;

    /**
     * The names of the roles left out.
     *
     * @var list<string>
     */
    protected array $hiddenRoles = [] ;

    /**
     * The model of the roles.
     */
    protected ListModel $roles ;

    /**
     * Finds the recipients of a share : `GET /medias/shares/recipients?search=<text>[&additionalType=user|role][&limit=<n>]`.
     *
     * The users first, then the roles, each by name. A search shorter than {@see self::SEARCH_MIN_LENGTH} characters, an
     * unknown type or a limit out of `1…`{@see self::LIMIT_MAX} answer `422`.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     Unused, kept for the signature of a route.
     * @param array<string,mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed The response, or the recipients without a response.
     *
     * @throws BindException
     * @throws CasbinException When the capabilities cannot be checked.
     */
    public function list( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $caller = $this->account( $request ) ;

        if ( $caller === null )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNAUTHORIZED , 'Only a user shares.' ) ;
        }

        if ( !$this->sharesSomething( $request ) )
        {
            return $this->fail( $request , $response , HttpStatusCode::FORBIDDEN , 'The caller may share nothing.' ) ;
        }

        $query  = $request?->getQueryParams() ?? [] ;
        $search = $query[ self::SEARCH ] ?? null ;
        $type   = $query[ Schema::ADDITIONAL_TYPE ] ?? null ;
        $limit  = $query[ self::LIMIT ] ?? self::LIMIT_DEFAULT ;
        $limit  = is_numeric( $limit ) ? (int) $limit : 0 ;

        if
        (
               !is_string( $search ) || mb_strlen( trim( $search ) ) < self::SEARCH_MIN_LENGTH
            || ( $type !== null && !MediaShareRecipient::includes( $type , true ) )
            || $limit < 1 || $limit > self::LIMIT_MAX
        )
        {
            return $this->fail
            (
                $request ,
                $response ,
                HttpStatusCode::UNPROCESSABLE_ENTITY ,
                sprintf( 'A search holds %d characters at least ; the type is user or role ; the limit, 1 to %d.' , self::SEARCH_MIN_LENGTH , self::LIMIT_MAX )
            ) ;
        }

        $needle = self::folded( $search ) ;
        $found  = [] ;

        if ( $type === null || $type === MediaShareRecipient::USER )
        {
            $found = [ ...$found , ...$this->users( $needle , $caller ) ] ;
        }

        if ( $type === null || $type === MediaShareRecipient::ROLE )
        {
            $found = [ ...$found , ...$this->rolesFound( $needle ) ] ;
        }

        $found = array_slice( $found , 0 , $limit ) ;

        $this->showMediaRecipients( $request , $found ) ;

        return $this->success( $request , $response , $found ) ;
    }

    /**
     * Writes a text as the search compares it : without accents, in lower case, trimmed.
     *
     * @param string $text The text.
     *
     * @return string
     */
    private static function folded( string $text ) :string
    {
        return trim( lower( latinize( $text ) ) ) ;
    }

    /**
     * Whether one of the texts holds the text searched.
     *
     * @param string       $needle The text searched, folded.
     * @param list<string> $texts  The texts.
     *
     * @return bool
     */
    private static function matches( string $needle , array $texts ) :bool
    {
        foreach ( $texts as $text )
        {
            if ( str_contains( self::folded( $text ) , $needle ) )
            {
                return true ;
            }
        }

        return false ;
    }

    /**
     * Returns the roles whose name or alternate names hold the text searched, by name — but the hidden ones.
     *
     * @param string $needle The text searched, folded.
     *
     * @return list<array<string,mixed>>
     */
    private function rolesFound( string $needle ) :array
    {
        $found = [] ;
        $roles = $this->roles->list( [ Arango::QUERY_FIELDS => self::ROLE_FIELDS , Arango::LIMIT => self::SCAN_LIMIT ] ) ;

        foreach ( $roles as $role )
        {
            if ( !is_object( $role ) )
            {
                continue ;
            }

            $name      = $role->{ Schema::NAME           } ?? null ;
            $key       = $role->{ Schema::_KEY           } ?? null ;
            $alternate = $role->{ Schema::ALTERNATE_NAME } ?? null ;
            $color     = $role->{ MediaProp::COLOR       } ?? null ;
            $alternate = is_object( $alternate ) ? (array) $alternate : ( is_array( $alternate ) ? $alternate : [] ) ;

            if ( !is_string( $name ) || !is_string( $key ) || in_array( $name , $this->hiddenRoles , true ) )
            {
                continue ;
            }

            if ( self::matches( $needle , [ $name , ...array_values( array_filter( $alternate , is_string( ... ) ) ) ] ) )
            {
                $found[] =
                [
                    Schema::ADDITIONAL_TYPE => MediaShareRecipient::ROLE ,
                    Schema::_KEY            => $key ,
                    Schema::NAME            => $name ,
                    Schema::ALTERNATE_NAME  => $alternate === [] ? null : $alternate ,
                    MediaProp::COLOR        => is_string( $color ) ? $color : null ,
                ] ;
            }
        }

        usort( $found , static fn( array $a , array $b ) :int => strcmp( (string) $a[ Schema::NAME ] , (string) $b[ Schema::NAME ] ) ) ;

        return $found ;
    }

    /**
     * Whether the caller may share something : a capability to send into a catalogue, or to manage one ; a share that
     * lets him share in turn ({@see MediaShareRights::offers()}) ; a media he owns ; the closed folders he administers.
     *
     * @param Request|null $request The request.
     *
     * @return bool
     *
     * @throws BindException
     * @throws CasbinException
     */
    private function sharesSomething( ?Request $request ) :bool
    {
        foreach ( $this->catalogues->keys() as $catalogue )
        {
            if ( $this->granted( $request , mediaManageCapability( $catalogue ) ) || $this->granted( $request , mediaUploadCapability( $catalogue ) ) )
            {
                return true ;
            }
        }

        if ( $this->administersClosed( $request ) )
        {
            return true ;
        }

        [ $account , $rights ] = $this->callerOf( $request ) ;

        return $rights?->offers() === true || ( $account !== null && $this->readShares?->owns( $account ) === true ) ;
    }

    /**
     * Returns the users whose given or family name holds the text searched, by family then given name — but the caller
     * and the disabled ones.
     *
     * @param string $needle The text searched, folded.
     * @param string $caller The key of the caller.
     *
     * @return list<array<string,mixed>>
     */
    private function users( string $needle , string $caller ) :array
    {
        $found = [] ;
        $users = $this->model->list( [ Arango::QUERY_FIELDS => self::USER_FIELDS , Arango::LIMIT => self::SCAN_LIMIT ] ) ;

        foreach ( $users as $user )
        {
            if ( !is_object( $user ) )
            {
                continue ;
            }

            $key    = $user->{ Schema::_KEY        } ?? null ;
            $given  = $user->{ Schema::GIVEN_NAME  } ?? null ;
            $family = $user->{ Schema::FAMILY_NAME } ?? null ;

            if ( !is_string( $key ) || $key === $caller || ( $user->{ Schema::STATUS } ?? null ) === UserStatus::DISABLED )
            {
                continue ;
            }

            $given  = is_string( $given  ) ? $given  : null ;
            $family = is_string( $family ) ? $family : null ;

            if ( self::matches( $needle , array_values( array_filter( [ $given , $family , trim( ( $given ?? '' ) . ' ' . ( $family ?? '' ) ) ] , is_string( ... ) ) ) ) )
            {
                $found[] =
                [
                    Schema::ADDITIONAL_TYPE => MediaShareRecipient::USER ,
                    Schema::_KEY            => $key ,
                    Schema::GIVEN_NAME      => $given ,
                    Schema::FAMILY_NAME     => $family ,
                ] ;
            }
        }

        usort
        (
            $found ,
            static fn( array $a , array $b ) :int => strcmp
            (
                self::folded( ( $a[ Schema::FAMILY_NAME ] ?? '' ) . ' ' . ( $a[ Schema::GIVEN_NAME ] ?? '' ) ) ,
                self::folded( ( $b[ Schema::FAMILY_NAME ] ?? '' ) . ' ' . ( $b[ Schema::GIVEN_NAME ] ?? '' ) )
            )
        ) ;

        return $found ;
    }
}
