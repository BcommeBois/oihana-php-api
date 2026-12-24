<?php

namespace oihana\api\medias\controllers ;

use InvalidArgumentException ;
use ReflectionException ;
use Throwable ;

use Casbin\Exceptions\CasbinException ;

use DI\Container ;
use DI\DependencyException ;
use DI\NotFoundException ;

use oihana\api\medias\Catalogues ;
use oihana\api\medias\controllers\traits\CatalogueRuleTrait ;
use oihana\api\medias\controllers\traits\MediaAccountTrait ;
use oihana\api\medias\enums\MediaDepositCan ;
use oihana\api\medias\enums\MediaDepositField ;
use oihana\api\medias\enums\MediaDepositReason ;
use oihana\api\medias\enums\MediaDepositStatus ;
use oihana\api\medias\enums\MediaRejection ;
use oihana\api\medias\enums\MediaShareObject ;
use oihana\api\medias\enums\MediaShareRefusal ;
use oihana\api\medias\exceptions\MediaRejectedException ;
use oihana\api\medias\MediaAccess ;
use oihana\api\medias\MediaDepositExaminer ;
use oihana\api\medias\MediaDeposits ;
use oihana\api\medias\MediaShares ;
use oihana\arango\controllers\DocumentsController ;
use oihana\enums\Char ;
use oihana\enums\http\HttpStatusCode ;
use oihana\enums\Output ;
use oihana\exceptions\BindException ;
use oihana\files\exceptions\StorageException ;

use org\schema\constants\Schema ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;
use Psr\Http\Message\ResponseInterface as Response ;
use Psr\Http\Message\ServerRequestInterface as Request ;

use function oihana\core\container\resolveDependency ;

/**
 * The files sent for a folder by the share links and that are not in it, for those who manage the folder
 * ({@see MediaDeposits}) :
 *
 * - {@see list()} — `GET /medias/folders/{id}/deposits`, those that wait, those that are held and those refused ;
 * - {@see admit()} — `POST /medias/folders/{id}/deposits/{deposit}/admit`, lets in a file nothing could look into ;
 * - {@see delete()} — `DELETE /medias/folders/{id}/deposits/{deposit}`, removes one.
 *
 * Who manages a folder is who holds the capability `manage.<key>` of its catalogue, or a share that manages it — in a closed
 * folder, the share alone ({@see MediaAccess::transfers()}). A folder the caller does not read answers `404` ; one they do not
 * manage, `403`. A service (M2M) reads the list, and decides of no file : the journal names who does.
 *
 * Nothing here gives the content of a file : a refused one may hold a virus, and a held one was never examined.
 *
 * ```php
 * new MediaDepositsController
 * (
 *     $container ,
 *     [
 *         Arango::MODEL                       => 'medias:deposits' ,
 *         MediaDepositsController::CATALOGUES => Catalogues::class ,
 *         MediaDepositsController::DEPOSITS   => MediaDeposits::class ,
 *         MediaDepositsController::EXAMINER   => MediaDepositExaminer::class ,
 *         MediaDepositsController::SHARES     => MediaShares::class ,
 *         ControllerParam::CAPABILITIES       => [ Capability::OBJECT => '/medias' ] ,
 *     ]
 * ) ;
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\controllers
 */
class MediaDepositsController extends DocumentsController
{
    /**
     * Creates the controller.
     *
     * @param Container           $container The DI container.
     * @param array<string,mixed> $init      The options of a documents controller, {@see self::CATALOGUES} and
     *                                       {@see self::SHARES} ; {@see self::DEPOSITS} and {@see self::EXAMINER}, without
     *                                       which the library takes no file by a link : `503`.
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws InvalidArgumentException If the register of the catalogues or the shares are missing.
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function __construct( Container $container , array $init = [] )
    {
        parent::__construct( $container , $init ) ;

        $this->initializeAccounts( $container , $init ) ;
        $this->initializeCatalogues( $container , $init , self::CATALOGUES ) ;

        $deposits = resolveDependency( $init[ self::DEPOSITS ] ?? null , $container ) ;
        $examiner = resolveDependency( $init[ self::EXAMINER ] ?? null , $container ) ;
        $shares   = resolveDependency( $init[ self::SHARES   ] ?? null , $container ) ;

        if ( !$shares instanceof MediaShares )
        {
            throw new InvalidArgumentException( 'The controller of the files sent by the share links needs the shares, as an instance or a service of the container.' ) ;
        }

        $this->deposits   = $deposits instanceof MediaDeposits ? $deposits : null ;
        $this->examiner   = $examiner instanceof MediaDepositExaminer ? $examiner : null ;
        $this->readShares = $shares ;
        $this->shares     = $shares ;
    }

    use CatalogueRuleTrait ,
        MediaAccountTrait ;

    /**
     * The method that lets a file held into its folder ({@see admit()}), for a route.
     */
    public const string ADMIT = 'admit' ;

    /**
     * The option of the register of the catalogues : a {@see Catalogues} instance, or its service in the container.
     */
    public const string CATALOGUES = 'catalogues' ;

    /**
     * The argument of the routes that names a deposit.
     */
    public const string DEPOSIT = 'deposit' ;

    /**
     * The option of the waiting room : a {@see MediaDeposits} instance, or its service in the container.
     */
    public const string DEPOSITS = 'deposits' ;

    /**
     * The option of what examines the files : a {@see MediaDepositExaminer} instance, or its service in the container.
     */
    public const string EXAMINER = 'examiner' ;

    /**
     * The fields of a deposit served as they are.
     */
    public const array FIELDS =
    [
        Schema::_KEY ,
        Schema::NAME ,
        Schema::ENCODING_FORMAT ,
        Schema::CONTENT_SIZE ,
        Schema::CREATED ,
        MediaDepositField::DEPOSITED_BY ,
        MediaDepositField::LINK ,
        MediaDepositField::STATUS ,
        MediaDepositField::REASON ,
        MediaDepositField::THREAT ,
        MediaDepositField::EXAMINED ,
        MediaDepositField::PURGE_DATE ,
    ] ;

    /**
     * The option of the shares : a {@see MediaShares} instance, or its service in the container.
     */
    public const string SHARES = 'shares' ;

    /**
     * The waiting room ; null when the library takes no file by a link.
     */
    protected ?MediaDeposits $deposits = null ;

    /**
     * What examines the files, and lets them in.
     */
    protected ?MediaDepositExaminer $examiner = null ;

    /**
     * The shares, which read a folder.
     */
    protected MediaShares $shares ;

    /**
     * Lets a file held into its folder : `POST /medias/folders/{id}/deposits/{deposit}/admit`, without a body. The examiner could
     * not look into it — an archive with a password, for one — : the caller takes it as it is, and the journal names them.
     *
     * | Answer | When                                                                                             |
     * | :--    | :--                                                                                              |
     * | `403`  | The caller does not manage the folder, or is a service.                                          |
     * | `404`  | The folder has no such file.                                                                     |
     * | `409`  | The file is not held (`reason` : what holds it), or its catalogue does not take it any longer.   |
     * | `507`  | Its catalogue, or the disk, is full : the file is still held.                                     |
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     The arguments of the route : `id`, the key of the folder, and `deposit`.
     * @param array<string,mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed The deposit, with the key of its `media`, or the response.
     *
     * @throws BindException   If a bind variable is already bound to another value.
     * @throws CasbinException When a capability cannot be checked.
     * @throws Throwable       When the file cannot be stored : it is still held.
     */
    public function admit( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $deposit = $this->decided( $request , $response , $args , $user , $refusal ) ;

        if ( $deposit === null )
        {
            return $refusal ;
        }

        $current = $deposit ;

        if ( self::statusOf( $deposit ) === MediaDepositStatus::HELD )
        {
            try
            {
                $current = $this->examiner?->accept( $deposit , $user ) ?? $this->depositOf( $args ) ?? $deposit ;
            }
            catch ( MediaRejectedException $rejection )
            {
                return $this->fail
                (
                    $request ,
                    $response ,
                    in_array( $rejection->reason , [ MediaRejection::CATALOGUE_FULL , MediaRejection::STORAGE_FULL ] , true ) ? HttpStatusCode::INSUFFICIENT_STORAGE : HttpStatusCode::CONFLICT ,
                    $rejection->getMessage() ,
                    [ Output::REASON => $rejection->reason ]
                ) ;
            }

            if ( self::statusOf( $current ) === MediaDepositStatus::ADMITTED )
            {
                return $this->success( $request , $response , [ ...$this->served( $current ) , MediaDepositField::MEDIA => $current->{ MediaDepositField::MEDIA } ?? null ] ) ;
            }
        }

        return $this->fail
        (
            $request ,
            $response ,
            HttpStatusCode::CONFLICT ,
            'Only a file that is held is let in by someone.' ,
            [ Output::REASON => $current->{ MediaDepositField::REASON } ?? self::statusOf( $current ) ]
        ) ;
    }

    /**
     * Removes a file that is not in its folder : `DELETE /medias/folders/{id}/deposits/{deposit}`. What its link counts does not
     * change.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     The arguments of the route : `id`, the key of the folder, and `deposit`.
     * @param array<string,mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed `204`, or true without a response ; `409` while the file is examined, or once it is in its folder.
     *
     * @throws BindException    If a bind variable is already bound to another value.
     * @throws CasbinException  When a capability cannot be checked.
     * @throws StorageException When the file cannot be erased.
     */
    public function delete( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $deposit = $this->decided( $request , $response , $args , $user , $refusal ) ;

        if ( $deposit === null )
        {
            return $refusal ;
        }

        if ( self::statusOf( $deposit ) === MediaDepositStatus::ADMITTED )
        {
            return $this->fail( $request , $response , HttpStatusCode::CONFLICT , 'The file is in its folder : it is removed as any media.' , [ Output::REASON => MediaDepositStatus::ADMITTED ] ) ;
        }

        if ( $this->examiner?->reject( $deposit , $user ) !== true )
        {
            return $this->fail( $request , $response , HttpStatusCode::CONFLICT , 'The file is being examined : it is removed once this is over.' , [ Output::REASON => MediaDepositReason::EXAMINING ] ) ;
        }

        return $response?->withStatus( HttpStatusCode::NO_CONTENT ) ?? true ;
    }

    /**
     * Reads the files sent for a folder that are not in it : `GET /medias/folders/{id}/deposits`, the oldest first. All of them : a
     * page is not asked. What is sent for the folders it holds is read on each.
     *
     * ```json
     * {
     *     "_key"           : "5f2a…" ,
     *     "name"           : "plans.zip" ,
     *     "encodingFormat" : "application/zip" ,
     *     "contentSize"    : 482133 ,
     *     "created"        : "2030-01-15T09:30:00Z" ,
     *     "depositedBy"    : "jane.doe@example.org" ,
     *     "link"           : "9001" ,
     *     "status"         : "held" ,
     *     "reason"         : "unexamined" ,
     *     "threat"         : "Heuristics.Encrypted.Zip" ,
     *     "examined"       : "2030-01-15T09:30:02Z" ,
     *     "purgeDate"      : "2030-02-14T09:30:00Z" ,
     *     "can"            : { "admit" : true , "delete" : true }
     * }
     * ```
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     The arguments of the route : `id`, the key of the folder.
     * @param array<string,mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed The response, or the deposits without a response.
     *
     * @throws BindException   If a bind variable is already bound to another value.
     * @throws CasbinException When a capability cannot be checked.
     */
    public function list( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $folder = $this->managed( $request , $response , $args , $refusal ) ;

        if ( $folder === null )
        {
            return $refusal ;
        }

        $decides = $this->account( $request ) !== null ;

        return $this->success( $request , $response , array_map( fn( object $deposit ) :array => $this->served( $deposit , $decides ) , $this->deposits?->ofFolder( $folder ) ?? [] ) ) ;
    }

    /**
     * Returns the deposit a user decides of.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     The arguments of the route : `id` and `deposit`.
     * @param string|null         $user     Set to the `_key` of the user ; empty when none decides.
     * @param mixed               $refusal  Set to the answer when nothing is decided.
     *
     * @return object|null
     *
     * @throws CasbinException When a capability cannot be checked.
     *
     * @param-out string $user
     */
    private function decided( ?Request $request , ?Response $response , array $args , ?string &$user = null , mixed &$refusal = null ) :?object
    {
        $user   = $this->account( $request ) ?? Char::EMPTY ;
        $folder = $this->managed( $request , $response , $args , $refusal ) ;

        if ( $folder === null )
        {
            return null ;
        }

        if ( $user === Char::EMPTY )
        {
            $refusal = $this->fail( $request , $response , HttpStatusCode::FORBIDDEN , 'A user decides of a file, never a service.' ) ;
            return null ;
        }

        $deposit = $this->depositOf( $args ) ;

        if ( $deposit === null || ( $deposit->{ Schema::IS_PART_OF } ?? null ) !== $folder )
        {
            $refusal = $this->fail( $request , $response , HttpStatusCode::NOT_FOUND ) ;
            return null ;
        }

        return $deposit ;
    }

    /**
     * Reads the deposit a route names.
     *
     * @param array<string,mixed> $args The arguments of the route : `deposit`.
     *
     * @return object|null
     */
    private function depositOf( array $args ) :?object
    {
        $key = $args[ self::DEPOSIT ] ?? null ;

        return is_string( $key ) ? $this->deposits?->get( $key ) : null ;
    }

    /**
     * Returns the key of the folder of a route, when the caller manages it.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     The arguments of the route : `id`.
     * @param mixed               $refusal  Set to the answer when they do not.
     *
     * @return string|null
     *
     * @throws CasbinException When a capability cannot be checked.
     */
    private function managed( ?Request $request , ?Response $response , array $args , mixed &$refusal = null ) :?string
    {
        $key    = $this->keyOf( $args ) ;
        $folder = $key === Char::EMPTY ? null : $this->shares->object( MediaShareObject::FOLDER , $key ) ;

        if ( $folder === null || !$this->reads( $request , $folder , MediaShareObject::FOLDER ) )
        {
            $refusal = $this->fail( $request , $response , HttpStatusCode::NOT_FOUND ) ;
            return null ;
        }

        if ( !$this->accessOf( $request , $folder , MediaShareObject::FOLDER )->transfers() )
        {
            $refusal = $this->fail( $request , $response , HttpStatusCode::FORBIDDEN ) ;
            return null ;
        }

        if ( $this->deposits === null || $this->examiner === null )
        {
            $refusal = $this->fail( $request , $response , HttpStatusCode::SERVICE_UNAVAILABLE , 'No file is taken by a share link.' , [ Output::REASON => MediaShareRefusal::UNAVAILABLE ] ) ;
            return null ;
        }

        return $key ;
    }

    /**
     * Serves a deposit, with what the caller may do with it, its `can` map ({@see MediaDepositCan}).
     *
     * @param object $deposit The deposit.
     * @param bool   $decides Whether the caller decides of a file : a service does not.
     *
     * @return array<string,mixed>
     */
    private function served( object $deposit , bool $decides = true ) :array
    {
        $served = [] ;
        $status = self::statusOf( $deposit ) ;

        foreach ( self::FIELDS as $field )
        {
            $served[ $field ] = $deposit->{ $field } ?? null ;
        }

        $served[ MediaDepositField::CAN ] =
        [
            MediaDepositCan::ADMIT  => $decides && $status === MediaDepositStatus::HELD ,
            MediaDepositCan::DELETE => $decides && $status !== MediaDepositStatus::ADMITTED && $this->deposits?->isExamined( $deposit ) === false ,
        ] ;

        return $served ;
    }

    /**
     * Returns the state of a deposit.
     *
     * @param object $deposit The deposit.
     *
     * @return string One of {@see MediaDepositStatus} ; empty when it holds none.
     */
    private static function statusOf( object $deposit ) :string
    {
        $status = $deposit->{ MediaDepositField::STATUS } ?? null ;

        return is_string( $status ) ? $status : Char::EMPTY ;
    }
}
