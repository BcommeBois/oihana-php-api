<?php

namespace tests\oihana\api\controllers\auth\traits;

use DI\Container;

use oihana\arango\models\Edges;

use oihana\api\controllers\auth\traits\ApiHasPermissionsTrait;
use oihana\arango\auth\traits\edges\PolicyHasPermissionsTrait;
use oihana\arango\auth\traits\edges\RoleHasPermissionsTrait;
use oihana\arango\auth\traits\edges\RoleHasPoliciesTrait;
use oihana\arango\auth\traits\edges\ServiceHasPermissionsTrait;
use oihana\arango\auth\traits\edges\ServiceHasPoliciesTrait;
use oihana\arango\auth\traits\edges\UserHasPermissionsTrait;
use oihana\arango\auth\traits\edges\UserHasRolesTrait;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use ReflectionClass;
use ReflectionException;
use ReflectionNamedType;

/**
 * Regression test enforcing the conventional shape of every `XxxYyyTrait`
 * (Edges) under {@see oihana\api\controllers\auth\traits}.
 *
 * Mirrors {@see ModelTraitsRegressionTest} for Edges models. Same intent :
 * pin the convention (constant + property + correctly named init method)
 * so a future copy-paste cannot break it silently.
 */
class EdgesTraitsRegressionTest extends TestCase
{
    /**
     * @return array<string, array{0: class-string, 1: string, 2: string, 3: string, 4: string}>
     *
     * Each row : [ trait class , constant name , constant value , property name , init method name ]
     */
    public static function traitMatrixProvider() :array
    {
        return
        [
            'apiHasPermissions'     => [ ApiHasPermissionsTrait::class     , 'API_HAS_PERMISSIONS'     , 'apiHasPermissions'     , 'apiHasPermissions'     , 'initializeApiHasPermissions'     ] ,
            'policyHasPermissions'  => [ PolicyHasPermissionsTrait::class  , 'POLICY_HAS_PERMISSIONS'  , 'policyHasPermissions'  , 'policyHasPermissions'  , 'initializePolicyHasPermissions'  ] ,
            'roleHasPermissions'    => [ RoleHasPermissionsTrait::class    , 'ROLE_HAS_PERMISSIONS'    , 'roleHasPermissions'    , 'roleHasPermissions'    , 'initializeRoleHasPermissions'    ] ,
            'roleHasPolicies'       => [ RoleHasPoliciesTrait::class       , 'ROLE_HAS_POLICIES'       , 'roleHasPolicies'       , 'roleHasPolicies'       , 'initializeRoleHasPolicies'       ] ,
            'serviceHasPermissions' => [ ServiceHasPermissionsTrait::class , 'SERVICE_HAS_PERMISSIONS' , 'serviceHasPermissions' , 'serviceHasPermissions' , 'initializeServiceHasPermissions' ] ,
            'serviceHasPolicies'    => [ ServiceHasPoliciesTrait::class    , 'SERVICE_HAS_POLICIES'    , 'serviceHasPolicies'    , 'serviceHasPolicies'    , 'initializeServiceHasPolicies'    ] ,
            'userHasPermissions'    => [ UserHasPermissionsTrait::class    , 'USER_HAS_PERMISSIONS'    , 'userHasPermissions'    , 'userHasPermissions'    , 'initializeUserHasPermissions'    ] ,
            'userHasRoles'          => [ UserHasRolesTrait::class          , 'USER_HAS_ROLES'          , 'userHasRoles'          , 'userHasRoles'          , 'initializeUserHasRoles'          ] ,
        ] ;
    }

    /**
     * @param class-string $traitClass
     *
     * @throws ReflectionException
     */
    #[DataProvider( 'traitMatrixProvider' )]
    public function testTraitExposesConstant
    (
        string $traitClass ,
        string $constantName ,
        string $constantValue ,
        string $propertyName ,
        string $methodName
    ) :void
    {
        $reflection = new ReflectionClass( $traitClass ) ;

        $this->assertTrue
        (
            $reflection->hasConstant( $constantName ) ,
            sprintf( '%s must expose constant %s' , $traitClass , $constantName )
        ) ;

        $this->assertSame
        (
            $constantValue ,
            $reflection->getConstant( $constantName ) ,
            sprintf( '%s::%s must equal %s' , $traitClass , $constantName , $constantValue )
        ) ;
    }

    /**
     * @param class-string $traitClass
     *
     * @throws ReflectionException
     */
    #[DataProvider( 'traitMatrixProvider' )]
    public function testTraitExposesProperty
    (
        string $traitClass ,
        string $constantName ,
        string $constantValue ,
        string $propertyName ,
        string $methodName
    ) :void
    {
        $reflection = new ReflectionClass( $traitClass ) ;

        $this->assertTrue
        (
            $reflection->hasProperty( $propertyName ) ,
            sprintf( '%s must declare protected property $%s' , $traitClass , $propertyName )
        ) ;

        $property = $reflection->getProperty( $propertyName ) ;

        $this->assertTrue( $property->isProtected() , sprintf( '%s::$%s must be protected' , $traitClass , $propertyName ) ) ;

        $type = $property->getType() ;

        $this->assertInstanceOf( ReflectionNamedType::class , $type , sprintf( '%s::$%s must have a single named type' , $traitClass , $propertyName ) ) ;
        $this->assertSame( Edges::class , $type->getName() , sprintf( '%s::$%s must be typed ?Edges' , $traitClass , $propertyName ) ) ;
        $this->assertTrue( $type->allowsNull() , sprintf( '%s::$%s must allow null' , $traitClass , $propertyName ) ) ;
    }

    /**
     * @param class-string $traitClass
     *
     * @throws ReflectionException
     */
    #[DataProvider( 'traitMatrixProvider' )]
    public function testTraitExposesInitMethodWithExpectedSignature
    (
        string $traitClass ,
        string $constantName ,
        string $constantValue ,
        string $propertyName ,
        string $methodName
    ) :void
    {
        $reflection = new ReflectionClass( $traitClass ) ;

        $this->assertTrue
        (
            $reflection->hasMethod( $methodName ) ,
            sprintf( '%s must declare protected method %s(array, ?Container) :static' , $traitClass , $methodName )
        ) ;

        $method = $reflection->getMethod( $methodName ) ;

        $this->assertTrue( $method->isProtected() , sprintf( '%s::%s must be protected' , $traitClass , $methodName ) ) ;
        $this->assertFalse( $method->isStatic() , sprintf( '%s::%s must be an instance method' , $traitClass , $methodName ) ) ;

        $parameters = $method->getParameters() ;

        $this->assertCount( 2 , $parameters , sprintf( '%s::%s must accept exactly 2 parameters' , $traitClass , $methodName ) ) ;

        $this->assertSame( 'init' , $parameters[ 0 ]->getName() ) ;
        $arrayType = $parameters[ 0 ]->getType() ;
        $this->assertInstanceOf( ReflectionNamedType::class , $arrayType ) ;
        $this->assertSame( 'array' , $arrayType->getName() ) ;

        $this->assertSame( 'container' , $parameters[ 1 ]->getName() ) ;
        $containerType = $parameters[ 1 ]->getType() ;
        $this->assertInstanceOf( ReflectionNamedType::class , $containerType ) ;
        $this->assertSame( Container::class , $containerType->getName() ) ;
        $this->assertTrue( $containerType->allowsNull() ) ;

        $returnType = $method->getReturnType() ;
        $this->assertInstanceOf( ReflectionNamedType::class , $returnType ) ;
        $this->assertSame( 'static' , $returnType->getName() ) ;
    }
}
