<?php

namespace oihana\api\controllers\auth\traits;

use DI\Container;

use oihana\arango\models\Edges;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

use function oihana\arango\models\helpers\edges\getEdges;

/**
 * Standalone trait for the `api_has_permissions` Edges model dependency.
 *
 * @package oihana\api\controllers\auth\traits
 * @author  Marc Alcaraz
 */
trait ApiHasPermissionsTrait
{
    /**
     * Initialization key for the api_has_permissions Edges model.
     */
    public const string API_HAS_PERMISSIONS = 'apiHasPermissions' ;

    /**
     * The api_has_permissions Edges model.
     */
    protected ?Edges $apiHasPermissions = null ;

    /**
     * Initializes the api_has_permissions edges dependency from the $init array.
     *
     * @param array $init The initialization array.
     * @param Container|null $container The DI container.
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     *
     * @return static
     */
    protected function initializeApiHasPermissions( array $init , ?Container $container ) :static
    {
        $this->apiHasPermissions = getEdges( $init , $container , self::API_HAS_PERMISSIONS ) ;
        return $this ;
    }
}
