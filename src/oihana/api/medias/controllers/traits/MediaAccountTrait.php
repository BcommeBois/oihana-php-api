<?php

namespace oihana\api\medias\controllers\traits ;

use ReflectionException ;

use DI\Container ;

use oihana\api\medias\interfaces\MediaCaller ;
use oihana\arango\auth\traits\models\UsersModelTrait ;
use oihana\arango\clients\exceptions\ArangoException ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;
use oihana\enums\http\RequestAttribute ;
use oihana\exceptions\BindException ;
use oihana\exceptions\ValidationException ;

use org\schema\constants\Schema ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;
use Psr\Http\Message\ServerRequestInterface as Request ;

use function oihana\core\container\resolveDependency ;

/**
 * Who a record of the media library names : the account of the caller, by its `_key`, and the service (M2M) that
 * calls.
 *
 * A record names a person by the `_key` of its user — never by the identifier of its provider of identity (the `sub`
 * of its token), which only the rights read. A call of a service (M2M) names no person : {@see account()} answers
 * null, and {@see service()} the `_key` of the service, once its token is verified.
 *
 * The class that uses it calls {@see initializeAccounts()} from its constructor, with the users model under
 * `usersModel` and the {@see MediaCaller} of the request under `serviceCall`.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\controllers\traits
 */
trait MediaAccountTrait
{
    use UsersModelTrait ;

    /**
     * The option of the {@see MediaCaller} of the request : an instance, or its service in the container.
     */
    public const string SERVICE_CALL = 'serviceCall' ;

    /**
     * The service (M2M) that calls, filled by the authentication.
     */
    protected ?MediaCaller $serviceCall = null ;

    /**
     * The `_key` of the user who calls ; null for a call of a service, an unknown caller, or without the users model.
     *
     * @param Request|null $request The request.
     *
     * @return string|null
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws ValidationException
     */
    protected function account( ?Request $request ) :?string
    {
        $identifier = $request?->getAttribute( RequestAttribute::USER_ID ) ;

        if ( !is_string( $identifier ) || $identifier === '' || $this->usersModel === null )
        {
            return null ;
        }

        // Without fields to read, the users model answers the whole account, its roles and permissions included.
        $user = $this->usersModel->get
        ([
            Arango::KEY          => Schema::IDENTIFIER ,
            Arango::QUERY_FIELDS => [ Schema::_KEY => Filter::DEFAULT ] ,
            Arango::VALUE        => $identifier ,
        ]) ;

        $key = is_object( $user ) ? ( $user->{ Schema::_KEY } ?? null ) : null ;

        return is_string( $key ) ? $key : null ;
    }

    /**
     * Reads the users model and the service that calls from the options of the controller.
     *
     * @param Container            $container The container.
     * @param array<string, mixed> $init      The options of the controller.
     *
     * @return void
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    protected function initializeAccounts( Container $container , array $init ) :void
    {
        $this->initializeUsersModel( $init , $container ) ;

        $call = resolveDependency( $init[ self::SERVICE_CALL ] ?? null , $container ) ;

        $this->serviceCall = $call instanceof MediaCaller ? $call : null ;
    }

    /**
     * The `_key` of the service (M2M) that calls, once its token is verified ; null for any other caller.
     *
     * @return string|null
     */
    protected function service() :?string
    {
        return $this->serviceCall?->verifiedKey() ;
    }
}
