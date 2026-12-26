<?php

namespace tests\oihana\api\auth ;

use oihana\api\auth\PermissionHolders ;
use oihana\arango\models\Edges ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\MockObject\Stub ;

use xyz\oihana\schema\constants\Oihana ;
use xyz\oihana\schema\constants\UserStatus ;

/**
 * A small base of rights, for the tests that read who holds a permission. Everything is fictitious.
 *
 * The permission `quotes` is given to the role `designer`, to the policy `quote_readers` — carried by the roles
 * `designer` and `seller` and by the service `showcase-site` —, to the service `archiver` and to two users. The
 * permission `me` is given to the base role, `guest`, and to one user ; `lost` is given to nobody.
 */
trait HoldersFixtureTrait
{
    /**
     * The names of the edges read, in order.
     *
     * @var list<string>
     */
    private array $edgesRead = [] ;

    /**
     * Edges that lead to a vertex from the vertices given for it.
     *
     * @param string                      $name     The name of the edges.
     * @param array<string, list<object>> $vertices The vertices, by the key they lead to.
     */
    private function inbound( string $name , array $vertices ) :Edges&Stub
    {
        $edges = static::getStubBuilder( Edges::class )->disableOriginalConstructor()->onlyMethods( [ 'getInboundVertices' ] )->getStub() ;

        $edges->method( 'getInboundVertices' )->willReturnCallback( function( ?string $to ) use ( $name , $vertices ) :array
        {
            $this->edgesRead[] = $name ;

            return $vertices[ $to ] ?? [] ;
        }) ;

        return $edges ;
    }

    /**
     * The reading of this base.
     *
     * @param string $baseRole The name of the base role.
     */
    private function holders( string $baseRole = 'guest' ) :PermissionHolders
    {
        $designer = (object) [ Schema::_KEY => '70007' , Schema::NAME => 'designer' , Schema::ALTERNATE_NAME => [ 'fr' => 'Graphiste' ] , Schema::COLOR => '#DB2777' ] ;
        $seller   = (object) [ Schema::_KEY => '70003' , Schema::NAME => 'seller' ] ;
        $guest    = (object) [ Schema::_KEY => '70001' , Schema::NAME => 'guest' , Schema::COLOR => '#9CA3AF' ] ;

        $readers  = (object) [ Schema::_KEY => '71003' , Schema::NAME => 'quote_readers' , Schema::COLOR => '#0EA5E9' ] ;

        $showcase = (object) [ Schema::_KEY => '72002' , Schema::NAME => 'showcase-site' , Schema::ACTIVE => false ] ;
        $archiver = (object) [ Schema::_KEY => '72001' , Schema::NAME => 'archiver' , Schema::ACTIVE => true ] ;

        $lea      = self::user( '73005' , 'Léa'   , 'Martin' , UserStatus::DISABLED ) ;
        $elodie   = self::user( '73001' , 'Élodie' , 'Étienne' ) ;
        $zoe      = self::user( '73002' , 'Zoé'   , 'Zeller' ) ;
        $adam     = self::user( '73003' , 'Adam'  , 'Martin' ) ;

        return new PermissionHolders
        (
            roleHasPermissions    : $this->inbound( 'role_has_permissions'    , [ 'quotes' => [ $designer ] , 'me' => [ $guest ] ] ) ,
            policyHasPermissions  : $this->inbound( 'policy_has_permissions'  , [ 'quotes' => [ $readers ] ] ) ,
            serviceHasPermissions : $this->inbound( 'service_has_permissions' , [ 'quotes' => [ $archiver ] ] ) ,
            userHasPermissions    : $this->inbound( 'user_has_permissions'    , [ 'quotes' => [ $zoe , $lea ] , 'me' => [ $adam ] ] ) ,
            roleHasPolicies       : $this->inbound( 'role_has_policies'       , [ '71003' => [ $seller , $designer ] ] ) ,
            serviceHasPolicies    : $this->inbound( 'service_has_policies'    , [ '71003' => [ $showcase ] ] ) ,
            userHasRoles          : $this->inbound( 'user_has_roles'          , [ '70007' => [ $lea , $adam ] , '70003' => [ $elodie , $lea ] , '70001' => [ $elodie , $adam ] ] ) ,
            baseRole              : $baseRole ,
        ) ;
    }

    /**
     * A user, as the base holds it.
     *
     * @param string $key        The key.
     * @param string $givenName  The given name.
     * @param string $familyName The family name.
     * @param string $status     The status, one of {@see UserStatus}.
     */
    private static function user( string $key , string $givenName , string $familyName , string $status = UserStatus::ACTIVE ) :object
    {
        return (object)
        [
            Schema::_KEY        => $key ,
            Oihana::GIVEN_NAME  => $givenName ,
            Oihana::FAMILY_NAME => $familyName ,
            Oihana::EMAIL       => "$key@example.com" ,
            Oihana::STATUS      => $status ,
        ] ;
    }
}
