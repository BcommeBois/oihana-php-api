<?php

namespace tests\oihana\api\privacy ;

use oihana\api\exceptions\PrivacyInvalidException ;
use oihana\api\privacy\PrivacyInput ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

/**
 * What a request tells of a person : somebody, clearly told, or a refusal that repeats nothing of it.
 *
 * @package tests\oihana\api\privacy
 * @author  Marc Alcaraz
 */
#[CoversClass( PrivacyInput::class )]
#[CoversClass( PrivacyInvalidException::class )]
final class PrivacyInputTest extends TestCase
{
    /**
     * @param array<array-key, mixed> $body
     * @param array<string, string>   $asked
     */
    #[DataProvider( 'searches' )]
    public function testASearchTakesAnAddressOrAName( array $body , array $asked ) :void
    {
        $this->assertSame( $asked , PrivacyInput::search( $body ) ) ;
    }

    /**
     * @return array<string, array{ array<array-key, mixed> , array<string, string> }>
     */
    public static function searches() :array
    {
        $longest = str_repeat( 'é' , PrivacyInput::MAX_NAME ) ;

        return
        [
            'an address'                 => [ [ 'email' => ' Nadia@example.com ' ]               , [ 'email' => 'Nadia@example.com' ] ] ,
            'an address no mail reaches' => [ [ 'email' => 'nadia@localhost' ]                   , [ 'email' => 'nadia@localhost'   ] ] ,
            'a name'                     => [ [ 'name'  => ' Nadia Exemple ' , 'email' => null ] , [ 'name'  => 'Nadia Exemple'     ] ] ,
            'two letters'                => [ [ 'name'  => 'Ôé' ]                                , [ 'name'  => 'Ôé'                ] ] ,
            'the longest name'           => [ [ 'name'  => $longest ]                            , [ 'name'  => $longest            ] ] ,
        ] ;
    }

    /**
     * @param array<array-key, mixed> $body
     * @param list<string>            $fields
     */
    #[DataProvider( 'refusedSearches' )]
    public function testASearchThatTellsNobodyIsRefused( array $body , array $fields ) :void
    {
        $this->assertRefused( $fields , static fn() :array => PrivacyInput::search( $body ) ) ;
    }

    /**
     * @return array<string, array{ array<array-key, mixed> , list<string> }>
     */
    public static function refusedSearches() :array
    {
        return
        [
            'nothing'             => [ []                                                                , [ 'email' ] ] ,
            'nothing but null'    => [ [ 'email' => null , 'name' => null ]                              , [ 'email' ] ] ,
            'both'                => [ [ 'email' => 'nadia@example.com' , 'name' => 'Nadia' ]            , [ 'name' ] ] ,
            'an empty address'    => [ [ 'email' => ' ' ]                                                , [ 'email' ] ] ,
            'no address'          => [ [ 'email' => 'nadia' ]                                            , [ 'email' ] ] ,
            'two addresses'       => [ [ 'email' => 'nadia@example.com paul@example.com' ]               , [ 'email' ] ] ,
            'a list of addresses' => [ [ 'email' => [ 'nadia@example.com' ] ]                            , [ 'email' ] ] ,
            'a long address'      => [ [ 'email' => str_repeat( 'a' , PrivacyInput::MAX_EMAIL ) . '@b' ] , [ 'email' ] ] ,
            'one letter'          => [ [ 'name' => ' N ' ]                                               , [ 'name' ] ] ,
            'no letter'           => [ [ 'name' => '%%, --' ]                                            , [ 'name' ] ] ,
            'a number'            => [ [ 'name' => 42 ]                                                  , [ 'name' ] ] ,
            'a long name'         => [ [ 'name' => str_repeat( 'a' , PrivacyInput::MAX_NAME + 1 ) ]      , [ 'name' ] ] ,
            'a name out of UTF-8' => [ [ 'name' => "Nadia \xB1" ]                                        , [ 'name' ] ] ,
            'a misspelt field'    => [ [ 'mail' => 'nadia@example.com' ]                                 , [ 'mail' ] ] ,
            'a field too many'    => [ [ 'name' => 'Nadia' , 'phone' => '0102030405' ]                   , [ 'phone' ] ] ,
        ] ;
    }

    public function testASubjectIsWhoWasChosen() :void
    {
        $many    = array_map( strval( ... ) , range( 1 , PrivacyInput::MAX_KEYS ) ) ;
        $subject = PrivacyInput::subject( [ 'users' => [ '42' ] , 'people' => $many , 'places' => [] , 'robots' => null , 'email' => ' Nadia@example.com' ] ) ;

        $this->assertSame( [ 'users' => [ '42' ] , 'people' => $many ] , $subject->keys ) ;
        $this->assertSame( 'nadia@example.com' , $subject->email ) ;

        $this->assertSame( [] , PrivacyInput::subject( [ 'email' => 'nadia@example.com' ] )->keys ) ; // an address alone is enough
        $this->assertNull( PrivacyInput::subject( [ 'users' => [ '42' ] ] )->email ) ;                 // so is a record
    }

    /**
     * @param array<array-key, mixed> $body
     * @param list<string>            $fields
     */
    #[DataProvider( 'refusedSubjects' )]
    public function testASubjectThatIsNobodyIsRefused( array $body , array $fields ) :void
    {
        $this->assertRefused( $fields , static fn() :mixed => PrivacyInput::subject( $body ) ) ;
    }

    /**
     * @return array<string, array{ array<array-key, mixed> , list<string> }>
     */
    public static function refusedSubjects() :array
    {
        return
        [
            'nobody'             => [ []                                                                       , [ 'email' ] ] ,
            'empty lists'        => [ [ 'users' => [] , 'people' => null , 'email' => null ]                   , [ 'email' ] ] ,
            'no address'         => [ [ 'users' => [ '42' ] , 'email' => 'nadia' ]                             , [ 'email' ] ] ,
            'a key alone'        => [ [ 'users' => '42' ]                                                      , [ 'users' ] ] ,
            'an object'          => [ [ 'users' => [ 'id' => '42' ] ]                                          , [ 'users' ] ] ,
            'a list as a body'   => [ [ '42' ]                                                                 , [ '0' ] ] ,
            'too many'           => [ [ 'users' => array_fill( 0 , PrivacyInput::MAX_KEYS + 1 , '42' ) ]       , [ 'users' ] ] ,
            'what is no key'     => [ [ 'users' => [ '42' , 43 , '' , ' ' , null ] , 'people' => [ [ '9' ] ] ] , [ 'users.1' , 'users.2' , 'users.3' , 'users.4' , 'people.0' ] ] ,
            'an identifier'      => [ [ 'users' => [ 'users/42' ] ]                                            , [ 'users.0' ] ] ,
            'a key out of UTF-8' => [ [ 'users' => [ "\xB1" ] ]                                                , [ 'users.0' ] ] ,
            'a key too long'     => [ [ 'users' => [ str_repeat( '4' , 255 ) ] ]                               , [ 'users.0' ] ] ,
        ] ;
    }

    /**
     * The messages go to the log : none repeats what was sent.
     */
    public function testARefusalDoesNotRepeatWhatWasSent() :void
    {
        foreach( [ [ 'email' => 'nadia at example.com' ] , [ 'name' => str_repeat( 'nadia' , 30 ) ] , [ 'email' => 'nadia@example.com' , 'name' => 'nadia' ] ] as $body )
        {
            try
            {
                PrivacyInput::search( $body ) ;

                $this->fail( 'The search was accepted.' ) ;
            }
            catch( PrivacyInvalidException $exception )
            {
                $this->assertStringNotContainsString( 'nadia' , $exception->getMessage() ) ;
            }
        }
    }

    /**
     * @param list<string>     $fields
     * @param callable():mixed $work
     */
    private function assertRefused( array $fields , callable $work ) :void
    {
        try
        {
            $work() ;

            $this->fail( 'The request was accepted.' ) ;
        }
        catch( PrivacyInvalidException $exception )
        {
            $this->assertSame( $fields , array_map( strval( ... ) , array_keys( $exception->errors ) ) ) ;
        }
    }
}
