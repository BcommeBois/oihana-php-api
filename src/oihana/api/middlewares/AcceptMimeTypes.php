<?php

namespace oihana\api\middlewares;

use oihana\files\enums\FileMimeType;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler;

use function oihana\middleware\helpers\negotiation\negotiateFormat;

/**
 * Resolves the response format the client asks for and exposes it as the
 * `format` request attribute.
 *
 * The work is done by {@see \oihana\middleware\helpers\negotiation\negotiateFormat()}
 * from `oihana/php-middleware`, in two steps :
 *
 * 1. **`Accept` header** — negotiated against the media types of
 *    {@see self::FORMAT_BY_MIME}, honouring q-values, surrounding whitespace
 *    and the `*​/*` and `type/*` wildcards (RFC 7231 §5.3), then mapped back to
 *    its short token (`json` / `csv` / `xml`).
 * 2. **`?format=` query parameter** — an explicit override that wins over the
 *    negotiation, **only when its value is one of those tokens**. An unknown
 *    value is ignored : the negotiated token stands, or `null` when there is
 *    none.
 *
 * ⚠️ No controller reads the `format` attribute yet : the API answers JSON
 * whatever it holds. The attribute is ready for the day an export needs it.
 *
 * @package oihana\api\middlewares
 */
class AcceptMimeTypes implements MiddlewareInterface
{
    /**
     * Short format token for CSV.
     */
    public const string CSV = 'csv' ;

    /**
     * The 'format' request-attribute / query-parameter key.
     */
    public const string FORMAT = 'format' ;

    /**
     * Short format token for JSON.
     */
    public const string JSON = 'json' ;

    /**
     * Short format token for XML.
     */
    public const string XML = 'xml' ;

    /**
     * Maps each negotiable media type to its short format token. The key
     * order is also the server preference order used to break q-value ties
     * (JSON first — the API's primary format, picked for a bare `*​/*`).
     *
     * @var array<string,string>
     */
    private const array FORMAT_BY_MIME =
    [
        FileMimeType::JSON => self::JSON ,
        FileMimeType::CSV  => self::CSV  ,
        FileMimeType::XML  => self::XML  ,
    ] ;

    /**
     * Posts the resolved format token — or `null` — as the `format` request attribute.
     *
     * @param Request        $request
     * @param RequestHandler $handler
     *
     * @return Response
     */
    public function process( Request $request , RequestHandler $handler ) : Response
    {
        $format = negotiateFormat( $request , self::FORMAT_BY_MIME , self::FORMAT ) ;

        return $handler->handle( $request->withAttribute( self::FORMAT , $format ) ) ;
    }
}
