<?php

namespace oihana\api\controllers\privacy ;

use InvalidArgumentException ;
use ReflectionException ;
use Throwable ;

use DI\Container ;
use DI\DependencyException ;
use DI\NotFoundException ;

use oihana\api\enums\PrivacyField ;
use oihana\api\exceptions\PrivacyInvalidException ;
use oihana\api\privacy\PrivacyInput ;
use oihana\api\privacy\PrivacyReader ;
use oihana\controllers\Controller ;
use oihana\enums\http\CacheControlDirective ;
use oihana\enums\http\HttpHeader ;
use oihana\enums\http\HttpStatusCode ;
use oihana\enums\Output ;

use org\iso\Iso8601Format ;
use org\schema\constants\Schema ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;
use Psr\Http\Message\ResponseInterface as Response ;
use Psr\Http\Message\ServerRequestInterface as Request ;

use function oihana\core\container\resolveDependency ;

/**
 * The routes by which somebody answers a person who asks what is kept about them.
 *
 * | Route | Method |
 * |---|---|
 * | `POST /privacy/search` | {@see self::postSearch()} |
 * | `POST /privacy/report` | {@see self::postReport()} |
 * | `POST /privacy/export` | {@see self::postExport()} |
 *
 * They only read, and are a `POST` all the same : an address written in a URL would stay in the logs of the server, and the audit
 * logs tell the writes alone.
 *
 * 🚨 These routes read the data of anybody, and do not look at who asks : the permissions decide. Three things are left to the
 * application :
 *
 * - it gives the permission of each route to the fewest people ;
 * - it takes `email` and `name` out of the audit logs, with
 *   {@see \oihana\api\middlewares\AuditLog::PATH_SENSITIVE_FIELDS} ;
 * - it names the routes in {@see \oihana\api\middlewares\Idempotency::EXCLUDED_PATHS}. Else a request that carries an
 *   `Idempotency-Key` has its whole answer kept in the base.
 *
 * No answer is kept on the way : each one is `no-store`, a refusal too. `422` refuses a body, and `errors` tells what is wrong, by
 * field.
 *
 * @package oihana\api\controllers\privacy
 * @author  Marc Alcaraz
 */
class PrivacyController extends Controller
{
    /**
     * Creates the controller.
     *
     * @param Container            $container The DI container.
     * @param array<string, mixed> $init      The options of a controller, with {@see self::READER}.
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws InvalidArgumentException When the reader is missing.
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function __construct( Container $container , array $init = [] )
    {
        parent::__construct( $container , $init ) ;

        $reader = resolveDependency( $init[ self::READER ] ?? null , $container ) ;

        if( !$reader instanceof PrivacyReader )
        {
            throw new InvalidArgumentException( static::class . ' needs what reads the data of a person.' ) ;
        }

        $this->reader = $reader ;
    }

    /**
     * The option of the reader : a {@see PrivacyReader}, or its service in the container.
     */
    public const string READER = 'reader' ;

    /**
     * What finds a person, and reads what is kept about them.
     */
    protected readonly PrivacyReader $reader ;

    /**
     * Gives what is kept about a person : `POST /privacy/export`.
     *
     * It takes the body of {@see self::postReport()}, and gives its answer, each place with its rows and the keys of those that
     * hold a free text to read. The total of a place tells when some rows were left out.
     *
     * @param Request|null         $request  The request.
     * @param Response|null        $response The response.
     * @param array<string, mixed> $args     Unused, kept for the signature of a route.
     * @param array<string, mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed What {@see PrivacyReader::export()} gives, as {@see self::told()} tells it.
     *
     * @throws Throwable When the base cannot be read.
     */
    public function postExport( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        return $this->answer( $request , $response , fn( array $body ) :array => $this->told
        (
            $this->reader->export( PrivacyInput::subject( $body ) )
        )) ;
    }

    /**
     * Tells what is kept about a person, without showing it : `POST /privacy/report`.
     *
     * The body names the records that were chosen, by kind, and an email address when it is known :
     *
     * ```json
     * { "users" : [ "42" ] , "people" : [ "901" ] , "email" : "nadia@example.com" }
     * ```
     *
     * @param Request|null         $request  The request.
     * @param Response|null        $response The response.
     * @param array<string, mixed> $args     Unused, kept for the signature of a route.
     * @param array<string, mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed What {@see PrivacyReader::report()} gives, as {@see self::told()} tells it.
     *
     * @throws Throwable When the base cannot be read.
     */
    public function postReport( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        return $this->answer( $request , $response , fn( array $body ) :array => $this->told
        (
            $this->reader->report( PrivacyInput::subject( $body ) )
        )) ;
    }

    /**
     * Proposes the records that may be a person : `POST /privacy/search`.
     *
     * The body tells an email address, `{ "email" : "nadia@example.com" }`, or a name, `{ "name" : "Nadia Exemple" }`. Two people
     * may share either : somebody has to choose.
     *
     * @param Request|null         $request  The request.
     * @param Response|null        $response The response.
     * @param array<string, mixed> $args     Unused, kept for the signature of a route.
     * @param array<string, mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed For each kind, {@see PrivacyField::ROWS} and {@see PrivacyField::MORE}.
     *
     * @throws Throwable When the base cannot be read.
     */
    public function postSearch( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        return $this->answer( $request , $response , function( array $body ) :array
        {
            $asked = PrivacyInput::search( $body ) ;

            return isset( $asked[ Schema::EMAIL ] )
                 ? $this->reader->searchByEmail( $asked[ Schema::EMAIL ] )
                 : $this->reader->searchByName( $asked[ Schema::NAME ] ) ;
        }) ;
    }

    /**
     * Answers a request, or tells why it is refused. Nothing on the way may keep the answer.
     *
     * @param Request|null                                              $request  The request.
     * @param Response|null                                             $response The response.
     * @param callable( array<array-key, mixed> ): array<string, mixed> $work     Reads what the body asks for.
     *
     * @return mixed
     *
     * @throws Throwable When something else than a refusal happens : the error handler of the application answers.
     */
    protected function answer( ?Request $request , ?Response $response , callable $work ) :mixed
    {
        try
        {
            $answer = $this->success( $request , $response , $work( (array) ( $request?->getParsedBody() ?? [] ) ) ) ;
        }
        catch( PrivacyInvalidException $exception )
        {
            $answer = $this->fail
            (
                $request ,
                $response ,
                HttpStatusCode::UNPROCESSABLE_ENTITY ,
                $exception->getMessage() ,
                [ Output::ERRORS => $exception->errors ]
            ) ;
        }

        return $answer instanceof Response
             ? $answer->withHeader( HttpHeader::CACHE_CONTROL , CacheControlDirective::NO_STORE )
             : $answer ;
    }

    /**
     * Tells what was read, when, and what is never read here.
     *
     * @param list<array<string, mixed>> $places The places, as the reader gives them.
     *
     * @return array<string, mixed>
     */
    protected function told( array $places ) :array
    {
        return
        [
            Schema::CREATED        => gmdate( Iso8601Format::DATE_TIME_ZULU ) ,
            PrivacyField::PLACES   => $places ,
            PrivacyField::EXCLUDED => $this->reader->registry->excluded ,
        ] ;
    }
}
