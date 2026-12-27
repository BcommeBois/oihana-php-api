<?php

namespace oihana\api\medias\controllers\traits ;

use DateInvalidTimeZoneException ;
use DateMalformedStringException ;
use InvalidArgumentException ;
use LogicException ;

use Casbin\Exceptions\CasbinException ;

use DI\Container ;

use oihana\api\medias\enums\MediaCapability ;
use oihana\api\medias\enums\MediaNature ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaQuery ;
use oihana\api\medias\enums\MediaRefusal ;
use oihana\api\medias\enums\MediaRejection ;
use oihana\api\medias\enums\MediaShareEventType ;
use oihana\api\medias\MediaLinks ;
use oihana\arango\controllers\enums\ModelOperation ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;
use oihana\auth\enums\CapabilityAction ;
use oihana\core\date\DateFormat ;
use oihana\enums\Char ;
use oihana\enums\http\HttpStatusCode ;
use oihana\enums\Output ;
use oihana\exceptions\BindException ;
use oihana\files\exceptions\FileException ;
use oihana\http\enums\SignedUrlField ;
use oihana\middleware\enums\CacheDirective ;

use org\schema\constants\Schema ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;
use Psr\Http\Message\ResponseInterface as Response ;
use Psr\Http\Message\ServerRequestInterface as Request ;

use function oihana\api\medias\helpers\mediaClientIp ;
use function oihana\api\medias\helpers\mediaHasPixels ;
use function oihana\api\medias\helpers\mediaIsPublic ;
use function oihana\api\medias\helpers\mediaPicture ;
use function oihana\api\medias\helpers\mediaLargestSize ;
use function oihana\api\medias\helpers\mediaRightsLeft ;
use function oihana\api\medias\helpers\mediaTrashCondition ;
use function oihana\core\container\resolveDependency ;
use function oihana\core\date\formatDateTime ;
use function oihana\middleware\helpers\cache\buildCacheControl ;

/**
 * The files read without a token : {@see file()}, `GET /files/{id}` — a published media of a public catalogue, or any
 * media through a signed link — and {@see link()}, `POST /medias/{id}/links`, which makes a signed link
 * ({@see MediaLinks}).
 *
 * The class that uses it uses {@see CatalogueRuleTrait}, {@see MediaFileTrait} and {@see MediaPresentationTrait},
 * whose public address it sets, and {@see MediaContentTrait}, whose journal keeps the links asked through a share ; it
 * calls {@see initializeLinks()} from its constructor.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\controllers\traits
 */
trait MediaLinkTrait
{
    /**
     * The method that returns a file without a token, {@see file()} : the method of its route.
     *
     * ```php
     * new GetRoute( $container ,
     * [
     *     Route::CONTROLLER_ID => 'medias' ,
     *     Route::METHOD        => MediasController::FILE ,
     *     Route::ROUTE         => '/files/{id:[0-9]+}' ,
     * ]) ;
     * ```
     */
    public const string FILE = 'file' ;

    /**
     * The fields the reading without a token reads : those of the content, and what decides if the media is public.
     */
    public const array FILE_FIELDS =
    [
        ...self::CONTENT_FIELDS ,
        Schema::DATE_PUBLISHED => Filter::DEFAULT ,
        Schema::EXPIRES        => Filter::DEFAULT ,
        MediaProp::CLOSED_IN   => Filter::DEFAULT ,
        MediaProp::TRASHED     => Filter::DEFAULT ,
    ] ;

    /**
     * The method that makes a signed link to a file, {@see link()} : the method of its route (`POST`).
     */
    public const string LINK = 'link' ;

    /**
     * The fields of the body of {@see link()} : the size of a copy, and when the link expires.
     */
    public const array LINK_FIELDS = [ MediaQuery::SIZE , Schema::EXPIRES ] ;

    /**
     * The fields of a media read to give its file or make a link : those of its file, its dimensions — which tell its
     * largest copy ({@see mediaLargestSize()}) —, and those that say whether the caller reads it through a share only —
     * its path and its accounts ({@see CatalogueRuleTrait::shareEnd()}, {@see CatalogueRuleTrait::readJournaled()}).
     */
    public const array LINK_MEDIA_FIELDS =
    [
        ...self::CONTENT_FIELDS ,
        Schema::AUTHOR        => Filter::DEFAULT ,
        Schema::CONTRIBUTOR   => Filter::DEFAULT ,
        Schema::HEIGHT        => Filter::DEFAULT ,
        Schema::OWNER         => Filter::DEFAULT ,
        Schema::WIDTH         => Filter::DEFAULT ,
        MediaProp::ANCESTORS  => Filter::DEFAULT ,
        MediaProp::CLOSED_IN  => Filter::DEFAULT ,
    ] ;

    /**
     * The option of the signed links : a {@see MediaLinks} instance, or its service in the container. Without it, or
     * without a secret, no link is made ({@see link()} answers `503`) and none opens.
     */
    public const string LINKS = 'links' ;

    /**
     * The option of how long a browser or a proxy keeps a file read without a token by its publication, in seconds —
     * the time a media unpublished may still be seen ; {@see self::PUBLIC_MAX_AGE_SECONDS} by default.
     */
    public const string PUBLIC_MAX_AGE = 'publicMaxAge' ;

    /**
     * How long a browser or a proxy keeps a file read without a token by its publication, by default : an hour.
     */
    public const int PUBLIC_MAX_AGE_SECONDS = 3600 ;

    /**
     * The option of the absolute address of the route that reads a file without a token — `https://api.example.org/files`.
     * Without it, every address of a record keeps its token, no link is made and none opens.
     */
    public const string PUBLIC_URL = 'publicUrl' ;

    /**
     * The signed links, needed by {@see link()} and by {@see file()} to open one.
     */
    protected ?MediaLinks $links = null ;

    /**
     * How long a browser or a proxy keeps a file read without a token by its publication, in seconds.
     */
    protected int $publicMaxAge = self::PUBLIC_MAX_AGE_SECONDS ;

    /**
     * Returns a file without a token : `GET /files/{id}`, with `?size=<name>` for a copy, and `?subtitle=<language>` for the
     * subtitles of a video ({@see subtitle()}). The route reads no token : it opens with one of two keys, and answers
     * `404` — without a reason — to anything else, so that an address read without a token tells nothing of a media it
     * does not open.
     *
     * 1. **The signed key** : the address carries `exp` and `sig`, the signature of its path and its query by the secret
     *    of the links ({@see MediaLinks::verify()}), not expired. It opens any media out of the trash whose catalogue is
     *    still declared, in the size the link names — or its original, when the link names none ({@see link()} makes
     *    that link only for a caller who reads the original). The file is kept privately until the link expires :
     *    `private, max-age=<seconds left>`. The link of a media of a closed folder is bound to that folder : one made
     *    before the folder was closed, or once it is opened again, no longer opens. The link of a video does not open its
     *    subtitles : its signature holds its query.
     * 2. **The public key** : the media is read without a token by its publication ({@see mediaIsPublic()}). Its copies
     *    are read, its subtitles too, and its original only when it is not an image its catalogue makes copies of — as for a
     *    caller without `content.original`. The file is kept by a browser or a proxy : `public, max-age=<publicMaxAge>` — never
     *    `immutable`, so that a media unpublished stops being seen —, and no longer than its rights of use last
     *    (`expires`, {@see mediaRightsLeft()}) : once they have ended, the public key opens nothing.
     *
     * The answer is that of {@see content()} : the same file, `ETag`, `304`, `Range`, name and format of a copy.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     The arguments of the route : `id`, the key of the media.
     * @param array<string,mixed> $init     Unused, kept for the signature of a route.
     *
     * @return Response|null Null without a response.
     *
     * @throws CasbinException          When the capability cannot be checked.
     * @throws FileException            When the file of the media cannot be read.
     * @throws InvalidArgumentException When the hash of the record is not a SHA-256 hash.
     * @throws LogicException           When the controller has no storages, or no copier to read a copy.
     */
    public function file( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :?Response
    {
        if ( $response === null )
        {
            return null ;
        }

        $storages = $this->storages ?? throw new LogicException( 'The media controller needs the storages to return a file.' ) ;

        $media = $this->model->get
        ([
            Arango::CONDITIONS   => [ mediaTrashCondition() ] ,
            Arango::KEY          => Schema::_KEY ,
            Arango::OPERATION    => ModelOperation::GET ,
            Arango::QUERY_FIELDS => self::FILE_FIELDS ,
            Arango::VALUE        => $args[ Arango::ID ] ?? null ,
        ]) ;

        if ( !is_object( $media ) || self::text( $media , MediaProp::NATURE ) !== MediaNature::HOSTED )
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND ) ;
        }

        $rules    = $this->catalogues->get( self::text( $media , MediaProp::CATALOGUE ) ) ;
        $query    = $request?->getQueryParams() ?? [] ;
        $size     = $query[ MediaQuery::SIZE     ] ?? null ;
        $subtitle = $query[ MediaQuery::SUBTITLE ] ?? null ;

        if ( array_key_exists( SignedUrlField::SIGNATURE , $query ) )
        {
            $path   = $this->publicPath( self::text( $media , Schema::_KEY ) ) ;
            $signed = $path === null ? null : $path . Char::QUESTION_MARK . $request->getUri()->getQuery() ;
            $expiry = $rules === null || $signed === null || $this->links?->verify( $signed , self::text( $media , MediaProp::CLOSED_IN ) ) !== true ? null : $this->links->expiry( $signed ) ;

            if ( $expiry === null )
            {
                return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND ) ;
            }

            $cacheControl = buildCacheControl
            ([
                CacheDirective::PRIVATE => true ,
                CacheDirective::MAX_AGE => max( 0 , $expiry - time() ) ,
            ]) ;
        }
        else
        {
            if ( !mediaIsPublic( $rules , $media ) || ( $size === null && $rules?->hasCopies() === true && mediaHasPixels( self::text( $media , Schema::ENCODING_FORMAT ) ) ) )
            {
                return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND ) ;
            }

            $cacheControl = buildCacheControl
            ([
                CacheDirective::PUBLIC  => true ,
                CacheDirective::MAX_AGE => min( $this->publicMaxAge , mediaRightsLeft( $media->{ Schema::EXPIRES } ?? null ) ?? $this->publicMaxAge ) ,
            ]) ;
        }

        if ( $subtitle !== null )
        {
            return $this->subtitle( $request , $response , $storages , $media , $subtitle , $cacheControl ) ;
        }

        return $size === null
             ? $this->original( $request , $response , $storages , $media , $cacheControl )
             : $this->copy( $request , $response , $rules , $media , $size , $cacheControl ) ;
    }

    /**
     * Makes a signed link to a file : `POST /medias/{id}/links`, a JSON body — an address that opens the file without a
     * token ({@see file()}), until it expires. Nothing is stored : changing the secret revokes every link.
     *
     * 1. The body, optional, holds only `size` — a size of the catalogue, for a copy ; else the original — and
     *    `expires` — a date ; else the link lives {@see MediaLinks::$ttl}. Anything else answers `422`.
     * 2. The record : one that does not exist, is in the trash, is of a catalogue the caller cannot read, or whose file
     *    the API does not keep answers `404` — as `GET /medias/{id}`.
     * 3. The size : one the catalogue does not declare, or a media that has no copies, answers `422`, `reason` =
     *    `unknownSize`. A link to the original of an image that has copies asks for `FIELDS:`
     *    {@see MediaCapability::CONTENT_ORIGINAL} — without it, `403` : a link opens nothing its maker cannot read.
     * 4. The expiry : not a date, or not in the future, answers `422` ; later than {@see MediaLinks::$maxTtl} from now,
     *    `422`, `reason` = `tooLong`. A media the caller reads through a share only ({@see CatalogueRuleTrait}) bounds
     *    its link too : the link expires at the latest end of the shares that cover it — later answers `422`,
     *    `reason` = `tooLong` ; without `expires`, the link lives until then at most. In a closed folder, a link lives
     *    {@see MediaLinks::$ttl} at most.
     * 5. Without a secret, `503` : no link is made.
     *
     * With the option {@see self::EVENTS}, a link asked by a user in a closed folder, or to a media they read through
     * the shares alone ({@see CatalogueRuleTrait::readJournaled()}), writes a line `linkSigned` in the journal of the
     * shares : the link opens the file without an account, so its asking is all the journal knows of it.
     *
     * ```json
     * { "url" : "https://api.example.org/files/42?exp=1767225600&sig=…&size=medium" , "expires" : "2026-01-01T00:00:00Z" }
     * ```
     *
     * The answer is `201`, with the absolute address of the link and when it expires.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     The arguments of the route : `id`, the key of the media.
     * @param array<string,mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed The response, or the link without a response.
     *
     * @throws BindException                If the bind variable of the rule is already bound to another value.
     * @throws CasbinException              When the capability cannot be checked.
     * @throws DateInvalidTimeZoneException
     * @throws DateMalformedStringException
     * @throws LogicException               When the controller has no address of the public route.
     */
    public function link( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $body = $request?->getParsedBody() ;
        $body = is_array( $body ) ? $body : [] ;

        $unknown = array_diff( array_map( strval( ... ) , array_keys( $body ) ) , self::LINK_FIELDS ) ;

        if ( $unknown !== [] )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , sprintf( 'The body holds properties a link does not take : %s.' , implode( ', ' , $unknown ) ) ) ;
        }

        $size    = $body[ MediaQuery::SIZE ] ?? null ;
        $expires = $body[ Schema::EXPIRES  ] ?? null ;

        if ( ( $size !== null && !is_string( $size ) ) || ( $expires !== null && !is_string( $expires ) ) )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , 'The size and the expiry of a link must be texts.' ) ;
        }

        $modelInit =
        [
            Arango::KEY          => Schema::_KEY ,
            Arango::OPERATION    => ModelOperation::GET ,
            Arango::QUERY_FIELDS => self::LINK_MEDIA_FIELDS ,
            Arango::VALUE        => $args[ Arango::ID ] ?? null ,
        ] ;

        $this->beforeModelCall( $request , $modelInit ) ;

        $media = $this->model->get( $modelInit ) ;

        if ( !is_object( $media ) || self::text( $media , MediaProp::NATURE ) !== MediaNature::HOSTED )
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND ) ;
        }

        $rules  = $this->catalogues->get( self::text( $media , MediaProp::CATALOGUE ) ) ;
        $copies = $rules?->hasCopies() === true ;

        if ( $size !== null && ( !$copies || mediaPicture( $media ) === null || $rules->size( $size ) === null ) )
        {
            return $this->fail
            (
                $request ,
                $response ,
                self::REJECTION_STATUS[ MediaRejection::UNKNOWN_SIZE ] ,
                sprintf( 'The media has no copy of the size "%s".' , $size ) ,
                [ Output::REASON => MediaRejection::UNKNOWN_SIZE ]
            ) ;
        }

        if ( $size === null && $copies && mediaHasPixels( self::text( $media , Schema::ENCODING_FORMAT ) ) && !$this->granted( $request , MediaCapability::CONTENT_ORIGINAL , CapabilityAction::FIELDS ) )
        {
            return $this->fail( $request , $response , HttpStatusCode::FORBIDDEN , 'A link to the original of this media is not allowed.' , [ Output::REASON => MediaRefusal::ORIGINAL ] ) ;
        }

        if ( $this->links?->enabled() !== true )
        {
            return $this->fail( $request , $response , HttpStatusCode::SERVICE_UNAVAILABLE , 'No link is made : the media library has no secret to sign them.' ) ;
        }

        $closedIn = self::text( $media , MediaProp::CLOSED_IN ) ;
        $maxTtl   = $closedIn === Char::EMPTY ? $this->links->maxTtl : $this->links->ttl ;
        $ttl      = $this->links->ttl ;
        $shareEnd = $this->shareEnd( $request , $media ) ;

        if ( $expires === null && $shareEnd !== null )
        {
            $ttl = min( $ttl , $shareEnd - time() ) ;
        }

        if ( $expires !== null )
        {
            $timestamp = strtotime( $expires ) ;

            if ( $timestamp === false || $timestamp <= time() )
            {
                return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , sprintf( 'The property "%s" must be a date to come.' , Schema::EXPIRES ) , [ Output::REASON => MediaRefusal::EXPIRES ] ) ;
            }

            $ttl = $timestamp - time() ;

            if ( $ttl > $maxTtl || ( $shareEnd !== null && $timestamp > $shareEnd ) )
            {
                return $this->fail
                (
                    $request ,
                    $response ,
                    self::REJECTION_STATUS[ MediaRejection::TOO_LONG ] ,
                    $shareEnd !== null && $timestamp > $shareEnd
                        ? sprintf( 'A link to a media read through a share expires at %s at the latest.' , formatDateTime( '@' . $shareEnd , format : DateFormat::ZULU ) )
                        : sprintf( 'A link lives %d seconds at most.' , $maxTtl ) ,
                    [ Output::REASON => MediaRejection::TOO_LONG ]
                ) ;
            }
        }

        $key  = self::text( $media , Schema::_KEY ) ;
        $path = $this->publicPath( $key ) ?? throw new LogicException( 'The media controller needs the address of the public route to make a link.' ) ;

        if ( $size !== null )
        {
            $path .= Char::QUESTION_MARK . http_build_query( [ MediaQuery::SIZE => $size ] ) ;
        }

        $signed = $this->links->sign( $path , $ttl , $closedIn ) ;
        $expiry = $this->links->expiry( $signed ) ?? time() + $ttl ;

        $link =
        [
            Schema::URL     => $this->publicUrl . substr( $signed , strlen( (string) $this->publicBase() ) ) ,
            Schema::EXPIRES => formatDateTime( '@' . $expiry , format : DateFormat::ZULU ) ,
        ] ;

        $user = $this->account( $request ) ;

        if ( $this->events !== null && $user !== null && $this->readJournaled( $request , $media ) )
        {
            $this->events->writeOf( MediaShareEventType::LINK_SIGNED , $user , $media , mediaClientIp( $request ) ) ;
        }

        return $this->success( $request , $response , $link , [ Output::STATUS => HttpStatusCode::CREATED ] ) ;
    }

    /**
     * Reads the signed links, the public address and how long a published file is kept from the options of the
     * controller : {@see self::LINKS}, {@see self::PUBLIC_URL} and {@see self::PUBLIC_MAX_AGE}.
     *
     * @param Container            $container The container.
     * @param array<string, mixed> $init      The options of the controller.
     *
     * @return static
     *
     * @throws ContainerExceptionInterface
     * @throws InvalidArgumentException If the public address or the duration of the public cache is not of its type.
     * @throws NotFoundExceptionInterface
     */
    protected function initializeLinks( Container $container , array $init ) :static
    {
        $links     = resolveDependency( $init[ self::LINKS ] ?? null , $container ) ;
        $publicUrl = $init[ self::PUBLIC_URL     ] ?? null ;
        $maxAge    = $init[ self::PUBLIC_MAX_AGE ] ?? self::PUBLIC_MAX_AGE_SECONDS ;

        if ( $publicUrl !== null && ( !is_string( $publicUrl ) || $publicUrl === Char::EMPTY ) )
        {
            throw new InvalidArgumentException( 'The address of the public route of the media must be a text.' ) ;
        }

        if ( !is_int( $maxAge ) || $maxAge < 0 )
        {
            throw new InvalidArgumentException( 'How long a published file is kept must be a number of seconds.' ) ;
        }

        $this->links        = $links instanceof MediaLinks ? $links : null ;
        $this->publicMaxAge = $maxAge ;
        $this->publicUrl    = $publicUrl === null ? null : rtrim( $publicUrl , Char::SLASH ) ;

        return $this ;
    }

    /**
     * The path of the public route, without the host : `/files`. Null without the address of the public route.
     */
    private function publicBase() :?string
    {
        $path = $this->publicUrl === null ? null : parse_url( $this->publicUrl , PHP_URL_PATH ) ;

        return is_string( $path ) ? $path : null ;
    }

    /**
     * The path of the public route of a media, without the host — what a link signs : `/files/42`. Null without the
     * address of the public route.
     */
    private function publicPath( string $key ) :?string
    {
        $base = $this->publicBase() ;

        return $base === null ? null : $base . Char::SLASH . rawurlencode( $key ) ;
    }
}
