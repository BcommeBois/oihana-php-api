<?php

namespace tests\oihana\api\controllers\auth\traits;

use oihana\api\controllers\auth\traits\ApiResolverTrait;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;

use org\schema\constants\Schema;

use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\TestCase;

use tests\oihana\api\controllers\ControllerContainer;

/**
 * Named fixture composing {@see ApiResolverTrait} and exposing its members.
 */
class ApiResolverFixture
{
    use ApiResolverTrait
    {
        initializeApiResolver as public ;
        resolveApiKey         as public ;
    }

    /**
     * The apis model the trait reads, when any.
     */
    public function apisModel() :?Documents
    {
        return $this->apisModel ;
    }

    /**
     * The default identifier the trait falls back on.
     */
    public function defaultIdentifier() :string
    {
        return $this->defaultIdentifier ;
    }
}

/**
 * Essays the resolution of a free-form reference to an `apis` document : a
 * `_key` is kept, an identifier is turned into its `_key`, an empty reference
 * falls back on the default identifier, and anything else resolves to nothing.
 */
#[CoversTrait( ApiResolverTrait::class )]
final class ApiResolverTraitTest extends TestCase
{
    private const string API_IDENTIFIER = 'example-api' ;
    private const string API_KEY        = '71000001' ;

    // =========================================================================
    // initializeApiResolver
    // =========================================================================

    public function testTheModelAndTheDefaultAreReadFromTheInit() :void
    {
        $apisModel = $this->apisModel( [] ) ;
        $fixture   = new ApiResolverFixture() ;

        $fixture->initializeApiResolver
        (
            [
                ApiResolverFixture::APIS_MODEL         => Documents::class ,
                ApiResolverFixture::DEFAULT_IDENTIFIER => self::API_IDENTIFIER ,
            ] ,
            ControllerContainer::create([ Documents::class => $apisModel ])
        ) ;

        $this->assertSame( $apisModel , $fixture->apisModel() ) ;
        $this->assertSame( self::API_IDENTIFIER , $fixture->defaultIdentifier() ) ;
    }

    public function testWithoutInitNothingIsWired() :void
    {
        $fixture = new ApiResolverFixture() ;

        $fixture->initializeApiResolver( [] , null ) ;

        $this->assertNull( $fixture->apisModel() ) ;
        $this->assertSame( '' , $fixture->defaultIdentifier() ) ;
    }

    // =========================================================================
    // resolveApiKey
    // =========================================================================

    public function testWithoutModelNothingResolves() :void
    {
        $this->assertNull( new ApiResolverFixture()->resolveApiKey( self::API_KEY ) ) ;
    }

    public function testAnEmptyReferenceWithoutDefaultResolvesToNothing() :void
    {
        $fixture = $this->fixture( [] , default : '' ) ;

        $this->assertNull( $fixture->resolveApiKey( '   ' ) ) ;
    }

    public function testAKeyIsKept() :void
    {
        $fixture = $this->fixture([ Schema::_KEY => [ self::API_KEY => (object) [ Schema::_KEY => self::API_KEY ] ] ]) ;

        $this->assertSame( self::API_KEY , $fixture->resolveApiKey( ' ' . self::API_KEY . ' ' ) ) ;
    }

    /**
     * A document found by key without `_key` field keeps the reference itself.
     */
    public function testADocumentFoundByKeyWithoutKeyFieldKeepsTheReference() :void
    {
        $fixture = $this->fixture([ Schema::_KEY => [ self::API_KEY => (object) [ Schema::NAME => 'Example' ] ] ]) ;

        $this->assertSame( self::API_KEY , $fixture->resolveApiKey( self::API_KEY ) ) ;
    }

    public function testAnIdentifierIsTurnedIntoItsKey() :void
    {
        $fixture = $this->fixture([ Schema::IDENTIFIER => [ self::API_IDENTIFIER => (object) [ Schema::_KEY => 71000001 ] ] ]) ;

        $this->assertSame( self::API_KEY , $fixture->resolveApiKey( self::API_IDENTIFIER ) ) ;
    }

    /**
     * An empty or non-string reference falls back on the default identifier.
     */
    public function testAMissingReferenceFallsBackOnTheDefaultIdentifier() :void
    {
        $fixture = $this->fixture([ Schema::IDENTIFIER => [ self::API_IDENTIFIER => (object) [ Schema::_KEY => self::API_KEY ] ] ]) ;

        $this->assertSame( self::API_KEY , $fixture->resolveApiKey( null ) ) ;
        $this->assertSame( self::API_KEY , $fixture->resolveApiKey( '' ) ) ;
        $this->assertSame( self::API_KEY , $fixture->resolveApiKey( [ self::API_IDENTIFIER ] ) ) ;
    }

    public function testADocumentFoundByIdentifierWithoutKeyResolvesToNothing() :void
    {
        $fixture = $this->fixture([ Schema::IDENTIFIER => [ self::API_IDENTIFIER => (object) [ Schema::NAME => 'Example' ] ] ]) ;

        $this->assertNull( $fixture->resolveApiKey( self::API_IDENTIFIER ) ) ;
    }

    public function testAnUnknownReferenceResolvesToNothing() :void
    {
        $this->assertNull( $this->fixture( [] )->resolveApiKey( 'unknown-api' ) ) ;
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    /**
     * An apis model answering, for each field read, the documents of the given map.
     *
     * @param array<string, array<string, object>> $documents The documents, by field then by value.
     */
    private function apisModel( array $documents ) :Documents
    {
        $model = static::getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'get' ])->getStub() ;

        $model->method( 'get' )->willReturnCallback
        (
            fn( array $init ) :?object => $documents[ $init[ Arango::KEY ] ?? '' ][ $init[ Arango::VALUE ] ?? '' ] ?? null
        ) ;

        return $model ;
    }

    /**
     * A fixture wired on the given documents and default identifier.
     *
     * @param array<string, array<string, object>> $documents The documents, by field then by value.
     */
    private function fixture( array $documents , string $default = self::API_IDENTIFIER ) :ApiResolverFixture
    {
        $fixture = new ApiResolverFixture() ;

        $fixture->initializeApiResolver
        (
            [
                ApiResolverFixture::APIS_MODEL         => $this->apisModel( $documents ) ,
                ApiResolverFixture::DEFAULT_IDENTIFIER => $default ,
            ] ,
            null
        ) ;

        return $fixture ;
    }
}
