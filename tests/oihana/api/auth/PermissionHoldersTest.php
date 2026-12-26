<?php

namespace tests\oihana\api\auth ;

use oihana\api\auth\enums\PermissionAccess ;
use oihana\api\auth\PermissionHolders ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\models\Edges ;
use oihana\enums\Output ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use xyz\oihana\schema\constants\Oihana ;

/**
 * Tests who holds a permission : itself, through a policy, through a role, and when every role inherits it.
 */
#[CoversClass( PermissionHolders::class )]
final class PermissionHoldersTest extends TestCase
{
    use HoldersFixtureTrait ;

    public function testARoleTellsWhetherItIsGivenThePermissionItselfAndThroughWhichPolicies() :void
    {
        $access = $this->holders()->read( 'quotes' ) ;
        $policy = [ '_key' => '71003' , 'name' => 'quote_readers' ] ;

        $this->assertSame
        (
            [
                [ '_key' => '70007' , 'name' => 'designer' , 'alternateName' => [ 'fr' => 'Graphiste' ] , 'color' => '#DB2777' , 'direct' => true  , 'policies' => [ $policy ] ] ,
                [ '_key' => '70003' , 'name' => 'seller'   , 'alternateName' => null                    , 'color' => null      , 'direct' => false , 'policies' => [ $policy ] ] ,
            ] ,
            $access[ Oihana::ROLES ]
        ) ;

        $this->assertSame( [ [ '_key' => '71003' , 'name' => 'quote_readers' , 'color' => '#0EA5E9' ] ] , $access[ Oihana::POLICIES ] ) ;
        $this->assertFalse( $access[ PermissionAccess::EVERYONE ] ) ;
    }

    public function testAServiceTellsWhetherItIsActive() :void
    {
        $this->assertSame
        (
            [
                [ '_key' => '72001' , 'name' => 'archiver'      , 'active' => true  , 'direct' => true  , 'policies' => [] ] ,
                [ '_key' => '72002' , 'name' => 'showcase-site' , 'active' => false , 'direct' => false , 'policies' => [ [ '_key' => '71003' , 'name' => 'quote_readers' ] ] ] ,
            ] ,
            $this->holders()->read( 'quotes' )[ Oihana::SERVICES ]
        ) ;
    }

    /**
     * A user given the permission twice — itself and through two roles — is one line. A blocked account stays, its
     * status told. An accented name is sorted with its letter.
     */
    public function testAUserIsOneLineWithEveryRoleThatGivesIt() :void
    {
        $users    = $this->holders()->read( 'quotes' )[ Oihana::USERS ] ;
        $designer = [ '_key' => '70007' , 'name' => 'designer' ] ;
        $seller   = [ '_key' => '70003' , 'name' => 'seller' ] ;

        $this->assertSame( 4 , $users[ Output::TOTAL ] ) ;
        $this->assertSame( [ '73001' , '73003' , '73005' , '73002' ] , array_column( $users[ PermissionAccess::ITEMS ] , Schema::_KEY ) ) ;
        $this->assertSame
        (
            [
                '_key'       => '73005' ,
                'givenName'  => 'Léa' ,
                'familyName' => 'Martin' ,
                'email'      => '73005@example.com' ,
                'status'     => 'disabled' ,
                'direct'     => true ,
                'roles'      => [ $designer , $seller ] ,
            ] ,
            $users[ PermissionAccess::ITEMS ][ 2 ]
        ) ;
        $this->assertSame( [ $seller ] , $users[ PermissionAccess::ITEMS ][ 0 ][ Oihana::ROLES ] ) ;
        $this->assertSame( [] , $users[ PermissionAccess::ITEMS ][ 3 ][ Oihana::ROLES ] ) ;
    }

    public function testUsersComeByPageAndTheTotalCountsThemAll() :void
    {
        $page = fn( int $limit , int $offset ) :array => $this->holders()->read( 'quotes' , limit : $limit , offset : $offset )[ Oihana::USERS ] ;

        $this->assertSame( [ '73001' , '73003' ] , array_column( $page( 2 , 0 )[ PermissionAccess::ITEMS ] , Schema::_KEY ) ) ;
        $this->assertSame( [ '73005' , '73002' ] , array_column( $page( 2 , 2 )[ PermissionAccess::ITEMS ] , Schema::_KEY ) ) ;
        $this->assertSame( [ '73002' ] , array_column( $page( 0 , 3 )[ PermissionAccess::ITEMS ] , Schema::_KEY ) , '0 : all of them' ) ;
        $this->assertSame( [ Output::TOTAL => 4 , PermissionAccess::ITEMS => [] ] , $page( 2 , 10 ) ) ;
    }

    /**
     * Every role inherits from the base role : the users are only those who hold the permission by another way.
     */
    public function testWhenTheBaseRoleHoldsItEveryoneDoesAndTheUsersAreTheOthers() :void
    {
        $access = $this->holders()->read( 'me' ) ;

        $this->assertTrue( $access[ PermissionAccess::EVERYONE ] ) ;
        $this->assertSame( [ 'guest' ] , array_column( $access[ Oihana::ROLES ] , Schema::NAME ) ) ;
        $this->assertSame( 1 , $access[ Oihana::USERS ][ Output::TOTAL ] ) ;
        $this->assertSame( '73003' , $access[ Oihana::USERS ][ PermissionAccess::ITEMS ][ 0 ][ Schema::_KEY ] ) ;
        $this->assertSame( [] , $access[ Oihana::USERS ][ PermissionAccess::ITEMS ][ 0 ][ Oihana::ROLES ] , 'the base role is not named' ) ;
    }

    public function testWithoutABaseRoleGuestIsARoleLikeTheOthers() :void
    {
        $access = $this->holders( '' )->read( 'me' ) ;

        $this->assertFalse( $access[ PermissionAccess::EVERYONE ] ) ;
        $this->assertSame( 2 , $access[ Oihana::USERS ][ Output::TOTAL ] ) ;
    }

    public function testAPermissionGivenToNobodyHasEmptyLists() :void
    {
        $this->assertSame
        (
            [ 'everyone' => false , 'roles' => [] , 'policies' => [] , 'services' => [] , 'users' => [ 'total' => 0 , 'items' => [] ] ] ,
            $this->holders()->read( 'lost' )
        ) ;
    }

    /**
     * A list not shown is absent, and so is each mention of it ; the users are not even read.
     */
    public function testAListNotShownIsAbsentAndNeverNamed() :void
    {
        $access = $this->holders()->read( 'quotes' , [ Oihana::ROLES , Oihana::SERVICES ] ) ;

        $this->assertSame( [ 'everyone' , 'roles' , 'services' ] , array_keys( $access ) ) ;
        $this->assertArrayNotHasKey( Oihana::POLICIES , $access[ Oihana::ROLES ][ 1 ] ) ;
        $this->assertArrayNotHasKey( Oihana::POLICIES , $access[ Oihana::SERVICES ][ 1 ] ) ;
        $this->assertFalse( $access[ Oihana::ROLES ][ 1 ][ PermissionAccess::DIRECT ] ) ;
        $this->assertNotContains( 'user_has_permissions' , $this->edgesRead ) ;
        $this->assertNotContains( 'user_has_roles' , $this->edgesRead ) ;

        $users = $this->holders()->read( 'quotes' , [ Oihana::USERS ] ) ;

        $this->assertSame( [ 'everyone' , 'users' ] , array_keys( $users ) ) ;
        $this->assertSame( 4 , $users[ Oihana::USERS ][ Output::TOTAL ] , 'the roles are followed all the same' ) ;
        $this->assertArrayNotHasKey( Oihana::ROLES , $users[ Oihana::USERS ][ PermissionAccess::ITEMS ][ 0 ] ) ;

        $this->assertSame( [ 'everyone' => false ] , $this->holders()->read( 'quotes' , [] ) ) ;
    }

    /**
     * Only the fields shown leave the base : never the whole account.
     */
    public function testOnlyTheFieldsShownAreRead() :void
    {
        $asked = [] ;
        $edges = static::getStubBuilder( Edges::class )->disableOriginalConstructor()->onlyMethods( [ 'getInboundVertices' ] )->getStub() ;

        $edges->method( 'getInboundVertices' )->willReturnCallback( function( ?string $to , array $init ) use ( &$asked ) :array
        {
            $asked[] = [ $init[ AQL::RAW ] ?? null , $init[ AQL::RETURN ] ?? null ] ;
            return [] ;
        }) ;

        new PermissionHolders( $edges , $edges , $edges , $edges , $edges , $edges , $edges )->read( 'quotes' ) ;

        $this->assertContains( [ true , 'KEEP(vertex,"_key","givenName","familyName","email","status")' ] , $asked ) ;
        $this->assertCount( 4 , $asked , 'no policy, no role : nothing else to follow' ) ;
    }
}
