<?php

namespace oihana\api\controllers\help ;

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
use oihana\api\exceptions\HelpMediaRefusedException ;
use oihana\api\help\HelpInput ;
use oihana\api\help\HelpReader ;
use oihana\api\help\HelpRegister ;
use oihana\arango\enums\Arango ;
use oihana\arango\exceptions\RequestValidationException ;
use oihana\controllers\Controller ;
use oihana\controllers\traits\prepare\PrepareLang ;
use oihana\enums\http\HttpStatusCode ;
use oihana\enums\http\RequestAttribute ;
use oihana\enums\Output ;
use oihana\medias\enums\MediaLinkField ;
use oihana\models\interfaces\ListModel ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;
use Psr\Http\Message\ResponseInterface as Response ;
use Psr\Http\Message\ServerRequestInterface as Request ;

use function oihana\core\container\resolveDependency ;
use function oihana\medias\helpers\mediaReadableCatalogues ;

/**
 * What the routes of the help guides share : who asks, in which language, and how a refusal is answered.
 *
 * Every read answers the guides that are online. `?manage=true` shows the rest to those who write them : it needs the permission
 * {@see self::PERMISSION} names, else the answer is `403`. When nothing can tell whether the caller holds it, they do not.
 *
 * A guide may be for some profiles, some roles and some people only : for anybody else, it does not exist. Whoever holds the permission
 * reads as the others do as long as they do not ask `?manage=true`.
 *
 * `?lang=en` gives each text in one language, the first one of the application when it is not translated. Without it, each text is
 * given in all of them.
 *
 * | Answer | When |
 * |---|---|
 * | `400` | a parameter of the address cannot be read, or is not one of this person : a filter on the state of a guide for its readers |
 * | `403` | `?manage=true` without the permission, or `profiles`, `roles` and `users` without the one to choose the readers |
 * | `404` | nothing the caller may see has this name |
 * | `409` | the state of the guide does not allow it : `reason` tells why ({@see \oihana\api\enums\ApiReason}) |
 * | `422` | the body is refused : `errors` tells what is wrong, by field |
 * | `422` | the content names a media it cannot : `reason` tells why ({@see \oihana\medias\enums\MediaRejection}), `media` gives its key |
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
     *                                        {@see self::READER}, {@see self::REGISTER}, `languages`,
     *                                        {@see CurrentUserTrait::USERS_MODEL} and, when a guide may be for a profile,
     *                                        {@see self::PROFILES_MODEL}.
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws InvalidArgumentException When the checks, the reader or the register are missing, or when the profiles are not a model.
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

        $input    = resolveDependency( $init[ self::INPUT          ] ?? null , $container ) ;
        $profiles = resolveDependency( $init[ self::PROFILES_MODEL ] ?? null , $container ) ;
        $reader   = resolveDependency( $init[ self::READER         ] ?? null , $container ) ;
        $register = resolveDependency( $init[ self::REGISTER       ] ?? null , $container ) ;

        if( !$input instanceof HelpInput || !$reader instanceof HelpReader || !$register instanceof HelpRegister )
        {
            throw new InvalidArgumentException( static::class . ' needs the checks, the reader and the register of the guides.' ) ;
        }

        if( $profiles !== null && !$profiles instanceof ListModel )
        {
            throw new InvalidArgumentException( static::class . ' needs a model of the profiles.' ) ;
        }

        $this->input      = $input ;
        $this->permission = $init[ self::PERMISSION ] ?? null ;
        $this->profiles   = $profiles ;
        $this->reader     = $reader ;
        $this->register   = $register ;
    }

    use AnswerRefusalTrait { answer as private answerRefusal ; }

    use CurrentUserTrait ,
        ManageTrait      ,
        PrepareLang      ;

    /**
     * The option of the checks : a {@see HelpInput}, or its service in the container.
     */
    public const string INPUT = 'input' ;

    /**
     * The option of the profiles of accounts : a model, or its service in the container. Without it, nobody reads a guide by their
     * profile.
     */
    public const string PROFILES_MODEL = 'profilesModel' ;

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
     * The profiles of accounts a guide may be for ; `null` when none is.
     */
    protected readonly ?ListModel $profiles ;

    /**
     * What reads the guides.
     */
    protected readonly HelpReader $reader ;

    /**
     * What writes the guides.
     */
    protected readonly HelpRegister $register ;

    /**
     * Answers a request, or tells why it is refused, a media that a content names among the reasons.
     *
     * @param Request|null     $request  The request.
     * @param Response|null    $response The response.
     * @param callable():mixed $work     Does what is asked, and returns the answer.
     *
     * @return mixed
     *
     * @throws Throwable When something else than a refusal happens : the error handler of the application answers.
     */
    protected function answer( ?Request $request , ?Response $response , callable $work ) :mixed
    {
        try
        {
            return $this->answerRefusal( $request , $response , $work ) ;
        }
        catch( RequestValidationException $exception )
        {
            return $this->fail( $request , $response , HttpStatusCode::BAD_REQUEST , $exception->getMessage() ) ;
        }
        catch( HelpMediaRefusedException $exception )
        {
            $options = [ Output::REASON => $exception->reason , MediaLinkField::PROPERTY => $exception->property ] ;

            if( $exception->media !== null )
            {
                $options[ MediaLinkField::MEDIA ] = $exception->media ;
            }

            return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , $exception->getMessage() , $options ) ;
        }
    }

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
     * Returns the catalogues of the media library the caller reads : the media of a content are chosen there.
     *
     * @param Request|null $request The request.
     *
     * @return list<string> Empty when nothing tells it : no media is taken then.
     *
     * @throws Throwable When the rights cannot be read.
     */
    protected function cataloguesOf( ?Request $request ) :array
    {
        $medias = $this->register->medias ;

        return $medias === null
             ? []
             : mediaReadableCatalogues( $medias->catalogues , $this->capabilityEnforcer , $request?->getAttribute( RequestAttribute::USER_ID ) , $medias->object ) ;
    }

    /**
     * Returns the caller as one of those a guide may be for.
     *
     * @param Request|null $request The request.
     * @param bool         $manage  Whether they see every guide : nothing is read then.
     *
     * @return AudienceMember|null
     *
     * @throws Throwable When the base cannot be read.
     */
    protected function memberOf( ?Request $request , bool $manage ) :?AudienceMember
    {
        return $manage ? null : $this->getCurrentUserMember( $request , $this->profiles ) ;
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
