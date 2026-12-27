<?php

namespace oihana\api\medias\controllers\traits ;

use InvalidArgumentException ;

use DI\Container ;

use oihana\api\medias\MediaHeldReader ;
use oihana\api\medias\enums\MediaRelation ;
use oihana\enums\Char ;
use oihana\enums\http\RequestAttribute ;
use oihana\models\interfaces\ListModel ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;
use Psr\Http\Message\ServerRequestInterface as Request ;

use function oihana\core\container\resolveDependency ;

/**
 * Gives the records a record holds their media, once that record is read ({@see MediaHeldReader}) : the icon of the roles of
 * a person, in the record of this person.
 *
 * ```php
 * new UsersController( $container ,
 * [
 *     MediaRelation::HELD        => [ 'icon' => [ 'roles' => 'model:roles' , 'roles.policies' => 'model:policies' ] ] ,
 *     MediaRelation::HELD_READER => MediaHeldReader::class ,
 * ]) ;
 * ```
 *
 * Without {@see MediaRelation::HELD}, nothing is read and nothing changes.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\controllers\traits
 */
trait MediaHeldTrait
{
    /**
     * The models of the records held, by property then by path.
     *
     * @var array<string, array<string, ListModel>>
     */
    protected array $mediaHeld = [] ;

    /**
     * What reads the media of the records held.
     */
    protected ?MediaHeldReader $mediaHeldReader = null ;

    /**
     * Sets the options of the media of the records held : {@see MediaRelation::HELD} and {@see MediaRelation::HELD_READER}.
     *
     * @param Container               $container The DI container.
     * @param array<array-key, mixed> $init      The options of the controller.
     *
     * @return static
     *
     * @throws ContainerExceptionInterface
     * @throws InvalidArgumentException    If a property or a path is not a name, a model reads no list, or the reader is missing.
     * @throws NotFoundExceptionInterface
     */
    protected function initializeMediaHeld( Container $container , array $init ) :static
    {
        $held = $init[ MediaRelation::HELD ] ?? [] ;

        if ( $held === [] )
        {
            return $this ;
        }

        $reader = resolveDependency( $init[ MediaRelation::HELD_READER ] ?? null , $container ) ;
        $models = [] ;

        if ( !$reader instanceof MediaHeldReader )
        {
            throw new InvalidArgumentException( sprintf( 'The controller %s shows the media of the records it holds : it needs their reader, as an instance or a service of the container.' , static::class ) ) ;
        }

        foreach ( is_array( $held ) ? $held : [ $held ] as $property => $paths )
        {
            foreach ( is_array( $paths ) ? $paths : [ $paths ] as $path => $model )
            {
                $model = resolveDependency( $model , $container ) ;

                if ( !is_string( $property ) || !is_string( $path ) || $property === Char::EMPTY || $path === Char::EMPTY || !$model instanceof ListModel )
                {
                    throw new InvalidArgumentException( sprintf( 'The controller %s shows the media of the records it holds : each property takes the model of these records, by path.' , static::class ) ) ;
                }

                $models[ $property ][ $path ] = $model ;
            }
        }

        $this->mediaHeld       = $models ;
        $this->mediaHeldReader = $reader ;

        return $this ;
    }

    /**
     * Gives the records held by a record, or by each record of a list, their media.
     *
     * @param Request|null $request The current request : who reads.
     * @param mixed        $result  What is about to be shown (by reference).
     *
     * @return void
     */
    protected function showMediaHeld( ?Request $request , mixed &$result ) :void
    {
        foreach ( $this->mediaHeld as $property => $models )
        {
            $this->mediaHeldReader?->show( $result , $models , $property , $request?->getAttribute( RequestAttribute::USER_ID ) ) ;
        }
    }
}
