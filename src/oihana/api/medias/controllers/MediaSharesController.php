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
use oihana\api\medias\controllers\traits\MediaShareJournalTrait ;
use oihana\api\medias\enums\MediaCapability ;
use oihana\api\medias\enums\MediaClosedChange ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaRelation ;
use oihana\api\medias\enums\MediaShareCan ;
use oihana\api\medias\enums\MediaShareField ;
use oihana\api\medias\enums\MediaShareMailStatus ;
use oihana\api\medias\enums\MediaShareObject ;
use oihana\api\medias\enums\MediaShareRecipient ;
use oihana\api\medias\enums\MediaShareRefusal ;
use oihana\api\medias\enums\MediaShareRole ;
use oihana\api\medias\enums\MediaShareStatus ;
use oihana\api\medias\exceptions\MediaShareRefusedException ;
use oihana\api\medias\interfaces\MediaDeferrer ;
use oihana\api\medias\MediaAccess ;
use oihana\api\medias\MediaClosedNotifier ;
use oihana\api\medias\MediaShareNotifier ;
use oihana\api\medias\MediaShareRights ;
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
 * - {@see delete()} removes it — `DELETE /medias/shares/{id}` ;
 * - {@see notify()} sends its mail again — `POST /medias/shares/{id}/notify`.
 *
 * A share to a user may tell him by mail ({@see MediaShareNotifier}, the option {@see self::NOTIFIER}) : `notify`
 * and `message` in the body of a `POST`. The share is kept whether the mail leaves or not ; it is served with
 * `notified`, the date the last mail left, `null` when none did, and `mailStatus`, what became of the last mail asked
 * ({@see MediaShareMailStatus}).
 *
 * The mail of a new share leaves after the response with the option {@see self::AFTER_RESPONSE}, when PHP can hand the
 * response over ({@see MediaDeferrer}) : the share is then answered with `mailStatus` at `pending`. Else the response
 * waits for the mail. A mail sent again always leaves before the response, which says whether it did.
 *
 * In every answer that gives a share, the user it is made to has his photo, under `image`, with
 * {@see MediaRelation::PORTRAITS}, and the role has its icon with {@see MediaRelation::HELD} ({@see MediaRecipientTrait}).
 *
 * Who may share an object, and up to which role :
 *
 * | Caller                                                          | Objects                        | Up to    |
 * |:----------------------------------------------------------------|:-------------------------------|:---------|
 * | holds the capability {@see mediaManageCapability()} of the catalogue | every folder and media of it | `manage` |
 * | receives a share `manage` that covers it                        | the folder or the media shared, and all it holds | `manage` |
 * | receives a share `contribute` with `canShare` that covers it    | the same                       | `contribute` |
 * | the owner of a media (`owner`)                                  | that media                     | `view`   |
 * | administers the closed folders ({@see MediaCapability::CLOSED_ADMIN}) | a closed folder, which he does not read | `manage` |
 *
 * Nobody gives through a share more than it gives him : `allFiles` with a share that holds it, and an end no later than
 * its own. The shares made so stay when that share ends or is removed.
 *
 * An object that does not exist, or that the caller cannot read, answers `404` ; one he may not share, `403`. A share the
 * caller could not have given — a role above his own — is neither changed nor removed by him : `403` ; nor is, through a
 * share, one that another made.
 *
 * Who administers the closed folders names, changes and removes the users of one, never himself : `403`, `reason` =
 * `self` ({@see MediaShareRefusal::SELF}). Those who manage the folder are told by mail ({@see self::CLOSED_NOTIFIER}).
 *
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
     *                                       {@see self::SHARES} and {@see self::TYPE} ; {@see self::NOTIFIER} to tell a
     *                                       recipient by mail, {@see self::AFTER_RESPONSE} to do it after the response ;
     *                                       {@see MediaRelation::PORTRAITS} and {@see MediaRelation::HELD} for the photo of
     *                                       the users shared with, and the icon of the roles.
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
        $this->initializeMediaRecipients( $container , $init ) ;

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

        $afterResponse = resolveDependency( $init[ self::AFTER_RESPONSE ] ?? null , $container ) ;
        $closed        = resolveDependency( $init[ self::CLOSED_NOTIFIER ] ?? null , $container ) ;
        $notifier      = resolveDependency( $init[ self::NOTIFIER ] ?? null , $container ) ;

        $this->afterResponse  = $afterResponse instanceof MediaDeferrer ? $afterResponse : null ;
        $this->closedNotifier = $closed instanceof MediaClosedNotifier ? $closed : null ;
        $this->notifier       = $notifier instanceof MediaShareNotifier ? $notifier : null ;
        $this->readShares     = $shares ;
        $this->shares         = $shares ;
        $this->type           = is_string( $type ) ? $type : null ;
    }

    use CatalogueRuleTrait ,
        MediaAccountTrait ,
        MediaRecipientTrait ,
        MediaShareJournalTrait ;

    /**
     * The option of the tasks left for after the response : an {@see MediaDeferrer} instance, or its service in the
     * container. Without it, the response of a new share waits for its mail.
     */
    public const string AFTER_RESPONSE = 'afterResponse' ;

    /**
     * The option of the register of the catalogues : a {@see Catalogues} instance, or its service in the container.
     */
    public const string CATALOGUES = 'catalogues' ;

    /**
     * The option of the mails to those who manage a closed folder, when who does not read it changes who enters it : a
     * {@see MediaClosedNotifier} instance, or its service in the container. Without it, nobody is told.
     */
    public const string CLOSED_NOTIFIER = 'closedNotifier' ;

    /**
     * The properties of a body that shares an object.
     */
    public const array CREATE_FIELDS =
    [
        MediaShareField::MESSAGE        ,
        MediaShareField::NOTIFY         ,
        MediaShareField::RECIPIENT      ,
        MediaShareField::RECIPIENT_TYPE ,
        ...MediaShares::RIGHTS ,
    ] ;

    /**
     * The option of the notifier : a {@see MediaShareNotifier} instance, or its service in the container. Without it,
     * no mail leaves : `notified` stays `null`, and a mail sent again answers `502`.
     */
    public const string NOTIFIER = 'notifier' ;

    /**
     * The method that sends the mail of a share again ({@see notify()}), for a route.
     */
    public const string NOTIFY = 'notify' ;

    /**
     * The properties of a body that sends the mail of a share again.
     */
    public const array NOTIFY_FIELDS =
    [
        MediaShareField::MESSAGE ,
    ] ;

    /**
     * The status of each refusal of the shares.
     *
     * @var array<string, int>
     */
    public const array REFUSAL_STATUS =
    [
        MediaShareRefusal::ALREADY_SHARED => HttpStatusCode::CONFLICT ,
        MediaShareRefusal::CLOSED         => HttpStatusCode::CONFLICT ,
        MediaShareRefusal::EXPIRED        => HttpStatusCode::CONFLICT ,
        MediaShareRefusal::EXPIRES        => HttpStatusCode::UNPROCESSABLE_ENTITY ,
        MediaShareRefusal::LAST_MANAGER   => HttpStatusCode::CONFLICT ,
        MediaShareRefusal::MESSAGE        => HttpStatusCode::UNPROCESSABLE_ENTITY ,
        MediaShareRefusal::NOTIFY         => HttpStatusCode::UNPROCESSABLE_ENTITY ,
        MediaShareRefusal::RECIPIENT      => HttpStatusCode::UNPROCESSABLE_ENTITY ,
        MediaShareRefusal::RIGHTS         => HttpStatusCode::UNPROCESSABLE_ENTITY ,
        MediaShareRefusal::SELF           => HttpStatusCode::FORBIDDEN ,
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
     * The tasks left for after the response ; null leaves none.
     */
    protected ?MediaDeferrer $afterResponse = null ;

    /**
     * The mails to those who manage a closed folder ; null sends none.
     */
    protected ?MediaClosedNotifier $closedNotifier = null ;

    /**
     * The notifier ; null sends no mail.
     */
    protected ?MediaShareNotifier $notifier = null ;

    /**
     * The shares.
     */
    protected MediaShares $shares ;

    /**
     * The type of the object the routes name ; null for the routes of a share.
     */
    protected ?string $type = null ;

    /**
     * Removes a share : `DELETE /medias/shares/{id}`. The last one that manages a closed folder stays : `409`, `reason` =
     * `lastManager` ({@see MediaShares::assertManaged()}).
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
        $share = $this->governed( $request , $args , $denial , outside : $outside ) ;

        if ( $share === null )
        {
            return $this->fail( $request , $response , $denial ?? HttpStatusCode::NOT_FOUND ) ;
        }

        $managers = $this->managersOf( $share , $outside ) ;

        try
        {
            $this->shares->assertManaged( $share ) ;
        }
        catch ( MediaShareRefusedException $refusal )
        {
            return $this->refused( $request , $response , $refusal ) ;
        }

        $this->shares->remove( [ $this->keyOf( $args ) ] ) ;
        $this->tellManagers( $request , MediaClosedChange::REMOVED , $share , $managers ) ;

        return $response?->withStatus( HttpStatusCode::NO_CONTENT ) ?? true ;
    }

    /**
     * Reads the shares of an object : `GET /medias/folders/{id}/shares`, `GET /medias/{id}/shares` — the oldest first,
     * the ended ones too ({@see presented()}).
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

        return $this->success( $request , $response , $this->presented( $request , $this->shares->of( $type , $key ) ) ) ;
    }

    /**
     * Sends the mail of a share again : `POST /medias/shares/{id}/notify`, a JSON body that may be empty.
     *
     * ```json
     * { "message" : "The photos of the site" }
     * ```
     *
     * Whoever may change the share may send its mail again. A share to a role answers `422` (`reason` : `notify`) ; an
     * ended share, `409` (`expired`), as one a closed folder pauses (`closed`) ; a mail that does not leave, `502` — the share keeps its `notified`, and its
     * `mailStatus` is `failed`. The answer is the share, with its new `notified`.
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
    public function notify( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $body    = $request?->getParsedBody() ;
        $body    = is_array( $body ) ? $body : [] ;
        $unknown = array_diff( array_map( strval( ... ) , array_keys( $body ) ) , self::NOTIFY_FIELDS ) ;

        if ( $unknown !== [] )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , sprintf( 'The body holds properties a mail does not take : %s.' , implode( ', ' , $unknown ) ) ) ;
        }

        $message = $body[ MediaShareField::MESSAGE ] ?? null ;

        if ( $message !== null && !self::isMessage( $message ) )
        {
            return $this->unannounced( $request , $response , MediaShareRefusal::MESSAGE ) ;
        }

        $share = $this->governed( $request , $args , $denial ) ;

        if ( $share === null )
        {
            return $this->fail( $request , $response , $denial ?? HttpStatusCode::NOT_FOUND ) ;
        }

        if ( ( $this->shares->recipientOf( $share )[ 0 ] ?? null ) !== MediaShareRecipient::USER )
        {
            return $this->unannounced( $request , $response , MediaShareRefusal::NOTIFY ) ;
        }

        if ( $this->shares->statusOf( $share ) === MediaShareStatus::EXPIRED )
        {
            return $this->unannounced( $request , $response , MediaShareRefusal::EXPIRED ) ;
        }

        if ( $this->shares->isPaused( $share ) )
        {
            return $this->unannounced( $request , $response , MediaShareRefusal::CLOSED ) ;
        }

        if ( !$this->tell( $share , is_string( $message ) ? $message : null ) )
        {
            return $this->fail( $request , $response , HttpStatusCode::BAD_GATEWAY , 'The mail of the share did not leave.' , [ Output::REASON => MediaShareRefusal::MAIL ] ) ;
        }

        return $this->success( $request , $response , $this->presented( $request , [ $this->shares->get( $this->keyOf( $args ) ) ?? $share ] )[ 0 ] ?? null ) ;
    }

    /**
     * Changes the rights or the end of a share : `PATCH /medias/shares/{id}`, a JSON body.
     *
     * The body holds only `role`, `allFiles`, `canShare` and `expires` ; anything else answers `422`. An ended share is
     * prolonged by a new `expires`. The last share that manages a closed folder is neither lowered nor given an end :
     * `409`, `reason` = `lastManager`.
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

        $share = $this->governed( $request , $args , $denial , $access , $outside ) ;

        if ( $share === null )
        {
            return $this->fail( $request , $response , $denial ?? HttpStatusCode::NOT_FOUND ) ;
        }

        if ( $outside && $this->shares->recipientOf( $share ) === [ MediaShareRecipient::USER , $this->account( $request ) ] )
        {
            return $this->refusedSelf( $request , $response ) ;
        }

        $managers = $this->managersOf( $share , $outside ) ;

        try
        {
            $changed = $this->shares->update( $share , $body , $access?->ceiling() ?? MediaShareRole::VIEW , $access?->offers() ?? [] ) ;
        }
        catch ( MediaShareRefusedException $refusal )
        {
            return $this->refused( $request , $response , $refusal ) ;
        }

        $this->tellManagers( $request , MediaClosedChange::CHANGED , $changed , $managers ) ;

        return $this->success( $request , $response , $this->presented( $request , [ $changed ] )[ 0 ] ?? null ) ;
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
     * `notify` (a boolean, false by default) tells a user by mail, with `message`, the words of the sender
     * ({@see MediaShareNotifier::MESSAGE_MAX_LENGTH} characters at most) : with a role, `422` (`reason` : `notify`) ; a
     * message without `notify`, or too long, `422` (`message`). The share is made whether the mail leaves or not :
     * `mailStatus` says what became of it, `pending` while it waits for the response to be sent.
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
        $object = $this->sharable( $request , $type , $this->keyOf( $args ) , $denial , $access , $outside ) ;

        if ( $object === null )
        {
            return $this->fail( $request , $response , $denial ?? HttpStatusCode::NOT_FOUND ) ;
        }

        if ( $outside && $recipientType === MediaShareRecipient::USER && $recipient === $this->account( $request ) )
        {
            return $this->refusedSelf( $request , $response ) ;
        }

        $managers = $outside ? $this->shares->managers( [ $this->keyOf( $args ) ] )[ $this->keyOf( $args ) ] ?? [] : [] ;

        $notify  = $body[ MediaShareField::NOTIFY  ] ?? false ;
        $message = $body[ MediaShareField::MESSAGE ] ?? null ;

        if ( !is_bool( $notify ) || ( $notify && $recipientType !== MediaShareRecipient::USER ) )
        {
            return $this->unannounced( $request , $response , MediaShareRefusal::NOTIFY ) ;
        }

        if ( $message !== null && ( !$notify || !self::isMessage( $message ) ) )
        {
            return $this->unannounced( $request , $response , MediaShareRefusal::MESSAGE ) ;
        }

        unset( $body[ MediaShareField::RECIPIENT_TYPE ] , $body[ MediaShareField::RECIPIENT ] , $body[ MediaShareField::NOTIFY ] , $body[ MediaShareField::MESSAGE ] ) ;

        try
        {
            $share = $this->shares->create( $type , $object , $recipientType , $recipient , $body , $this->account( $request ) , $access?->ceiling() ?? MediaShareRole::VIEW , $access?->offers() ?? [] ) ;
        }
        catch ( MediaShareRefusedException $refusal )
        {
            return $this->refused( $request , $response , $refusal ) ;
        }

        $this->tellManagers( $request , MediaClosedChange::ADDED , $share , $managers ) ;

        if ( $notify )
        {
            $share = $this->announce( $share , is_string( $message ) ? $message : null ) ;
        }

        return $this->success
        (
            $request ,
            $response ,
            $this->presented( $request , [ $share ] )[ 0 ] ?? null ,
            [ Output::STATUS => HttpStatusCode::CREATED ]
        ) ;
    }

    /**
     * Tells the recipient of a new share by mail : after the response when it can wait, else at once.
     *
     * @param object      $share   The share.
     * @param string|null $message The words of the sender.
     *
     * @return object The share, read again.
     */
    private function announce( object $share , ?string $message ) :object
    {
        $key = $share->{ Schema::_KEY } ?? null ;

        if ( !is_string( $key ) )
        {
            return $share ;
        }

        if ( $this->notifier !== null && $this->afterResponse?->isAvailable() === true )
        {
            $pending = $this->shares->markMail( $key , MediaShareMailStatus::PENDING ) ?? $share ;

            $this->afterResponse->defer( fn() :bool => $this->tell( $pending , $message ) ) ;

            return $pending ;
        }

        $this->tell( $share , $message ) ;

        return $this->shares->get( $key ) ?? $share ;
    }

    /**
     * Returns the share a route names, when it is the caller's to change : he may share its object, and could have given
     * it. Who manages the catalogue changes any share ; the owner of a media, those that let it be seen ; any other,
     * who shares through a share, only those he made — but in a closed folder, who manages it changes them all.
     *
     * @param Request|null        $request The request.
     * @param array<string,mixed> $args    The arguments of the route : `id`, the key of the share.
     * @param int|null            $denial  Set to `403` when the share exists but is not the caller's to change.
     * @param MediaAccess|null    $access  Set to what the caller may do with the object of the share.
     * @param bool|null           $outside Set to whether he administers its closed folder without reading it.
     *
     * @param-out bool $outside
     *
     * @return object|null The share ; null when it is not found, or not governed.
     *
     * @throws BindException
     * @throws CasbinException
     */
    private function governed( ?Request $request , array $args , ?int &$denial = null , ?MediaAccess &$access = null , ?bool &$outside = null ) :?object
    {
        $denial  = null ;
        $outside = false ;

        $share  = $this->shares->get( $this->keyOf( $args ) ) ;
        $object = $share === null ? null : $this->shares->objectOf( $share ) ;

        if ( $share === null || $object === null || $this->sharable( $request , $object[ 0 ] , $object[ 1 ] , $denial , $access , $outside ) === null )
        {
            return null ;
        }

        $role   = $share->{ MediaShareField::ROLE } ?? null ;
        $rank   = MediaShareRole::RANKS[ is_string( $role ) ? $role : MediaShareRole::MANAGE ] ?? 0 ;
        $author = MediaShareRights::keyOf( $share->{ Schema::AUTHOR } ?? null ) ;

        $his = $access?->manages === true
            || ( $access?->closed === true && $access->transfers() )
            || ( $access?->possesses() === true && $role === MediaShareRole::VIEW )
            || ( $author !== '' && $author === $this->callerOf( $request )[ 0 ] ) ;

        if ( !$his || $rank > ( MediaShareRole::RANKS[ $access?->ceiling() ?? ( $access?->closed === true ? MediaShareRole::MANAGE : MediaShareRole::VIEW ) ] ?? 0 ) )
        {
            $denial = HttpStatusCode::FORBIDDEN ;
            return null ;
        }

        return $share ;
    }

    /**
     * Whether the words of a sender may go with a mail : a text, {@see MediaShareNotifier::MESSAGE_MAX_LENGTH}
     * characters at most.
     *
     * @param mixed $message The words.
     *
     * @return bool
     */
    private static function isMessage( mixed $message ) :bool
    {
        return is_string( $message ) && mb_strlen( $message ) <= MediaShareNotifier::MESSAGE_MAX_LENGTH ;
    }

    /**
     * Returns the shares of those who manage the closed folder of a share, before who does not read it changes it.
     *
     * @param object    $share   The share.
     * @param bool|null $outside Whether the caller administers the folder without reading it ; else nobody is told.
     *
     * @return list<object>
     *
     * @throws BindException
     */
    private function managersOf( object $share , ?bool $outside ) :array
    {
        $folder = $outside === true ? ( $this->shares->objectOf( $share )[ 1 ] ?? null ) : null ;

        return $folder === null ? [] : ( $this->shares->managers( [ $folder ] )[ $folder ] ?? [] ) ;
    }

    /**
     * Returns the shares as they are served ({@see MediaShares::present()}), each with `can` : `events` says whether the
     * caller reads its journal ({@see MediaShareCan::EVENTS}). The objects, and what the caller may on each, are read
     * once for all.
     *
     * @param Request|null $request The request.
     * @param list<object> $shares  The shares.
     *
     * @return array<array-key, mixed>
     *
     * @throws BindException
     * @throws CasbinException
     */
    private function presented( ?Request $request , array $shares ) :array
    {
        $objects = [] ;
        $owners  = [] ;
        $readers = [] ;
        $served  = $this->shares->present( $shares ) ;

        foreach ( $shares as $index => $share )
        {
            $served[ $index ][ MediaProp::CAN ] = [ MediaShareCan::EVENTS => $this->readsJournalOf( $request , $share , $objects , $owners , $readers ) ] ;
        }

        $this->showMediaRecipients( $request , $served , MediaShareField::RECIPIENT ) ;

        return $served ;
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
     * Answers who administers the closed folders, and would open one to himself.
     *
     * @param Request|null  $request  The request.
     * @param Response|null $response The response.
     *
     * @return mixed
     */
    private function refusedSelf( ?Request $request , ?Response $response ) :mixed
    {
        return $this->fail
        (
            $request ,
            $response ,
            self::REFUSAL_STATUS[ MediaShareRefusal::SELF ] ,
            'Who administers the closed folders opens none to himself : name another user.' ,
            [ Output::REASON => MediaShareRefusal::SELF ]
        ) ;
    }

    /**
     * Returns an object the caller reads and may share, and what he may do with it — the highest role he gives
     * ({@see MediaAccess::ceiling()}), and what bounds it ({@see MediaAccess::offers()}). Who manages a closed folder
     * sees and removes the shares it pauses on what it holds ; a new one is refused ({@see MediaShareRefusal::CLOSED}).
     * Who administers the closed folders shares one without reading it — the folder, never what it holds.
     *
     * @param Request|null     $request The request.
     * @param string           $type    The type of the object, one of {@see MediaShareObject}.
     * @param string           $key     Its key.
     * @param int|null         $denial  Set to `403` when he reads the object but may not share it.
     * @param MediaAccess|null $access  Set to what he may do with it.
     * @param bool|null        $outside Set to whether he does it as who administers the closed folders, from outside.
     *
     * @param-out bool $outside
     *
     * @return object|null The object ; null when it is not found — or not read by the caller —, or not his to share.
     *
     * @throws BindException
     * @throws CasbinException When the capability cannot be checked.
     */
    private function sharable( ?Request $request , string $type , string $key , ?int &$denial = null , ?MediaAccess &$access = null , ?bool &$outside = null ) :?object
    {
        $access  = null ;
        $denial  = null ;
        $outside = false ;

        $object = $key === '' ? null : $this->shares->object( $type , $key ) ;

        if ( $object === null )
        {
            return null ;
        }

        if ( $this->reads( $request , $object , $type ) )
        {
            $access = $this->accessOf( $request , $object , $type ) ;

            if ( $access->ceiling() !== null || ( $access->closed && $access->transfers() ) )
            {
                return $object ;
            }

            $denial = HttpStatusCode::FORBIDDEN ;
        }

        if ( $type === MediaShareObject::FOLDER && MediaShareRights::keyOf( $object->{ MediaProp::CLOSED_IN } ?? null ) === $key && $this->administersClosed( $request ) )
        {
            $access  = MediaAccess::of( $type , (object) [] , true ) ;
            $denial  = null ;
            $outside = true ;

            return $object ;
        }

        return null ;
    }

    /**
     * Sends the mail of a share. Without a notifier no mail leaves, and the share says so.
     *
     * @param object      $share   The share.
     * @param string|null $message The words of the sender.
     *
     * @return bool Whether the mail left.
     */
    private function tell( object $share , ?string $message ) :bool
    {
        if ( $this->notifier !== null )
        {
            return $this->notifier->notify( $share , $message ) ;
        }

        $key = $share->{ Schema::_KEY } ?? null ;

        if ( is_string( $key ) )
        {
            $this->shares->markMail( $key , MediaShareMailStatus::FAILED ) ;
        }

        return false ;
    }

    /**
     * Tells those who managed a closed folder what who does not read it did to a share of it.
     *
     * @param Request|null $request  The request.
     * @param string       $change   One of {@see MediaClosedChange}.
     * @param object       $share    The share, as it is now — or was, once removed.
     * @param list<object> $managers Their shares ({@see managersOf()}) ; none tells nobody.
     *
     * @return void
     */
    private function tellManagers( ?Request $request , string $change , object $share , array $managers ) :void
    {
        $actor = $managers === [] ? null : $this->account( $request ) ;

        if ( $actor === null || $this->closedNotifier === null )
        {
            return ;
        }

        $object = $this->shares->objectOf( $share ) ;
        $folder = $object === null ? null : ( $this->shares->object( ...$object )->{ Schema::NAME } ?? null ) ;
        $role   = $share->{ MediaShareField::ROLE } ?? null ;

        $this->closedNotifier->notify
        (
            $change ,
            is_string( $folder ) ? $folder : '' ,
            $managers ,
            $actor ,
            $this->shares->recipientOf( $share )[ 1 ] ?? null ,
            is_string( $role ) ? $role : null ,
            allFiles : ( $share->{ MediaShareField::ALL_FILES } ?? false ) === true ,
            canShare : ( $share->{ MediaShareField::CAN_SHARE } ?? false ) === true
        ) ;
    }

    /**
     * Answers a mail refused : a share to a role, an ended or a paused share, words that cannot go.
     *
     * @param Request|null  $request  The request.
     * @param Response|null $response The response.
     * @param string        $reason   One of {@see MediaShareRefusal} : `notify`, `message`, `expired` or `closed`.
     *
     * @return mixed
     */
    private function unannounced( ?Request $request , ?Response $response , string $reason ) :mixed
    {
        $message = match ( $reason )
        {
            MediaShareRefusal::CLOSED  => 'The object of the share lies in a closed folder : no mail announces it.' ,
            MediaShareRefusal::EXPIRED => 'The share has ended : no mail announces it.' ,
            MediaShareRefusal::MESSAGE => sprintf( 'The message goes with notify, as a text of %d characters at most.' , MediaShareNotifier::MESSAGE_MAX_LENGTH ) ,
            default                    => 'A mail goes to a user only : notify is true or false.' ,
        } ;

        return $this->fail
        (
            $request ,
            $response ,
            self::REFUSAL_STATUS[ $reason ] ?? HttpStatusCode::UNPROCESSABLE_ENTITY ,
            $message ,
            [ Output::REASON => $reason ]
        ) ;
    }
}
