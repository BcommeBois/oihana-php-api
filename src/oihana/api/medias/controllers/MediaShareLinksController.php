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
use oihana\api\medias\enums\MediaCapability ;
use oihana\api\medias\enums\MediaClosedChange ;
use oihana\api\medias\enums\MediaExternal ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaShareField ;
use oihana\api\medias\enums\MediaShareLinkField ;
use oihana\api\medias\enums\MediaShareMailStatus ;
use oihana\api\medias\enums\MediaShareObject ;
use oihana\api\medias\enums\MediaShareRefusal ;
use oihana\api\medias\enums\MediaShareRole ;
use oihana\api\medias\enums\MediaShareStatus ;
use oihana\api\medias\exceptions\MediaShareRefusedException ;
use oihana\api\medias\interfaces\MediaDeferrer ;
use oihana\api\medias\MediaAccess ;
use oihana\api\medias\MediaClosedNotifier ;
use oihana\api\medias\MediaSecurity ;
use oihana\api\medias\MediaShareGrant ;
use oihana\api\medias\MediaShareLinkNotifier ;
use oihana\api\medias\MediaShareLinkRemovedNotifier ;
use oihana\api\medias\MediaShareLinks ;
use oihana\api\medias\MediaShareNotifier ;
use oihana\api\medias\MediaShareRights ;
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
use function oihana\api\medias\helpers\mediaUploadCapability ;
use function oihana\core\container\resolveDependency ;

/**
 * The controller of the share links of the media library, for those who make them ({@see MediaShareLinks}) : a folder or
 * a media opened to whoever holds the address of the link. What the visitor calls is elsewhere
 * ({@see MediaSharePublicController}).
 *
 * - {@see list()} reads the links of an object — `GET /medias/folders/{id}/shares/links`, `GET /medias/{id}/shares/links` ;
 * - {@see post()} makes one — `POST` on the same routes ;
 * - {@see patch()} changes its name, its end, its password, its downloads or the files it takes — `PATCH /medias/shares/links/{id}` ;
 * - {@see renew()} gives it another address — `POST /medias/shares/links/{id}/renew` ;
 * - {@see resume()} lets a personal link into its folder closed since — `POST /medias/shares/links/{id}/resume` ;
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
 * | administers the links ({@see MediaCapability::LINKS_ADMIN})          | elsewhere ²              | none                   | every one |
 *
 * In a **closed folder**, only a user it is shared with counts, whatever the capabilities :
 *
 * | Caller                                                  | Reads      | Makes, changes | Resumes   | Removes   |
 * |:--------------------------------------------------------|:-----------|:---------------|:----------|:----------|
 * | manages the folder                                      | every link | his own        | every one | every one |
 * | administers the closed folders, and does not read it ¹  | every link | none           | none      | every one |
 *
 * ¹ {@see MediaCapability::CLOSED_ADMIN}. Who administers the links removes those too.
 *
 * ² {@see MediaShareLinksAdminController}, all those of the library.
 *
 * A link opens a closed folder when it is personal and the catalogue lets it ({@see MediaExternal::CLOSED}). Those who
 * manage the folder are told by mail of a link an administrator removes ; and, when the catalogue asks for it
 * ({@see MediaSecurity::$notifyManagers}), of one that another of them makes or resumes — with the option
 * {@see self::CLOSED_NOTIFIER} ({@see MediaClosedNotifier}).
 *
 * Who made a link is told by mail when another user removes it, with the option {@see self::REMOVED_NOTIFIER}
 * ({@see MediaShareLinkRemovedNotifier}).
 *
 * The address of a link is served to its author only. A service (M2M) makes no link : nobody would answer for it.
 *
 * A link with the address of its recipient, `email`, is **personal** : he alone opens it, with a code sent there. The API
 * sends it to him when asked (`notify`), with the option {@see self::NOTIFIER} ({@see MediaShareLinkNotifier}) — after the
 * response with {@see self::AFTER_RESPONSE}. Without a notifier no mail leaves, and the link says so (`mailStatus`).
 *
 * With the `role` {@see MediaShareRole::DEPOSIT}, a personal link takes files into a folder and shows nothing of it. Its
 * author sends files into the folder himself, and its catalogue lets it ({@see MediaSecurity::$deposit}).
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
     *                                       {@see self::AFTER_RESPONSE} to do it after the response,
     *                                       {@see self::CLOSED_NOTIFIER} to tell those who manage a closed folder, and
     *                                       {@see self::REMOVED_NOTIFIER} to tell who made a link that it is removed.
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

        $afterResponse   = resolveDependency( $init[ self::AFTER_RESPONSE   ] ?? null , $container ) ;
        $closedNotifier  = resolveDependency( $init[ self::CLOSED_NOTIFIER  ] ?? null , $container ) ;
        $links           = resolveDependency( $init[ self::LINKS            ] ?? null , $container ) ;
        $notifier        = resolveDependency( $init[ self::NOTIFIER         ] ?? null , $container ) ;
        $removedNotifier = resolveDependency( $init[ self::REMOVED_NOTIFIER ] ?? null , $container ) ;
        $shares          = resolveDependency( $init[ self::SHARES           ] ?? null , $container ) ;
        $type            = $init[ self::TYPE ] ?? null ;

        if ( !$links instanceof MediaShareLinks || !$shares instanceof MediaShares )
        {
            throw new InvalidArgumentException( 'The controller of the share links needs the links and the shares, as instances or services of the container.' ) ;
        }

        if ( $type !== null && !MediaShareObject::includes( $type , true ) )
        {
            throw new InvalidArgumentException( 'The type of the controller of the share links is a folder, a media, or none.' ) ;
        }

        $this->afterResponse   = $afterResponse instanceof MediaDeferrer ? $afterResponse : null ;
        $this->closedNotifier  = $closedNotifier instanceof MediaClosedNotifier ? $closedNotifier : null ;
        $this->links           = $links ;
        $this->notifier        = $notifier instanceof MediaShareLinkNotifier ? $notifier : null ;
        $this->readShares      = $shares ;
        $this->removedNotifier = $removedNotifier instanceof MediaShareLinkRemovedNotifier ? $removedNotifier : null ;
        $this->shares          = $shares ;
        $this->type            = is_string( $type ) ? $type : null ;
    }

    use CatalogueRuleTrait ,
        MediaAccountTrait ;

    /**
     * The option of the tasks left for after the response : an {@see MediaDeferrer} instance, or its service in the
     * container. Without it, the mail of a new link leaves before the response.
     */
    public const string AFTER_RESPONSE = 'afterResponse' ;

    /**
     * What the body of a new link takes : what it may change later, its recipient, its role, and whether he is told.
     */
    public const array CREATE_FIELDS =
    [
        ...MediaShareLinks::WRITES ,
        MediaShareLinkField::EMAIL ,
        MediaShareLinkField::ROLE  ,
        MediaShareField::MESSAGE   ,
        MediaShareField::NOTIFY    ,
    ] ;

    /**
     * The option of the register of the catalogues : a {@see Catalogues} instance, or its service in the container.
     */
    public const string CATALOGUES = 'catalogues' ;

    /**
     * The option of the mails to those who manage a closed folder : a {@see MediaClosedNotifier} instance, or its service
     * in the container. Without it, nobody is told.
     */
    public const string CLOSED_NOTIFIER = 'closedNotifier' ;

    /**
     * What is told of a link that takes files, by what is told of any other.
     *
     * @var array<string, string>
     */
    private const array DEPOSIT_CHANGES =
    [
        MediaClosedChange::LINK_ADDED   => MediaClosedChange::DEPOSIT_ADDED   ,
        MediaClosedChange::LINK_REMOVED => MediaClosedChange::DEPOSIT_REMOVED ,
        MediaClosedChange::LINK_RESUMED => MediaClosedChange::DEPOSIT_RESUMED ,
    ] ;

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
        MediaShareRefusal::CLOSED            => HttpStatusCode::CONFLICT             ,
        MediaShareRefusal::DEPOSIT           => HttpStatusCode::UNPROCESSABLE_ENTITY ,
        MediaShareRefusal::DOWNLOADS         => HttpStatusCode::UNPROCESSABLE_ENTITY ,
        MediaShareRefusal::EMAIL             => HttpStatusCode::UNPROCESSABLE_ENTITY ,
        MediaShareRefusal::EXHAUSTED         => HttpStatusCode::CONFLICT             ,
        MediaShareRefusal::EXPIRED           => HttpStatusCode::CONFLICT             ,
        MediaShareRefusal::EXPIRES           => HttpStatusCode::UNPROCESSABLE_ENTITY ,
        MediaShareRefusal::MESSAGE           => HttpStatusCode::UNPROCESSABLE_ENTITY ,
        MediaShareRefusal::NAME              => HttpStatusCode::UNPROCESSABLE_ENTITY ,
        MediaShareRefusal::NOT_ALLOWED       => HttpStatusCode::FORBIDDEN            ,
        MediaShareRefusal::NOTIFY            => HttpStatusCode::UNPROCESSABLE_ENTITY ,
        MediaShareRefusal::PASSWORD          => HttpStatusCode::UNPROCESSABLE_ENTITY ,
        MediaShareRefusal::PASSWORD_REQUIRED => HttpStatusCode::UNPROCESSABLE_ENTITY ,
        MediaShareRefusal::PAUSED            => HttpStatusCode::CONFLICT             ,
        MediaShareRefusal::ROLE              => HttpStatusCode::UNPROCESSABLE_ENTITY ,
        MediaShareRefusal::TRASHED           => HttpStatusCode::CONFLICT             ,
        MediaShareRefusal::UNAVAILABLE       => HttpStatusCode::SERVICE_UNAVAILABLE  ,
    ] ;

    /**
     * The option of the mail to who made a link someone else removes : a {@see MediaShareLinkRemovedNotifier} instance, or
     * its service in the container. Without it, he is not told.
     */
    public const string REMOVED_NOTIFIER = 'removedNotifier' ;

    /**
     * The method that gives a link another address ({@see renew()}), for a route.
     */
    public const string RENEW = 'renew' ;

    /**
     * The method that lets a link into its folder closed since ({@see resume()}), for a route.
     */
    public const string RESUME = 'resume' ;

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
    protected ?MediaDeferrer $afterResponse = null ;

    /**
     * The mails to those who manage a closed folder ; null sends none.
     */
    protected ?MediaClosedNotifier $closedNotifier = null ;

    /**
     * The links.
     */
    protected MediaShareLinks $links ;

    /**
     * The notifier ; null sends no mail.
     */
    protected ?MediaShareLinkNotifier $notifier = null ;

    /**
     * The mail to who made a link someone else removes ; null sends none.
     */
    protected ?MediaShareLinkRemovedNotifier $removedNotifier = null ;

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
     * Who made it is told by mail when another user removes it ({@see self::REMOVED_NOTIFIER}) — not when a service does,
     * nobody would be named. Those who manage a closed folder are told too when an administrator who does not read it removes
     * one ; who made the link receives the first mail only.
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

        if ( $link === null || !$this->removes( $request , $link , $denial , $outside ) )
        {
            return $this->fail( $request , $response , $denial ?? HttpStatusCode::NOT_FOUND ) ;
        }

        $folder = $outside === true ? $this->links->objectOf( $link ) : null ;

        $this->links->remove( [ $this->keyOf( $args ) ] ) ;

        [ $account ] = $this->callerOf( $request ) ;

        if ( $account !== null )
        {
            $this->removedNotifier?->notify( $link , $account ) ;
        }

        if ( $folder !== null )
        {
            $this->tellManagers( $request , MediaClosedChange::LINK_REMOVED , $folder , $link , true , $this->removedNotifier === null ? null : MediaShareLinks::authorOf( $link ) ) ;
        }

        return $response?->withStatus( HttpStatusCode::NO_CONTENT ) ?? true ;
    }

    /**
     * Reads the links of an object : `GET /medias/folders/{id}/shares/links`, `GET /medias/{id}/shares/links` — the
     * oldest first, the ended ones too ({@see MediaShareLinks::present()}). Who manages the catalogue — for a closed folder,
     * who manages the folder, and who administers the closed ones — reads them all ; any other, his own.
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
            return $this->administersAt( $request , $type , $this->shares->object( $type , $key ) )
                 ? $this->success( $request , $response , $this->links->present( $this->links->of( $type , $key ) , null ) )
                 : $this->fail( $request , $response , $denial ?? HttpStatusCode::NOT_FOUND ) ;
        }

        $account = $this->account( $request ) ;
        $links   = $this->links->of( $type , $key ) ;

        if ( !self::governs( $access ) )
        {
            $links = array_values( array_filter( $links , static fn( object $link ) :bool => $account !== null && MediaShareLinks::authorOf( $link ) === $account ) ) ;
        }

        return $this->success( $request , $response , $this->links->present( $links , $account ) ) ;
    }

    /**
     * Reads the links the caller made, the most recent first, the ended and the paused ones too :
     * `GET /me/shares/links`. An object that lies in a closed folder is named only when he manages that folder.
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
            return $this->fail( $request , $response , HttpStatusCode::BAD_GATEWAY , 'The mail of the share link did not leave.' , [ Output::REASON => MediaShareRefusal::MAIL ] ) ;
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
     * A personal link to a folder may take files, and show none :
     *
     * ```json
     * { "email" : "jane.doe@example.org" , "role" : "deposit" , "maxFiles" : 20 , "maxTotalBytes" : 104857600 }
     * ```
     *
     * - `role`, `view` by default : `deposit` asks that the caller sends files into the folder himself, else `403` ; `503`
     *   when the library takes no file by a link ({@see MediaShareLinks::takesDeposits()}) ;
     * - `maxFiles` and `maxTotalBytes`, the caps of the library by default, and never above them. `canDownload` and
     *   `maxDownloads` are refused.
     *
     * Anything else answers `422`. The answer is the link, with its address under `url` : `201`.
     *
     * A closed folder takes a personal link only, from who manages it : else `409`, `closed` — as for what it holds.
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

        if ( $type === MediaShareObject::FOLDER && ( $body[ MediaShareLinkField::ROLE ] ?? null ) === MediaShareRole::DEPOSIT && !$this->sendsInto( $request , $object , $access ) )
        {
            return $this->fail( $request , $response , HttpStatusCode::FORBIDDEN , 'Only who sends files into the folder makes a link that takes some.' , [ Output::REASON => MediaShareRefusal::TOO_MUCH ] ) ;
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

        $this->tellManagers( $request , MediaClosedChange::LINK_ADDED , $object , $link ) ;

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
     * Lets a personal link into its folder, closed since : `POST /medias/shares/links/{id}/resume`, without a body. Closing
     * a folder pauses its links ; whoever manages the folder resumes one, whether he made it or not, and then answers for
     * it ({@see MediaShareLinks::resume()}). `canResume` tells beforehand whether he may.
     *
     * The answer is the link : one that opens its folder already is not changed. What the closing alone did not pause
     * answers `409` : `expired`, `exhausted`, `closed` for a link that never opens a closed folder, `paused` for any other.
     * A link the caller reads without managing the folder answers `403`.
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
    public function resume( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $link    = $this->links->get( $this->keyOf( $args ) ) ;
        $object  = $link === null ? null : $this->links->objectOf( $link ) ;
        $account = $this->account( $request ) ;

        if ( $link === null || $object === null || $this->sharable( $request , self::typeOf( $link ) , MediaShareRights::keyOf( $object ) , $denial , $access ) === null )
        {
            return $this->fail( $request , $response , $denial ?? HttpStatusCode::NOT_FOUND ) ;
        }

        if ( $account === null || !self::governs( $access ) )
        {
            return $this->fail( $request , $response , HttpStatusCode::FORBIDDEN , 'Only who manages the folder resumes its share links.' , [ Output::REASON => MediaShareRefusal::MANAGE ] ) ;
        }

        try
        {
            $resumed = $this->links->resume( $link , $account ) ;
        }
        catch ( MediaShareRefusedException $refusal )
        {
            return $this->refused( $request , $response , $refusal ) ;
        }

        if ( $resumed !== $link )
        {
            $this->tellManagers( $request , MediaClosedChange::LINK_RESUMED , $object , $resumed ) ;
        }

        return $this->served( $request , $response , $resumed ) ;
    }

    /**
     * Whether the caller administers a closed folder without reading it : the folder itself, never what it holds.
     *
     * @param Request|null $request The request.
     * @param string       $type    The type of the object, one of {@see MediaShareObject}.
     * @param object|null  $object  The object.
     *
     * @return bool
     */
    private function administersAt( ?Request $request , string $type , ?object $object ) :bool
    {
        return $object !== null && MediaShareLinks::isClosedItself( $type , $object ) && $this->administersClosed( $request ) ;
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
     * Whether the caller governs every link of an object : he manages its catalogue — in a closed folder, that folder.
     *
     * @param MediaAccess|null $access What he may do with the object.
     *
     * @return bool
     */
    private static function governs( ?MediaAccess $access ) :bool
    {
        return $access !== null && ( $access->manages || ( $access->closed && $access->transfers() ) ) ;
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
     * Whether the caller removes a link : he made it, governs those of its object ({@see governs()}), administers the
     * closed folder it opens, or administers the links — even those whose object is gone.
     *
     * @param Request|null $request The request.
     * @param object       $link    The link.
     * @param int|null     $denial  Set to `403` when he reads the object but may not remove the link.
     * @param bool|null    $outside Set to whether the link opens a closed folder he does not govern : he administers
     *                              the closed folders, or the links.
     *
     * @param-out bool $outside
     *
     * @return bool
     *
     * @throws BindException
     * @throws CasbinException
     */
    private function removes( ?Request $request , object $link , ?int &$denial = null , ?bool &$outside = null ) :bool
    {
        $denial  = null ;
        $outside = false ;
        $account = $this->account( $request ) ;

        if ( $account !== null && MediaShareLinks::authorOf( $link ) === $account )
        {
            return true ;
        }

        $type   = self::typeOf( $link ) ;
        $object = $this->links->objectOf( $link ) ;

        $reads  = $object !== null && $this->reads( $request , $object , $type ) ;

        if ( $reads && self::governs( $this->accessOf( $request , $object , $type ) ) )
        {
            return true ;
        }

        if ( $this->administersAt( $request , $type , $object ) )
        {
            return $outside = true ;
        }

        if ( $this->administersLinks( $request ) )
        {
            $outside = $object !== null && MediaShareLinks::isClosedItself( $type , $object ) ;

            return true ;
        }

        $denial = $reads ? HttpStatusCode::FORBIDDEN : null ;

        return false ;
    }

    /**
     * Whether the caller sends files into a folder himself ({@see CatalogueRuleTrait::sends()}).
     *
     * @param Request|null     $request The request.
     * @param object           $folder  The folder.
     * @param MediaAccess|null $access  What he may do with it.
     *
     * @return bool
     *
     * @throws CasbinException When the capability cannot be checked.
     */
    private function sendsInto( ?Request $request , object $folder , ?MediaAccess $access ) :bool
    {
        $catalogue = $folder->{ MediaProp::CATALOGUE } ?? null ;

        return $access !== null && is_string( $catalogue ) && $this->sends( $access , $catalogue , $this->granted( $request , mediaUploadCapability( $catalogue ) ) ) ;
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

        if ( $access->ceiling() === null && !self::governs( $access ) )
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
     * Tells the others who manage a closed folder what was done to a link that opens it ({@see MediaClosedNotifier}) — when
     * its catalogue asks for it, or in any case. A link that takes files is told as such.
     *
     * @param Request|null $request The request.
     * @param string       $change  What was done, one of {@see MediaClosedChange}.
     * @param object       $folder  The object of the link : nobody is told of one that is not closed.
     * @param object       $link    The link.
     * @param bool         $always  Whether they are told whatever the catalogue says.
     * @param string|null  $except  The key of one of them who is told by another mail.
     *
     * @return void
     *
     * @throws BindException If a bind variable is already bound to another value.
     */
    private function tellManagers( ?Request $request , string $change , object $folder , object $link , bool $always = false , ?string $except = null ) :void
    {
        $account   = $this->account( $request ) ;
        $catalogue = $folder->{ MediaProp::CATALOGUE } ?? null ;
        $closedIn  = MediaShareRights::keyOf( $folder->{ MediaProp::CLOSED_IN } ?? null ) ;
        $expires   = $link->{ MediaShareLinkField::EXPIRES } ?? null ;
        $name      = $folder->{ Schema::NAME } ?? null ;
        $recipient = MediaShareLinks::recipientOf( $link ) ;

        if ( $this->closedNotifier === null || $account === null || $closedIn === Char::EMPTY || $recipient === null )
        {
            return ;
        }

        if ( $always || ( is_string( $catalogue ) && $this->catalogues->get( $catalogue )?->security->notifyManagers === true ) )
        {
            $managers = $this->shares->managers( [ $closedIn ] )[ $closedIn ] ?? [] ;

            $this->closedNotifier->notifyLink
            (
                MediaShareLinks::isDeposit( $link ) ? self::DEPOSIT_CHANGES[ $change ] ?? $change : $change ,
                is_string( $name ) ? $name : Char::EMPTY ,
                array_values( array_filter( $managers , fn( object $share ) :bool => $except === null || ( $this->shares->recipientOf( $share )[ 1 ] ?? null ) !== $except ) ) ,
                $account ,
                $recipient ,
                $change !== MediaClosedChange::LINK_REMOVED && is_string( $expires ) ? $expires : null
            ) ;
        }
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
        $type = $link->{ Schema::ADDITIONAL_TYPE } ?? null ;

        return is_string( $type ) ? $type : MediaShareObject::FOLDER ;
    }
}
