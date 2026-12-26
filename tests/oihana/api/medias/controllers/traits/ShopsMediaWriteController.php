<?php

namespace tests\oihana\api\medias\controllers\traits ;

use DI\Container ;
use DI\DependencyException ;
use DI\NotFoundException ;

use oihana\api\medias\controllers\traits\MediaPropertyWriteTrait ;
use oihana\arango\controllers\DocumentsController ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;
use Psr\Http\Message\ServerRequestInterface as Request ;

use ReflectionException ;

/**
 * The controller of a resource of the tests, `shops`, that writes its media with its records
 * ({@see MediaPropertyWriteTrait}).
 *
 * @package tests\oihana\api\medias\controllers\traits
 * @author  Marc Alcaraz
 */
final class ShopsMediaWriteController extends DocumentsController
{
    /**
     * Creates the controller.
     *
     * @param Container           $container The DI container.
     * @param array<string,mixed> $init      The options of a documents controller and of the media of its records.
     * @param bool                $writes    Whether it is given what writes the media.
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function __construct( Container $container , array $init = [] , bool $writes = true )
    {
        parent::__construct( $container , $init ) ;

        if ( $writes )
        {
            $this->initializeMediaWrites( $container , $init ) ;
        }
    }

    use MediaPropertyWriteTrait ;

    /**
     * Writes the media of the record, then gives them their copies.
     *
     * @param Request|null $request The current request.
     * @param array<mixed> $init    The init array forwarded to the model (by reference).
     * @param mixed        $result  The result of the model (by reference).
     *
     * @return void
     */
    protected function afterModelCall( ?Request $request , array &$init , mixed &$result ) :void
    {
        parent::afterModelCall( $request , $init , $result ) ;

        $this->writeMediaProperties( $request , $init , $result ) ;
        $this->presentMediaRelations( $result ) ;
    }

    /**
     * Binds the catalogues the caller reads.
     *
     * @param Request|null        $request The current request.
     * @param array<string,mixed> $init    The init array forwarded to the model (by reference).
     *
     * @return void
     */
    protected function beforeModelCall( ?Request $request , array &$init ) :void
    {
        parent::beforeModelCall( $request , $init ) ;

        if ( $this->mediaAttacher !== null )
        {
            $this->bindMediaRelations( $request , $init ) ;
        }
    }
}
