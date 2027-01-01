<?php

namespace tests\oihana\api\helpers\audience ;

use oihana\api\audience\AudienceMember ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use function oihana\api\helpers\audience\audienceCondition ;

/**
 * The condition that keeps what somebody reads.
 *
 * @package tests\oihana\api\helpers\audience
 * @author  Marc Alcaraz
 */
#[CoversClass( AudienceMember::class )]
#[CoversFunction( 'oihana\api\helpers\audience\audienceCondition' )]
final class AudienceConditionTest extends TestCase
{
    /**
     * What is for everybody.
     */
    private const string OPEN = '(doc.restricted != true && LENGTH(doc.profiles) == 0 && LENGTH(doc.roles) == 0 && LENGTH(doc.users) == 0)' ;

    /**
     * @return array<string, array{ 0 : AudienceMember , 1 : string , 2 : array<string, mixed> }>
     */
    public static function members() :array
    {
        return
        [
            'nobody in particular'     => [ new AudienceMember()                   , self::OPEN , [] ] ,
            'a person'                 => [ new AudienceMember( '42' )             , '(' . self::OPEN . ' || @audience_users IN doc.users)' , [ 'audience_users' => '42' ] ] ,
            'a person who has a role'  => [ new AudienceMember( '42' , [ '7' ] )   , '(' . self::OPEN . ' || doc.roles ANY IN @audience_roles || @audience_users IN doc.users)' , [ 'audience_roles' => [ '7' ] , 'audience_users' => '42' ] ] ,
            'a person of a profile'    =>
            [
                new AudienceMember( '42' , [ '7' ] , [ '4' ] ) ,
                '(' . self::OPEN . ' || doc.profiles ANY IN @audience_profiles || doc.roles ANY IN @audience_roles || @audience_users IN doc.users)' ,
                [ 'audience_profiles' => [ '4' ] , 'audience_roles' => [ '7' ] , 'audience_users' => '42' ] ,
            ] ,
            'roles without an account' => [ new AudienceMember( roles : [ '7' ] )  , '(' . self::OPEN . ' || doc.roles ANY IN @audience_roles)' , [ 'audience_roles' => [ '7' ] ] ] ,
        ] ;
    }

    /**
     * @param array<string, mixed> $expected
     */
    #[DataProvider( 'members' )]
    public function testItAsksOnlyWhatThePersonHas( AudienceMember $member , string $condition , array $expected ) :void
    {
        $binds = [] ;

        $this->assertSame( $condition , audienceCondition( $member , $binds ) ) ;
        $this->assertSame( $expected , $binds ) ;
    }

    public function testItIsWrittenOnAnyDocumentBesideOtherVariables() :void
    {
        $binds     = [ 'status' => 'published' ] ;
        $condition = audienceCondition( new AudienceMember( '42' ) , $binds , 'help_' , 'guide' ) ;

        $this->assertStringContainsString( '@help_users IN guide.users' , $condition ) ;
        $this->assertStringNotContainsString( 'doc.' , $condition ) ;
        $this->assertSame( [ 'status' => 'published' , 'help_users' => '42' ] , $binds ) ;
    }
}
