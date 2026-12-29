<?php

namespace oihana\api\middlewares;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use oihana\api\enums\SensitiveBodyField;
use oihana\arango\auth\traits\models\AuditLogsModelTrait;
use oihana\arango\auth\traits\models\UsersModelTrait;
use oihana\arango\enums\Arango;
use oihana\arango\enums\Filter;
use oihana\controllers\Controller;
use oihana\enums\http\HttpMethod;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\http\RequestAttribute;

use org\iso\Iso8601Format;
use org\schema\constants\Schema;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler;

use ReflectionException;
use Throwable;

use xyz\oihana\schema\constants\Oihana;
use xyz\oihana\schema\enumerations\AuditActionType;

use function oihana\core\arrays\omit;

/**
 * Audit logging middleware.
 *
 * Logs the write operations that succeeded (POST, PATCH, PUT, DELETE) and the
 * rejected requests (403) to an ArangoDB audit_logs collection. Signing in and
 * out is not logged here : the sessions tell it.
 *
 * The user is told by their ArangoDB _key and Zitadel identifier, never by a
 * name or an email. The row still holds personal data : the IP of the request,
 * and what the body of a write holds.
 *
 * 🚨 The body of a write is copied into `object` **without its secret fields**
 * ({@see self::DEFAULT_SENSITIVE_FIELDS}) : a password or a verification code
 * must never land in the audit trail, whatever the route. A route may take another field that must not be kept, as the
 * address of someone without an account : {@see self::PATH_SENSITIVE_FIELDS}. The body of a refused write is not kept.
 *
 * @package oihana\api\middlewares
 * @author  Marc Alcaraz
 */
class AuditLog extends Controller implements MiddlewareInterface
{
    use AuditLogsModelTrait ,
        UsersModelTrait     ;

    /**
     * Creates a new AuditLog instance.
     *
     * @param Container $container The DI container reference.
     * @param array     $init      Supports:
     *                             - {@see self::AUDIT_LOGS_MODEL}: Documents model for audit_logs
     *                             - {@see self::USERS_MODEL}: Documents model for users (resolve _key from identifier)
     *                             - {@see self::ENABLED}: bool
     *                             - {@see self::EXCLUDE_PATHS}: list of glob patterns
     *                             - {@see self::PATH_SENSITIVE_FIELDS}: body fields removed too, by glob pattern of path
     *                             - {@see self::PURGE_AFTER}: int (days)
     *                             - {@see self::SENSITIVE_FIELDS}: body fields removed before storage
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function __construct( Container $container , array $init = [] )
    {
        parent::__construct( $container , $init ) ;

        $this->initializeAuditLogsModel( $init , $container ) ;
        $this->initializeUsersModel    ( $init , $container ) ;

        $this->enabled      = (bool) ( $init[ self::ENABLED ] ?? false ) ;
        $this->purgeAfter   = (int) ( $init[ self::PURGE_AFTER ] ?? 0 ) ;
        $this->excludePaths = $init[ self::EXCLUDE_PATHS ] ?? [] ;

        $sensitiveFields       = $init[ self::SENSITIVE_FIELDS ] ?? null ;
        $this->sensitiveFields = is_array( $sensitiveFields )
                               ? array_values( array_filter( $sensitiveFields , is_string( ... ) ) )
                               : self::DEFAULT_SENSITIVE_FIELDS ;

        $pathSensitiveFields = $init[ self::PATH_SENSITIVE_FIELDS ] ?? null ;

        foreach( is_array( $pathSensitiveFields ) ? $pathSensitiveFields : [] as $pattern => $fields )
        {
            $this->pathSensitiveFields[ (string) $pattern ] = is_array( $fields ) ? array_values( array_filter( $fields , is_string( ... ) ) ) : [] ;
        }
    }

    /**
     * The request body fields removed from the audited copy of a write.
     */
    public const array DEFAULT_SENSITIVE_FIELDS =
    [
        SensitiveBodyField::CODE              ,
        SensitiveBodyField::CURRENT_PASSWORD  ,
        SensitiveBodyField::NEW_PASSWORD      ,
        SensitiveBodyField::PASSWORD          ,
        SensitiveBodyField::VERIFICATION_CODE ,
    ] ;

    /**
     * Initialization key for the enabled flag.
     */
    public const string ENABLED = 'enabled' ;

    /**
     * Initialization key for excluded path patterns (glob-style, e.g. '/logs*').
     */
    public const string EXCLUDE_PATHS = 'excludePaths' ;

    /**
     * Initialization key for the body fields removed on some paths only, on top of the {@see self::SENSITIVE_FIELDS} : the
     * lists of fields, by pattern of path (glob-style, e.g. '/medias/*').
     */
    public const string PATH_SENSITIVE_FIELDS = 'pathSensitiveFields' ;

    /**
     * Initialization key for the purge delay in days (0 = no purge).
     */
    public const string PURGE_AFTER = 'purgeAfter' ;

    /**
     * The field of an activity holding the day ArangoDB purges it, read by the TTL index of the
     * audit collection.
     */
    public const string PURGE_AT = 'purgeAt' ;

    /**
     * Initialization key for the body fields removed before storage (defaults to {@see self::DEFAULT_SENSITIVE_FIELDS}).
     */
    public const string SENSITIVE_FIELDS = 'sensitiveFields' ;

    /**
     * Whether audit logging is enabled.
     */
    protected bool $enabled = false ;

    /**
     * Path patterns to exclude from audit logging (glob-style).
     *
     * @var string[]
     */
    protected array $excludePaths = [] ;

    /**
     * The body fields removed on some paths only, by pattern of path.
     *
     * @var array<string, list<string>>
     */
    protected array $pathSensitiveFields = [] ;

    /**
     * Number of days before an audit log is eligible for TTL purge (0 = no purge).
     */
    protected int $purgeAfter = 0 ;

    /**
     * The body fields removed from the audited copy of a write.
     *
     * @var array<int, string>
     */
    protected array $sensitiveFields = self::DEFAULT_SENSITIVE_FIELDS ;

    /**
     * Process an incoming request and log auditable events.
     *
     * @param Request        $request Incoming PSR-7 request.
     * @param RequestHandler $handler Next request handler.
     *
     * @return ResponseInterface The resulting response.
     */
    public function process( Request $request , RequestHandler $handler ) :ResponseInterface
    {
        $response = $handler->handle( $request ) ;

        if( !$this->enabled || !$this->auditLogsModel )
        {
            return $response ;
        }

        try
        {
            $method = $request->getMethod() ;
            $status = $response->getStatusCode() ;
            $path   = $request->getUri()->getPath() ;

            // Skip OPTIONS and non-auditable requests
            if( $method === HttpMethod::OPTIONS )
            {
                return $response ;
            }

            // Skip excluded paths
            if( $this->isExcluded( $path ) )
            {
                return $response ;
            }

            // Determine if this event should be logged
            $actionType = $this->resolveActionType( $method , $path , $status ) ;

            if( $actionType === null )
            {
                return $response ;
            }

            // Resolve user identity
            $userId    = $request->getAttribute( RequestAttribute::USER_ID ) ;
            $agentKey  = null ;

            if( $userId && $this->usersModel )
            {
                $user = $this->usersModel->get
                ([
                    Arango::KEY          => Schema::IDENTIFIER ,
                    Arango::QUERY_FIELDS => [ Schema::_KEY => Filter::DEFAULT ] ,
                    Arango::VALUE        => $userId ,
                ]) ;

                $agentKey = $user->_key ?? null ;
            }

            // Extract resource info from path
            $segments   = array_values( array_filter( explode( '/' , $path ) ) ) ;
            $resource   = $segments[0] ?? null ;
            $resourceId = $segments[1] ?? null ;

            // Build the audit document
            $doc =
            [
                Schema::ADDITIONAL_TYPE => $actionType ,
                Schema::AGENT           => $agentKey ,
                Schema::IDENTIFIER      => $userId ,
                Oihana::IP              => ClientIp::from( $request ) ,
                Oihana::METHOD          => $method ,
                Oihana::PATH            => $path ,
                Oihana::RESOURCE        => $resource ,
                Oihana::RESOURCE_ID     => $resourceId ,
                Oihana::STATUS_CODE     => $status ,
            ] ;

            // Set purgeAt for TTL auto-deletion (if configured)
            if( $this->purgeAfter > 0 )
            {
                $doc[ self::PURGE_AT ] = gmdate( Iso8601Format::DATE_TIME_ZULU , time() + ( $this->purgeAfter * 86400 ) ) ;
            }

            // The body of a write that was done. A refused one wrote nothing : who, what and when are enough.
            if( $actionType !== AuditActionType::REJECT && in_array( $method , [ HttpMethod::POST , HttpMethod::PATCH , HttpMethod::PUT ] , true ) )
            {
                $body = $request->getParsedBody() ;

                if( is_array( $body ) )
                {
                    $doc[ Schema::OBJECT ] = omit( $body , $this->sensitiveFieldsOf( $path ) ) ;
                }
            }

            $this->auditLogsModel->insert([ Arango::DOC => $doc ]) ;
        }
        catch( Throwable $e )
        {
            // Never let audit logging break the request
            $this->logger?->warning( "Audit log failed: " . $e->getMessage() ) ;
        }

        return $response ;
    }

    // =========================================================================
    // Private
    // =========================================================================

    /**
     * Checks if a path matches any excluded pattern.
     *
     * Supports glob-style patterns with '*' wildcard.
     * Examples: '/logs*' matches '/logs', '/logs/file.log', '/logs/2026/01'
     *
     * @param string $path The request path.
     *
     * @return bool True if the path should be excluded from audit logging.
     */
    private function isExcluded( string $path ) :bool
    {
        return array_any( $this->excludePaths , fn( string $pattern ) :bool => fnmatch( $pattern , $path ) ) ;
    }

    /**
     * Determine the audit action type based on the request.
     *
     * @param string $method The HTTP method.
     * @param string $path   The request path.
     * @param int    $status The response status code.
     *
     * @return string|null The AuditActionType constant, or null if not auditable.
     */
    private function resolveActionType( string $method , string $path , int $status ) :?string
    {
        // 403 Forbidden → always log as reject
        if( $status === HttpStatusCode::FORBIDDEN )
        {
            return AuditActionType::REJECT ;
        }

        // Skip auth events (login/logout sessions are managed by Zitadel)

        // Only log successful write operations
        if( $status >= HttpStatusCode::BAD_REQUEST )
        {
            return null ;
        }

        // Edge operations (path with 4+ segments like /roles/{id}/permissions/{targetId})
        $isEdge = count( array_filter( explode( '/' , $path ) ) ) >= 4 ;

        return match( $method )
        {
            HttpMethod::DELETE                  => AuditActionType::DELETE ,
            HttpMethod::PATCH , HttpMethod::PUT => AuditActionType::UPDATE ,
            HttpMethod::POST                    => $isEdge ? AuditActionType::ADD : AuditActionType::CREATE ,
            default                             => null ,
        } ;
    }

    /**
     * Returns the body fields removed from the audited copy of a write on a path.
     *
     * @param string $path The request path.
     *
     * @return list<string>
     */
    private function sensitiveFieldsOf( string $path ) :array
    {
        $fields = $this->sensitiveFields ;

        foreach( $this->pathSensitiveFields as $pattern => $others )
        {
            if( fnmatch( $pattern , $path ) )
            {
                array_push( $fields , ...$others ) ;
            }
        }

        return array_values( $fields ) ;
    }
}
