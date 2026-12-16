<?php

namespace tests\oihana\api\config;

use oihana\api\config\ConfigDiff;
use oihana\api\config\enums\ConfigDiffKey;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass( ConfigDiff::class )]
class ConfigDiffTest extends TestCase
{
    private ConfigDiff $diff ;

    protected function setUp() :void
    {
        $this->diff = new ConfigDiff() ;
    }

    public function testFlattenDescendsAssociativeArrays() :void
    {
        $flat = $this->diff->flatten([ 'app' => [ 'baseUrl' => 'x' , 'debug' => true ] ]) ;

        $this->assertArrayHasKey( 'app.baseUrl' , $flat ) ;
        $this->assertArrayHasKey( 'app.debug'   , $flat ) ;
    }

    public function testFlattenTreatsListsAsLeaves() :void
    {
        // A list value (passthrough = [ ... ]) must be a single leaf, not
        // descended into per-index.
        $flat = $this->diff->flatten([ 'auth' => [ 'passthrough' => [ '/a' , '/b' ] ] ]) ;

        $this->assertArrayHasKey( 'auth.passthrough' , $flat ) ;
        $this->assertArrayNotHasKey( 'auth.passthrough.0' , $flat ) ;
    }

    public function testFlattenTreatsEmptyArrayAsLeaf() :void
    {
        $flat = $this->diff->flatten([ 'exposed' => [] ]) ;

        $this->assertSame( [ 'exposed' => true ] , $flat ) ;
    }

    public function testCompareDetectsMissingAndExtra() :void
    {
        $reference = [ 'emails' => [ 'logoUrl' => 'x' , 'loginUrl' => 'y' ] ] ;
        $candidate = [ 'emails' => [ 'logoUrl' => 'x' , 'companyName' => 'z' ] ] ;

        $result = $this->diff->compare( $reference , $candidate ) ;

        $this->assertSame( [ 'emails.loginUrl' ]    , $result[ ConfigDiffKey::MISSING ] ) ;
        $this->assertSame( [ 'emails.companyName' ] , $result[ ConfigDiffKey::EXTRA ] ) ;
    }

    public function testFlattenValuesPreservesLeafValues() :void
    {
        $flat = $this->diff->flattenValues([ 'arango' => [ 'password' => 'xxxxxx' , 'timeout' => 6 ] ]) ;

        $this->assertSame( 'xxxxxx' , $flat[ 'arango.password' ] ) ;
        $this->assertSame( 6        , $flat[ 'arango.timeout' ] ) ;
    }

    public function testCompareIgnoresValues() :void
    {
        // Same keys, different values (placeholder vs real) → no diff.
        $reference = [ 'ui' => [ 'baseUrl' => '{{{ui.baseUrl}}}' ] ] ;
        $candidate = [ 'ui' => [ 'baseUrl' => 'https://app.example.com' ] ] ;

        $result = $this->diff->compare( $reference , $candidate ) ;

        $this->assertSame( [] , $result[ ConfigDiffKey::MISSING ] ) ;
        $this->assertSame( [] , $result[ ConfigDiffKey::EXTRA ] ) ;
    }
}
