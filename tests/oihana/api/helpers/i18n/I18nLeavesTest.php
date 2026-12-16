<?php

namespace tests\oihana\api\helpers\i18n;

use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\TestCase;

use function oihana\api\helpers\i18n\i18nLeaves;

#[CoversFunction( 'oihana\api\helpers\i18n\i18nLeaves' )]
class I18nLeavesTest extends TestCase
{
    // -------------------------------------------------------------------------
    // Nominal
    // -------------------------------------------------------------------------

    public function testExpandsOneLeafPerLanguage() :void
    {
        $this->assertSame
        (
            [ 'alternateName.fr' , 'alternateName.en' ] ,
            i18nLeaves( 'alternateName' , [ 'fr' , 'en' ] )
        ) ;
    }

    public function testLeafOrderFollowsTheLanguageOrder() :void
    {
        // The order reaches AQL::SEARCHABLE verbatim, so it must be the
        // caller's, not an alphabetical one imposed by the helper.
        $this->assertSame
        (
            [ 'description.en' , 'description.fr' ] ,
            i18nLeaves( 'description' , [ 'en' , 'fr' ] )
        ) ;
    }

    public function testSingleLanguageYieldsASingleLeaf() :void
    {
        $this->assertSame( [ 'name.fr' ] , i18nLeaves( 'name' , [ 'fr' ] ) ) ;
    }

    public function testExtraLanguageIsExposedWithoutACodeChange() :void
    {
        // The whole point of deriving the leaves from `[api].languages`.
        $this->assertSame
        (
            [ 'alternateName.fr' , 'alternateName.en' , 'alternateName.de' ] ,
            i18nLeaves( 'alternateName' , [ 'fr' , 'en' , 'de' ] )
        ) ;
    }

    // -------------------------------------------------------------------------
    // Edge cases
    // -------------------------------------------------------------------------

    public function testNoLanguageYieldsNoLeaf() :void
    {
        // A property with no declared language has no queryable leaf — the
        // caller spreads the result, so an empty array must stay a no-op
        // rather than leak a bare `alternateName` root into the filters.
        $this->assertSame( [] , i18nLeaves( 'alternateName' , [] ) ) ;
    }

    public function testLanguageKeysAreUsedVerbatim() :void
    {
        // No trimming, no case folding : the config is the authority on what a
        // valid language code is, and silently rewriting it here would make the
        // leaf diverge from the key actually stored in the document.
        $this->assertSame
        (
            [ 'alternateName.pt-BR' , 'alternateName.EN' ] ,
            i18nLeaves( 'alternateName' , [ 'pt-BR' , 'EN' ] )
        ) ;
    }

    public function testDuplicateLanguagesAreNotDeduplicated() :void
    {
        // Mirrors the config verbatim. A duplicate there is a config bug, and
        // array_fill_keys / array_combine collapse it harmlessly downstream —
        // hiding it here would mask the misconfiguration.
        $this->assertSame
        (
            [ 'name.fr' , 'name.fr' ] ,
            i18nLeaves( 'name' , [ 'fr' , 'fr' ] )
        ) ;
    }

    public function testNonListLanguageArrayIsIteratedByValue() :void
    {
        // `[api].languages` is a TOML list, but a config overlay could hand
        // over an associative array — only the values are meaningful.
        $this->assertSame
        (
            [ 'alternateName.fr' , 'alternateName.en' ] ,
            i18nLeaves( 'alternateName' , [ 'first' => 'fr' , 'second' => 'en' ] )
        ) ;
    }

    // -------------------------------------------------------------------------
    // Consumer shapes — see normalizeSortable() for the accepted notations
    // -------------------------------------------------------------------------

    public function testLeavesSpreadIntoTheShorthandNotations() :void
    {
        // AQL::SEARCHABLE and AQL::SORTABLE both take a plain list — the sort
        // shorthand resolves the token to the identical field, so no glue.
        $leaves = i18nLeaves( 'alternateName' , [ 'fr' , 'en' ] ) ;

        $this->assertSame( [ 'name' , 'alternateName.fr' , 'alternateName.en' ] , [ 'name' , ...$leaves ] ) ;
    }

    public function testLeavesFeedTheFilterMap() :void
    {
        // AQL::FILTERS is the one consumer needing a map (leaf => filter type).
        $leaves = i18nLeaves( 'alternateName' , [ 'fr' , 'en' ] ) ;

        $this->assertSame
        (
            [ 'alternateName.fr' => 'string' , 'alternateName.en' => 'string' ] ,
            array_fill_keys( $leaves , 'string' )
        ) ;
    }
}
