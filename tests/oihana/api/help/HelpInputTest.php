<?php

namespace tests\oihana\api\help ;

use oihana\api\exceptions\InvalidFieldsException ;
use oihana\api\help\HelpInput ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

/**
 * What a request may tell of a help guide.
 *
 * @package tests\oihana\api\help
 * @author  Marc Alcaraz
 */
#[CoversClass( HelpInput::class )]
final class HelpInputTest extends TestCase
{
    /**
     * What a new guide needs.
     */
    private const array GUIDE = [ 'name' => 'from-basket-to-quote' , 'about' => 'selling' ] ;

    public function testWhatSuitsIsTaken() :void
    {
        $input  = new HelpInput( [ 'fr' , 'en' ] ) ;
        $says   = [ 'alternateName' => [ 'fr' => 'Du panier au devis' ] , 'description' => [ 'fr' => 'Une phrase' ] , 'text' => [ 'fr' => '## Ouvrez' ] , 'keywords' => [ 'fr' => [ 'offre' ] ] ] ;
        $guide  = [ ...self::GUIDE , 'color' => '#22C55E' , 'places' => [ 'basket' , 'quotes.list' ] , 'position' => 2 , ...$says ] ;
        $sorted = [ 'about' => 'selling' , 'guides' => [ 'b' , 'a' ] ] ;

        $this->assertSame( self::GUIDE , $input->creation( self::GUIDE ) ) ;
        $this->assertSame( $guide , $input->creation( $guide ) ) ;
        $this->assertSame( [] , $input->change( [] ) ) ;
        $this->assertSame( [ 'places' => null , 'color' => null ] , $input->change( [ 'places' => null , 'color' => null ] ) ) ;
        $this->assertSame( [ 'outdated' => [ 'en' ] ] , $input->change( [ 'outdated' => [ 'en' ] ] ) ) ;
        $this->assertSame( [ 'outdated' => [] ] , $input->change( [ 'outdated' => [] ] ) ) ;
        $this->assertSame( [ ...$says , 'modified' => 'x' ] , $input->draft( [ ...$says , 'modified' => 'x' ] ) ) ;
        $this->assertSame( [ 'keywords' => [ 'fr' => null ] ] , $input->draft( [ 'keywords' => [ 'fr' => null ] ] ) ) ;
        $this->assertSame( [] , $input->publication( [] ) ) ;
        $this->assertSame( [ 'modified' => 'x' ] , $input->publication( [ 'modified' => 'x' ] ) ) ;
        $this->assertSame( $sorted , $input->ordering( $sorted ) ) ;
    }

    public function testEachPageAndEachWordIsKeptOnce() :void
    {
        $input = new HelpInput( [ 'fr' ] ) ;

        $this->assertSame( [ 'places' => [ 'basket' , 'quotes' ] ] , $input->change( [ 'places' => [ 'basket' , 'quotes' , 'basket' ] ] ) ) ;
        $this->assertSame( [ 'keywords' => [ 'fr' => [ 'offre' , 'prix' ] ] ] , $input->draft( [ 'keywords' => [ 'fr' => [ 'offre' , ' offre ' , 'prix' ] ] ] ) ) ;
    }

    public function testEachReaderIsKeptOnce() :void
    {
        $told = new HelpInput( [ 'fr' , 'en' ] )->change( [ 'roles' => [ '7' , '8' , '7' ] , 'users' => [ '42' , '42' ] ] ) ;

        $this->assertSame( [ 'roles' => [ '7' , '8' ] , 'users' => [ '42' ] ] , $told ) ;
        $this->assertSame( [ 'roles' => [] , 'users' => [] ] , new HelpInput( [ 'fr' ] )->change( [ 'roles' => [] , 'users' => [] ] ) ) ;

        $told = new HelpInput( [ 'fr' ] )->change( [ 'profiles' => [ '4' , ' 5' , '4' ] , 'roles' => [] , 'users' => [] ] ) ;

        $this->assertEquals( [ 'profiles' => [ '4' , '5' ] , 'roles' => [] , 'users' => [] ] , $told ) ;
    }

    public function testAnImageOfTheMediaLibraryIsTakenOnceTheApplicationSaysSo() :void
    {
        $input = new HelpInput( [ 'fr' ] , medias : true ) ;
        $says  = [ 'text' => [ 'fr' => 'Ouvrez : ![Le panier](/medias/100042)' ] ] ;

        $this->assertSame( $says , $input->draft( $says ) ) ;
        $this->assertRefused( 'text.fr' , static fn() :array => $input->draft( [ 'text' => [ 'fr' => '![Le panier](https://example.org/a.png)' ] ] ) ) ;
    }

    public function testTheLengthsAreThoseOfTheApplication() :void
    {
        $input = new HelpInput( [ 'fr' ] , maxTitle : 3 , maxText : 4 , maxDescription : 5 ) ;
        $says  = [ 'alternateName' => [ 'fr' => 'abc' ] , 'text' => [ 'fr' => 'abcd' ] , 'description' => [ 'fr' => 'abcde' ] ] ;

        $this->assertSame( $says , $input->draft( $says ) ) ;

        foreach( $says as $field => $text )
        {
            $this->assertRefused( $field . '.fr' , static fn() :array => $input->draft( [ $field => [ 'fr' => $text[ 'fr' ] . 'x' ] ] ) ) ;
        }
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider( 'refused' )]
    public function testWhatIsWrongIsToldByField( string $method , array $body , string $field ) :void
    {
        $this->assertRefused( $field , static fn() :array => new HelpInput( [ 'fr' , 'en' ] )->{ $method }( $body ) ) ;
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, string}>
     */
    public static function refused() :iterable
    {
        yield 'no name'                    => [ 'creation' , [ 'about' => 'selling' ]                           , 'name'            ] ;
        yield 'no subject'                 => [ 'creation' , [ 'name' => 'a' ]                                  , 'about'           ] ;
        yield 'a name with capitals'       => [ 'creation' , [ ...self::GUIDE , 'name' => 'Basket' ]            , 'name'            ] ;
        yield 'a name too long'            => [ 'creation' , [ ...self::GUIDE , 'name' => str_repeat( 'a' , 65 ) ] , 'name'         ] ;
        yield 'a name that is an address'  => [ 'creation' , [ ...self::GUIDE , 'name' => 'order' ]             , 'name'            ] ;
        yield 'another one'                => [ 'creation' , [ ...self::GUIDE , 'name' => 'searches' ]          , 'name'            ] ;
        yield 'a search without words'     => [ 'search'   , []                                                 , 'search'          ] ;
        yield 'a search that is no text'   => [ 'search'   , [ 'search' => [ 'a' ] ]                            , 'search'          ] ;
        yield 'a search too long'          => [ 'search'   , [ 'search' => str_repeat( 'é' , 101 ) ]            , 'search'          ] ;
        yield 'who searches'               => [ 'search'   , [ 'search' => 'a' , 'author' => 'paul' ]           , 'author'          ] ;
        yield 'a state that is chosen'     => [ 'creation' , [ ...self::GUIDE , 'status' => 'published' ]       , 'status'          ] ;
        yield 'a new guide with HTML'      => [ 'creation' , [ ...self::GUIDE , 'text' => [ 'fr' => '<b>x</b>' ] ] , 'text.fr'      ] ;
        yield 'words that are not a list'  => [ 'creation' , [ ...self::GUIDE , 'keywords' => [ 'fr' => [ 'a' => 'b' ] ] ] , 'keywords.fr' ] ;
        yield 'a name that changes'        => [ 'change'   , [ 'name' => 'other' ]                              , 'name'            ] ;
        yield 'a title out of the draft'   => [ 'change'   , [ 'alternateName' => [ 'fr' => 'x' ] ]             , 'alternateName'   ] ;
        yield 'a subject that is emptied'  => [ 'change'   , [ 'about' => null ]                                , 'about'           ] ;
        yield 'a color that is not one'    => [ 'change'   , [ 'color' => 'green' ]                             , 'color'           ] ;
        yield 'a place before the first'   => [ 'change'   , [ 'position' => 0 ]                                , 'position'        ] ;
        yield 'a place that is a text'     => [ 'change'   , [ 'position' => '2' ]                              , 'position'        ] ;
        yield 'a place that is emptied'    => [ 'change'   , [ 'position' => null ]                             , 'position'        ] ;
        yield 'pages that are not a list'  => [ 'change'   , [ 'places' => [ 'a' => 'basket' ] ]                , 'places'          ] ;
        yield 'a page that is an address'  => [ 'change'   , [ 'places' => [ 'basket' , '/quotes' ] ]           , 'places.1'        ] ;
        yield 'a page that is empty'       => [ 'change'   , [ 'places' => [ '' ] ]                             , 'places.0'        ] ;
        yield 'too many pages'             => [ 'change'   , [ 'places' => array_map( strval( ... ) , range( 1 , 51 ) ) ] , 'places' ] ;
        yield 'roles without the people'   => [ 'change'   , [ 'roles' => [] ]                                  , 'users'           ] ;
        yield 'people without the roles'   => [ 'creation' , [ ...self::GUIDE , 'users' => [ '42' ] ]           , 'roles'           ] ;
        yield 'roles that are nothing'     => [ 'change'   , [ 'roles' => null , 'users' => [] ]                , 'roles'           ] ;
        yield 'roles that are a text'      => [ 'change'   , [ 'roles' => '7' , 'users' => [] ]                 , 'roles'           ] ;
        yield 'people that are no list'    => [ 'change'   , [ 'roles' => [] , 'users' => [ 'a' => '42' ] ]     , 'users'           ] ;
        yield 'a role that is a number'    => [ 'change'   , [ 'roles' => [ 7 ] , 'users' => [] ]               , 'roles.0'         ] ;
        yield 'a person that is empty'     => [ 'change'   , [ 'roles' => [] , 'users' => [ '' ] ]              , 'users.0'         ] ;
        yield 'too many roles'             => [ 'change'   , [ 'roles' => array_map( strval( ... ) , range( 1 , 51 ) ) , 'users' => [] ] , 'roles' ] ;
        yield 'too many people'            => [ 'change'   , [ 'roles' => [] , 'users' => array_map( strval( ... ) , range( 1 , 201 ) ) ] , 'users' ] ;
        yield 'a guide closed by hand'     => [ 'change'   , [ 'restricted' => false ]                          , 'restricted'      ] ;
        yield 'profiles without the roles' => [ 'change'   , [ 'profiles' => [] , 'users' => [] ]               , 'roles'           ] ;
        yield 'profiles without people'    => [ 'change'   , [ 'profiles' => [] , 'roles' => [] ]               , 'users'           ] ;
        yield 'profiles that are nothing'  => [ 'change'   , [ 'profiles' => null , 'roles' => [] , 'users' => [] ] , 'profiles'      ] ;
        yield 'a profile that is a number' => [ 'change'   , [ 'profiles' => [ 4 ] , 'roles' => [] , 'users' => [] ] , 'profiles.0'   ] ;
        yield 'too many profiles'          => [ 'change'   , [ 'profiles' => array_map( strval( ... ) , range( 1 , 51 ) ) , 'roles' => [] , 'users' => [] ] , 'profiles' ] ;
        yield 'readers in a draft'         => [ 'draft'    , [ 'roles' => [] ]                                  , 'roles'           ] ;
        yield 'a new guide that is behind' => [ 'creation' , [ ...self::GUIDE , 'outdated' => [ 'en' ] ]        , 'outdated'        ] ;
        yield 'a draft that is behind'     => [ 'draft'    , [ 'outdated' => [ 'en' ] ]                         , 'outdated'        ] ;
        yield 'languages that are a text'  => [ 'change'   , [ 'outdated' => 'en' ]                             , 'outdated'        ] ;
        yield 'languages that are no list' => [ 'change'   , [ 'outdated' => [ 'a' => 'en' ] ]                  , 'outdated'        ] ;
        yield 'a language that is a number' => [ 'change'  , [ 'outdated' => [ 12 ] ]                           , 'outdated.0'      ] ;
        yield 'a language not taken'       => [ 'draft'    , [ 'text' => [ 'xx' => 'x' ] ]                      , 'text'            ] ;
        yield 'an image'                   => [ 'draft'    , [ 'text' => [ 'fr' => '![x](/medias/1)' ] ]        , 'text.fr'         ] ;
        yield 'a word that is empty'       => [ 'draft'    , [ 'keywords' => [ 'fr' => [ 'offre' , '' ] ] ]     , 'keywords.fr.1'   ] ;
        yield 'a word too long'            => [ 'draft'    , [ 'keywords' => [ 'fr' => [ str_repeat( 'a' , 51 ) ] ] ] , 'keywords.fr.0' ] ;
        yield 'too many words'             => [ 'draft'    , [ 'keywords' => [ 'fr' => array_map( strval( ... ) , range( 1 , 31 ) ) ] ] , 'keywords.fr' ] ;
        yield 'words that are a text'      => [ 'draft'    , [ 'keywords' => 'offre' ]                          , 'keywords'        ] ;
        yield 'a date that is not a text'  => [ 'draft'    , [ 'modified' => 12 ]                               , 'modified'        ] ;
        yield 'a subject in a draft'       => [ 'draft'    , [ 'about' => 'selling' ]                           , 'about'           ] ;
        yield 'a text that is published'   => [ 'publication' , [ 'text' => [ 'fr' => 'x' ] ]                   , 'text'            ] ;
        yield 'an order without a subject' => [ 'ordering' , [ 'guides' => [ 'a' ] ]                            , 'about'           ] ;
        yield 'an order without guides'    => [ 'ordering' , [ 'about' => 'selling' , 'guides' => [] ]          , 'guides'          ] ;
        yield 'a guide named twice'        => [ 'ordering' , [ 'about' => 'selling' , 'guides' => [ 'a' , 'a' ] ] , 'guides'        ] ;
        yield 'guides that are no list'    => [ 'ordering' , [ 'about' => 'selling' , 'guides' => [ 'x' => 'a' ] ] , 'guides'       ] ;
    }

    /**
     * Asserts that one field is refused, and no other.
     *
     * @param callable():array<string, mixed> $check
     */
    private function assertRefused( string $field , callable $check ) :void
    {
        try
        {
            $check() ;
        }
        catch( InvalidFieldsException $exception )
        {
            $this->assertSame( [ $field ] , array_keys( $exception->errors ) ) ;
            return ;
        }

        $this->fail( $field . ' was taken.' ) ;
    }
}
