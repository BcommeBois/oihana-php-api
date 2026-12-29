<?php

namespace oihana\api\controllers\legal ;

use InvalidArgumentException ;
use ReflectionException ;
use Throwable ;

use DI\Container ;
use DI\DependencyException ;
use DI\NotFoundException ;

use oihana\api\enums\RoleName ;
use oihana\api\legal\LegalAgreements ;
use oihana\api\middlewares\CheckJwtAuthentication ;
use oihana\arango\enums\Arango ;
use oihana\enums\http\HttpStatusCode ;
use oihana\enums\Output ;
use oihana\exceptions\http\Error403 ;

use org\schema\constants\Schema ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;
use Psr\Http\Message\ResponseInterface as Response ;
use Psr\Http\Message\ServerRequestInterface as Request ;

use xyz\oihana\schema\legal\LegalAgreement ;

use function oihana\api\helpers\auth\tokenClientId ;
use function oihana\core\container\resolveDependency ;

/**
 * The routes by which a person knows which texts wait for them, answers, and finds again what they read or accepted.
 *
 * | Route | Method |
 * |---|---|
 * | `GET /me/legal`                 | {@see self::list()}           |
 * | `GET /me/legal/agreements`      | {@see self::listAgreements()} |
 * | `POST /me/legal/agreements`     | {@see self::postAgreement()}  |
 * | `GET /me/legal/agreements/{id}` | {@see self::getAgreement()}   |
 *
 * One answers for oneself only : no route tells for whom. Nothing changes nor removes an answer. A machine reads and accepts
 * nothing : it receives `403`, as any caller who has no account.
 *
 * `?manage=true` tells nothing here. {@see LegalController} tells the other refusals.
 *
 * @package oihana\api\controllers\legal
 * @author  Marc Alcaraz
 */
class MeLegalController extends LegalController
{
    /**
     * Creates the controller.
     *
     * @param Container            $container The DI container.
     * @param array<string, mixed> $init      The options of {@see LegalController}, with {@see self::AGREEMENTS}.
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws InvalidArgumentException When what keeps the answers, or an option of {@see LegalController}, is missing.
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function __construct( Container $container , array $init = [] )
    {
        parent::__construct( $container , $init ) ;

        $agreements = resolveDependency( $init[ self::AGREEMENTS ] ?? null , $container ) ;

        if( !$agreements instanceof LegalAgreements )
        {
            throw new InvalidArgumentException( static::class . ' needs what keeps the answers to the texts.' ) ;
        }

        $this->agreements = $agreements ;
    }

    /**
     * The option of what keeps the answers : a {@see LegalAgreements}, or its service in the container.
     */
    public const string AGREEMENTS = 'agreements' ;

    /**
     * The parameter that asks only for the texts that wait for the caller : `?pending=true`.
     */
    public const string PENDING = 'pending' ;

    /**
     * What keeps the answers.
     */
    protected readonly LegalAgreements $agreements ;

    /**
     * Reads an answer of the caller, with the text as they read it : `GET /me/legal/agreements/{id}`.
     *
     * It is given in the language it was shown in, even once the version was cancelled or the text retired.
     *
     * @param Request|null         $request  The request.
     * @param Response|null        $response The response.
     * @param array<string, mixed> $args     The arguments of the route : `id`, the key of the answer.
     * @param array<string, mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed The answer.
     *
     * @throws Throwable When the base cannot be read.
     */
    public function getAgreement( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        return $this->answer( $request , $response , function() use ( $request , $response , $args , $init ) :mixed
        {
            $key = (string) ( $args[ Arango::ID ] ?? '' ) ;

            return $this->success( $request , $response , $this->agreements->answer( $this->personOf( $request ) , $key ) ) ;
        }) ;
    }

    /**
     * Reads the texts of the caller, without what they say : `GET /me/legal`. Each one tells whether it waits for them.
     *
     * An application calls it when it starts, with `?pending=true` : an empty list, and there is nothing to show.
     *
     * Nothing ever blocks a superadmin. A text that is badly set would otherwise close the application to the only one who can
     * correct it.
     *
     * @param Request|null         $request  The request.
     * @param Response|null        $response The response.
     * @param array<string, mixed> $args     Unused, kept for the signature of a route.
     * @param array<string, mixed> $init     The values the route gives to `lang` and `pending` when the request does not.
     *
     * @return mixed The texts.
     *
     * @throws Throwable When the base cannot be read.
     */
    public function list( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        return $this->answer( $request , $response , function() use ( $request , $response , $args , $init ) :mixed
        {
            $userKey = $this->personOf( $request ) ;
            $roles   = $this->getCurrentUserRoles( $request ) ;
            $keys    = static fn() :array => array_column( $roles , Schema::_KEY ) ;
            $exempt  = in_array( RoleName::SUPERADMIN , array_column( $roles , Schema::NAME ) , true ) ;
            $lang    = $this->prepareLang( $request , $init ) ;

            $documents = $this->prepareBoolean( $request , $init , name : self::PENDING ) === true
                       ? $this->agreements->pending  ( $userKey , $keys , $lang , $exempt )
                       : $this->agreements->documents( $userKey , $keys , $lang , $exempt ) ;

            return $this->success( $request , $response , $documents , [ Output::TOTAL => count( $documents ) ] ) ;
        }) ;
    }

    /**
     * Reads the answers of the caller, the last one first, without what the texts say : `GET /me/legal/agreements`.
     *
     * @param Request|null         $request  The request.
     * @param Response|null        $response The response.
     * @param array<string, mixed> $args     Unused, kept for the signature of a route.
     * @param array<string, mixed> $init     The value the route gives to `lang` when the request does not.
     *
     * @return mixed The answers.
     *
     * @throws Throwable When the base cannot be read.
     */
    public function listAgreements( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        return $this->answer( $request , $response , function() use ( $request , $response , $args , $init ) :mixed
        {
            $answers = $this->agreements->answers( $this->personOf( $request ) , $this->prepareLang( $request , $init ) ) ;

            return $this->success( $request , $response , $answers , [ Output::TOTAL => count( $answers ) ] ) ;
        }) ;
    }

    /**
     * Keeps that the caller read or accepted a text : `POST /me/legal/agreements`.
     *
     * The body tells the text, the version and the language that were shown :
     *
     * ```json
     * { "document" : "personal-data" , "version" : 3 , "inLanguage" : "en" }
     * ```
     *
     * Another version is in force since : `409`, and the application shows it. A request sent twice receives the first answer.
     *
     * @param Request|null         $request  The request.
     * @param Response|null        $response The response.
     * @param array<string, mixed> $args     Unused, kept for the signature of a route.
     * @param array<string, mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed The answer, `201`, or `200` when it was already there.
     *
     * @throws Throwable When the base cannot be read or written.
     */
    public function postAgreement( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        return $this->answer( $request , $response , function() use ( $request , $response , $args , $init ) :mixed
        {
            $userKey = $this->personOf( $request ) ;
            $fields  = $this->input->agreement( $this->bodyOf( $request ) ) ;

            $answer = $this->agreements->agree
            (
                userKey    : $userKey ,
                name       : $fields[ LegalAgreement::DOCUMENT ] ,
                number     : (int) $fields[ LegalAgreement::VERSION ] ,
                language   : $fields[ LegalAgreement::IN_LANGUAGE ] ,
                roles      : $this->rolesOf( $request ) ,
                instrument : tokenClientId( $request?->getAttribute( CheckJwtAuthentication::ATTR_JWT ) )
            ) ;

            $status = $answer->created ? HttpStatusCode::CREATED : HttpStatusCode::OK ;

            return $this->success( $request , $response , $answer->agreement , [ Output::STATUS => $status ] ) ;
        }) ;
    }

    /**
     * Returns the key of the account of the person who asks.
     *
     * @param Request|null $request The request.
     *
     * @return string
     *
     * @throws Error403  When no account of a person asks : a machine has none.
     * @throws Throwable When the base cannot be read.
     */
    private function personOf( ?Request $request ) :string
    {
        return $this->callerOf( $request ) ?? throw new Error403( 'Only the account of a person reads or accepts a text' ) ;
    }
}
