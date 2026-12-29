<?php

namespace oihana\api\controllers\auth\traits ;

use InvalidArgumentException ;

use DI\Container ;

use oihana\zitadel\DeviceMemory ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;

use function oihana\core\container\resolveDependency ;

/**
 * Gives a class that creates sessions what remembers the devices of the users ({@see DeviceMemory}).
 *
 * @package oihana\api\controllers\auth\traits
 * @author  Marc Alcaraz
 */
trait DeviceMemoryTrait
{
    /**
     * Initialization key of what remembers the devices : an instance, or its service in the container.
     */
    public const string DEVICE_MEMORY = 'deviceMemory' ;

    /**
     * What remembers the devices ; null when they are not remembered : the sessions tell nothing.
     */
    protected ?DeviceMemory $deviceMemory = null ;

    /**
     * Sets what remembers the devices, from {@see self::DEVICE_MEMORY}.
     *
     * @param array<array-key, mixed> $init      The options of the class.
     * @param Container|null          $container The DI container.
     *
     * @return static
     *
     * @throws ContainerExceptionInterface
     * @throws InvalidArgumentException    If the option is not what remembers the devices.
     * @throws NotFoundExceptionInterface
     */
    protected function initializeDeviceMemory( array $init , ?Container $container ) :static
    {
        $option = $init[ self::DEVICE_MEMORY ] ?? null ;

        if ( $option === null )
        {
            return $this ;
        }

        $memory = resolveDependency( $option , $container ) ;

        if ( !$memory instanceof DeviceMemory )
        {
            throw new InvalidArgumentException( sprintf( 'The option "%s" of %s is what remembers the devices, as an instance or a service of the container.' , self::DEVICE_MEMORY , static::class ) ) ;
        }

        $this->deviceMemory = $memory ;

        return $this ;
    }
}
