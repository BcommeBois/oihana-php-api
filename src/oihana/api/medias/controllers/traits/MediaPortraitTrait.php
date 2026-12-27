<?php

namespace oihana\api\medias\controllers\traits ;

use InvalidArgumentException ;
use Throwable ;

use DI\Container ;

use oihana\api\medias\MediaPortraits ;
use oihana\api\medias\enums\MediaRelation ;
use oihana\enums\Char ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;

use function oihana\api\mail\helpers\maskEmailsIn ;
use function oihana\core\container\resolveDependency ;

/**
 * Gives the persons a controller shows their photo, once they are read ({@see MediaPortraits}).
 *
 * ```php
 * new UsersController( $container , [ MediaRelation::PORTRAITS => MediaPortraits::class ] ) ;
 * ```
 *
 * Without {@see MediaRelation::PORTRAITS}, nothing is read and nothing changes.
 *
 * The class that uses it is a controller : it logs with `warning()`.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\controllers\traits
 */
trait MediaPortraitTrait
{
    /**
     * The photo of the persons ; null when the controller shows none.
     */
    protected ?MediaPortraits $mediaPortraits = null ;

    /**
     * Sets the photo of the persons from the options of the controller : {@see MediaRelation::PORTRAITS}.
     *
     * @param Container               $container The DI container.
     * @param array<array-key, mixed> $init      The options of the controller.
     *
     * @return static
     *
     * @throws ContainerExceptionInterface
     * @throws InvalidArgumentException    If the option is not what reads the photos.
     * @throws NotFoundExceptionInterface
     */
    protected function initializeMediaPortraits( Container $container , array $init ) :static
    {
        $option = $init[ MediaRelation::PORTRAITS ] ?? null ;

        if ( $option === null )
        {
            return $this ;
        }

        $portraits = resolveDependency( $option , $container ) ;

        if ( !$portraits instanceof MediaPortraits )
        {
            throw new InvalidArgumentException( sprintf( 'The controller %s shows the photo of persons : it needs what reads them, as an instance or a service of the container.' , static::class ) ) ;
        }

        $this->mediaPortraits = $portraits ;

        return $this ;
    }

    /**
     * Gives a person, or each person of a list, the photo to show. A reading that fails never keeps a person from being shown :
     * the logger tells why.
     *
     * ```php
     * $this->showMediaPortraits( $user ) ;                   // the person, or the list, itself
     * $this->showMediaPortraits( $access , 'users.items' ) ; // the persons at the end of a path
     * ```
     *
     * @param mixed       $result What is about to be shown (by reference).
     * @param string|null $path   The path that leads to the persons, through arrays ; null when they are what is shown. A path
     *                            that leads nowhere reads nothing.
     *
     * @return void
     */
    protected function showMediaPortraits( mixed &$result , ?string $path = null ) :void
    {
        $persons = &$result ;

        foreach ( $path === null ? [] : explode( Char::DOT , $path ) as $name )
        {
            if ( !is_array( $persons ) || !isset( $persons[ $name ] ) )
            {
                return ;
            }

            $persons = &$persons[ $name ] ;
        }

        try
        {
            $this->mediaPortraits?->show( $persons ) ;
        }
        catch ( Throwable $error )
        {
            $this->warning( sprintf( 'The photo of the persons could not be read : %s' , maskEmailsIn( $error->getMessage() ) ) ) ;
        }
    }
}
