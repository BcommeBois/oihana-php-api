<?php

namespace tests\oihana\api\medias\controllers\traits ;

use DI\Container ;
use DI\DependencyException ;
use DI\NotFoundException ;

use oihana\api\medias\controllers\traits\MediaRelationTrait ;
use oihana\arango\controllers\DocumentsController ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;
use Psr\Http\Message\ServerRequestInterface as Request ;

use ReflectionException ;

/**
 * The controller of a resource of the tests, `shops`, that shows its media in its records
 * ({@see MediaRelationTrait}).
 *
 * @package tests\oihana\api\medias\controllers\traits
 * @author  Marc Alcaraz
 */
final class ShopsMediaController extends DocumentsController
{
    /**
     * Creates the controller.
     *
     * @param Container           $container The DI container.
     * @param array<string,mixed> $init      The options of a documents controller and of the media of its records.
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function __construct( Container $container , array $init = [] )
    {
        parent::__construct( $container , $init ) ;

        $this->initializeMediaRelations( $container , $init ) ;
    }

    use MediaRelationTrait ;

    /**
     * Gives the media of the records their copies.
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

        $this->bindMediaRelations( $request , $init ) ;
    }
}
