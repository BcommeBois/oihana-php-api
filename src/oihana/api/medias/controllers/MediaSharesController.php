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
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaShareField ;
use oihana\api\medias\enums\MediaShareObject ;
use oihana\api\medias\enums\MediaShareRefusal ;
use oihana\api\medias\enums\MediaShareRole ;
use oihana\api\medias\exceptions\MediaShareRefusedException ;
use oihana\api\medias\MediaShares ;
use oihana\arango\controllers\DocumentsController ;
use oihana\enums\http\HttpStatusCode ;
use oihana\enums\Output ;
use oihana\exceptions\BindException ;

use org\schema\constants\Schema ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;
use Psr\Http\Message\ResponseInterface as Response ;
use Psr\Http\Message\ServerRequestInterface as Request ;

use function oihana\api\medias\helpers\mediaManageCapability ;
use function oihana\core\container\resolveDependency ;

/**
 * The controller of the shares of the media library : a folder or a media opened to a user or a role
 * ({@see MediaShares}).
 *
 * - {@see list()} reads the shares of an object — `GET /medias/folders/{id}/shares`, `GET /medias/{id}/shares` —, the
 *   ended ones too, each with its state ;
 * - {@see post()} shares an object — `POST` on the same routes ;
 * - {@see patch()} changes the rights or the end of a share — `PATCH /medias/shares/{id}` ;
 * - {@see delete()} removes it — `DELETE /medias/shares/{id}`.
 *
 * Who may share an object, and up to which role :
 *
 * | Caller                                                          | Objects                        | Up to    |
 * |:----------------------------------------------------------------|:-------------------------------|:---------|
 * | holds the capability {@see mediaManageCapability()} of the catalogue | every folder and media of it | `manage` |
 * | the owner of a media (`owner`)                                  | that media                     | `view`   |
 *
 * An object that does not exist, or of a catalogue the caller cannot read, answers `404` ; one the caller may not share,
 * `403`. A share the caller could not have given — a role above his own — is neither changed nor removed by him : `403`.
 * A refusal of the shares answers the status of {@see self::REFUSAL_STATUS}, and its reason under `reason`.
 *
 * The routes of an object name its type with {@see self::TYPE} ; those of a share need none.
 *
 * ```php
 * new MediaSharesController
 * (
 *     $container ,
 *     [
 *         Arango::MODEL                      => 'medias:shares' ,
 *         MediaSharesController::CATALOGUES  => Catalogues::class ,
 *         MediaSharesController::SHARES      => MediaShares::class ,
 *         MediaSharesController::TYPE        => MediaShareObject::FOLDER ,
 *         ControllerParam::CAPABILITIES      => [ Capability::OBJECT => '/medias' ] ,
 *     ]
 * ) ;
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\controllers
 */
class MediaSharesController extends DocumentsController
{
    /**
     * Creates the controller.
     *
     * @param Container           $container The DI container.
     * @param array<string,mixed> $init      The options of a documents controller, {@see self::CATALOGUES},
     *                                       {@see self::SHARES} and {@see self::TYPE}.
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws InvalidArgumentException If the register of the catalogues or the shares are missing, or the type is not
     *                                  one of an object.
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function __construct( Container $container , array $init = [] )
    {
        parent::__construct( $container , $init ) ;

        $this->initializeAccounts( $container , $init ) ;
        $this->initializeCatalogues( $container , $init , self::CATALOGUES ) ;

        $shares = resolveDependency( $init[ self::SHARES ] ?? null , $container ) ;

        if ( !$shares instanceof MediaShares )
        {
            throw new InvalidArgumentException( 'The controller of the shares needs the shares, as an instance or a service of the container.' ) ;
        }

        $type = $init[ self::TYPE ] ?? null ;

        if ( $type !== null && !MediaShareObject::includes( $type , true ) )
        {
            throw new InvalidArgumentException( 'The type of the controller of the shares is a folder, a media, or none.' ) ;
        }

        $this->shares = $shares ;
        $this->type   = is_string( $type ) ? $type : null ;
    }

    use CatalogueRuleTrait ,
        MediaAccountTrait ;

    /**
     * The option of the register of the catalogues : a {@see Catalogues} instance, or its service in the container.
     */
    public const string CATALOGUES = 'catalogues' ;

    /**
     * The properties of a body that shares an object.
     */
    public const array CREATE_FIELDS =
    [
        MediaShareField::RECIPIENT      ,
        MediaShareField::RECIPIENT_TYPE ,
        ...MediaShares::RIGHTS ,
    ] ;

    /**
     * The status of each refusal of the shares.
     *
     * @var array<string, int>
     */
    public const array REFUSAL_STATUS =
    [
        MediaShareRefusal::ALREADY_SHARED => HttpStatusCode::CONFLICT ,
        MediaShareRefusal::EXPIRES        => HttpStatusCode::UNPROCESSABLE_ENTITY ,
        MediaShareRefusal::RECIPIENT      => HttpStatusCode::UNPROCESSABLE_ENTITY ,
        MediaShareRefusal::RIGHTS         => HttpStatusCode::UNPROCESSABLE_ENTITY ,
        MediaShareRefusal::TOO_MUCH       => HttpStatusCode::FORBIDDEN ,
        MediaShareRefusal::TRASHED        => HttpStatusCode::CONFLICT ,
    ] ;

    /**
     * The key under which a `409` names the share already there.
     */
    public const string SHARE = 'share' ;

    /**
     * The option of the shares : a {@see MediaShares} instance, or its service in the container.
     */
    public const string SHARES = 'shares' ;

    /**
     * The option of the type of the object the routes name, one of {@see MediaShareObject} ; none for the routes of a
     * share.
     */
    public const string TYPE = 'type' ;

    /**
     * The shares.
     */
    protected MediaShares $shares ;

    /**
     * The type of the object the routes name ; null for the routes of a share.
     */
    protected ?string $type = null ;

    /**
     * Removes a share : `DELETE /medias/shares/{id}`.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     The arguments of the route : `id`, the key of the share.
     * @param array<string,mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed `204`, or true without a response.
     *
     * @throws BindException   If a bind variable is already bound to another value.
     * @throws CasbinException When the capability cannot be checked.
     */
    public function delete( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $share = $this->governed( $request , $args , $denial ) ;

        if ( $share === null )
        {
            return $this->fail( $request , $response , $denial ?? HttpStatusCode::NOT_FOUND ) ;
        }

        $this->shares->remove( [ $this->keyOf( $args ) ] ) ;

        return $response?->withStatus( HttpStatusCode::NO_CONTENT ) ?? true ;
    }

    /**
     * Reads the shares of an object : `GET /medias/folders/{id}/shares`, `GET /medias/{id}/shares` — the oldest first,
     * the ended ones too ({@see MediaShares::present()}).
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     The arguments of the route : `id`, the key of the object.
     * @param array<string,mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed The response, or the shares without a response.
     *
     * @throws BindException   If a bind variable is already bound to another value.
     * @throws CasbinException When the capability cannot be checked.
     */
    public function list( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $type   = $this->type ?? MediaShareObject::FOLDER ;
        $key    = $this->keyOf( $args ) ;
        $object = $this->sharable( $request , $type , $key , $denial ) ;

        if ( $object === null )
        {
            return $this->fail( $request , $response , $denial ?? HttpStatusCode::NOT_FOUND ) ;
        }

        return $this->success( $request , $response , $this->shares->present( $this->shares->of( $type , $key ) ) ) ;
    }

    /**
     * Changes the rights or the end of a share : `PATCH /medias/shares/{id}`, a JSON body.
     *
     * The body holds only `role`, `allFiles`, `canShare` and `expires` ; anything else answers `422`. An ended share is
     * prolonged by a new `expires`.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     The arguments of the route : `id`, the key of the share.
     * @param array<string,mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed The response, or the share without a response.
     *
     * @throws BindException   If a bind variable is already bound to another value.
     * @throws CasbinException When the capability cannot be checked.
     */
    public function patch( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $body = $this->readBody( $request , MediaShares::RIGHTS , $error ) ;

        if ( $body === null )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , $error ) ;
        }

        $share = $this->governed( $request , $args , $denial , $ceiling ) ;

        if ( $share === null )
        {
            return $this->fail( $request , $response , $denial ?? HttpStatusCode::NOT_FOUND ) ;
        }

        try
        {
            $changed = $this->shares->update( $share , $body , $ceiling ?? MediaShareRole::VIEW ) ;
        }
        catch ( MediaShareRefusedException $refusal )
        {
            return $this->refused( $request , $response , $refusal ) ;
        }

        return $this->success( $request , $response , $this->shares->present( [ $changed ] )[ 0 ] ?? null ) ;
    }

    /**
     * Shares an object : `POST /medias/folders/{id}/shares`, `POST /medias/{id}/shares`, a JSON body.
     *
     * ```json
     * { "recipientType" : "user" , "recipient" : "4711" , "role" : "view" }
     * ```
     *
     * The body holds `recipientType` (`user` or `role`) and `recipient` (its key), required, and the rights : `role`
     * (required), `allFiles`, `canShare`, `expires`. Anything else answers `422`. The answer is the share : `201`.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     The arguments of the route : `id`, the key of the object.
     * @param array<string,mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed The response, or the share without a response.
     *
     * @throws BindException   If a bind variable is already bound to another value.
     * @throws CasbinException When the capability cannot be checked.
     */
    public function post( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $body = $this->readBody( $request , self::CREATE_FIELDS , $error ) ;

        if ( $body === null )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , $error ) ;
        }

        $recipientType = $body[ MediaShareField::RECIPIENT_TYPE ] ?? null ;
        $recipient     = $body[ MediaShareField::RECIPIENT      ] ?? null ;

        if ( !is_string( $recipientType ) || !is_string( $recipient ) || $recipient === '' )
        {
            return $this->fail
            (
                $request ,
                $response ,
                HttpStatusCode::UNPROCESSABLE_ENTITY ,
                'A share needs its recipient : recipientType and recipient.' ,
                [ Output::REASON => MediaShareRefusal::RECIPIENT ]
            ) ;
        }

        $type   = $this->type ?? MediaShareObject::FOLDER ;
        $object = $this->sharable( $request , $type , $this->keyOf( $args ) , $denial , $ceiling ) ;

        if ( $object === null )
        {
            return $this->fail( $request , $response , $denial ?? HttpStatusCode::NOT_FOUND ) ;
        }

        unset( $body[ MediaShareField::RECIPIENT_TYPE ] , $body[ MediaShareField::RECIPIENT ] ) ;

        try
        {
            $share = $this->shares->create( $type , $object , $recipientType , $recipient , $body , $this->account( $request ) , $ceiling ?? MediaShareRole::VIEW ) ;
        }
        catch ( MediaShareRefusedException $refusal )
        {
            return $this->refused( $request , $response , $refusal ) ;
        }

        return $this->success
        (
            $request ,
            $response ,
            $this->shares->present( [ $share ] )[ 0 ] ?? null ,
            [ Output::STATUS => HttpStatusCode::CREATED ]
        ) ;
    }

    /**
     * Returns the share a route names, when the caller may share its object and could have given it.
     *
     * @param Request|null        $request The request.
     * @param array<string,mixed> $args    The arguments of the route : `id`, the key of the share.
     * @param int|null            $denial  Set to `403` when the share exists but is not the caller's to change.
     * @param string|null         $ceiling Set to the highest role the caller may give.
     *
     * @return object|null The share ; null when it is not found, or not governed.
     *
     * @throws BindException
     * @throws CasbinException
     */
    private function governed( ?Request $request , array $args , ?int &$denial = null , ?string &$ceiling = null ) :?object
    {
        $denial = null ;
        $share  = $this->shares->get( $this->keyOf( $args ) ) ;
        $object = $share === null ? null : $this->shares->objectOf( $share ) ;

        if ( $share === null || $object === null || $this->sharable( $request , $object[ 0 ] , $object[ 1 ] , $denial , $ceiling ) === null )
        {
            return null ;
        }

        $role = $share->{ MediaShareField::ROLE } ?? null ;

        if ( ( MediaShareRole::RANKS[ is_string( $role ) ? $role : MediaShareRole::MANAGE ] ?? 0 ) > ( MediaShareRole::RANKS[ $ceiling ?? MediaShareRole::VIEW ] ?? 0 ) )
        {
            $denial = HttpStatusCode::FORBIDDEN ;
            return null ;
        }

        return $share ;
    }

    /**
     * Reads the body of a request : only the properties given.
     *
     * @param Request|null $request The request.
     * @param list<string> $allowed The properties the body may hold.
     * @param string|null  $error   Set to the reason of the refusal.
     *
     * @return array<string,mixed>|null The properties ; null when the body is refused.
     */
    private function readBody( ?Request $request , array $allowed , ?string &$error = null ) :?array
    {
        $error = null ;
        $body  = $request?->getParsedBody() ;
        $body  = is_array( $body ) ? $body : [] ;

        if ( $body === [] )
        {
            $error = 'The body says nothing.' ;
            return null ;
        }

        $unknown = array_diff( array_map( strval( ... ) , array_keys( $body ) ) , $allowed ) ;

        if ( $unknown !== [] )
        {
            $error = sprintf( 'The body holds properties a share does not take, or that cannot change : %s.' , implode( ', ' , $unknown ) ) ;
            return null ;
        }

        $fields = [] ;

        foreach ( $body as $field => $value )
        {
            $fields[ (string) $field ] = $value ;
        }

        return $fields ;
    }

    /**
     * Answers a refusal of the shares.
     *
     * @param Request|null               $request  The request.
     * @param Response|null              $response The response.
     * @param MediaShareRefusedException $refusal  The refusal.
     *
     * @return mixed
     */
    private function refused( ?Request $request , ?Response $response , MediaShareRefusedException $refusal ) :mixed
    {
        $options = [ Output::REASON => $refusal->reason ] ;

        if ( $refusal->share !== null )
        {
            $options[ self::SHARE ] = $refusal->share ;
        }

        return $this->fail
        (
            $request ,
            $response ,
            self::REFUSAL_STATUS[ $refusal->reason ] ?? HttpStatusCode::UNPROCESSABLE_ENTITY ,
            $refusal->getMessage() ,
            $options
        ) ;
    }

    /**
     * Returns an object the caller may share, and the highest role he may give on it.
     *
     * @param Request|null $request The request.
     * @param string       $type    The type of the object, one of {@see MediaShareObject}.
     * @param string       $key     Its key.
     * @param int|null     $denial  Set to `403` when the object exists but is not the caller's to share.
     * @param string|null  $ceiling Set to the highest role the caller may give.
     *
     * @return object|null The object ; null when it is not found — or of a catalogue the caller cannot read —, or not
     *                     his to share.
     *
     * @throws CasbinException When the capability cannot be checked.
     */
    private function sharable( ?Request $request , string $type , string $key , ?int &$denial = null , ?string &$ceiling = null ) :?object
    {
        $denial    = null ;
        $ceiling   = null ;
        $object    = $key === '' ? null : $this->shares->object( $type , $key ) ;
        $catalogue = $object === null ? null : ( $object->{ MediaProp::CATALOGUE } ?? null ) ;

        if ( $object === null || !is_string( $catalogue ) || !in_array( $catalogue , $this->readableCatalogues( $request ) , true ) )
        {
            return null ;
        }

        if ( $this->granted( $request , mediaManageCapability( $catalogue ) ) )
        {
            $ceiling = MediaShareRole::MANAGE ;
            return $object ;
        }

        $account = $this->account( $request ) ;

        if ( $type === MediaShareObject::MEDIA && $account !== null && ( $object->{ Schema::OWNER } ?? null ) === $account )
        {
            $ceiling = MediaShareRole::VIEW ;
            return $object ;
        }

        $denial = HttpStatusCode::FORBIDDEN ;

        return null ;
    }
}
