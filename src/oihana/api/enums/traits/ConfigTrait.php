<?php

namespace oihana\api\enums\traits;

use oihana\reflect\traits\ConstantsTrait;

trait ConfigTrait
{
    use AlertsConfigTrait ,
        AuthConfigTrait   ,
        ConstantsTrait    ,
        EmailsTrait       ,
        SMTPTrait         ;

    public const string API                     = 'api' ;
    public const string APP                     = 'app' ;
    public const string BACKUPS                 = 'backups' ;
    public const string BASE_URL                = 'baseUrl' ;
    public const string CACHE                   = 'cache' ;
    public const string CONFIG                  = 'config' ;
    public const string CONFIG_GROUP            = 'configGroup' ;
    public const string CONFIG_MODE             = 'configMode' ;
    public const string DEBUG                   = 'debug' ;
    public const string DESCRIPTION             = 'description' ;
    public const string DIR                     = 'dir' ;
    public const string DUMPS                   = 'dumps' ;
    public const string ERRORS                  = 'errors' ;
    public const string JSON_PRETTY_PRINT       = 'jsonPrettyPrint' ;
    public const string LANGUAGES               = 'languages' ;
    public const string LOGGABLE                = 'loggable' ;
    public const string LOGGER                  = 'logger' ;
    public const string MAINTENANCE             = 'maintenance' ;
    public const string MAINTENANCE_RETRY_AFTER = 'maintenanceRetryAfter' ;
    public const string MANIFEST                = 'manifest' ;
    public const string MEMORY_LIMIT            = 'memoryLimit' ;
    public const string NAME                    = 'name' ;
    public const string NEXT                    = 'next' ;
    public const string PAGINATION              = 'pagination' ;
    public const string PATH                    = 'path' ;
    public const string RETIRED                 = 'retired' ;
    public const string SETTINGS                = 'settings' ;
    public const string STATUS                  = 'status' ;
    public const string TIMEZONE                = 'timezone' ;
    public const string TWIG                    = 'twig' ;
    public const string VERSION                 = 'version' ;
    public const string WHOOPS                  = 'whoops' ;
}