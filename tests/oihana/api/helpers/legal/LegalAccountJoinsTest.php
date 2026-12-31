<?php

namespace tests\oihana\api\helpers\legal ;

use oihana\arango\db\enums\AQL ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\TestCase ;

use xyz\oihana\schema\legal\LegalDocument ;
use xyz\oihana\schema\legal\LegalDocumentVersion ;

use function oihana\api\helpers\legal\legalAccountJoins ;

/**
 * The accounts a text people read or accept names : their name, and nothing else.
 *
 * @package tests\oihana\api\helpers\legal
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\api\helpers\legal\legalAccountJoins' )]
final class LegalAccountJoinsTest extends TestCase
{
    public function testEachAccountIsServedByItsNameAlone() :void
    {
        $joins = legalAccountJoins( 'users.model' ) ;
        $names = [ LegalDocument::RETIRED_BY , LegalDocument::USERS , LegalDocumentVersion::CANCELLED_BY , LegalDocumentVersion::PUBLISHED_BY , Schema::AUTHOR ] ;

        $this->assertEqualsCanonicalizing( $names , array_keys( $joins ) ) ;

        foreach( $joins as $join )
        {
            $this->assertSame( 'users.model' , $join[ AQL::MODEL ] ) ;
            $this->assertSame( Schema::_KEY , $join[ AQL::KEY ] ) ;
            $this->assertSame( [ Schema::_KEY , Schema::GIVEN_NAME , Schema::FAMILY_NAME ] , array_keys( $join[ AQL::FIELDS ] ) ) ;
        }
    }
}
