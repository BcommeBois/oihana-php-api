<?php

namespace oihana\api\controllers\legal ;

use InvalidArgumentException ;
use ReflectionException ;
use Throwable ;

use DI\Container ;
use DI\DependencyException ;
use DI\NotFoundException ;

use oihana\api\audience\AudienceMember ;
use oihana\api\controllers\auth\traits\CurrentUserTrait ;
use oihana\api\controllers\traits\AnswerRefusalTrait ;
use oihana\api\controllers\traits\ManageTrait ;
use oihana\api\legal\LegalInput ;
use oihana\api\legal\LegalReader ;
use oihana\api\legal\LegalRegister ;
use oihana\arango\enums\Arango ;
use oihana\controllers\Controller ;
use oihana\controllers\traits\prepare\PrepareLang ;
use oihana\exceptions\http\Error403 ;
use oihana\medias\controllers\traits\MediaHeldTrait ;
use oihana\medias\enums\MediaRelation ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;
use Psr\Http\Message\ServerRequestInterface as Request ;

use function oihana\core\container\resolveDependency ;

/**
 * What the routes of the texts people read or accept share : who asks, in which language, and how a refusal is answered.
 *
 * Every read answers what the caller may see : the texts for them or for their roles, in force. `?manage=true` shows the rest to
 * those who write the texts : it needs the permission {@see self::PERMISSION} names, else the answer is `403`. When nothing can tell
 * whether the caller holds it, they do not.
 *
 * `?lang=en` gives each text in one language, the first one of the application when it is not translated. Without it, each text is
 * given in all of them.
 *
 * A text shows its icon, an image of a media library, once the application gives the options of {@see MediaHeldTrait} : the model
 * that reads the icon of the texts, under {@see MediaRelation::ITSELF}. The icon is read apart, once the texts are : one that
 * cannot be read keeps no text from being shown.
 *
 * | Answer | When |
 * |---|---|
 * | `400` | a parameter of the address cannot be read |
 * | `403` | `?manage=true` without the permission |
 * | `404` | nothing the caller may see has this name |
 * | `409` | the state of the text does not allow it : `reason` tells why ({@see \oihana\api\enums\ApiReason}) |
 * | `422` | the body is refused : `errors` tells what is wrong, by field |
 *
 * @package oihana\api\controllers\legal
 * @author  Marc Alcaraz
 */
abstract class LegalController extends Controller
{
    /**
     * Creates the controller.
     *
     * @param Container            $container The DI container.
     * @param array<string, mixed> $init      The options of a controller, with {@see self::INPUT}, {@see self::PERMISSION},
     *                                        {@see self::READER}, {@see self::REGISTER}, `languages` and
     *                                        {@see CurrentUserTrait::USERS_MODEL} ; those of {@see MediaHeldTrait}, for the
     *                                        icon.
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws InvalidArgumentException When the checks, the reader or the register are missing, or when the icon is half set.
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

        if( !$input instanceof LegalInput || !$reader instanceof LegalReader || !$register instanceof LegalRegister )
        {
            throw new InvalidArgumentException( static::class . ' needs the checks, the reader and the register of the texts.' ) ;
        }

        $this->initializeMediaHeld( $container , $init ) ;

        $this->input      = $input ;
        $this->permission = $init[ self::PERMISSION ] ?? null ;
        $this->reader     = $reader ;
        $this->register   = $register ;
    }

    use AnswerRefusalTrait ,
        CurrentUserTrait   ,
        ManageTrait        ,
        MediaHeldTrait     ,
        PrepareLang        ;

    /**
     * The option of the checks : a {@see LegalInput}, or its service in the container.
     */
    public const string INPUT = 'input' ;

    /**
     * The option of the reader : a {@see LegalReader}, or its service in the container.
     */
    public const string READER = 'reader' ;

    /**
     * The option of the register : a {@see LegalRegister}, or its service in the container.
     */
    public const string REGISTER = 'register' ;

    /**
     * The checks of what a request tells.
     */
    protected readonly LegalInput $input ;

    /**
     * What reads the texts.
     */
    protected readonly LegalReader $reader ;

    /**
     * What writes the texts.
     */
    protected readonly LegalRegister $register ;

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
     * Returns the short name of the text a route is about.
     *
     * @param array<string, mixed> $args The arguments of the route.
     *
     * @return string
     */
    protected function nameOf( array $args ) :string
    {
        return (string) ( $args[ Arango::ID ] ?? '' ) ;
    }

    /**
     * Returns what gives the caller as one of those a text may be for, or `null` when they ask to see every text. Their account is read
     * once, and only when a text is not for everybody.
     *
     * @param Request|null         $request The request.
     * @param array<string, mixed> $init    The options of the route.
     *
     * @return callable():AudienceMember|null
     *
     * @throws Error403 When the caller asks to see every text without the permission.
     */
    protected function readerOf( ?Request $request , array $init ) :?callable
    {
        $member = null ;

        return $this->manages( $request , $init ) ? null : function() use ( $request , &$member ) :AudienceMember
        {
            return $member ??= $this->getCurrentUserMember( $request ) ;
        } ;
    }

    /**
     * Returns what gives the keys of the roles of the caller. They are read once, and only when a text is for some roles.
     *
     * @param Request|null $request The request.
     *
     * @return callable():list<string>
     */
    protected function rolesOf( ?Request $request ) :callable
    {
        $keys = null ;

        return function() use ( $request , &$keys ) :array
        {
            return $keys ??= $this->getCurrentUserRoleKeys( $request ) ;
        } ;
    }
}
