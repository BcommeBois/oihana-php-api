<?php

namespace oihana\api\controllers\auth\traits ;

use InvalidArgumentException ;

use DI\Container ;

use oihana\api\auth\AccountPhotos ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;

use function oihana\core\container\resolveDependency ;

/**
 * Gives a class the photo the users have in Zitadel ({@see AccountPhotos}).
 *
 * @package oihana\api\controllers\auth\traits
 * @author  Marc Alcaraz
 */
trait AccountPhotosTrait
{
    /**
     * Initialization key of the photo the users have in Zitadel : an instance, or its service in the container.
     */
    public const string ACCOUNT_PHOTOS = 'accountPhotos' ;

    /**
     * The photo the users have in Zitadel ; null when it is not used.
     */
    protected ?AccountPhotos $accountPhotos = null ;

    /**
     * Sets the photo the users have in Zitadel, from {@see self::ACCOUNT_PHOTOS}.
     *
     * @param array<array-key, mixed> $init      The options of the class.
     * @param Container|null          $container The DI container.
     *
     * @return static
     *
     * @throws ContainerExceptionInterface
     * @throws InvalidArgumentException    If the option is not what reads these photos.
     * @throws NotFoundExceptionInterface
     */
    protected function initializeAccountPhotos( array $init , ?Container $container ) :static
    {
        $option = $init[ self::ACCOUNT_PHOTOS ] ?? null ;

        if ( $option === null )
        {
            return $this ;
        }

        $photos = resolveDependency( $option , $container ) ;

        if ( !$photos instanceof AccountPhotos )
        {
            throw new InvalidArgumentException( sprintf( 'The option "%s" of %s is what reads the photo of the accounts, as an instance or a service of the container.' , self::ACCOUNT_PHOTOS , static::class ) ) ;
        }

        $this->accountPhotos = $photos ;

        return $this ;
    }
}
