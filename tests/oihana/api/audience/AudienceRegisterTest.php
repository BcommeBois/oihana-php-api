<?php

namespace tests\oihana\api\audience ;

use oihana\api\audience\AudienceRegister ;
use oihana\api\exceptions\InvalidFieldsException ;
use oihana\arango\clients\exceptions\enums\ErrorCode ;
use oihana\arango\models\Documents ;
use oihana\models\notices\AfterDelete ;
use oihana\signals\Signal ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Psr\Log\LoggerInterface ;

use tests\oihana\api\help\HelpModel ;

/**
 * Who reads a thing : the readers somebody chooses, and what is left of them once an account is removed.
 *
 * @package tests\oihana\api\audience
 * @author  Marc Alcaraz
 */
#[CoversClass( AudienceRegister::class )]
final class AudienceRegisterTest extends TestCase
{
    protected function setUp() :void
    {
        $this->things = new HelpModel
        ([
            'both'  => [ '_key' => 'both'  , 'roles' => [ '7' ] , 'users' => [ '42' , '43' ] , 'restricted' => true ] ,
            'last'  => [ '_key' => 'last'  , 'roles' => []      , 'users' => [ '42' ]        , 'restricted' => true ] ,
            'open'  => [ '_key' => 'open'  , 'roles' => []      , 'users' => []              , 'restricted' => false ] ,
            'older' => [ '_key' => 'older' ] ,
        ]) ;

        $this->register = $this->register() ;
    }

    /**
     * The register.
     */
    private AudienceRegister $register ;

    /**
     * The things, in memory.
     */
    private HelpModel $things ;

    // =========================================================================
    // Choosing
    // =========================================================================

    public function testAThingIsClosedAsSoonAsItHasAReader() :void
    {
        $this->assertSame( [ 'roles' => [ '7' ] , 'users' => []       , 'restricted' => true  ] , $this->register->chosen( [ '7' ] , [] ) ) ;
        $this->assertSame( [ 'roles' => []      , 'users' => [ '42' ] , 'restricted' => true  ] , $this->register->chosen( [] , [ '42' ] ) ) ;
        $this->assertSame( [ 'roles' => []      , 'users' => []       , 'restricted' => false ] , $this->register->chosen( [] , [] ) ) ;
    }

    public function testAThingMayBeForProfiles() :void
    {
        $register = $this->register( profiles : true ) ;

        $this->assertSame( [ 'profiles' => [ '4' ] , 'roles' => [] , 'users' => [] , 'restricted' => true  ] , $register->chosen( [] , [] , null , [ '4' ] ) ) ;
        $this->assertSame( [ 'profiles' => []      , 'roles' => [] , 'users' => [] , 'restricted' => false ] , $register->chosen( [] , [] , (object) [ 'profiles' => [ '4' ] ] , [] ) ) ;
        $this->assertTrue( AudienceRegister::isRestricted( (object) [ 'profiles' => [ '4' ] ] ) ) ;
    }

    /**
     * 🔑 An application that does not know the profiles changes the readers of a thing that has none, and of no other.
     */
    public function testTheProfilesOfAThingAreNeverForgotten() :void
    {
        $register = $this->register( profiles : true ) ;

        $this->assertSame( [ 'roles' => [ '7' ] , 'users' => [] , 'restricted' => true ] , $register->chosen( [ '7' ] , [] , (object) [ 'profiles' => [] ] ) ) ;
        $this->assertSame( [ 'profiles' ] , self::refused( static fn() => $register->chosen( [] , [] , (object) [ 'profiles' => [ '4' ] ] ) ) ) ;
    }

    public function testAProfileIsRefusedWhenItIsUnknownOrWhenNothingIsForThem() :void
    {
        $register = $this->register( profiles : true ) ;

        $this->assertSame( [ 'profiles' ] , self::refused( static fn() => $register->chosen( [ '7' ] , [] , null , [ '4' , '999' ] ) ) ) ;
        $this->assertSame( [ 'profiles' ] , self::refused( fn() => $this->register->chosen( [ '7' ] , [] , null , [] ) ) ) ;
        $this->assertSame( [ '999' ] , $register->chosen( [] , [] , (object) [ 'profiles' => [ '999' ] ] , [ '999' ] )[ 'profiles' ] ) ; // it has it already
    }

    public function testTheProfilesAreNamedAndANameMayBeShared() :void
    {
        $profiles = new HelpModel
        ([
            '4' => [ '_key' => '4' , 'name' => 'Seller' ] ,
            '5' => [ '_key' => '5' , 'name' => 'Buyer'  ] ,
            '6' => [ '_key' => '6' , 'name' => 'Seller' ] ,
            '9' => [ '_key' => '9' , 'name' => 'Seller' ] ,
        ]) ;

        $names = new AudienceRegister( $this->things , new HelpModel() , new HelpModel() , profiles : $profiles )->profileNames() ;

        $this->assertSame( [ 4 => 'Seller' , 5 => 'Buyer' , 6 => 'Seller' , 9 => 'Seller' ] , $names ) ;
        $this->assertSame( [ 'Seller' ] , AudienceRegister::sharedNames( $names ) ) ;
        $this->assertSame( [] , AudienceRegister::sharedNames( [ 4 => 'Seller' , 5 => 'Buyer' ] ) ) ;
        $this->assertSame( [] , $this->register->profileNames() ) ;
    }

    public function testAThingWithoutAReaderMayStayClosed() :void
    {
        $this->assertSame( [ 'roles' => [] , 'users' => [] , 'restricted' => true ] , $this->register->closed() ) ;
    }

    public function testAThingIsRestrictedWhenItSaysSoOrHasAReader() :void
    {
        foreach( [ [ 'restricted' => true ] , [ 'roles' => [ '7' ] ] , [ 'users' => [ '42' ] , 'restricted' => false ] ] as $thing )
        {
            $this->assertTrue( AudienceRegister::isRestricted( (object) $thing ) ) ;
        }

        foreach( [ [] , [ 'restricted' => false , 'roles' => [] , 'users' => [] ] , [ 'restricted' => null , 'roles' => null , 'users' => null ] ] as $thing )
        {
            $this->assertFalse( AudienceRegister::isRestricted( (object) $thing ) ) ;
        }
    }

    public function testTheRolesAreNamed() :void
    {
        $roles = new HelpModel( [ '7' => [ '_key' => '7' , 'name' => 'admin' ] , '8' => [ '_key' => '8' , 'name' => 'seller' ] ] ) ;

        $this->assertSame( [ 7 => 'admin' , 8 => 'seller' ] , new AudienceRegister( $this->things , $roles , new HelpModel() )->roleNames() ) ;
    }

    public function testAnUnknownReaderIsNamed() :void
    {
        try
        {
            $this->register->chosen( [ '7' , '999' ] , [ '42' , '888' , '777' ] ) ;
        }
        catch( InvalidFieldsException $exception )
        {
            $this->assertSame( [ 'roles' , 'users' ] , array_keys( $exception->errors ) ) ;
            $this->assertStringEndsWith( ': 999'      , $exception->errors[ 'roles' ] ) ;
            $this->assertStringEndsWith( ': 888, 777' , $exception->errors[ 'users' ] ) ;
            return ;
        }

        $this->fail( 'Unknown readers were taken.' ) ;
    }

    public function testAReaderTheThingAlreadyHasIsNotCheckedAgain() :void
    {
        $stored = (object) [ 'roles' => [ '999' ] , 'users' => [ '888' ] ] ;

        $this->assertSame( [ '999' , '7' ] , $this->register->chosen( [ '999' , '7' ] , [ '888' ] , $stored )[ 'roles' ] ) ;

        $this->expectException( InvalidFieldsException::class ) ;

        $this->register->chosen( [ '888' ] , [] , $stored ) ; // one of its people is not one of its roles
    }

    // =========================================================================
    // An account that is removed
    // =========================================================================

    public function testAnAccountThatIsRemovedLeavesEveryListAndOpensNothing() :void
    {
        $users = $this->users() ;

        $this->assertSame( $this->register , $this->register->register( $users ) ) ;

        $users->afterDelete?->emit( new AfterDelete( data : (object) [ '_key' => '42' ] , target : $users ) ) ;

        $this->assertSame( [ [ '43' ] , [] ] , [ $this->things->rows[ 'both' ][ 'users' ] , $this->things->rows[ 'last' ][ 'users' ] ] ) ;
        $this->assertTrue( $this->things->rows[ 'last' ][ 'restricted' ] ) ;
        $this->assertTrue( $this->things->untouched ) ;
        $this->assertArrayNotHasKey( 'users' , $this->things->rows[ 'older' ] ) ;
    }

    public function testSeveralAccountsAreRemovedAtOnce() :void
    {
        $users = $this->users() ;

        $this->register->register( $users ) ;

        $users->afterDelete?->emit( new AfterDelete( data : [ (object) [ '_key' => '42' ] , null , (object) [ '_key' => '' ] , (object) [ '_key' => '43' ] ] , target : $users ) ) ;

        $this->assertSame( [] , $this->things->rows[ 'both' ][ 'users' ] ) ;
        $this->assertSame( [ '7' ] , $this->things->rows[ 'both' ][ 'roles' ] ) ;
    }

    public function testAFailureIsToldAndStopsNothing() :void
    {
        $logger = $this->createMock( LoggerInterface::class ) ;
        $users  = $this->users() ;

        $logger->expects( $this->once() )->method( 'error' )->with( $this->stringContains( 'The user 42' ) ) ;

        $this->register( $logger )->register( $users ) ;
        $this->things->error = ErrorCode::ARANGO_CONFLICT ;

        $users->afterDelete?->emit( new AfterDelete( data : (object) [ '_key' => '42' ] , target : $users ) ) ;
    }

    /**
     * Returns the fields that are refused.
     *
     * @param callable():mixed $work
     *
     * @return list<string>
     */
    private static function refused( callable $work ) :array
    {
        try
        {
            $work() ;
        }
        catch( InvalidFieldsException $exception )
        {
            return array_keys( $exception->errors ) ;
        }

        return [] ;
    }

    /**
     * Returns the register : the roles 7 and 8 exist, the accounts 42 and 43, and the profile 4 when a thing may be for one.
     */
    private function register( ?LoggerInterface $logger = null , bool $profiles = false ) :AudienceRegister
    {
        return new AudienceRegister
        (
            $this->things ,
            new HelpModel( [ '7' => [ '_key' => '7' ] , '8' => [ '_key' => '8' ] ] ) ,
            new HelpModel( [ '42' => [ '_key' => '42' ] , '43' => [ '_key' => '43' ] ] ) ,
            $logger ,
            $profiles ? new HelpModel( [ '4' => [ '_key' => '4' ] ] ) : null
        ) ;
    }

    /**
     * Returns a model of the accounts that tells what it removes.
     */
    private function users() :Documents
    {
        $users = static::getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods( [] )->getStub() ;

        $users->afterDelete = new Signal() ;

        return $users ;
    }
}
