<?php

namespace tests\oihana\api\controllers\auth\traits;

use DI\Container;

use oihana\arango\models\Documents;

use oihana\arango\auth\traits\models\ApisModelTrait;
use oihana\arango\auth\traits\models\AuditLogsModelTrait;
use oihana\arango\auth\traits\models\InvitationsModelTrait;
use oihana\arango\auth\traits\models\PermissionsModelTrait;
use oihana\arango\auth\traits\models\PoliciesModelTrait;
use oihana\arango\auth\traits\models\RolesModelTrait;
use oihana\arango\auth\traits\models\ServicesModelTrait;
use oihana\arango\auth\traits\models\SessionsModelTrait;
use oihana\arango\auth\traits\models\UsersModelTrait;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use ReflectionClass;
use ReflectionException;
use ReflectionNamedType;

/**
 * Regression test enforcing the conventional shape of every `XxxModelTrait`
 *
 * Born from a copy-paste bug discovered in 2026-05 where 3 of the 5 existing
 * traits had their `initialize*` method wrongly named `initializePoliciesModel`
 * regardless of the model they were supposed to wire — making them silently
 * unusable. The test pins down the contract (constant + property + correctly
 * named init method) so the bug cannot resurface.
 */
class ModelTraitsRegressionTest extends TestCase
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
            'users'       => [ UsersModelTrait::class       , 'USERS_MODEL'       , 'usersModel'       , 'usersModel'       , 'initializeUsersModel'       ] ,
            'roles'       => [ RolesModelTrait::class       , 'ROLES_MODEL'       , 'rolesModel'       , 'rolesModel'       , 'initializeRolesModel'       ] ,
            'services'    => [ ServicesModelTrait::class    , 'SERVICES_MODEL'    , 'servicesModel'    , 'servicesModel'    , 'initializeServicesModel'    ] ,
            'permissions' => [ PermissionsModelTrait::class , 'PERMISSIONS_MODEL' , 'permissionsModel' , 'permissionsModel' , 'initializePermissionsModel' ] ,
            'policies'    => [ PoliciesModelTrait::class    , 'POLICIES_MODEL'    , 'policiesModel'    , 'policiesModel'    , 'initializePoliciesModel'    ] ,
            'sessions'    => [ SessionsModelTrait::class    , 'SESSIONS_MODEL'    , 'sessionsModel'    , 'sessionsModel'    , 'initializeSessionsModel'    ] ,
            'invitations' => [ InvitationsModelTrait::class , 'INVITATIONS_MODEL' , 'invitationsModel' , 'invitationsModel' , 'initializeInvitationsModel' ] ,
            'apis'        => [ ApisModelTrait::class        , 'APIS_MODEL'        , 'apisModel'        , 'apisModel'        , 'initializeApisModel'        ] ,
            'auditLogs'   => [ AuditLogsModelTrait::class   , 'AUDIT_LOGS_MODEL'  , 'auditLogsModel'   , 'auditLogsModel'   , 'initializeAuditLogsModel'   ] ,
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
        $this->assertSame( Documents::class , $type->getName() , sprintf( '%s::$%s must be typed ?Documents' , $traitClass , $propertyName ) ) ;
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
