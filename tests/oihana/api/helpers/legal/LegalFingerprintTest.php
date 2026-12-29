<?php

namespace tests\oihana\api\helpers\legal ;

use JsonException ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\TestCase ;

use function oihana\api\helpers\legal\legalFingerprint ;

/**
 * The fingerprint of a version of a text.
 *
 * @package tests\oihana\api\helpers\legal
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\api\helpers\legal\legalFingerprint' )]
final class LegalFingerprintTest extends TestCase
{
    /**
     * The title of the version, by language.
     */
    private const array HEADLINE = [ 'en' => 'Your data' , 'fr' => 'Vos données' ] ;

    /**
     * The content of the version, by language.
     */
    private const array TEXT = [ 'en' => '## Kept / used' , 'fr' => '## Gardé / utilisé' ] ;

    /**
     * 🔑 The format is written here in full : were it to change, the fingerprints already kept would no longer match.
     *
     * @return void
     */
    public function testTheFormatNeverChanges() :void
    {
        $json = '{"name":"personal-data","version":2,"headline":{"en":"Your data","fr":"Vos données"},"text":{"en":"## Kept / used","fr":"## Gardé / utilisé"}}' ;

        $this->assertSame( hash( 'sha256' , $json ) , legalFingerprint( 'personal-data' , 2 , self::HEADLINE , self::TEXT ) ) ;
    }

    /**
     * The separator of lines `U+2028` is a letter outside ASCII as the others : it is not escaped.
     *
     * @return void
     */
    public function testNoLetterIsEscaped() :void
    {
        $this->assertSame
        (
            hash( 'sha256' , '{"name":"a","version":1,"headline":{},"text":{"en":"one' . "\u{2028}" . 'two"}}' ) ,
            legalFingerprint( 'a' , 1 , null , [ 'en' => "one\u{2028}two" ] )
        ) ;
    }

    public function testAVersionWithoutATextStillHasOne() :void
    {
        $this->assertSame( hash( 'sha256' , '{"name":"a","version":1,"headline":{},"text":{}}' ) , legalFingerprint( 'a' , 1 , null , [] ) ) ;
    }

    public function testTheOrderOfTheLanguagesDoesNotCount() :void
    {
        $this->assertSame
        (
            legalFingerprint( 'personal-data' , 2 , self::HEADLINE , self::TEXT ) ,
            legalFingerprint( 'personal-data' , 2 , array_reverse( self::HEADLINE ) , (object) array_reverse( self::TEXT ) )
        ) ;
    }

    public function testALanguageWithoutATextIsAsIfItWasNotThere() :void
    {
        $this->assertSame
        (
            legalFingerprint( 'personal-data' , 2 , self::HEADLINE , self::TEXT ) ,
            legalFingerprint( 'personal-data' , 2 , [ ...self::HEADLINE , 'es' => null ] , [ ...self::TEXT , 'es' => '' ] )
        ) ;
    }

    public function testWhateverChangesChangesIt() :void
    {
        $fingerprints =
        [
            legalFingerprint( 'personal-data'  , 2 , self::HEADLINE , self::TEXT ) ,
            legalFingerprint( 'personal-datas' , 2 , self::HEADLINE , self::TEXT ) ,
            legalFingerprint( 'personal-data'  , 3 , self::HEADLINE , self::TEXT ) ,
            legalFingerprint( 'personal-data'  , 2 , [ ...self::HEADLINE , 'fr' => 'Vos donnees' ] , self::TEXT ) ,
            legalFingerprint( 'personal-data'  , 2 , self::HEADLINE , [ ...self::TEXT , 'en' => '## Kept / used.' ] ) ,
            legalFingerprint( 'personal-data'  , 2 , self::HEADLINE , [ ...self::TEXT , 'es' => '## Guardado' ] ) ,
            legalFingerprint( 'personal-data'  , 2 , self::TEXT , self::HEADLINE ) ,
        ] ;

        $this->assertSame( $fingerprints , array_unique( $fingerprints ) ) ;
    }

    public function testATextThatCannotBeWrittenIsNotSilent() :void
    {
        $this->expectException( JsonException::class ) ;

        legalFingerprint( 'personal-data' , 2 , self::HEADLINE , [ 'en' => "\xFF" ] ) ;
    }
}
