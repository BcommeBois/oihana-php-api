<?php

namespace tests\oihana\api\controllers\auth\traits;

use oihana\api\controllers\auth\traits\CurrentUserTrait;
use oihana\arango\enums\Arango;
use oihana\arango\enums\Filter;
use oihana\arango\models\Documents;
use oihana\controllers\enums\Skin;
use oihana\enums\http\RequestAttribute;

use org\schema\constants\Schema;
use org\schema\Person;

use xyz\oihana\schema\auth\Role;
use xyz\oihana\schema\auth\User;
use xyz\oihana\schema\business\BusinessIdentity;

use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\TestCase;

use Psr\Http\Message\ServerRequestInterface;

use Slim\Psr7\Factory\ServerRequestFactory;

use tests\oihana\api\help\HelpModel;

/**
 * Named fixture composing {@see CurrentUserTrait} and exposing its members.
 */
class CurrentUserFixture
{
    use CurrentUserTrait
    {
        getCurrentUserId       as public ;
        getCurrentUserMaxLevel as public ;
        getCurrentUserMember   as public ;
        getCurrentUserRoleKeys as public ;
        resolveUserKey         as public ;
    }

    /**
     * Sets the users model the caller is read from.
     */
    public function withUsersModel( ?Documents $usersModel ) :static
    {
        $this->usersModel = $usersModel ;
        return $this ;
    }
}

/**
 * Essays the resolution of the current user : their Zitadel id read from the
 * request, the highest level of their roles, and their `_key`.
 *
 * Every path that cannot read the caller answers the most restrictive value :
 * no id, a level of zero, no key.
 */
#[CoversTrait( CurrentUserTrait::class )]
final class CurrentUserTraitTest extends TestCase
{
    private const string CALLER_ID  = '600001' ;
    private const string CALLER_KEY = '500001' ;

    // =========================================================================
    // getCurrentUserId
    // =========================================================================

    public function testTheIdIsReadFromTheRequest() :void
    {
        $this->assertSame( self::CALLER_ID , new CurrentUserFixture()->getCurrentUserId( $this->callerRequest() ) ) ;
    }

    public function testANonStringIdOrNoRequestIsNoId() :void
    {
        $fixture = new CurrentUserFixture() ;

        $this->assertNull( $fixture->getCurrentUserId( null ) ) ;
        $this->assertNull( $fixture->getCurrentUserId( $this->anonymousRequest()->withAttribute( RequestAttribute::USER_ID , 600001 ) ) ) ;
    }

    // =========================================================================
    // getCurrentUserMaxLevel
    // =========================================================================

    public function testWithoutRequestOrModelTheLevelIsZero() :void
    {
        $this->assertSame( 0 , new CurrentUserFixture()->getCurrentUserMaxLevel( $this->callerRequest() ) ) ;
        $this->assertSame( 0 , new CurrentUserFixture()->withUsersModel( $this->usersModel( $this->caller( 50 ) ) )->getCurrentUserMaxLevel( null ) ) ;
    }

    public function testAnAnonymousCallerHasLevelZero() :void
    {
        $usersModel = $this->getMockBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'get' ])->getMock() ;
        $usersModel->expects( $this->never() )->method( 'get' ) ;

        $this->assertSame( 0 , new CurrentUserFixture()->withUsersModel( $usersModel )->getCurrentUserMaxLevel( $this->anonymousRequest() ) ) ;
    }

    public function testAnUnknownOrRolelessCallerHasLevelZero() :void
    {
        $this->assertSame( 0 , $this->levelOf( null ) ) ;
        $this->assertSame( 0 , $this->levelOf( (object) [ Schema::_KEY => self::CALLER_KEY ] ) ) ;
        $this->assertSame( 0 , $this->levelOf( (object) [ User::ROLES => [] ] ) ) ;
        $this->assertSame( 0 , $this->levelOf( (object) [ User::ROLES => 'admin' ] ) ) ;
    }

    /**
     * 🚨 A level that cannot be read grants nothing : it counts as zero, and the
     * highest readable level wins.
     */
    public function testTheLevelIsTheHighestReadableOne() :void
    {
        $user = (object)
        [
            User::ROLES =>
            [
                (object) [ Role::LEVEL => '30' ] ,
                (object) [ Role::LEVEL => 'high' ] ,
                (object) [] ,
                [ Role::LEVEL => 900 ] ,
            ] ,
        ] ;

        $this->assertSame( 30 , $this->levelOf( $user ) ) ;
    }

    /**
     * The model given to the call outranks the one of the trait, and the caller
     * is read by their identifier with the default skin : the full one would load
     * every permission of every role for one number.
     */
    public function testTheGivenModelOutranksTheOneOfTheTrait() :void
    {
        $read  = null ;
        $model = static::getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'get' ])->getStub() ;

        $model->method( 'get' )->willReturnCallback
        (
            function( array $init ) use ( &$read ) :object
            {
                $read = $init ;
                return $this->caller( 70 ) ;
            }
        ) ;

        $fixture = new CurrentUserFixture()->withUsersModel( $this->usersModel( $this->caller( 10 ) ) ) ;

        $this->assertSame( 70 , $fixture->getCurrentUserMaxLevel( $this->callerRequest() , $model ) ) ;
        $this->assertSame( [ Arango::KEY => Schema::IDENTIFIER , Arango::VALUE => self::CALLER_ID , Arango::SKIN => Skin::DEFAULT ] , $read ) ;
    }

    // =========================================================================
    // getCurrentUserMember
    // =========================================================================

    public function testACallerReadsWithTheirKeyAndTheirRoles() :void
    {
        $user   = (object) [ Schema::_KEY => self::CALLER_KEY , User::ROLES => [ (object) [ Schema::_KEY => '30' ] , (object) [] ] ] ;
        $member = new CurrentUserFixture()->withUsersModel( $this->usersModel( $user ) )->getCurrentUserMember( $this->callerRequest() ) ;

        $this->assertSame( [ self::CALLER_KEY , [ '30' ] ] , [ $member->key , $member->roles ] ) ;
    }

    /**
     * 🔑 The profiles are told by what the account holds now : its roles, and the persons it is linked to. Nothing is read of them when
     * nobody asks for them.
     */
    public function testACallerReadsWithTheirProfilesWhereTheyAreAsked() :void
    {
        $profiles = new HelpModel
        ([
            '4' => [ '_key' => '4' , 'role' => '30' , 'expectedType' => 'Seller' ] ,
            '5' => [ '_key' => '5' , 'role' => '30' , 'expectedType' => 'Buyer'  ] ,
            '6' => [ '_key' => '6' , 'role' => '31' , 'expectedType' => 'Seller' ] ,
            '7' => [ '_key' => '7' , 'role' => '30' , 'expectedType' => 'Driver' ] ,
        ]) ;

        $user = (object)
        [
            Schema::_KEY     => self::CALLER_KEY ,
            User::ROLES      => [ (object) [ Schema::_KEY => '30' ] ] ,
            User::IDENTITIES =>
            [
                new BusinessIdentity( [ BusinessIdentity::SUBJECT => new Person( [ Schema::ADDITIONAL_TYPE => 'Seller' ] ) ] ) ,
                new BusinessIdentity( [ BusinessIdentity::SUBJECT => [ Schema::ADDITIONAL_TYPE => [ 'Other' , 'Driver' ] ] ] ) ,
                new BusinessIdentity( [ BusinessIdentity::SUBJECT => '12' ] ) ,
                (object) [] ,
                'Buyer' ,
            ] ,
        ] ;

        $fixture = new CurrentUserFixture()->withUsersModel( $this->usersModel( $user ) ) ;

        $this->assertSame( [ '4' , '7' ] , $fixture->getCurrentUserMember( $this->callerRequest() , $profiles )->profiles ) ;
        $this->assertSame( [] , $fixture->getCurrentUserMember( $this->callerRequest() )->profiles ) ;
        $this->assertSame( [] , $fixture->getCurrentUserMember( $this->anonymousRequest() , $profiles )->profiles ) ;
    }

    public function testWhoIsNoAccountReadsWithNothing() :void
    {
        $user = (object) [ Schema::_KEY => self::CALLER_KEY ] ;

        foreach( [ [ null , $this->callerRequest() ] , [ $user , $this->anonymousRequest() ] , [ (object) [ Schema::_KEY => 12 , User::ROLES => '30' ] , $this->callerRequest() ] ] as [ $found , $request ] )
        {
            $member = new CurrentUserFixture()->withUsersModel( $this->usersModel( $found ) )->getCurrentUserMember( $request ) ;

            $this->assertSame( [ null , [] ] , [ $member->key , $member->roles ] ) ;
        }
    }

    // =========================================================================
    // getCurrentUserRoleKeys
    // =========================================================================

    public function testTheKeysOfTheRolesAreThoseThatCanBeRead() :void
    {
        $roles   = [ (object) [ Schema::_KEY => '30' ] , (object) [] , (object) [ Schema::_KEY => 31 ] , (object) [ Schema::_KEY => '32' ] , 'admin' ] ;
        $fixture = new CurrentUserFixture()->withUsersModel( $this->usersModel( (object) [ User::ROLES => $roles ] ) ) ;

        $this->assertSame( [ '30' , '32' ] , $fixture->getCurrentUserRoleKeys( $this->callerRequest() ) ) ;
    }

    public function testACallerWhoIsNotAUserHasNoRole() :void
    {
        $this->assertSame( [] , new CurrentUserFixture()->withUsersModel( $this->usersModel( null ) )->getCurrentUserRoleKeys( $this->callerRequest() ) ) ;
        $this->assertSame( [] , new CurrentUserFixture()->withUsersModel( $this->usersModel( $this->caller( 50 ) ) )->getCurrentUserRoleKeys( $this->anonymousRequest() ) ) ;
        $this->assertSame( [] , new CurrentUserFixture()->getCurrentUserRoleKeys( $this->callerRequest() ) ) ;
    }

    // =========================================================================
    // resolveUserKey
    // =========================================================================

    public function testWithoutModelNoKeyResolves() :void
    {
        $this->assertNull( new CurrentUserFixture()->resolveUserKey( self::CALLER_ID ) ) ;
    }

    /**
     * The account is found by its identifier, and only its `_key` is read.
     */
    public function testTheKeyAloneIsReadByTheIdentifier() :void
    {
        $read  = null ;
        $model = static::getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'get' ])->getStub() ;

        $model->method( 'get' )->willReturnCallback
        (
            function( array $init ) use ( &$read ) :object
            {
                $read = $init ;
                return (object) [ Schema::_KEY => self::CALLER_KEY ] ;
            }
        ) ;

        $this->assertSame( self::CALLER_KEY , new CurrentUserFixture()->withUsersModel( $model )->resolveUserKey( self::CALLER_ID ) ) ;

        $this->assertSame
        (
            [
                Arango::KEY          => Schema::IDENTIFIER ,
                Arango::QUERY_FIELDS => [ Schema::_KEY => Filter::DEFAULT ] ,
                Arango::VALUE        => self::CALLER_ID ,
            ] ,
            $read
        ) ;
    }

    /**
     * A missing or empty identifier resolves to nothing, without reading the users.
     */
    public function testAMissingIdentifierResolvesToNothingWithoutAnyRead() :void
    {
        $model = $this->getMockBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'get' ])->getMock() ;
        $model->expects( $this->never() )->method( 'get' ) ;

        $fixture = new CurrentUserFixture()->withUsersModel( $model ) ;

        $this->assertNull( $fixture->resolveUserKey( null ) ) ;
        $this->assertNull( $fixture->resolveUserKey( ''   ) ) ;
    }

    public function testAnUnknownUserOrANonStringKeyResolvesToNothing() :void
    {
        $this->assertNull( new CurrentUserFixture()->withUsersModel( $this->usersModel( null ) )->resolveUserKey( self::CALLER_ID ) ) ;
        $this->assertNull( new CurrentUserFixture()->withUsersModel( $this->usersModel( (object) [ Schema::_KEY => 500001 ] ) )->resolveUserKey( self::CALLER_ID ) ) ;
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    /**
     * A request without authenticated caller.
     */
    private function anonymousRequest() :ServerRequestInterface
    {
        return new ServerRequestFactory()->createServerRequest( 'GET' , '/me' ) ;
    }

    /**
     * A user holding one role of the given level.
     */
    private function caller( int $level ) :object
    {
        return (object) [ Schema::_KEY => self::CALLER_KEY , User::ROLES => [ (object) [ Role::LEVEL => $level ] ] ] ;
    }

    /**
     * A request carrying the authenticated caller.
     */
    private function callerRequest() :ServerRequestInterface
    {
        return $this->anonymousRequest()->withAttribute( RequestAttribute::USER_ID , self::CALLER_ID ) ;
    }

    /**
     * The level of the caller when the users model answers the given user.
     */
    private function levelOf( ?object $user ) :int
    {
        return new CurrentUserFixture()->withUsersModel( $this->usersModel( $user ) )->getCurrentUserMaxLevel( $this->callerRequest() ) ;
    }

    /**
     * A users model answering the given user to any read.
     */
    private function usersModel( ?object $user ) :Documents
    {
        $model = static::getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'get' ])->getStub() ;
        $model->method( 'get' )->willReturn( $user ) ;

        return $model ;
    }
}
