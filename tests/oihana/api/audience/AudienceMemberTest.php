<?php

namespace tests\oihana\api\audience ;

use oihana\api\audience\AudienceMember ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

/**
 * Somebody who asks to read what may be for some profiles, some roles or some people only.
 *
 * @package tests\oihana\api\audience
 * @author  Marc Alcaraz
 */
#[CoversClass( AudienceMember::class )]
final class AudienceMemberTest extends TestCase
{
    /**
     * @return iterable<string, array{bool, array<string, mixed>}>
     */
    public static function things() :iterable
    {
        yield 'their account'                => [ true  , [ 'users' => [ '43' , '42' ] , 'restricted' => true ] ] ;
        yield 'one of their roles'           => [ true  , [ 'roles' => [ '7' , '9' ] ] ] ;
        yield 'both'                         => [ true  , [ 'roles' => [ '7' ] , 'users' => [ '42' ] ] ] ;
        yield 'one of their profiles'        => [ true  , [ 'profiles' => [ '4' , '5' ] , 'roles' => [ '9' ] ] ] ;
        yield 'another profile'              => [ false , [ 'profiles' => [ '5' , '7' , '42' ] , 'restricted' => true ] ] ;
        yield 'somebody else, another role'  => [ false , [ 'roles' => [ '9' ] , 'users' => [ '43' ] ] ] ;
        yield 'an account, not a role'       => [ false , [ 'roles' => [ '42' ] , 'users' => [ '7' ] ] ] ;
        yield 'nobody'                       => [ false , [ 'roles' => [] , 'users' => [] , 'restricted' => true ] ] ;
        yield 'nothing told'                 => [ false , [ 'roles' => null , 'users' => null ] ] ;
        yield 'nothing at all'               => [ false , [] ] ;
    }

    /**
     * @param array<string, mixed> $thing
     */
    #[DataProvider( 'things' )]
    public function testAThingNamesThemOneOfTheirRolesOrOneOfTheirProfiles( bool $named , array $thing ) :void
    {
        $this->assertSame( $named , new AudienceMember( '42' , [ '7' , '8' ] , [ '4' ] )->isNamedBy( (object) $thing ) ) ;
        $this->assertFalse( new AudienceMember()->isNamedBy( (object) $thing ) ) ; // no account asks
    }
}
