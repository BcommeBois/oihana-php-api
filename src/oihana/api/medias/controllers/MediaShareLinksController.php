<?php

namespace oihana\api\medias\controllers ;

use InvalidArgumentException ;
use ReflectionException ;

use Casbin\Exceptions\CasbinException ;

use DI\Container ;
use DI\DependencyException ;
use DI\NotFoundException ;

use oihana\api\init\AfterResponse ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\controllers\traits\CatalogueRuleTrait ;
use oihana\api\medias\controllers\traits\MediaAccountTrait ;
use oihana\api\medias\enums\MediaShareField ;
use oihana\api\medias\enums\MediaShareLinkField ;
use oihana\api\medias\enums\MediaShareMailStatus ;
use oihana\api\medias\enums\MediaShareObject ;
use oihana\api\medias\enums\MediaShareRefusal ;
use oihana\api\medias\enums\MediaShareStatus ;
use oihana\api\medias\exceptions\MediaShareRefusedException ;
use oihana\api\medias\MediaAccess ;
use oihana\api\medias\MediaShareGrant ;
use oihana\api\medias\MediaShareLinkNotifier ;
use oihana\api\medias\MediaShareLinks ;
use oihana\api\medias\MediaShareNotifier ;
use oihana\api\medias\MediaShares ;
use oihana\arango\controllers\DocumentsController ;
use oihana\arango\enums\Arango ;
use oihana\enums\Char ;
use oihana\enums\http\HttpStatusCode ;
use oihana\enums\Output ;
use oihana\exceptions\BindException ;

use org\schema\constants\Schema ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;
use Psr\Http\Message\ResponseInterface as Response ;
use Psr\Http\Message\ServerRequestInterface as Request ;

use Random\RandomException ;

use function oihana\api\medias\helpers\mediaManageCapability ;
use function oihana\core\container\resolveDependency ;

/**
 * The controller of the share links of the media library, for those who make them ({@see MediaShareLinks}) : a folder or
 * a media opened to whoever holds the address of the link. What the visitor calls is elsewhere
 * ({@see MediaSharePublicController}).
 *
 * - {@see list()} reads the links of an object — `GET /medias/folders/{id}/shares/links`, `GET /medias/{id}/shares/links` ;
 * - {@see post()} makes one — `POST` on the same routes ;
 * - {@see patch()} changes its name, its end, its password or its downloads — `PATCH /medias/shares/links/{id}` ;
 * - {@see renew()} gives it another address — `POST /medias/shares/links/{id}/renew` ;
 * - {@see notify()} sends a personal link to its recipient again — `POST /medias/shares/links/{id}/notify` ;
 * - {@see delete()} removes it — `DELETE /medias/shares/links/{id}` ;
 * - {@see mine()} reads the links the caller made — `GET /me/shares/links`.
 *
 * Who does what :
 *
 * | Caller                                                               | Reads                    | Changes, renews, sends | Removes   |
 * |:---------------------------------------------------------------------|:-------------------------|:-----------------------|:----------|
 * | holds the capability {@see mediaManageCapability()} of the catalogue | every link of the object | his own                | every one |
 * | may share the object ({@see MediaAccess::ceiling()})                 | his own                  | his own                | his own   |
 * | may not share the object any longer                                  | his own, by `mine()`     | none                   | his own   |
 *
 * The address of a link is served to its author only. A service (M2M) makes no link : nobody would answer for it.
 *
 * A link with the address of its recipient, `email`, is **personal** : he alone opens it, with a code sent there. The API
 * sends it to him when asked (`notify`), with the option {@see self::NOTIFIER} ({@see MediaShareLinkNotifier}) — after the
 * response with {@see self::AFTER_RESPONSE}. Without a notifier no mail leaves, and the link says so (`mailStatus`).
 *
 * An object that does not exist, or that the caller cannot read, answers `404` ; one he may not share, `403`. A refusal of
 * the links answers the status of {@see self::REFUSAL_STATUS}, and its reason under `reason`. Without a secret in the
 * configuration, no address is made : `503`.
 *
 * ```php
 * new MediaShareLinksController
 * (
 *     $container ,
 *     [
 *         Arango::MODEL                         => 'medias:shares:links' ,
 *         MediaShareLinksController::CATALOGUES => Catalogues::class ,
 *         MediaShareLinksController::LINKS      => MediaShareLinks::class ,
 *         MediaShareLinksController::SHARES     => MediaShares::class ,
 *         MediaShareLinksController::TYPE       => MediaShareObject::FOLDER ,
 *         ControllerParam::CAPABILITIES         => [ Capability::OBJECT => '/medias' ] ,
 *     ]
 * ) ;
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\controllers
 */
class MediaShareLinksController extends DocumentsController
{
    /**
     * Creates the controller.
     *
     * @param Container           $container The DI container.
     * @param array<string,mixed> $init      The options of a documents controller, {@see self::CATALOGUES},
     *                                       {@see self::LINKS}, {@see self::SHARES} and {@see self::TYPE} ;
     *                                       {@see self::NOTIFIER} to send a personal link to its recipient,
     *                                       {@see self::AFTER_RESPONSE} to do it after the response.
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws InvalidArgumentException If the register of the catalogues, the links or the shares are missing, or the
     *                                  type is not one of an object.
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function __construct( Container $container , array $init = [] )
    {
        parent::__construct( $container , $init ) ;

        $this->initializeAccounts( $container , $init ) ;
        $this->initializeCatalogues( $container , $init , self::CATALOGUES ) ;

        $afterResponse = resolveDependency( $init[ self::AFTER_RESPONSE ] ?? null , $container ) ;
        $links         = resolveDependency( $init[ self::LINKS          ] ?? null , $container ) ;
        $notifier      = resolveDependency( $init[ self::NOTIFIER       ] ?? null , $container ) ;
        $shares        = resolveDependency( $init[ self::SHARES         ] ?? null , $container ) ;
        $type          = $init[ self::TYPE ] ?? null ;

        if ( !$links instanceof MediaShareLinks || !$shares instanceof MediaShares )
        {
            throw new InvalidArgumentException( 'The controller of the share links needs the links and the shares, as instances or services of the container.' ) ;
        }

        if ( $type !== null && !MediaShareObject::includes( $type , true ) )
        {
            throw new InvalidArgumentException( 'The type of the controller of the share links is a folder, a media, or none.' ) ;
        }

        $this->afterResponse = $afterResponse instanceof AfterResponse ? $afterResponse : null ;
        $this->links         = $links ;
        $this->notifier      = $notifier instanceof MediaShareLinkNotifier ? $notifier : null ;
        $this->readShares    = $shares ;
        $this->shares        = $shares ;
        $this->type          = is_string( $type ) ? $type : null ;
    }

    use CatalogueRuleTrait ,
        MediaAccountTrait ;

    /**
     * The option of the tasks left for after the response : an {@see AfterResponse} instance, or its service in the
     * container. Without it, the mail of a new link leaves before the response.
     */
    public const string AFTER_RESPONSE = 'afterResponse' ;

    /**
     * What the body of a new link takes : what it may change later, its recipient, and whether he is told.
     */
    public const array CREATE_FIELDS =
    [
        ...MediaShareLinks::WRITES ,
        MediaShareLinkField::EMAIL ,
        MediaShareField::MESSAGE   ,
        MediaShareField::NOTIFY    ,
    ] ;

    /**
     * The option of the register of the catalogues : a {@see Catalogues} instance, or its service in the container.
     */
    public const string CATALOGUES = 'catalogues' ;

    /**
     * The option of the links : a {@see MediaShareLinks} instance, or its service in the container.
     */
    public const string LINKS = 'links' ;

    /**
     * The method that reads the links the caller made ({@see mine()}), for a route.
     */
    public const string MINE = 'mine' ;

    /**
     * The option of the notifier : a {@see MediaShareLinkNotifier} instance, or its service in the container. Without it,
     * no mail leaves.
     */
    public const string NOTIFIER = 'notifier' ;

    /**
     * The method that sends a personal link to its recipient again ({@see notify()}), for a route.
     */
    public const string NOTIFY = 'notify' ;

    /**
     * What the body of a mail sent again takes.
     */
    public const array NOTIFY_FIELDS = [ MediaShareField::MESSAGE ] ;

    /**
     * The status of each refusal of the links.
     *
     * @var array<string, int>
     */
    public const array REFUSAL_STATUS =
    [
        MediaShareRefusal::CLOSED      => HttpStatusCode::CONFLICT             ,
        MediaShareRefusal::DOWNLOADS   => HttpStatusCode::UNPROCESSABLE_ENTITY ,
        MediaShareRefusal::EMAIL       => HttpStatusCode::UNPROCESSABLE_ENTITY ,
        MediaShareRefusal::EXHAUSTED   => HttpStatusCode::CONFLICT             ,
        MediaShareRefusal::EXPIRED     => HttpStatusCode::CONFLICT             ,
        MediaShareRefusal::EXPIRES     => HttpStatusCode::UNPROCESSABLE_ENTITY ,
        MediaShareRefusal::MESSAGE     => HttpStatusCode::UNPROCESSABLE_ENTITY ,
        MediaShareRefusal::NAME        => HttpStatusCode::UNPROCESSABLE_ENTITY ,
        MediaShareRefusal::NOT_ALLOWED => HttpStatusCode::FORBIDDEN            ,
        MediaShareRefusal::NOTIFY      => HttpStatusCode::UNPROCESSABLE_ENTITY ,
        MediaShareRefusal::PASSWORD    => HttpStatusCode::UNPROCESSABLE_ENTITY ,
        MediaShareRefusal::PAUSED      => HttpStatusCode::CONFLICT             ,
        MediaShareRefusal::TRASHED     => HttpStatusCode::CONFLICT             ,
    ] ;

    /**
     * The method that gives a link another address ({@see renew()}), for a route.
     */
    public const string RENEW = 'renew' ;

    /**
     * The option of the shares : a {@see MediaShares} instance, or its service in the container.
     */
    public const string SHARES = 'shares' ;

    /**
     * The option of the type of the object the routes name, one of {@see MediaShareObject} ; none for the routes of a
     * link.
     */
    public const string TYPE = 'type' ;

    /**
     * The tasks left for after the response ; null sends the mail at once.
     */
    protected ?AfterResponse $afterResponse = null ;

    /**
     * The links.
     */
    protected MediaShareLinks $links ;

    /**
     * The notifier ; null sends no mail.
     */
    protected ?MediaShareLinkNotifier $notifier = null ;

    /**
     * The shares, which read an object.
     */
    protected MediaShares $shares ;

    /**
     * The type of the object the routes name ; null for the routes of a link.
     */
    protected ?string $type = null ;

    /**
     * Removes a link : `DELETE /medias/shares/links/{id}`. Its address opens nothing any longer. The author of a link
     * always removes it, even when he may not share its object any longer.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     The arguments of the route : `id`, the key of the link.
     * @param array<string,mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed `204`, or true without a response.
     *
     * @throws BindException   If a bind variable is already bound to another value.
     * @throws CasbinException When the capability cannot be checked.
     */
    public function delete( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $link = $this->links->get( $this->keyOf( $args ) ) ;

        if ( $link === null || !$this->removes( $request , $link , $denial ) )
        {
            return $this->fail( $request , $response , $denial ?? HttpStatusCode::NOT_FOUND ) ;
        }

        $this->links->remove( [ $this->keyOf( $args ) ] ) ;

        return $response?->withStatus( HttpStatusCode::NO_CONTENT ) ?? true ;
    }

    /**
     * Reads the links of an object : `GET /medias/folders/{id}/shares/links`, `GET /medias/{id}/shares/links` — the
     * oldest first, the ended ones too ({@see MediaShareLinks::present()}). Who manages the catalogue reads them all ;
     * any other, his own.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     The arguments of the route : `id`, the key of the object.
     * @param array<string,mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed The response, or the links without a response.
     *
     * @throws BindException   If a bind variable is already bound to another value.
     * @throws CasbinException When the capability cannot be checked.
     */
    public function list( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $type   = $this->type ?? MediaShareObject::FOLDER ;
        $key    = $this->keyOf( $args ) ;
        $object = $this->sharable( $request , $type , $key , $denial , $access ) ;

        if ( $object === null )
        {
            return $this->fail( $request , $response , $denial ?? HttpStatusCode::NOT_FOUND ) ;
        }

        $account = $this->account( $request ) ;
        $links   = $this->links->of( $type , $key ) ;

        if ( $access?->manages !== true )
        {
            $links = array_values( array_filter( $links , static fn( object $link ) :bool => $account !== null && MediaShareLinks::authorOf( $link ) === $account ) ) ;
        }

        return $this->success( $request , $response , $this->links->present( $links , $account ) ) ;
    }

    /**
     * Reads the links the caller made, the most recent first, the ended and the paused ones too :
     * `GET /me/shares/links`. An object that now lies in a closed folder is not named.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     Unused, kept for the signature of a route.
     * @param array<string,mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed The response, or the links without a response ; `401` for a caller who is no user.
     *
     * @throws BindException If a bind variable is already bound to another value.
     */
    public function mine( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $account = $this->account( $request ) ;

        if ( $account === null )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNAUTHORIZED , 'Only a user makes share links.' ) ;
        }

        return $this->success( $request , $response , $this->links->present( $this->links->by( $account ) , $account , false ) ) ;
    }

    /**
     * Sends a personal link to its recipient again : `POST /medias/shares/links/{id}/notify`, a JSON body that may be empty.
     *
     * ```json
     * { "message" : "The plans of the terrace" }
     * ```
     *
     * The mail is sent before the answer. A link without a recipient answers `422` (`notify`) ; one that opens nothing now,
     * `409` : `expired`, `exhausted` or `paused` ; a mail that did not leave, `502`.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     The arguments of the route : `id`, the key of the link.
     * @param array<string,mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed The response, or the link without a response.
     *
     * @throws BindException   If a bind variable is already bound to another value.
     * @throws CasbinException When the capability cannot be checked.
     */
    public function notify( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $body = $this->readLinkBody( $request , self::NOTIFY_FIELDS , $error ) ;

        if ( $body === null )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , $error ) ;
        }

        $link = $this->owned( $request , $args , $denial ) ;

        if ( $link === null )
        {
            return $this->fail( $request , $response , $denial ?? HttpStatusCode::NOT_FOUND ) ;
        }

        try
        {
            $message = self::messageOf( $body , MediaShareLinks::recipientOf( $link ) !== null , true ) ;

            $this->assertActive( $link ) ;
        }
        catch ( MediaShareRefusedException $refusal )
        {
            return $this->refused( $request , $response , $refusal ) ;
        }

        if ( !$this->tell( $link , $message ) )
        {
            return $this->fail( $request , $response , HttpStatusCode::BAD_GATEWAY , 'The mail of the share link did not leave.' ) ;
        }

        return $this->served( $request , $response , $this->links->get( $this->keyOf( $args ) ) ?? $link ) ;
    }

    /**
     * Changes a link : `PATCH /medias/shares/links/{id}`, a JSON body.
     *
     * ```json
     * { "name" : "Oak Street" , "expires" : "2027-02-01T00:00:00Z" , "password" : null }
     * ```
     *
     * The body holds only `name`, `expires`, `password`, `canDownload` and `maxDownloads` ; anything else answers `422`. An
     * ended link is prolonged by a new `expires`. A null `password` removes it ; another one asks the visitors for it again.
     * `canDownload` false lets see only ; `maxDownloads` caps the downloads, those already given counted, and null removes
     * the cap. The recipient of a personal link never changes, and it takes no password.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     The arguments of the route : `id`, the key of the link.
     * @param array<string,mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed The response, or the link without a response.
     *
     * @throws BindException   If a bind variable is already bound to another value.
     * @throws CasbinException When the capability cannot be checked.
     */
    public function patch( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $body = $this->readLinkBody( $request , MediaShareLinks::WRITES , $error ) ;

        if ( $body === null || $body === [] )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , $error ?? 'The body says nothing.' ) ;
        }

        $link = $this->owned( $request , $args , $denial , $access ) ;

        if ( $link === null )
        {
            return $this->fail( $request , $response , $denial ?? HttpStatusCode::NOT_FOUND ) ;
        }

        try
        {
            $changed = $this->links->update( $link , $body , self::boundsOf( $access ) ) ;
        }
        catch ( MediaShareRefusedException $refusal )
        {
            return $this->refused( $request , $response , $refusal ) ;
        }

        return $this->served( $request , $response , $changed ) ;
    }

    /**
     * Makes a link to an object : `POST /medias/folders/{id}/shares/links`, `POST /medias/{id}/shares/links`, a JSON body
     * that may be empty.
     *
     * ```json
     * { "name" : "Oak Street" , "expires" : "2027-01-20T00:00:00Z" , "password" : "oak-and-pine" }
     * ```
     *
     * The body holds only `name`, `expires`, `password`, `canDownload` — true by default — and `maxDownloads`, none of them
     * required, and what makes it personal :
     *
     * ```json
     * { "email" : "jane.doe@example.org" , "notify" : true , "message" : "The plans of the terrace" }
     * ```
     *
     * - `email`, the address of its recipient : a code sent there opens the link, which takes no password ;
     * - `notify`, false by default : the API sends him the link ;
     * - `message`, with `notify` only : the words of the sender, {@see MediaShareNotifier::MESSAGE_MAX_LENGTH} characters at
     *   most. They are not kept.
     *
     * Anything else answers `422`. The answer is the link, with its address under `url` : `201`.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     The arguments of the route : `id`, the key of the object.
     * @param array<string,mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed The response, or the link without a response.
     *
     * @throws BindException   If a bind variable is already bound to another value.
     * @throws CasbinException When the capability cannot be checked.
     * @throws RandomException When the address cannot be drawn.
     */
    public function post( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $body = $this->readLinkBody( $request , self::CREATE_FIELDS , $error ) ;

        if ( $body === null )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , $error ) ;
        }

        $type    = $this->type ?? MediaShareObject::FOLDER ;
        $object  = $this->sharable( $request , $type , $this->keyOf( $args ) , $denial , $access ) ;
        $account = $this->account( $request ) ;

        if ( $object === null )
        {
            return $this->fail( $request , $response , $denial ?? HttpStatusCode::NOT_FOUND ) ;
        }

        if ( $account === null )
        {
            return $this->fail( $request , $response , HttpStatusCode::FORBIDDEN , 'Only a user makes share links.' ) ;
        }

        if ( !$this->links->enabled() )
        {
            return $this->disabled( $request , $response ) ;
        }

        $notify = $body[ MediaShareField::NOTIFY ] ?? false ;

        try
        {
            $message = self::messageOf( $body , ( $body[ MediaShareLinkField::EMAIL ] ?? null ) !== null , $notify ) ;

            unset( $body[ MediaShareField::MESSAGE ] , $body[ MediaShareField::NOTIFY ] ) ;

            $link = $this->links->create( $type , $object , $body , $account , self::boundsOf( $access ) ) ;
        }
        catch ( MediaShareRefusedException $refusal )
        {
            return $this->refused( $request , $response , $refusal ) ;
        }

        return $this->served( $request , $response , $notify === true ? $this->announce( $link , $message ) : $link , HttpStatusCode::CREATED ) ;
    }

    /**
     * Gives a link another address : `POST /medias/shares/links/{id}/renew`. The former one opens nothing any longer ; the
     * name, the end, the password and the counts stay.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     The arguments of the route : `id`, the key of the link.
     * @param array<string,mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed The response, or the link without a response.
     *
     * @throws BindException   If a bind variable is already bound to another value.
     * @throws CasbinException When the capability cannot be checked.
     * @throws RandomException When the address cannot be drawn.
     */
    public function renew( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $link = $this->owned( $request , $args , $denial ) ;

        if ( $link === null )
        {
            return $this->fail( $request , $response , $denial ?? HttpStatusCode::NOT_FOUND ) ;
        }

        if ( !$this->links->enabled() )
        {
            return $this->disabled( $request , $response ) ;
        }

        return $this->served( $request , $response , $this->links->renew( $link ) ) ;
    }

    /**
     * Sends a new link to its recipient : after the response when it can wait, else at once.
     *
     * @param object      $link    The link.
     * @param string|null $message The words of the sender.
     *
     * @return object The link, read again.
     */
    private function announce( object $link , ?string $message ) :object
    {
        $key  = $this->keyOf( [ Arango::ID => $link->{ Schema::_KEY } ?? null ] ) ;
        $link = $this->links->get( $key ) ?? $link ;

        if ( $this->notifier !== null && $this->afterResponse?->isAvailable() === true )
        {
            $this->links->markMail( $link , MediaShareMailStatus::PENDING ) ;
            $this->afterResponse->defer( fn() :bool => $this->tell( $link , $message ) ) ;
        }
        else
        {
            $this->tell( $link , $message ) ;
        }

        return $this->links->get( $key ) ?? $link ;
    }

    /**
     * Refuses to send a link that opens nothing now.
     *
     * @param object $link The link.
     *
     * @return void
     *
     * @throws MediaShareRefusedException
     */
    private function assertActive( object $link ) :void
    {
        $reason = match ( $this->links->statusOf( $link , $this->links->objectOf( $link ) ) )
        {
            MediaShareStatus::ACTIVE    => null ,
            MediaShareStatus::EXHAUSTED => MediaShareRefusal::EXHAUSTED ,
            MediaShareStatus::EXPIRED   => MediaShareRefusal::EXPIRED ,
            default                     => MediaShareRefusal::PAUSED ,
        } ;

        if ( $reason !== null )
        {
            throw new MediaShareRefusedException( $reason , 'The link opens nothing now : no mail sends it.' ) ;
        }
    }

    /**
     * Returns what bounds the end of the links of a caller : what he shares through, unless he manages the catalogue.
     *
     * @param MediaAccess|null $access What he may do with the object.
     *
     * @return list<MediaShareGrant>
     */
    private static function boundsOf( ?MediaAccess $access ) :array
    {
        return $access === null || $access->manages ? [] : $access->offers() ;
    }

    /**
     * Answers that no address is made.
     *
     * @param Request|null  $request  The request.
     * @param Response|null $response The response.
     *
     * @return mixed
     */
    private function disabled( ?Request $request , ?Response $response ) :mixed
    {
        return $this->fail( $request , $response , HttpStatusCode::SERVICE_UNAVAILABLE , 'No share link is made : the media library has no secret for their addresses.' ) ;
    }

    /**
     * Reads the words of the sender, and whether they may go : a mail goes to the recipient of a personal link only, and
     * the words with a mail only.
     *
     * @param array<string,mixed> $body     The body of the request.
     * @param bool                $personal Whether the link has a recipient.
     * @param mixed               $notify   Whether a mail is asked for.
     *
     * @return string|null Null without words.
     *
     * @throws MediaShareRefusedException
     */
    private static function messageOf( array $body , bool $personal , mixed $notify ) :?string
    {
        if ( !is_bool( $notify ) || ( $notify && !$personal ) )
        {
            throw new MediaShareRefusedException( MediaShareRefusal::NOTIFY , 'A mail goes to the recipient of a personal link only : notify is true or false.' ) ;
        }

        $message = $body[ MediaShareField::MESSAGE ] ?? null ;

        if ( $message === null )
        {
            return null ;
        }

        if ( !$notify || !is_string( $message ) || mb_strlen( $message ) > MediaShareNotifier::MESSAGE_MAX_LENGTH )
        {
            throw new MediaShareRefusedException( MediaShareRefusal::MESSAGE , sprintf( 'The message goes with notify, as a text of %d characters at most.' , MediaShareNotifier::MESSAGE_MAX_LENGTH ) ) ;
        }

        return $message ;
    }

    /**
     * Returns the link a route names, when the caller made it and may still share its object.
     *
     * @param Request|null        $request The request.
     * @param array<string,mixed> $args    The arguments of the route : `id`, the key of the link.
     * @param int|null            $denial  Set to `403` when he reads the object but may not change the link.
     * @param MediaAccess|null    $access  Set to what he may do with the object.
     *
     * @return object|null The link ; null when it is not found, or not his to change.
     *
     * @throws BindException
     * @throws CasbinException
     */
    private function owned( ?Request $request , array $args , ?int &$denial = null , ?MediaAccess &$access = null ) :?object
    {
        $access = null ;
        $denial = null ;
        $link   = $this->links->get( $this->keyOf( $args ) ) ;
        $object = $link === null ? null : $this->links->objectOf( $link ) ;

        if ( $link === null || $object === null || $this->sharable( $request , self::typeOf( $link ) , $this->keyOf( [ Arango::ID => $object->{ Schema::_KEY } ?? null ] ) , $denial , $access ) === null )
        {
            return null ;
        }

        if ( MediaShareLinks::authorOf( $link ) !== $this->account( $request ) )
        {
            $denial = HttpStatusCode::FORBIDDEN ;
            return null ;
        }

        return $link ;
    }

    /**
     * Reads the body of a request : only the properties the route takes.
     *
     * @param Request|null $request The request.
     * @param list<string> $allowed The properties.
     * @param string|null  $error   Set to the reason of the refusal.
     *
     * @return array<string,mixed>|null The properties, none for an empty body ; null when the body is refused.
     */
    private function readLinkBody( ?Request $request , array $allowed , ?string &$error = null ) :?array
    {
        $error  = null ;
        $fields = [] ;
        $body   = $request?->getParsedBody() ;

        foreach ( is_array( $body ) ? $body : [] as $field => $value )
        {
            $fields[ (string) $field ] = $value ;
        }

        $unknown = array_diff( array_map( strval( ... ) , array_keys( $fields ) ) , $allowed ) ;

        if ( $unknown !== [] )
        {
            $error = sprintf( 'The body holds properties this route does not take : %s.' , implode( ', ' , $unknown ) ) ;
            return null ;
        }

        return $fields ;
    }

    /**
     * Answers a refusal of the links.
     *
     * @param Request|null               $request  The request.
     * @param Response|null              $response The response.
     * @param MediaShareRefusedException $refusal  The refusal.
     *
     * @return mixed
     */
    private function refused( ?Request $request , ?Response $response , MediaShareRefusedException $refusal ) :mixed
    {
        return $this->fail
        (
            $request ,
            $response ,
            self::REFUSAL_STATUS[ $refusal->reason ] ?? HttpStatusCode::UNPROCESSABLE_ENTITY ,
            $refusal->getMessage() ,
            [ Output::REASON => $refusal->reason ]
        ) ;
    }

    /**
     * Whether the caller removes a link : he made it, or manages the catalogue of its object and reads it.
     *
     * @param Request|null $request The request.
     * @param object       $link    The link.
     * @param int|null     $denial  Set to `403` when he reads the object but may not remove the link.
     *
     * @return bool
     *
     * @throws BindException
     * @throws CasbinException
     */
    private function removes( ?Request $request , object $link , ?int &$denial = null ) :bool
    {
        $denial  = null ;
        $account = $this->account( $request ) ;

        if ( $account !== null && MediaShareLinks::authorOf( $link ) === $account )
        {
            return true ;
        }

        $type   = self::typeOf( $link ) ;
        $object = $this->links->objectOf( $link ) ;

        if ( $object === null || !$this->reads( $request , $object , $type ) )
        {
            return false ;
        }

        if ( $this->accessOf( $request , $object , $type )->manages )
        {
            return true ;
        }

        $denial = HttpStatusCode::FORBIDDEN ;

        return false ;
    }

    /**
     * Serves a link to the caller.
     *
     * @param Request|null  $request  The request.
     * @param Response|null $response The response.
     * @param object        $link     The link.
     * @param int           $status   The status of the answer.
     *
     * @return mixed
     */
    private function served( ?Request $request , ?Response $response , object $link , int $status = HttpStatusCode::OK ) :mixed
    {
        return $this->success
        (
            $request ,
            $response ,
            $this->links->present( [ $link ] , $this->account( $request ) )[ 0 ] ?? null ,
            [ Output::STATUS => $status ]
        ) ;
    }

    /**
     * Returns an object the caller reads and may share.
     *
     * @param Request|null     $request The request.
     * @param string           $type    The type of the object, one of {@see MediaShareObject}.
     * @param string           $key     Its key.
     * @param int|null         $denial  Set to `403` when he reads the object but may not share it.
     * @param MediaAccess|null $access  Set to what he may do with it.
     *
     * @return object|null The object ; null when it is not found — or not read by the caller —, or not his to share.
     *
     * @throws BindException
     * @throws CasbinException When the capability cannot be checked.
     */
    private function sharable( ?Request $request , string $type , string $key , ?int &$denial = null , ?MediaAccess &$access = null ) :?object
    {
        $access = null ;
        $denial = null ;
        $object = $key === Char::EMPTY ? null : $this->shares->object( $type , $key ) ;

        if ( $object === null || !$this->reads( $request , $object , $type ) )
        {
            return null ;
        }

        $access = $this->accessOf( $request , $object , $type ) ;

        if ( $access->ceiling() === null && !$access->manages )
        {
            $denial = HttpStatusCode::FORBIDDEN ;
            return null ;
        }

        return $object ;
    }

    /**
     * Sends a link to its recipient. Without a notifier no mail leaves, and the link says so.
     *
     * @param object      $link    The link.
     * @param string|null $message The words of the sender.
     *
     * @return bool Whether the mail left.
     */
    private function tell( object $link , ?string $message ) :bool
    {
        if ( $this->notifier !== null )
        {
            return $this->notifier->invite( $link , $message ) ;
        }

        $this->links->markMail( $link , MediaShareMailStatus::FAILED ) ;

        return false ;
    }

    /**
     * Returns the type of the object of a link.
     *
     * @param object $link The link.
     *
     * @return string One of {@see MediaShareObject}.
     */
    private static function typeOf( object $link ) :string
    {
        $type = $link->{ MediaShareLinkField::TYPE } ?? null ;

        return is_string( $type ) ? $type : MediaShareObject::FOLDER ;
    }
}
