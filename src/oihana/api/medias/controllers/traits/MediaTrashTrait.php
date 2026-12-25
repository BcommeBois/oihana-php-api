<?php

namespace oihana\api\medias\controllers\traits ;

use DateInvalidTimeZoneException ;
use DateMalformedStringException ;
use LogicException ;

use Casbin\Exceptions\CasbinException ;

use DI\Container ;

use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\MediaAccess ;
use oihana\api\medias\MediaPurger ;
use oihana\arango\enums\Arango ;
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

use function oihana\api\medias\helpers\mediaPurgeDate ;
use function oihana\api\medias\helpers\mediaTrashCondition ;
use function oihana\core\container\resolveDependency ;
use function oihana\core\date\now ;

/**
 * The trash of the media library : {@see delete()} puts a media in it, {@see trash()} lists it, {@see restore()} takes a
 * media out of it and {@see purge()} removes it for good ({@see MediaPurger}).
 *
 * The class that uses it uses {@see CatalogueRuleTrait}, {@see MediaFileTrait} and {@see MediaUsagesTrait}, and calls
 * {@see initializeTrash()} from its constructor.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\controllers\traits
 */
trait MediaTrashTrait
{
    /**
     * The method that removes a media of the trash for good, {@see purge()} : the method of its route.
     */
    public const string PURGE = 'purge' ;

    /**
     * The option of the way out : a {@see MediaPurger} instance, or its service in the container.
     */
    public const string PURGER = 'purger' ;

    /**
     * The method that takes a media out of the trash, {@see restore()} : the method of its route.
     */
    public const string RESTORE = 'restore' ;

    /**
     * The method that lists the trash, {@see trash()} : the method of its route.
     */
    public const string TRASH = 'trash' ;

    /**
     * The way out, needed by {@see purge()}.
     */
    protected ?MediaPurger $purger = null ;

    /**
     * Puts a media in the trash : `DELETE /medias/{id}`.
     *
     * The record keeps everything, plus the date it went to the trash (`trashed`), who put it there (`trashedBy`) and
     * the day it will be purged (`purgeDate`), written once with the days its catalogue keeps it now : a later change
     * of the catalogue never moves it ; its file stays where it is. From then on, it is out of every reading but the
     * trash. A media that does not exist, that is already in the trash, or that the caller cannot read answers `404` ;
     * one he may not take from its place ({@see MediaAccess::leaves()}), `403`.
     *
     * A media the resources use answers `409`, `reason` = `used`, and `count`, how many times : `?force=true` confirms it. One
     * a property needs answers `409`, `reason` = `requiredProperty`, confirmed or not ({@see MediaUsagesTrait::useRefusal()}).
     * The links stay : a media restored is shown again.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     The arguments of the route : `id`, the key of the media.
     * @param array<string,mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed `204`, or the record without a response.
     *
     * @throws BindException                If the bind variable of the rule is already bound to another value.
     * @throws CasbinException              When the capability cannot be checked.
     * @throws DateInvalidTimeZoneException
     * @throws DateMalformedStringException
     */
    public function delete( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $media = $this->managed( $request , $args , false , $denial , static fn( MediaAccess $access ) :bool => $access->leaves() ) ;

        if ( $media === null )
        {
            return $this->fail( $request , $response , $denial ?? HttpStatusCode::NOT_FOUND ) ;
        }

        $refusal = $this->useRefusal( $request , $this->keyOf( $args ) ) ;

        if ( $refusal !== null )
        {
            return $this->fail( $request , $response , self::REJECTION_STATUS[ $refusal->reason ] , $refusal->getMessage() , [ Output::REASON => $refusal->reason , ...$refusal->details ] ) ;
        }

        $now       = now() ;
        $catalogue = $media->{ MediaProp::CATALOGUE } ?? null ;
        $rules     = is_string( $catalogue ) ? $this->catalogues->get( $catalogue ) : null ;

        $trashed = $this->model->update
        ([
            Arango::DOC   =>
            [
                MediaProp::TRASHED    => $now ,
                MediaProp::TRASHED_BY => $this->account( $request ) ,
                MediaProp::PURGE_DATE => $rules === null ? null : mediaPurgeDate( $now , $rules->trashDays ) ,
            ] ,
            Arango::VALUE => $this->keyOf( $args ) ,
        ]) ;

        return $response?->withStatus( HttpStatusCode::NO_CONTENT ) ?? $trashed ;
    }

    /**
     * Removes a media of the trash for good : `DELETE /medias/trash/{id}`.
     *
     * The record goes, then its file when no other record holds it ({@see MediaPurger}). A media that is not in the
     * trash, or that the caller cannot read, answers `404` ; one he may not erase ({@see MediaAccess::purges()}), `403`.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     The arguments of the route : `id`, the key of the media.
     * @param array<string,mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed `204`, or whether the file was erased without a response.
     *
     * @throws BindException    If the bind variable of the rule is already bound to another value.
     * @throws CasbinException  When the capability cannot be checked.
     * @throws LogicException   When the controller has no way out.
     * @throws StorageException When the file cannot be erased.
     */
    public function purge( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $purger = $this->purger ?? throw new LogicException( 'The media controller needs the way out to purge a media.' ) ;

        $media = $this->managed( $request , $args , true , $denial , static fn( MediaAccess $access ) :bool => $access->purges() ) ;

        if ( $media === null )
        {
            return $this->fail( $request , $response , $denial ?? HttpStatusCode::NOT_FOUND ) ;
        }

        $erased = $purger->purge( $media ) ;

        return $response?->withStatus( HttpStatusCode::NO_CONTENT ) ?? $erased ;
    }

    /**
     * Takes a media out of the trash : `POST /medias/trash/{id}`.
     *
     * `trashed` and `trashedBy` are cleared, and the record is answered. A media whose folder is gone goes back to the
     * root of its catalogue (`isPartOf` null, `ancestors` empty) — or, in a closed folder, to that folder : a media thrown
     * away there never comes back out of it. A media that is not in the trash, or that the caller cannot
     * read, answers `404` ; one he may not take from its place ({@see MediaAccess::leaves()}), `403`.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     The arguments of the route : `id`, the key of the media.
     * @param array<string,mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed The response, or the record without a response.
     *
     * @throws BindException   If the bind variable of the rule is already bound to another value.
     * @throws CasbinException When a capability cannot be checked.
     */
    public function restore( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $media = $this->managed( $request , $args , true , $denial , static fn( MediaAccess $access ) :bool => $access->leaves() ) ;

        if ( $media === null )
        {
            return $this->fail( $request , $response , $denial ?? HttpStatusCode::NOT_FOUND ) ;
        }

        $key       = $this->keyOf( $args ) ;
        $fields    = [ MediaProp::TRASHED => null , MediaProp::TRASHED_BY => null , MediaProp::PURGE_DATE => null ] ;
        $folder    = $media->{ Schema::IS_PART_OF } ?? null ;
        $catalogue = $media->{ MediaProp::CATALOGUE  } ?? null ;

        if ( is_string( $folder ) && $folder !== '' && $this->folders?->belongsTo( $folder , is_string( $catalogue ) ? $catalogue : '' ) !== true )
        {
            $closedIn = self::text( $media , MediaProp::CLOSED_IN ) ;
            $closedIn = $closedIn === Char::EMPTY ? null : $closedIn ;

            $fields[ Schema::IS_PART_OF   ] = $closedIn ;
            $fields[ MediaProp::ANCESTORS ] = $closedIn === null ? [] : ( $this->folders?->ancestorsOf( $closedIn ) ?? [ $closedIn ] ) ;
        }

        $this->model->update( [ Arango::DOC => $fields , Arango::VALUE => $key ] ) ;

        return $this->success( $request , $response , $this->readMedia( $request , $key ) ) ;
    }

    /**
     * Lists the trash : `GET /medias/trash`, the media thrown away of the catalogues the caller may read, with the
     * options of a list (`limit`, `offset`, `filter`, `sort`…). Each gets the day it will be purged, `purgeDate`
     * ({@see afterModelCall()}) : null for a media of a catalogue no longer declared.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     The arguments of the route.
     * @param array<string,mixed> $init     The options of a list.
     *
     * @return mixed The response, or the list without a response.
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function trash( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $conditions = $init[ Arango::CONDITIONS ] ?? [] ;
        $conditions = is_array( $conditions ) ? $conditions : [ $conditions ] ;

        return $this->list( $request , $response , $args , [ ...$init , Arango::CONDITIONS => [ ...$conditions , mediaTrashCondition( true ) ] ] ) ;
    }

    /**
     * Reads the way out from the options of the controller : {@see self::PURGER}.
     *
     * @param Container            $container The container.
     * @param array<string, mixed> $init      The options of the controller.
     *
     * @return static
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    protected function initializeTrash( Container $container , array $init ) :static
    {
        $purger = resolveDependency( $init[ self::PURGER ] ?? null , $container ) ;

        $this->purger = $purger instanceof MediaPurger ? $purger : null ;

        return $this ;
    }
}
