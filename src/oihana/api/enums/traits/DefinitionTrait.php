<?php

namespace oihana\api\enums\traits;

trait DefinitionTrait
{
    // ------- Auth / Casbin

    public const string AUTH_ROLES            = 'auth:roles'           ;
    public const string CASBIN_ADAPTER        = 'casbin:adapter'       ;
    public const string CASBIN_ENFORCER       = 'casbin:enforcer'      ;
    public const string CASBIN_POLICY_VERSION = 'casbin:policyVersion' ;

    // ------- Core

    public const string API_PATH          = 'apiPath' ;
    public const string APP_PATH          = 'appPath' ;
    public const string API               = 'api' ;
    public const string ARANGO_ANALYZERS  = 'arangoAnalyzers' ;
    public const string ARANGO_INDEXES    = 'arangoIndexes' ;
    public const string ARANGO_MODELS     = 'arangoModels' ;
    public const string BACKUPS           = 'backups' ;
    public const string BASE_URL          = 'baseUrl' ;
    public const string CACHE_MEMCACHED   = 'cache:memcached' ;
    public const string CACHE_MEMORY      = 'cache:memory' ;
    public const string CSRF              = 'csrf' ;
    public const string COMMANDS          = 'commands' ;
    public const string CONFIG            = 'config' ;
    public const string CONFIG_PATH       = 'configPath' ;
    public const string CONSOLE           = 'console' ;
    public const string DEBUG             = 'debug' ;
    public const string DUMPS             = 'dumps' ;
    public const string EAGERS            = 'eagers' ;
    public const string ERRORS            = 'errors' ;
    public const string IGNORE_LOG_ROUTES = 'ignoreRoutes' ;
    public const string JSON_OPTIONS      = 'jsonOptions' ;
    public const string LANGUAGES         = 'languages' ;
    public const string LOGGABLE          = 'loggable' ;
    public const string LOGGER            = 'logger' ;
    public const string LOGGER_M2M        = 'logger:m2m' ;
    public const string MAILER            = 'mailer' ;
    public const string MAIL_RENDERER     = 'mail:renderer' ;
    public const string MEMCACHED         = 'memcached' ;
    public const string MEMORY_LIMIT      = 'memoryLimit' ;
    public const string MIGRATIONS        = 'migrations' ;
    public const string MOCK              = 'mock' ;
    public const string NAME              = 'name' ;
    public const string PAGINATION        = 'pagination' ;
    public const string PATH              = 'path' ;
    public const string ROUTES            = 'routes' ;
    public const string TIMEZONE          = 'timezone' ;
    public const string TWIG              = 'twig' ;
    public const string USER_INFOS        = 'userInfos' ;
    public const string VERSION           = 'version' ;
}