<?php

namespace oihana\api\controllers\help ;

use InvalidArgumentException ;
use ReflectionException ;
use Throwable ;

use DI\Container ;
use DI\DependencyException ;
use DI\NotFoundException ;

use oihana\api\controllers\auth\traits\CurrentUserTrait ;
use oihana\api\controllers\traits\AnswerRefusalTrait ;
use oihana\api\controllers\traits\ManageTrait ;
use oihana\api\help\HelpInput ;
use oihana\api\help\HelpReader ;
use oihana\api\help\HelpRegister ;
use oihana\arango\enums\Arango ;
use oihana\controllers\Controller ;
use oihana\controllers\traits\prepare\PrepareLang ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;
use Psr\Http\Message\ServerRequestInterface as Request ;

use function oihana\core\container\resolveDependency ;

/**
 * What the routes of the help guides share : who asks, in which language, and how a refusal is answered.
 *
 * Every read answers the guides that are online. `?manage=true` shows the rest to those who write them : it needs the permission
 * {@see self::PERMISSION} names, else the answer is `403`. When nothing can tell whether the caller holds it, they do not.
 *
 * `?lang=en` gives each text in one language, the first one of the application when it is not translated. Without it, each text is
 * given in all of them.
 *
 * | Answer | When |
 * |---|---|
 * | `400` | a parameter of the address cannot be read |
 * | `403` | `?manage=true` without the permission |
 * | `404` | nothing the caller may see has this name |
 * | `409` | the state of the guide does not allow it : `reason` tells why ({@see \oihana\api\enums\ApiReason}) |
 * | `422` | the body is refused : `errors` tells what is wrong, by field |
 *
 * @package oihana\api\controllers\help
 * @author  Marc Alcaraz
 */
abstract class HelpController extends Controller
{
    /**
     * Creates the controller.
     *
     * @param Container            $container The DI container.
     * @param array<string, mixed> $init      The options of a controller, with {@see self::INPUT}, {@see self::PERMISSION},
     *                                        {@see self::READER}, {@see self::REGISTER}, `languages` and
     *                                        {@see CurrentUserTrait::USERS_MODEL}.
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws InvalidArgumentException When the checks, the reader or the register are missing.
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function __construct( Container $container , array $init = [] )
    {
        parent::__construct( $container , $init ) ;

        $this->initializeAuthorizationContext( $init )
             ->initializeLanguages  ( $init , $container )
             ->initializeUsersModel ( $init , $container ) ;

        $input    = resolveDependency( $init[ self::INPUT    ] ?? null , $container ) ;
        $reader   = resolveDependency( $init[ self::READER   ] ?? null , $container ) ;
        $register = resolveDependency( $init[ self::REGISTER ] ?? null , $container ) ;

        if( !$input instanceof HelpInput || !$reader instanceof HelpReader || !$register instanceof HelpRegister )
        {
            throw new InvalidArgumentException( static::class . ' needs the checks, the reader and the register of the guides.' ) ;
        }

        $this->input      = $input ;
        $this->permission = $init[ self::PERMISSION ] ?? null ;
        $this->reader     = $reader ;
        $this->register   = $register ;
    }

    use AnswerRefusalTrait ,
        CurrentUserTrait   ,
        ManageTrait        ,
        PrepareLang        ;

    /**
     * The option of the checks : a {@see HelpInput}, or its service in the container.
     */
    public const string INPUT = 'input' ;

    /**
     * The option of the reader : a {@see HelpReader}, or its service in the container.
     */
    public const string READER = 'reader' ;

    /**
     * The option of the register : a {@see HelpRegister}, or its service in the container.
     */
    public const string REGISTER = 'register' ;

    /**
     * The checks of what a request tells.
     */
    protected readonly HelpInput $input ;

    /**
     * What reads the guides.
     */
    protected readonly HelpReader $reader ;

    /**
     * What writes the guides.
     */
    protected readonly HelpRegister $register ;

    /**
     * Returns the key of the account of the caller, kept with what they write.
     *
     * @param Request|null $request The request.
     *
     * @return string|null `null` when no account asks.
     *
     * @throws Throwable When the base cannot be read.
     */
    protected function callerOf( ?Request $request ) :?string
    {
        return $this->resolveUserKey( $this->getCurrentUserId( $request ) ) ;
    }

    /**
     * Returns the short name of the guide a route is about.
     *
     * @param array<string, mixed> $args The arguments of the route.
     *
     * @return string
     */
    protected function nameOf( array $args ) :string
    {
        return (string) ( $args[ Arango::ID ] ?? '' ) ;
    }
}
