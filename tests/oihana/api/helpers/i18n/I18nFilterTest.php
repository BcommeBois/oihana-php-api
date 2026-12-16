<?php

namespace tests\oihana\api\helpers\i18n;

use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\TestCase;

use oihana\arango\db\enums\AQL;
use oihana\arango\enums\Filter;
use oihana\arango\models\enums\filters\FilterType;

use function oihana\api\helpers\i18n\i18nFilter;

#[CoversFunction( 'oihana\api\helpers\i18n\i18nFilter' )]
class I18nFilterTest extends TestCase
{
    /**
     * The property is declared as a sub-document, so a dotted key finds its root.
     */
    public function testDeclaresThePropertyAsASubDocument() :void
    {
        $this->assertSame( Filter::DOCUMENT , i18nFilter( [ 'fr' , 'en' ] )[ AQL::TYPE ] ) ;
    }

    /**
     * One string leaf per language, in the language order.
     */
    public function testDeclaresOneStringLeafPerLanguage() :void
    {
        $this->assertSame
        (
            [ 'fr' => FilterType::STRING , 'en' => FilterType::STRING , 'it' => FilterType::STRING ] ,
            i18nFilter( [ 'fr' , 'en' , 'it' ] )[ AQL::FILTERS ]
        ) ;
    }

    /**
     * No language, no leaf : the declaration still has the shape the filter layer compiles.
     */
    public function testNoLanguageYieldsAnEmptyLeafList() :void
    {
        $this->assertSame( [ AQL::TYPE => Filter::DOCUMENT , AQL::FILTERS => [] ] , i18nFilter( [] ) ) ;
    }
}
