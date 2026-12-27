<?php

namespace oihana\api\medias\interfaces ;

/**
 * Tells which service (M2M) makes the request, once the application has checked who it is.
 *
 * @package oihana\api\medias\interfaces
 * @author  Marc Alcaraz
 */
interface MediaCaller
{
    /**
     * The `_key` of the service that calls.
     *
     * @return string|null Null for any other caller, and for a service whose identity is not checked yet.
     */
    public function verifiedKey() :?string ;
}
