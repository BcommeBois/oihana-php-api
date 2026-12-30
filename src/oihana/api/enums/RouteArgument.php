<?php

namespace oihana\api\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * The names of the route placeholders the controllers read from `$args`, beside `Param::ID`.
 *
 * The application declares the routes (`/users/{id}/sessions/{sessionId}`…) : these names are the
 * contract between its paths and the controllers that read them.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\enums
 */
class RouteArgument
{
    use ConstantsTrait ;

    /**
     * `{activityId}` — the key of an activity of the audit.
     */
    public const string ACTIVITY_ID = 'activityId' ;

    /**
     * `{media}` — the key of a media a help guide shows.
     */
    public const string MEDIA = 'media' ;

    /**
     * `{revision}` — the key of a content of a help guide published before.
     */
    public const string REVISION = 'revision' ;

    /**
     * `{serviceId}` — the key of a service account.
     */
    public const string SERVICE_ID = 'serviceId' ;

    /**
     * `{sessionId}` — the key of a session.
     */
    public const string SESSION_ID = 'sessionId' ;

    /**
     * `{version}` — the number of a version of a text people read or accept.
     */
    public const string VERSION = 'version' ;
}
