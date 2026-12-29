<?php

namespace oihana\api\controllers\legal ;

use InvalidArgumentException ;
use ReflectionException ;
use Throwable ;

use DI\Container ;
use DI\DependencyException ;
use DI\NotFoundException ;

use oihana\api\exceptions\LegalInvalidException ;
use oihana\api\legal\LegalInput ;
use oihana\arango\enums\Arango ;
use oihana\controllers\traits\prepare\PrepareSearch ;
use oihana\enums\http\HttpStatusCode ;
use oihana\enums\Output ;
use oihana\exceptions\http\Error400 ;
use oihana\medias\controllers\traits\MediaPropertyWriteTrait ;
use oihana\medias\enums\MediaFieldType ;
use oihana\medias\enums\MediaRelation ;
use oihana\medias\exceptions\MediaRejectedException ;

use org\schema\constants\Schema ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;
use Psr\Http\Message\ResponseInterface as Response ;
use Psr\Http\Message\ServerRequestInterface as Request ;

use xyz\oihana\schema\legal\LegalDocument ;

/**
 * The routes of the texts people read or accept.
 *
 * | Route | Method |
 * |---|---|
 * | `GET /legal`               | {@see self::list()}    |
 * | `POST /legal`              | {@see self::post()}    |
 * | `GET /legal/{id}`          | {@see self::get()}     |
 * | `PATCH /legal/{id}`        | {@see self::patch()}   |
 * | `DELETE /legal/{id}`       | {@see self::delete()}  |
 * | `POST /legal/{id}/retire`  | {@see self::retire()}  |
 * | `POST /legal/{id}/restore` | {@see self::restore()} |
 *
 * The list is searched with `?search=`, also in what the texts say : {@see \oihana\api\legal\LegalReader::documents()}.
 *
 * What a write answers is the text as those who write see it. {@see LegalController} tells the refusals.
 *
 * A text has an icon once the application gives the options of {@see MediaPropertyWriteTrait}. Its key is written with the other
 * fields, and `null` takes it out :
 *
 * ```http
 * PATCH /legal/personal-data
 *
 * { "color" : "#22C55E" , "icon" : "1048576" }
 * ```
 *
 * The media is checked first : when it is refused, nothing is written, not even the color. The answer tells the `reason`, and the
 * field under `property`. Without these options, `icon` is refused as any unknown field.
 *
 * @package oihana\api\controllers\legal
 * @author  Marc Alcaraz
 */
class LegalDocumentsController extends LegalController
{
    /**
     * Creates the controller.
     *
     * @param Container            $container The DI container.
     * @param array<string, mixed> $init      The options of {@see LegalController} ; with {@see MediaRelation::RESOURCE}, those of
     *                                        {@see MediaPropertyWriteTrait}, for the icon.
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws InvalidArgumentException When an option of {@see LegalController} is missing, or what writes the icon.
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function __construct( Container $container , array $init = [] )
    {
        parent::__construct( $container , $init ) ;

        if( isset( $init[ MediaRelation::RESOURCE ] ) )
        {
            $this->initializeMediaWrites( $container , $init ) ;
        }
    }

    use MediaPropertyWriteTrait ,
        PrepareSearch ;

    /**
     * Removes a text that was never published : `DELETE /legal/{id}`.
     *
     * @param Request|null         $request  The request.
     * @param Response|null        $response The response.
     * @param array<string, mixed> $args     The arguments of the route : `id`, the short name of the text.
     * @param array<string, mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed `204`.
     *
     * @throws Throwable When the base cannot be read or written.
     */
    public function delete( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        return $this->answer( $request , $response , function() use ( $request , $response , $args , $init ) :mixed
        {
            $this->register->remove( $this->nameOf( $args ) ) ;

            return $response?->withStatus( HttpStatusCode::NO_CONTENT ) ;
        }) ;
    }

    /**
     * Reads a text, with what its version in force says : `GET /legal/{id}`.
     *
     * @param Request|null         $request  The request.
     * @param Response|null        $response The response.
     * @param array<string, mixed> $args     The arguments of the route : `id`, the short name of the text.
     * @param array<string, mixed> $init     The values the route gives to `lang` and `manage` when the request does not.
     *
     * @return mixed The text.
     *
     * @throws Throwable When the base cannot be read or written.
     */
    public function get( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        return $this->answer( $request , $response , function() use ( $request , $response , $args , $init ) :mixed
        {
            $roles    = $this->readerOf( $request , $init ) ;
            $document = $this->reader->document( $this->nameOf( $args ) , $roles , $this->prepareLang( $request , $init ) ) ;

            $this->showMediaHeld( $request , $document ) ;

            return $this->success( $request , $response , $document ) ;
        }) ;
    }

    /**
     * Reads the texts, without what they say : `GET /legal`, or `GET /legal?search=retention`.
     *
     * @param Request|null         $request  The request.
     * @param Response|null        $response The response.
     * @param array<string, mixed> $args     Unused, kept for the signature of a route.
     * @param array<string, mixed> $init     The values the route gives to `lang` and `manage` when the request does not.
     *
     * @return mixed The texts, or `400` when the search holds more than {@see LegalInput::MAX_SEARCH} characters.
     *
     * @throws Throwable When the base cannot be read or written.
     */
    public function list( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        return $this->answer( $request , $response , function() use ( $request , $response , $args , $init ) :mixed
        {
            $params = [] ;
            $search = $this->prepareSearch( $request , $init , $params ) ;

            if( mb_strlen( $search ?? '' ) > LegalInput::MAX_SEARCH )
            {
                throw new Error400( sprintf( 'The search holds at most %d characters.' , LegalInput::MAX_SEARCH ) ) ;
            }

            $documents = $this->reader->documents
            (
                roles    : $this->readerOf( $request , $init ) ,
                language : $this->prepareLang( $request , $init ) ,
                search   : $search ,
            ) ;

            $this->showMediaHeld( $request , $documents ) ;

            return $this->success( $request , $response , $documents ,
            [
                Output::PARAMS => $params ,
                Output::TOTAL  => count( $documents ) ,
            ]) ;
        }) ;
    }

    /**
     * Changes a text, not what its versions say : `PATCH /legal/{id}`. What the body leaves out stays.
     *
     * @param Request|null         $request  The request.
     * @param Response|null        $response The response.
     * @param array<string, mixed> $args     The arguments of the route : `id`, the short name of the text.
     * @param array<string, mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed The text.
     *
     * @throws Throwable When the base cannot be read or written.
     */
    public function patch( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        return $this->answer( $request , $response , function() use ( $request , $response , $args , $init ) :mixed
        {
            $name   = $this->nameOf( $args ) ;
            $body   = $this->bodyOf( $request ) ;
            $icon   = $this->takeIcon( $body ) ;
            $fields = $this->input->change( $body ) ;

            $this->checkIcon( $request , $name , $icon ) ;

            $this->register->change( $name , $fields ) ;

            $this->linkIcon( $request , $name , $icon ) ;

            return $this->written( $request , $response , $name ) ;
        }) ;
    }

    /**
     * Creates a text, which has no version yet : `POST /legal`.
     *
     * @param Request|null         $request  The request.
     * @param Response|null        $response The response.
     * @param array<string, mixed> $args     Unused, kept for the signature of a route.
     * @param array<string, mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed The text, `201`.
     *
     * @throws Throwable When the base cannot be read or written.
     */
    public function post( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        return $this->answer( $request , $response , function() use ( $request , $response , $args , $init ) :mixed
        {
            $body   = $this->bodyOf( $request ) ;
            $icon   = $this->takeIcon( $body ) ;
            $fields = $this->input->creation( $body ) ;
            $name   = $fields[ Schema::NAME ] ;

            $this->checkIcon( $request , null , $icon ) ;

            $this->register->create( $name , $fields ) ;

            $this->linkIcon( $request , $name , $icon ) ;

            return $this->written( $request , $response , $name , HttpStatusCode::CREATED ) ;
        }) ;
    }

    /**
     * Puts a retired text back : `POST /legal/{id}/restore`.
     *
     * @param Request|null         $request  The request.
     * @param Response|null        $response The response.
     * @param array<string, mixed> $args     The arguments of the route : `id`, the short name of the text.
     * @param array<string, mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed The text.
     *
     * @throws Throwable When the base cannot be read or written.
     */
    public function restore( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        return $this->answer( $request , $response , function() use ( $request , $response , $args , $init ) :mixed
        {
            $name = $this->nameOf( $args ) ;

            $this->register->restore( $name ) ;

            return $this->written( $request , $response , $name ) ;
        }) ;
    }

    /**
     * Retires a text, which nobody reads any more but those who write : `POST /legal/{id}/retire`.
     *
     * @param Request|null         $request  The request.
     * @param Response|null        $response The response.
     * @param array<string, mixed> $args     The arguments of the route : `id`, the short name of the text.
     * @param array<string, mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed The text.
     *
     * @throws Throwable When the base cannot be read or written.
     */
    public function retire( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        return $this->answer( $request , $response , function() use ( $request , $response , $args , $init ) :mixed
        {
            $name = $this->nameOf( $args ) ;

            $this->register->retire( $name , $this->callerOf( $request ) ) ;

            return $this->written( $request , $response , $name ) ;
        }) ;
    }

    /**
     * Does what a route asks, and answers the refusals, that of an icon among them.
     *
     * @param Request|null     $request  The request.
     * @param Response|null    $response The response.
     * @param callable():mixed $work     What the route does.
     *
     * @return mixed
     *
     * @throws Throwable When the base cannot be read or written.
     */
    protected function answer( ?Request $request , ?Response $response , callable $work ) :mixed
    {
        try
        {
            return parent::answer( $request , $response , $work ) ;
        }
        catch( MediaRejectedException $rejection )
        {
            return $this->rejectMedia( $request , $response , LegalDocument::ICON , $rejection ) ;
        }
    }

    /**
     * Checks the icon a request names, before anything is written.
     *
     * @param Request|null         $request The request.
     * @param string|null          $name    The short name of the text ; `null` for one about to be created.
     * @param array<string, mixed> $icon    What {@see self::takeIcon()} gave.
     *
     * @return void
     *
     * @throws MediaRejectedException When the media would be refused.
     * @throws Throwable              When the base cannot be read.
     */
    private function checkIcon( ?Request $request , ?string $name , array $icon ) :void
    {
        [ $attacher , $resource ] = $icon === [] ? [ null , null ] : $this->mediaLinks() ;

        $attacher?->assertReplaceable
        (
            $resource ,
            $name ,
            LegalDocument::ICON ,
            $icon[ LegalDocument::ICON ][ Arango::VALUE ] ,
            catalogues : $this->mediaRelationCatalogues( $request )
        ) ;
    }

    /**
     * Links the icon a request names to its text, just written, or takes it out.
     *
     * @param Request|null         $request The request.
     * @param string               $name    The short name of the text.
     * @param array<string, mixed> $icon    What {@see self::takeIcon()} gave.
     *
     * @return void
     *
     * @throws MediaRejectedException When the media left since it was checked. The rest of the text is written.
     * @throws Throwable              When the base cannot be read or written.
     */
    private function linkIcon( ?Request $request , string $name , array $icon ) :void
    {
        $this->linkMedias( $request , [ Arango::RELATIONS => $icon ] , (object) [ Schema::_KEY => $name ] ) ;
    }

    /**
     * Takes the icon out of the body of a request : it is a link to a media, not a field of the text. Without the options of the
     * icon, the body is left as it is, and the field is refused with the unknown ones.
     *
     * @param array<array-key, mixed> $body What the request tells (by reference).
     *
     * @return array<string, mixed> The icon, as {@see MediaPropertyWriteTrait} writes it ; empty when the request names none.
     *
     * @throws LegalInvalidException When it is neither a key nor null.
     */
    private function takeIcon( array &$body ) :array
    {
        if( $this->mediaResource === null || !array_key_exists( LegalDocument::ICON , $body ) )
        {
            return [] ;
        }

        $media = $body[ LegalDocument::ICON ] ;

        unset( $body[ LegalDocument::ICON ] ) ;

        if( $media !== null && !is_int( $media ) && ( !is_string( $media ) || $media === '' ) )
        {
            throw new LegalInvalidException([ LegalDocument::ICON => sprintf( self::MEDIA_RULE , LegalDocument::ICON ) ]) ;
        }

        return
        [
            LegalDocument::ICON =>
            [
                Arango::TYPE  => MediaFieldType::MEDIA ,
                Arango::VALUE => $media === null ? null : (string) $media ,
            ] ,
        ] ;
    }

    /**
     * Answers the text that was just written.
     *
     * @param Request|null  $request  The request.
     * @param Response|null $response The response.
     * @param string        $name     The short name of the text.
     * @param int           $status   The status of the answer.
     *
     * @return mixed
     *
     * @throws Throwable When the base cannot be read.
     */
    private function written( ?Request $request , ?Response $response , string $name , int $status = HttpStatusCode::OK ) :mixed
    {
        $document = $this->reader->document( $name , null ) ;

        $this->showMediaHeld( $request , $document ) ;

        return $this->success( $request , $response , $document , [ Output::STATUS => $status ] ) ;
    }
}
