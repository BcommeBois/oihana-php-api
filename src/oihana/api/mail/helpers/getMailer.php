<?php

namespace oihana\api\mail\helpers;

use oihana\api\mail\MailerService;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;

/**
 * Resolves a {@see MailerService} instance from various types of input definitions.
 *
 * Behavior:
 * - {@see MailerService} instance → returned as-is.
 * - array → looked up under `$key` (default `'mailer'`).
 * - string + container.has() → resolved via the container.
 * - otherwise → `$default`.
 *
 * @param array|string|MailerService|null $definition
 * @param ContainerInterface|null         $container
 * @param string                          $key
 * @param MailerService|null              $default
 *
 * @return MailerService|null
 *
 * @throws ContainerExceptionInterface
 * @throws NotFoundExceptionInterface
 *
 * @author  Marc Alcaraz (eKameleon)
 * @package oihana\api\mail\helpers
 */
function getMailer
(
    array|string|null|MailerService $definition = null ,
    ?ContainerInterface             $container  = null ,
    string                          $key        = 'mailer' ,
    ?MailerService                  $default    = null ,
)
:?MailerService
{
    if( $definition instanceof MailerService )
    {
        return $definition ;
    }

    if( is_array( $definition ) )
    {
        $definition = $definition[ $key ] ?? null ;
    }

    if( is_string( $definition ) && !empty( $definition ) && $container?->has( $definition ) )
    {
        $definition = $container->get( $definition ) ;
    }

    return $definition instanceof MailerService ? $definition : $default ;
}
