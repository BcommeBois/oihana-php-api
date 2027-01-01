<?php

namespace tests\oihana\api\helpers\audience ;

use oihana\arango\db\enums\AQL ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\TestCase ;

use function oihana\api\helpers\audience\audienceJoins ;

/**
 * The readers a thing names : what is needed to show them, and nothing else.
 *
 * @package tests\oihana\api\helpers\audience
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\api\helpers\audience\audienceJoins' )]
final class AudienceJoinsTest extends TestCase
{
    public function testTheRolesAndThePeopleAreServedByWhatShowsThem() :void
    {
        $joins = audienceJoins( 'roles.model' , 'users.model' ) ;

        $this->assertSame( [ 'roles' , 'users' ] , array_keys( $joins ) ) ;
        $this->assertSame( [ 'roles.model' , 'users.model' ] , array_column( $joins , AQL::MODEL ) ) ;
        $this->assertSame( [ '_key' , '_key' ] , array_column( $joins , AQL::KEY ) ) ;
        $this->assertSame( [ '_key' , 'name' , 'alternateName' , 'color' ] , array_keys( $joins[ 'roles' ][ AQL::FIELDS ] ) ) ;
        $this->assertSame( [ '_key' , 'givenName' , 'familyName' ] , array_keys( $joins[ 'users' ][ AQL::FIELDS ] ) ) ;
    }

    public function testTheProfilesAreServedWhereAThingMayBeForThem() :void
    {
        $joins = audienceJoins( 'roles.model' , 'users.model' , 'profiles.model' ) ;

        $this->assertEquals( audienceJoins( 'roles.model' , 'users.model' ) , array_diff_key( $joins , [ 'profiles' => 0 ] ) ) ;
        $this->assertSame( [ '_key' , 'profiles.model' ] , [ $joins[ 'profiles' ][ AQL::KEY ] , $joins[ 'profiles' ][ AQL::MODEL ] ] ) ;
        $this->assertSame( [ '_key' , 'name' , 'color' ] , array_keys( $joins[ 'profiles' ][ AQL::FIELDS ] ) ) ;
    }
}
