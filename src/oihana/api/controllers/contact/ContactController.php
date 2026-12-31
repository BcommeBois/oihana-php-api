<?php

namespace oihana\api\controllers\contact ;

use InvalidArgumentException ;
use ReflectionException ;
use Throwable ;

use DI\Container ;
use DI\DependencyException ;
use DI\NotFoundException ;

use oihana\api\contact\ContactImage ;
use oihana\api\contact\ContactInput ;
use oihana\api\contact\ContactMailer ;
use oihana\api\controllers\auth\traits\CurrentUserTrait ;
use oihana\api\controllers\traits\AnswerRefusalTrait ;
use oihana\api\enums\ContactField ;
use oihana\api\exceptions\ContactRefusedException ;
use oihana\api\exceptions\InvalidFieldsException ;
use oihana\api\middlewares\traits\RateLimitResponseTrait ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;
use oihana\controllers\Controller ;
use oihana\enums\http\HttpStatusCode ;
use oihana\enums\Output ;
use oihana\exceptions\http\Error403 ;
use oihana\medias\controllers\traits\MediaReceiveTrait ;
use oihana\middleware\enums\RateLimitOption ;
use oihana\middleware\rateLimit\RateLimitStore ;

use org\schema\constants\Schema ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;
use Psr\Http\Message\ResponseInterface as Response ;
use Psr\Http\Message\ServerRequestInterface as Request ;
use Psr\Http\Message\UploadedFileInterface ;

use function oihana\core\container\resolveDependency ;
use function oihana\middleware\helpers\rateLimit\enforceRateLimit ;

/**
 * Writes to the administrators from the application : `POST /contact`.
 *
 * ```json
 * { "kind" : "question" , "message" : "How do I redo an invoice ?" , "lang" : "en" , "context" : { "page" : "/help" } }
 * ```
 *
 * With an image, the same fields are sent in a `multipart/form-data` form (`context[page]`), the image under `file`.
 *
 * | Answer | `reason` | When |
 * |---|---|---|
 * | `204` | | the mail server took the message |
 * | `403` | | no account of a person writes : a machine has none |
 * | `413` | `tooLarge` | the image is too heavy |
 * | `415` | `typeNotAllowed` | the image is not a PNG, a JPEG nor a WebP |
 * | `422` | | a field is refused : `errors` tells what is wrong, by field |
 * | `422` | `empty`, `infected`, `tooManyPixels`, `unreadableImage` | the image is refused |
 * | `429` | `rate_limited` | the person wrote too many messages : `Retry-After` tells when to write again |
 * | `502` | `email_not_sent` | the mail server refused the message, or did not answer |
 * | `503` | `contact_unavailable` | nobody receives these messages |
 * | `503` | `mailer_not_configured` | the application sends no mail |
 * | `503` | `scannerUnavailable` | the antivirus does not answer |
 *
 * The mail leaves before the answer, which tells the truth. A message refused does not count, one the mail server refused does.
 *
 * 🚨 Nothing of the message is kept here. An application that keeps a log of what is written leaves `message` and `context` out
 * of it.
 *
 * @package oihana\api\controllers\contact
 * @author  Marc Alcaraz
 */
class ContactController extends Controller
{
    /**
     * Creates the controller.
     *
     * @param Container            $container The DI container.
     * @param array<string, mixed> $init      The options of a controller, with {@see self::COUNTERS}, {@see self::IMAGE},
     *                                        {@see self::INPUT}, {@see self::MAILER}, {@see CurrentUserTrait::USERS_MODEL}, and
     *                                        maybe {@see self::LIMIT} and {@see self::WINDOW}.
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws InvalidArgumentException When the counters, the checks, the mailer or what prepares the images is missing.
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function __construct( Container $container , array $init = [] )
    {
        parent::__construct( $container , $init ) ;

        $this->initializeUsersModel( $init , $container ) ;

        $counters = resolveDependency( $init[ self::COUNTERS ] ?? null , $container ) ;
        $image    = resolveDependency( $init[ self::IMAGE    ] ?? null , $container ) ;
        $input    = resolveDependency( $init[ self::INPUT    ] ?? null , $container ) ;
        $mailer   = resolveDependency( $init[ self::MAILER   ] ?? null , $container ) ;

        if
        (
               !$counters instanceof RateLimitStore
            || !$image    instanceof ContactImage
            || !$input    instanceof ContactInput
            || !$mailer   instanceof ContactMailer
        )
        {
            throw new InvalidArgumentException( static::class . ' needs its counters, its images, its checks and its mailer.' ) ;
        }

        $this->contactCounters = $counters ;
        $this->contactImage    = $image ;
        $this->contactInput    = $input ;
        $this->contactLimit    = self::positive( $init[ self::LIMIT  ] ?? null , self::DEFAULT_LIMIT  ) ;
        $this->contactMailer   = $mailer ;
        $this->contactWindow   = self::positive( $init[ self::WINDOW ] ?? null , self::DEFAULT_WINDOW ) ;
    }

    use AnswerRefusalTrait { answer as private answerRefusal ; }

    use CurrentUserTrait       ,
        MediaReceiveTrait      ,
        RateLimitResponseTrait ;

    /**
     * The option of what counts the messages of each person : a {@see RateLimitStore}, or its service in the container.
     */
    public const string COUNTERS = 'counters' ;

    /**
     * How many messages a person writes in a window, when nothing says otherwise.
     */
    public const int DEFAULT_LIMIT = 5 ;

    /**
     * How long a window lasts, in seconds, when nothing says otherwise : an hour.
     */
    public const int DEFAULT_WINDOW = 3600 ;

    /**
     * The option of what prepares the images : a {@see ContactImage}, or its service in the container.
     */
    public const string IMAGE = 'image' ;

    /**
     * The option of the checks : a {@see ContactInput}, or its service in the container.
     */
    public const string INPUT = 'input' ;

    /**
     * The option of how many messages a person writes in a window : {@see self::DEFAULT_LIMIT} when it is not a number above 0.
     */
    public const string LIMIT = 'limit' ;

    /**
     * The option of what sends the messages : a {@see ContactMailer}, or its service in the container.
     */
    public const string MAILER = 'mailer' ;

    /**
     * The option of how long a window lasts, in seconds : {@see self::DEFAULT_WINDOW} when it is not a number above 0.
     */
    public const string WINDOW = 'window' ;

    /**
     * What tells the messages from the other calls that are counted.
     */
    private const string COUNTER_SCOPE = 'contact' ;

    /**
     * What counts the messages of each person.
     */
    private readonly RateLimitStore $contactCounters ;

    /**
     * What prepares the images.
     */
    private readonly ContactImage $contactImage ;

    /**
     * The checks of what a request tells.
     */
    private readonly ContactInput $contactInput ;

    /**
     * How many messages a person writes in a window.
     */
    private readonly int $contactLimit ;

    /**
     * What sends the messages.
     */
    private readonly ContactMailer $contactMailer ;

    /**
     * How long a window lasts, in seconds.
     */
    private readonly int $contactWindow ;

    /**
     * Sends a message to the administrators : `POST /contact`.
     *
     * @param Request|null         $request  The request.
     * @param Response|null        $response The response.
     * @param array<string, mixed> $args     Unused, kept for the signature of a route.
     * @param array<string, mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed `204`, or why the message does not leave.
     *
     * @throws Throwable When the account cannot be read, or the mail cannot be written.
     */
    public function post( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        return $this->answer( $request , $response , function() use ( $request , $response ) :mixed
        {
            $account = $this->accountOf( $request ) ;
            $message = $this->contactInput->message( $this->bodyOf( $request ) ) ;
            $file    = self::imageOf( $request ) ;

            $this->contactMailer->recipientsOf( $message->kind ) ; // nothing is examined for a message nobody receives

            if( $file !== null && $file->getError() !== UPLOAD_ERR_OK )
            {
                return $this->refuseUpload( $request , $response , $file->getError() ) ;
            }

            $image    = $file === null ? null : $this->prepare( $file , $account->{ Schema::_KEY } ) ;
            $decision = enforceRateLimit( $request , $this->contactCounters ,
            [
                RateLimitOption::KEY    => $account->{ Schema::_KEY } ,
                RateLimitOption::LIMIT  => $this->contactLimit ,
                RateLimitOption::SCOPE  => self::COUNTER_SCOPE ,
                RateLimitOption::WINDOW => $this->contactWindow ,
            ]) ;

            if( !$decision->allowed )
            {
                return $this->tooManyRequests( $decision->limit , $decision->reset ) ;
            }

            $this->contactMailer->send( $message , $account , $image ) ;

            return $response?->withStatus( HttpStatusCode::NO_CONTENT ) ;
        }) ;
    }

    /**
     * Answers a request, or tells why it is refused, an image or a mail that does not leave among the reasons.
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
        catch( ContactRefusedException $exception )
        {
            $options = [ Output::REASON => $exception->reason ] ;

            return $this->fail( $request , $response , $exception->status , $exception->getMessage() , $options ) ;
        }
    }

    /**
     * Reads the account of who writes : its key, its address and its names, and nothing else.
     *
     * @param Request|null $request The request.
     *
     * @return object
     *
     * @throws Error403  When no account of a person writes : a machine has none.
     * @throws Throwable When the base cannot be read.
     */
    private function accountOf( ?Request $request ) :object
    {
        $identifier = $this->getCurrentUserId( $request ) ;

        $account = $identifier === null || $identifier === '' ? null : $this->usersModel?->get
        ([
            Arango::KEY          => Schema::IDENTIFIER ,
            Arango::QUERY_FIELDS =>
            [
                Schema::_KEY        => Filter::DEFAULT ,
                Schema::EMAIL       => Filter::DEFAULT ,
                Schema::FAMILY_NAME => Filter::DEFAULT ,
                Schema::GIVEN_NAME  => Filter::DEFAULT ,
                Schema::NAME        => Filter::DEFAULT ,
            ] ,
            Arango::VALUE        => $identifier ,
        ]) ;

        return is_object( $account ) && is_string( $account->{ Schema::_KEY } ?? null )
             ? $account
             : throw new Error403( 'Only the account of a person writes to the administrators' ) ;
    }

    /**
     * Returns the image a form holds.
     *
     * @param Request|null $request The request.
     *
     * @return UploadedFileInterface|null Null when there is none.
     *
     * @throws InvalidFieldsException When the form holds several files, or one under another name.
     */
    private static function imageOf( ?Request $request ) :?UploadedFileInterface
    {
        $files  = $request?->getUploadedFiles() ?? [] ;
        $errors = [] ;

        foreach( $files as $name => $file )
        {
            if( $name !== ContactField::FILE )
            {
                $errors[ $name ] = sprintf( '%s is not expected here' , $name ) ;
            }
            else if( !$file instanceof UploadedFileInterface )
            {
                $errors[ $name ] = sprintf( '%s must be one image' , $name ) ;
            }
        }

        return $errors === [] ? self::uploadedFile( $request , ContactField::FILE ) : throw new InvalidFieldsException( $errors ) ;
    }

    /**
     * Keeps a setting that is a number above 0.
     *
     * @param mixed $value   The setting.
     * @param int   $default What takes its place otherwise.
     *
     * @return int
     */
    private static function positive( mixed $value , int $default ) :int
    {
        return is_int( $value ) && $value > 0 ? $value : $default ;
    }

    /**
     * Receives an image, and prepares it. Its file is removed, whatever happens.
     *
     * @param UploadedFileInterface $file   The image.
     * @param string                $sender The key of the account that sends it.
     *
     * @return string The JPEG to join.
     *
     * @throws Throwable When the image is refused, or cannot be received.
     */
    private function prepare( UploadedFileInterface $file , string $sender ) :string
    {
        $temporary = self::temporaryFile() ;

        try
        {
            $file->moveTo( $temporary ) ;

            return $this->contactImage->prepare( $temporary , $sender ) ;
        }
        finally
        {
            if( is_file( $temporary ) )
            {
                unlink( $temporary ) ;
            }
        }
    }
}
