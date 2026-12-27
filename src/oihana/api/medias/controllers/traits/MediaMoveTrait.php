<?php

namespace oihana\api\medias\controllers\traits ;

use InvalidArgumentException ;
use LogicException ;

use Casbin\Exceptions\CasbinException ;

use DI\Container ;

use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaRefusal ;
use oihana\api\medias\exceptions\MediaRejectedException ;
use oihana\api\medias\MediaMover ;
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

use function oihana\api\medias\helpers\mediaManageCapability ;
use function oihana\api\medias\helpers\mediaUploadCapability ;
use function oihana\core\container\resolveDependency ;

/**
 * The move of a media to another catalogue : {@see move()}, `POST /medias/{id}/move` ({@see MediaMover}).
 *
 * The class that uses it uses {@see CatalogueRuleTrait}, and calls {@see initializeMove()} from its constructor.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\controllers\traits
 */
trait MediaMoveTrait
{
    /**
     * The method that moves a media to another catalogue, {@see move()} : the method of its route.
     */
    public const string MOVE = 'move' ;

    /**
     * The option of the move of a media to another catalogue : a {@see MediaMover} instance, or its service in the
     * container — needed by {@see move()}.
     */
    public const string MOVER = 'mover' ;

    /**
     * The move of a media to another catalogue, needed by {@see move()}.
     */
    protected ?MediaMover $mover = null ;

    /**
     * Moves a media to another catalogue : `POST /medias/{id}/move`, the body `{ "catalogue" : … , "isPartOf" : … }`.
     *
     * The same record, the same key, the same file — which stays on its storage. The media must be out of the trash
     * and of a catalogue the caller manages ({@see mediaManageCapability()}) — else `404`, or `403` without the
     * capability ; the caller must send into the target ({@see mediaUploadCapability()}) — and publish there, when the
     * target publishes its files as soon as they enter ({@see CatalogueRuleTrait::publishesInto()}) — else `403`. The target is
     * checked by {@see MediaMover} as a sending would check the file, and refuses with the status and the `reason` of
     * a sending ({@see self::REJECTION_STATUS}) : `sameCatalogue`, `typeNotAllowed`, `embedNotAllowed`, `tooLarge`, `tooManyPixels`,
     * `duplicate` (the record that holds the file in `media`), `catalogueFull`, `archivedCatalogue`, `unknownCatalogue`
     * — and `409 notAdmitted` when a property the media is linked to does not take the target, its links in `usages`.
     * A folder that is not one of the target : `422`, as for a sending. A media the resources use, that would lose its
     * publication or go to a closed folder : `409 used`, confirmed by `?force=true`, or `409 requiredProperty`.
     *
     * The record lies in the folder given, or at the root of the target ; it loses the data of the photo the target
     * drops, and its publication when the target is not public.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     The arguments of the route : `id`, the key of the media.
     * @param array<string,mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed The record moved, or the response.
     *
     * @throws BindException    If the bind variable of the rule is already bound to another value.
     * @throws CasbinException  When a capability cannot be checked.
     * @throws LogicException   When the controller has no move, or no temporary file can be made to read a SVG.
     * @throws StorageException When the storage of a SVG cannot be read.
     */
    public function move( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $mover = $this->mover ?? throw new LogicException( 'The media controller needs the move to move a media.' ) ;

        $body      = $request?->getParsedBody() ;
        $catalogue = is_array( $body ) ? ( $body[ MediaProp::CATALOGUE ] ?? null ) : null ;
        $folder    = is_array( $body ) ? ( $body[ Schema::IS_PART_OF ] ?? null ) : null ;

        if ( !is_string( $catalogue ) || $catalogue === Char::EMPTY || ( $folder !== null && !is_string( $folder ) ) )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , 'The move needs the key of the catalogue, and the key of a folder or nothing.' ) ;
        }

        $media = $this->managed( $request , $args , false , $denial ) ;

        if ( $media === null )
        {
            return $this->fail( $request , $response , $denial ?? HttpStatusCode::NOT_FOUND ) ;
        }

        if ( !$this->granted( $request , mediaUploadCapability( $catalogue ) ) )
        {
            return $this->fail( $request , $response , HttpStatusCode::FORBIDDEN , 'Sending into the target catalogue is not allowed.' , [ Output::REASON => MediaRefusal::UPLOAD ] ) ;
        }

        $folder = $folder === Char::EMPTY ? null : $folder ;
        $denial = $folder === null || $this->folders === null ? null : $this->folderDenial( $request , $this->folders , $folder , true ) ;

        if ( $denial !== null )
        {
            $foreign = $denial === HttpStatusCode::UNPROCESSABLE_ENTITY ;

            return $this->fail
            (
                $request ,
                $response ,
                $denial ,
                $foreign ? self::FOREIGN_FOLDER : 'Sending into the target folder is not allowed.' ,
                [ Output::REASON => $foreign ? MediaRefusal::FOREIGN_FOLDER : MediaRefusal::PLACE ]
            ) ;
        }

        if ( !$this->publishesInto( $request , $catalogue , $this->folders?->closedInOf( $folder ) !== null ) )
        {
            return $this->fail( $request , $response , HttpStatusCode::FORBIDDEN , sprintf( self::PUBLISHES_AT_ONCE , $catalogue ) , [ Output::REASON => MediaRefusal::PUBLISH ] ) ;
        }

        $key = $this->keyOf( $args ) ;

        try
        {
            $mover->move( $key , $catalogue , $folder , $this->account( $request ) , $this->confirms( $request ) ) ;
        }
        catch ( MediaRejectedException $rejection )
        {
            return $this->fail
            (
                $request ,
                $response ,
                self::REJECTION_STATUS[ $rejection->reason ] ?? HttpStatusCode::UNPROCESSABLE_ENTITY ,
                $rejection->getMessage() ,
                [ Output::REASON => $rejection->reason , ...$rejection->details ]
            ) ;
        }
        catch ( InvalidArgumentException $exception )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , $exception->getMessage() ) ;
        }

        return $this->success( $request , $response , $this->readMedia( $request , $key ) ) ;
    }

    /**
     * Reads the move from the options of the controller : {@see self::MOVER}.
     *
     * @param Container            $container The container.
     * @param array<string, mixed> $init      The options of the controller.
     *
     * @return static
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    protected function initializeMove( Container $container , array $init ) :static
    {
        $mover = resolveDependency( $init[ self::MOVER ] ?? null , $container ) ;

        $this->mover = $mover instanceof MediaMover ? $mover : null ;

        return $this ;
    }
}
