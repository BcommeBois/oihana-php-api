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
use oihana\enums\Output ;

use org\schema\constants\Schema ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;
use Psr\Http\Message\ResponseInterface as Response ;
use Psr\Http\Message\ServerRequestInterface as Request ;

use xyz\oihana\schema\legal\LegalAgreement ;

use function oihana\core\container\resolveDependency ;

/**
 * What the routes of the texts of one person share, whether that person asks or somebody who follows them : the same answers,
 * computed by the same rules.
 *
 * @package oihana\api\controllers\legal
 * @author  Marc Alcaraz
 */
abstract class LegalAgreementsController extends LegalController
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
     * The parameter that asks only for the texts that wait for the person : `?pending=true`.
     */
    public const string PENDING = 'pending' ;

    /**
     * What keeps the answers.
     */
    protected readonly LegalAgreements $agreements ;

    /**
     * Answers what a person answered, the last one first, without what the texts say.
     *
     * @param Request|null         $request  The request.
     * @param Response|null        $response The response.
     * @param array<string, mixed> $init     The value the route gives to `lang` when the request does not.
     * @param string               $userKey  The key of the account of the person.
     *
     * @return mixed The answers.
     *
     * @throws Throwable When the base cannot be read.
     */
    protected function agreementsFor( ?Request $request , ?Response $response , array $init , string $userKey ) :mixed
    {
        $agreements = $this->agreements->answers( $userKey , $this->prepareLang( $request , $init ) ) ;
        $documents  = array_column( $agreements , LegalAgreement::DOCUMENT ) ;

        $this->showMediaHeld( $request , $documents ) ;

        return $this->success( $request , $response , $agreements , [ Output::TOTAL => count( $agreements ) ] ) ;
    }

    /**
     * Answers the texts of a person, without what they say. Each one tells whether it waits for them.
     *
     * Nothing ever blocks a superadmin. A text that is badly set would otherwise close the application to the only one who can
     * correct it.
     *
     * @param Request|null            $request  The request.
     * @param Response|null           $response The response.
     * @param array<string, mixed>    $init     The values the route gives to `lang` and `pending` when the request does not.
     * @param string                  $userKey  The key of the account of the person.
     * @param array<array-key, mixed> $roles    Their roles, each with its key and its name.
     *
     * @return mixed The texts.
     *
     * @throws Throwable When the base cannot be read.
     */
    protected function documentsFor( ?Request $request , ?Response $response , array $init , string $userKey , array $roles ) :mixed
    {
        $keys   = static fn() :array => array_column( $roles , Schema::_KEY ) ;
        $exempt = in_array( RoleName::SUPERADMIN , array_column( $roles , Schema::NAME ) , true ) ;
        $lang   = $this->prepareLang( $request , $init ) ;

        $documents = $this->prepareBoolean( $request , $init , name : self::PENDING ) === true
                   ? $this->agreements->pending  ( $userKey , $keys , $lang , $exempt )
                   : $this->agreements->documents( $userKey , $keys , $lang , $exempt ) ;

        $this->showMediaHeld( $request , $documents ) ;

        return $this->success( $request , $response , $documents , [ Output::TOTAL => count( $documents ) ] ) ;
    }
}
