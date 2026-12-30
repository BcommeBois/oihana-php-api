<?php

namespace tests\oihana\api\helpers\accounts ;

use oihana\arango\db\enums\AQL ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\TestCase ;

use function oihana\api\helpers\accounts\accountJoins ;

/**
 * The accounts a document names : their name, and nothing else.
 *
 * @package tests\oihana\api\helpers\accounts
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\api\helpers\accounts\accountJoins' )]
final class AccountJoinsTest extends TestCase
{
    public function testEachAccountIsServedByItsNameAlone() :void
    {
        $joins = accountJoins( 'users.model' , 'author' , 'publishedBy' ) ;

        $this->assertSame( [ 'author' , 'publishedBy' ] , array_keys( $joins ) ) ;

        foreach( $joins as $join )
        {
            $this->assertSame( 'users.model' , $join[ AQL::MODEL ] ) ;
            $this->assertSame( Schema::_KEY , $join[ AQL::KEY ] ) ;
            $this->assertSame( [ Schema::_KEY , Schema::GIVEN_NAME , Schema::FAMILY_NAME ] , array_keys( $join[ AQL::FIELDS ] ) ) ;
        }
    }

    public function testNoFieldGivesNoJoin() :void
    {
        $this->assertSame( [] , accountJoins( 'users.model' ) ) ;
    }
}
