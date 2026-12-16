<?php

namespace oihana\api\mail\traits;

use oihana\api\mail\MailerService;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;

use function oihana\api\mail\helpers\getMailer;

/**
 * Standalone trait for the {@see MailerService} dependency.
 *
 * Provides:
 * - {@see self::MAILER} — canonical array / service-id key.
 * - {@see self::$mailer} — the resolved client (nullable).
 * - {@see self::initializeMailer()} — wires `$mailer` from an `$init`
 *   array, optionally falling through to a PSR-11 container.
 *
 * @package oihana\api\mail\traits
 * @author  Marc Alcaraz
 *
 * @example Direct instance
 * ```php
 * use oihana\api\mail\traits\MailerTrait;
 *
 * class Notifier
 * {
 *     use MailerTrait;
 *
 *     public function __construct( array $init = [] )
 *     {
 *         $this->initializeMailer( $init , null ) ;
 *     }
 * }
 * ```
 *
 * @example Via a PSR-11 container
 * ```php
 * use DI\Container;
 * use oihana\api\mail\MailerService;
 * use oihana\api\mail\traits\MailerTrait;
 *
 * class Notifier
 * {
 *     use MailerTrait;
 *
 *     public function __construct( Container $container , array $init = [] )
 *     {
 *         $this->initializeMailer( $init , $container ) ;
 *     }
 * }
 *
 * $notifier = new Notifier( $container , [ Notifier::MAILER => MailerService::class ] ) ;
 * ```
 */
trait MailerTrait
{
    /**
     * Canonical key used to look up the {@see MailerService} in the `$init`
     * array passed to {@see self::initializeMailer()}, and the default
     * service id key when resolving from a PSR-11 container.
     */
    public const string MAILER = 'mailer' ;

    /**
     * The MailerService reference, or `null` when the trait has not been
     * initialized or no matching definition was found.
     *
     * @var MailerService|null
     */
    protected ?MailerService $mailer = null ;

    /**
     * Initializes the {@see MailerService} dependency from the `$init` array.
     *
     * Mirrors the canonical `$init` / `$container` pattern used across the
     * Oihana stack. The value found under {@see self::MAILER} in `$init`
     * may be:
     *
     * - a {@see MailerService} instance — used as-is;
     * - a non-empty `string` — treated as a service id and resolved from
     *   `$container` (when both `$container` is provided and `has()` returns
     *   `true`);
     * - anything else (including a missing key) — leaves
     *   {@see self::$mailer} as `null`.
     *
     * Resolution itself is delegated to {@see getMailer()}.
     *
     * @param array                   $init      The initialization array, typically
     *                                           the one passed to the constructor.
     *                                           Looks up {@see self::MAILER}.
     * @param ContainerInterface|null $container Optional PSR-11 container used to
     *                                           resolve string service ids.
     *
     * @return void
     *
     * @throws ContainerExceptionInterface If the container throws while resolving the service id.
     * @throws NotFoundExceptionInterface  If the container reports the service id missing
     *                                     after `has()` returned `true`.
     *
     * @see getMailer()
     */
    protected function initializeMailer( array $init , ?ContainerInterface $container ) :void
    {
        $this->mailer = getMailer( $init , $container , self::MAILER ) ;
    }
}
