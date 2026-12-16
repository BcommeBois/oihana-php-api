<?php

namespace oihana\api\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * The fields of a line of the log of the service accounts (M2M), written by
 * {@see \oihana\api\middlewares\ServiceAccessLog} in its context.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\enums
 */
class ServiceLogField
{
    use ConstantsTrait ;

    /**
     * The number of documents of a list, read in the envelope of the response.
     */
    public const string COUNT = 'count' ;

    /**
     * The class of the exception that stopped the request — never its message.
     */
    public const string EXCEPTION = 'exception' ;

    /**
     * The address of the caller.
     */
    public const string IP = 'ip' ;

    /**
     * The duration of the request, in milliseconds.
     */
    public const string MS = 'ms' ;

    /**
     * The name of the service.
     */
    public const string NAME = 'name' ;

    /**
     * The query string, cut and with its secret parameters masked.
     */
    public const string QUERY = 'query' ;

    /**
     * The reason of a refusal, read in the body of the response.
     */
    public const string REASON = 'reason' ;

    /**
     * The template of the route (`/products/:id`).
     */
    public const string ROUTE = 'route' ;

    /**
     * The `_key` of the service.
     */
    public const string SERVICE = 'service' ;

    /**
     * The total of a list, read in the envelope of the response.
     */
    public const string TOTAL = 'total' ;

    /**
     * Whether the token naming the service was verified by the API.
     */
    public const string VERIFIED = 'verified' ;
}
