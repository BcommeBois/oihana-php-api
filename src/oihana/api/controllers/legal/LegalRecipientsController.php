<?php

namespace oihana\api\controllers\legal ;

use InvalidArgumentException ;
use ReflectionException ;
use Throwable ;

use DI\Container ;
use DI\DependencyException ;
use DI\NotFoundException ;

use oihana\api\legal\LegalInput ;
use oihana\api\legal\LegalRecipients ;
use oihana\api\legal\LegalReminders ;
use oihana\controllers\traits\prepare\PrepareLimit ;
use oihana\controllers\traits\prepare\PrepareSearch ;
use oihana\enums\Boolean ;
use oihana\enums\Output ;
use oihana\exceptions\http\Error400 ;
use oihana\exceptions\http\Error403 ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;
use Psr\Http\Message\ResponseInterface as Response ;
use Psr\Http\Message\ServerRequestInterface as Request ;

use xyz\oihana\schema\legal\LegalRecipient ;

use function oihana\controllers\helpers\getQueryParam ;
use function oihana\core\container\resolveDependency ;

/**
 * The routes by which who follows a text knows who has not answered, and reminds them.
 *
 * | Route | Method |
 * |---|---|
 * | `GET /legal/{id}/recipients`         | {@see self::list()}         |
 * | `GET /legal/{id}/recipients/summary` | {@see self::summary()}      |
 * | `POST /legal/{id}/reminders`         | {@see self::postReminder()} |
 *
 * The text is found whatever the roles of the caller : the routes decide who may ask. {@see LegalController} tells the refusals ;
 * besides, `409` with `legal_document_retired` refuses to remind anybody of a retired text.
 *
 * @package oihana\api\controllers\legal
 * @author  Marc Alcaraz
 */
class LegalRecipientsController extends LegalController
{
    /**
     * Creates the controller.
     *
     * @param Container            $container The DI container.
     * @param array<string, mixed> $init      The options of {@see LegalController}, with {@see self::RECIPIENTS} and
     *                                        {@see self::REMINDERS}.
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws InvalidArgumentException When what lists the persons, what reminds them, or an option of {@see LegalController}, is
     *                                  missing.
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function __construct( Container $container , array $init = [] )
    {
        parent::__construct( $container , $init ) ;

        $recipients = resolveDependency( $init[ self::RECIPIENTS ] ?? null , $container ) ;
        $reminders  = resolveDependency( $init[ self::REMINDERS  ] ?? null , $container ) ;

        if( !$recipients instanceof LegalRecipients || !$reminders instanceof LegalReminders )
        {
            throw new InvalidArgumentException( static::class . ' needs what lists the persons, and what reminds them.' ) ;
        }

        $this->recipients = $recipients ;
        $this->reminders  = $reminders ;
    }

    use PrepareLimit  ,
        PrepareSearch ;

    /**
     * The parameter that asks for the persons who came at least once (`?activated=true`), or for those who never did.
     */
    public const string ACTIVATED = LegalRecipient::ACTIVATED ;

    /**
     * The parameter that asks for the persons the text waits for (`?pending=true`), or for the others.
     */
    public const string PENDING = LegalRecipient::PENDING ;

    /**
     * The option of what lists the persons : a {@see LegalRecipients}, or its service in the container.
     */
    public const string RECIPIENTS = 'recipients' ;

    /**
     * The option of what reminds them : a {@see LegalReminders}, or its service in the container.
     */
    public const string REMINDERS = 'reminders' ;

    /**
     * What lists the persons a text is for.
     */
    protected readonly LegalRecipients $recipients ;

    /**
     * What reminds them.
     */
    protected readonly LegalReminders $reminders ;

    /**
     * Reads the persons a text is for, by their names : `GET /legal/{id}/recipients`.
     *
     * `?pending=`, `?activated=` and `?search=` keep some of them, `?limit=` and `?offset=` give a page. `total` counts those that
     * are kept, on every page. `400` refuses a `pending` or an `activated` that is neither true nor false : everybody would be
     * given in place of some.
     *
     * @param Request|null         $request  The request.
     * @param Response|null        $response The response.
     * @param array<string, mixed> $args     The arguments of the route : `id`, the short name of the text.
     * @param array<string, mixed> $init     The values the route gives to the parameters when the request does not.
     *
     * @return mixed The persons.
     *
     * @throws Throwable When the base cannot be read.
     */
    public function list( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        return $this->answer( $request , $response , function() use ( $request , $response , $args , $init ) :mixed
        {
            $params    = [] ;
            $name      = $this->nameOf( $args ) ;
            $pending   = $this->choiceOf( $request , $init , $params , self::PENDING   ) ;
            $activated = $this->choiceOf( $request , $init , $params , self::ACTIVATED ) ;
            $search    = $this->prepareSearch( $request , $init , $params ) ;
            $limit     = max( 1 , $this->prepareLimit( $request , $init , $params , LegalRecipients::LIMIT ) ) ;
            $offset    = $this->prepareOffset( $request , $init , $params ) ;

            $persons = $this->recipients->list( $name , $pending , $activated , $search , $limit , $offset ) ;

            return $this->success( $request , $response , $persons ,
            [
                Output::COUNT  => count( $persons ) ,
                Output::LIMIT  => $limit ,
                Output::OFFSET => $offset ,
                Output::PARAMS => $params ,
                Output::TOTAL  => $this->recipients->count( $name , $pending , $activated , $search ) ,
            ]) ;
        }) ;
    }

    /**
     * Reminds some of the persons a text waits for, by mail : `POST /legal/{id}/reminders`.
     *
     * The body names them :
     *
     * ```json
     * { "recipients" : [ "4242" , "4243" ] }
     * ```
     *
     * The answer tells who a mail is about to leave for, and who is left out, with the reason. {@see self::list()} tells later what
     * became of each mail.
     *
     * @param Request|null         $request  The request.
     * @param Response|null        $response The response.
     * @param array<string, mixed> $args     The arguments of the route : `id`, the short name of the text.
     * @param array<string, mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed What {@see LegalReminders::remind()} gives.
     *
     * @throws Throwable When the base cannot be read or written.
     */
    public function postReminder( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        return $this->answer( $request , $response , function() use ( $request , $response , $args , $init ) :mixed
        {
            $agent     = $this->callerOf( $request ) ?? throw new Error403( 'Only the account of a person sends a reminder' ) ;
            $persons   = $this->input->reminding( $this->bodyOf( $request ) )[ LegalInput::RECIPIENTS ] ;
            $reminding = $this->reminders->remind( $this->nameOf( $args ) , array_values( $persons ) , $agent ) ;

            return $this->success( $request , $response , $reminding ) ;
        }) ;
    }

    /**
     * Counts the persons a text is for, by where they are with it : `GET /legal/{id}/recipients/summary`.
     *
     * @param Request|null         $request  The request.
     * @param Response|null        $response The response.
     * @param array<string, mixed> $args     The arguments of the route : `id`, the short name of the text.
     * @param array<string, mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed What {@see LegalRecipients::summary()} gives.
     *
     * @throws Throwable When the base cannot be read.
     */
    public function summary( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        return $this->answer( $request , $response , function() use ( $request , $response , $args , $init ) :mixed
        {
            return $this->success( $request , $response , $this->recipients->summary( $this->nameOf( $args ) ) ) ;
        }) ;
    }

    /**
     * Reads a parameter that keeps some persons, those it is false for, or everybody when it is left out.
     *
     * @param Request|null         $request The request.
     * @param array<string, mixed> $init    The value the route gives when the request does not.
     * @param array<string, mixed> $params  The parameters the request gave, completed.
     * @param string               $name    The name of the parameter.
     *
     * @return bool|null `null` when it is left out.
     *
     * @throws Error400 When it is neither true nor false.
     */
    private function choiceOf( ?Request $request , array $init , array &$params , string $name ) :?bool
    {
        $value = getQueryParam( $request , $name ) ;

        if( $value === null || $value === '' )
        {
            return $init[ $name ] ?? null ;
        }

        $choice = filter_var( $value , FILTER_VALIDATE_BOOLEAN , FILTER_NULL_ON_FAILURE )
               ?? throw new Error400( sprintf( 'The %s parameter is true or false.' , $name ) ) ;

        $params[ $name ] = $choice ? Boolean::TRUE : Boolean::FALSE ;

        return $choice ;
    }
}
