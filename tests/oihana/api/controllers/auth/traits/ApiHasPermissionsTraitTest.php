<?php

namespace tests\oihana\api\controllers\auth\traits ;

use ReflectionClass ;
use ReflectionException ;

use DI\Container ;

use PHPUnit\Framework\Attributes\CoversTrait ;
use PHPUnit\Framework\TestCase ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;

use oihana\arango\models\Edges ;

use oihana\api\controllers\auth\traits\ApiHasPermissionsTrait ;

/**
 * A consumer of the trait, which shows the edges it was given.
 */
final class ApiHasPermissionsConsumer
{
    use ApiHasPermissionsTrait ;

    /**
     * @param array<string, mixed> $init
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function __construct( array $init , ?Container $container )
    {
        $this->initializeApiHasPermissions( $init , $container ) ;
    }

    public function edges() :?Edges
    {
        return $this->apiHasPermissions ;
    }
}

/**
 * The edges between the API and its permissions, read from the init or from the container.
 *
 * @package tests\oihana\api\controllers\auth\traits
 * @author  Marc Alcaraz
 */
#[CoversTrait( ApiHasPermissionsTrait::class )]
final class ApiHasPermissionsTraitTest extends TestCase
{
    /**
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function testTheEdgesGivenInTheInitAreKept() :void
    {
        $edges = $this->edgesModel() ;

        $this->assertSame( $edges , new ApiHasPermissionsConsumer( [ ApiHasPermissionsConsumer::API_HAS_PERMISSIONS => $edges ] , null )->edges() ) ;
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function testAServiceIdIsResolvedFromTheContainer() :void
    {
        $edges     = $this->edgesModel() ;
        $container = new Container( [ 'edges:apiHasPermissions' => $edges ] ) ;

        $this->assertSame( $edges , new ApiHasPermissionsConsumer( [ ApiHasPermissionsConsumer::API_HAS_PERMISSIONS => 'edges:apiHasPermissions' ] , $container )->edges() ) ;
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function testNoEdgesLeavesNone() :void
    {
        $this->assertNull( new ApiHasPermissionsConsumer( [] , null )->edges() ) ;
    }

    /**
     * An edges model built without its database : the trait only keeps it.
     *
     * @throws ReflectionException
     */
    private function edgesModel() :Edges
    {
        return new ReflectionClass( Edges::class )->newInstanceWithoutConstructor() ;
    }
}
