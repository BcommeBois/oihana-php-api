<?php

namespace oihana\api\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * The resources an activity of the audit names.
 *
 * `AuditLog` records the first segment of the path a request reached as the `resource` of its
 * activity : these values are those segments, read back by the routes that list the activities
 * of one resource.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\enums
 */
class AuditResource
{
    use ConstantsTrait ;

    /**
     * The media library — `/medias/…` ; its storages, changed by the command, too.
     */
    public const string MEDIAS = 'medias' ;

    /**
     * The roles — `/roles/…` ; their permissions, changed by the command, too.
     */
    public const string ROLES = 'roles' ;

    /**
     * The service accounts — `/services/…`.
     */
    public const string SERVICES = 'services' ;

    /**
     * The user accounts — `/users/…`.
     */
    public const string USERS = 'users' ;
}
