<?php

namespace oihana\api\init ;

use Closure;

use Middlewares\TrailingSlash;

use oihana\api\middlewares\AcceptMimeTypes;
use oihana\api\middlewares\AuditLog;
use oihana\api\middlewares\Authorized;
use oihana\api\middlewares\CheckJwtAuthentication;
use oihana\api\middlewares\ClientIp;
use oihana\api\middlewares\ConditionalRequest;
use oihana\api\middlewares\Cors;
use oihana\api\middlewares\Idempotency;
use oihana\api\middlewares\LogStatus;
use oihana\api\middlewares\MaxBodySize;
use oihana\api\middlewares\MultipartBodyParsing;
use oihana\api\middlewares\RateLimit;
use oihana\api\middlewares\ResponseTime;
use oihana\api\middlewares\Retired;
use oihana\api\middlewares\SecurityHeaders;
use oihana\api\middlewares\ServiceAccessLog;
use oihana\api\middlewares\ServicePagination;
use oihana\api\middlewares\ServiceRateLimit;
use oihana\api\middlewares\TrustedHosts;
use oihana\api\middlewares\UnderMaintenance;

use Psr\Container\ContainerInterface;

use Slim\App;
use Slim\HttpCache\Cache;
use Slim\Middleware\BodyParsingMiddleware;
use Slim\Middleware\ErrorMiddleware;
use Slim\Middleware\RoutingMiddleware;
use Slim\Views\Twig;
use Slim\Views\TwigMiddleware;

/**
 * The application middleware stack, in reading order : from the outermost layer — the first to
 * see the request and the last to see the response — to the innermost one.
 *
 * 🚨 Slim wraps the whole stack on every `add()`, so the **last** middleware added is the
 * **outermost** (`Slim\MiddlewareDispatcher::addMiddleware()`). Writing the `add()` calls in
 * reading order inverts the chain : that is how `SecurityHeaders`, `ResponseTime`,
 * `TrustedHosts` and `ClientIp` ended up at its very centre, where no client address reached
 * the rate limiter, the audit trail or the service IP allowlist. The stack is therefore
 * declared here in reading order, and {@see initMiddlewares()} adds it backwards.
 *
 * Each entry is keyed by the middleware class. Its value is either the class name, resolved by
 * the container when the first request comes in, or a closure that registers a middleware Slim
 * builds itself. A closure is never handed to `App::add()` : Slim would take it for a callable
 * middleware.
 *
 * The ordering invariants are pinned by `tests\oihana\api\init\ApplicationMiddlewaresTest`.
 *
 * @param App<ContainerInterface|null> $app The Slim application the closures register on.
 *
 * @return array<class-string, class-string|Closure> The stack, outermost first.
 */
function applicationMiddlewares( App $app ) :array
{
    return
    [
        // Above the error middleware : the 404, 405 and 500 it produces carry the headers too.
        SecurityHeaders::class        => SecurityHeaders::class ,
        ResponseTime::class           => ResponseTime::class ,

        // 🚨 Above the error middleware and every layer that answers on its own : an answer that
        // skips Cors carries no Access-Control-Allow-Origin, and the browser turns it into a network
        // error — a 404, 405, 413 or 500 the client cannot read, and a queue that thinks it is offline.
        // Above routing too, which would answer 405 to a preflight on a route declaring no OPTIONS.
        Cors::class                   => Cors::class ,

        ErrorMiddleware::class        => ErrorMiddleware::class ,

        TrustedHosts::class           => TrustedHosts::class ,

        // Before every reader of the client address : RateLimit, CheckJwtAuthentication, AuditLog.
        ClientIp::class               => ClientIp::class ,

        // Before every reader of the body : RateLimit hashes the raw body of the public auth routes.
        MaxBodySize::class            => MaxBodySize::class ,

        // 🚨 Right under MaxBodySize, before every reader of the body : request_parse_body() reads the body itself,
        // and returns nothing — without any error — once RateLimit or BodyParsingMiddleware has read it.
        // Under MaxBodySize, so an oversized body is refused before PHP writes its files to the disk.
        MultipartBodyParsing::class   => MultipartBodyParsing::class ,

        TrailingSlash::class          => fn() => $app->add( new TrailingSlash()->redirect() ) ,
        RoutingMiddleware::class      => fn() => $app->addRoutingMiddleware() ,
        TwigMiddleware::class         => fn() => $app->add( TwigMiddleware::createFromContainer( $app , Twig::class ) ) ,

        Retired::class                => Retired::class ,
        UnderMaintenance::class       => UnderMaintenance::class ,
        // 🔑 Above every layer that refuses a service account : RateLimit and ServiceRateLimit (429),
        // CheckJwtAuthentication (401, 403, 503), ServicePagination (400), Authorized (403), and the controllers. It reads which
        // service called from the ServiceCall they fill. Under routing : it writes the route template.
        ServiceAccessLog::class       => ServiceAccessLog::class ,
        RateLimit::class              => RateLimit::class ,
        AcceptMimeTypes::class        => AcceptMimeTypes::class ,
        CheckJwtAuthentication::class => CheckJwtAuthentication::class ,

        // 🚨 Inside CheckJwtAuthentication : the quota of a service is counted once its token is
        // verified, never before (ANOMALIES A-053). Above ServicePagination : over its quota, a
        // service is answered 429 before its page is read.
        ServiceRateLimit::class       => ServiceRateLimit::class ,

        // Inside CheckJwtAuthentication, which tells a service account apart : a page out of its
        // bounds is refused before the body is parsed or anything is read.
        ServicePagination::class      => ServicePagination::class ,

        // AuditLog reads the identity, the parsed body and the Casbin refusals of Authorized.
        BodyParsingMiddleware::class  => fn() => $app->addBodyParsingMiddleware() ,
        AuditLog::class               => AuditLog::class ,
        Authorized::class             => Authorized::class ,
        // Idempotency inside Authorized : a replay goes through the permissions again, and a
        // 401 / 403 never touches the store. It reads the identity and the parsed body.
        Idempotency::class            => Idempotency::class ,

        // ConditionalRequest inside Cache : its `private, no-cache` pre-empts the `no-store` of Cache.
        Cache::class                  => Cache::class ,
        ConditionalRequest::class     => ConditionalRequest::class ,

        LogStatus::class              => LogStatus::class ,
    ] ;
}
