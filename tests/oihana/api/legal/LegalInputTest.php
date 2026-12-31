<?php

namespace tests\oihana\api\legal ;

use oihana\api\exceptions\LegalInvalidException ;
use oihana\api\legal\LegalInput ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

/**
 * What a request may tell of a text people read or accept.
 *
 * @package tests\oihana\api\legal
 * @author  Marc Alcaraz
 */
#[CoversClass( LegalInput::class )]
final class LegalInputTest extends TestCase
{
    /**
     * What a person tells when they answer.
     */
    private const array ANSWERED = [ 'document' => 'personal-data' , 'version' => 3 , 'inLanguage' => 'en' ] ;

    /**
     * A text as it is created.
     */
    private const array CREATED = [ 'name' => 'personal-data' , 'agreementType' => 'read' , 'alternateName' => [ 'fr' => 'Vos données' ] ] ;

    // =========================================================================
    // What is taken
    // =========================================================================

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider( 'taken' )]
    public function testWhatIsRightIsTakenAsItIs( string $method , array $body ) :void
    {
        $this->assertSame( $body , $this->input()->{ $method }( $body ) ) ;
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function taken() :iterable
    {
        yield 'a creation, the least'        => [ 'creation' , self::CREATED ] ;
        yield 'a creation, all of it'        => [ 'creation' , [ ...self::CREATED , 'additionalType' => 'privacy' , 'description' => [ 'fr' => 'Une page' , 'en' => null ] , 'roles' => [ '12' ] ] ] ;
        yield 'a creation for everybody'     => [ 'creation' , [ ...self::CREATED , 'roles' => [] ] ] ;
        yield 'a creation, what is optional' => [ 'creation' , [ ...self::CREATED , 'additionalType' => null , 'description' => null , 'roles' => null ] ] ;
        yield 'a name with a number'         => [ 'creation' , [ ...self::CREATED , 'name' => 'terms-2030' ] ] ;
        yield 'a creation with its color'    => [ 'creation' , [ ...self::CREATED , 'color' => '#22C55E' ] ] ;
        yield 'a change of the color'        => [ 'change'   , [ 'color' => '#22c55e' ] ] ;
        yield 'a color taken out'            => [ 'change'   , [ 'color' => null ] ] ;
        yield 'a change of nothing'          => [ 'change'   , [] ] ;
        yield 'a change of one thing'        => [ 'change'   , [ 'roles' => [ '12' , '13' ] ] ] ;
        yield 'a change of who it is for'    => [ 'change'   , [ 'roles' => [ '12' ] , 'users' => [ '42' , '43' ] ] ] ;
        yield 'a text put before everybody'  => [ 'change'   , [ 'roles' => [] , 'users' => [] ] ] ;
        yield 'a creation for one person'    => [ 'creation' , [ ...self::CREATED , 'roles' => [] , 'users' => [ '42' ] ] ] ;
        yield 'a change of the title'        => [ 'change'   , [ 'alternateName' => [ 'fr' => 'Vos données' , 'en' => 'Your data' ] ] ] ;
        yield 'an empty draft'               => [ 'draft'    , [] ] ;
        yield 'a draft that lacks a lot'     => [ 'draft'    , [ 'headline' => [ 'en' => 'Your data' ] , 'text' => null , 'strategy' => null , 'deadline' => null , 'fullReadRequired' => null , 'reviewRequired' => null ] ] ;
        yield 'a draft, all of it'           => [ 'draft'    , [ 'headline' => [ 'fr' => 'Titre' ] , 'text' => [ 'fr' => "# Titre\n\n**Vos données**" ] , 'changeSummary' => [ 'fr' => 'Une durée change' ] , 'strategy' => 'deadline' , 'deadline' => '2030-04-16T00:00:00+02:00' , 'fullReadRequired' => true , 'reviewRequired' => false ] ] ;
        yield 'a draft and the date read'    => [ 'draft'    , [ 'modified' => '2030-03-03T08:58:12.401Z' , 'strategy' => 'reminder' ] ] ;
        yield 'the longest title'            => [ 'draft'    , [ 'headline' => [ 'fr' => str_repeat( 'é' , 200 ) ] ] ] ;
        yield 'the longest summary'          => [ 'draft'    , [ 'changeSummary' => [ 'fr' => str_repeat( 'é' , 2_000 ) ] ] ] ;
        yield 'the longest content'          => [ 'draft'    , [ 'text' => [ 'fr' => str_repeat( 'é' , 100_000 ) ] ] ] ;
        yield 'a publication now'            => [ 'publication' , [ 'modified' => '2030-01-05T09:00:00.000Z' ] ] ;
        yield 'a publication later'          => [ 'publication' , [ 'modified' => 'x' , 'validFrom' => '2030-03-16T00:00:00+01:00' , 'validThrough' => '2031-03-16T00:00:00.000Z' ] ] ;
        yield 'a cancellation'               => [ 'cancellation' , [ 'cancelledReason' => 'La durée est fausse' ] ] ;
        yield 'an answer'                    => [ 'agreement' , self::ANSWERED ] ;
        yield 'a reminder'                   => [ 'reminding' , [ 'recipients' => [ '4242' ] ] ] ;
        yield 'a reminder of the most'       => [ 'reminding' , [ 'recipients' => array_map( strval( ... ) , range( 1 , 50 ) ) ] ] ;
    }

    // =========================================================================
    // What is refused
    // =========================================================================

    /**
     * @param array<array-key, mixed> $body
     */
    #[DataProvider( 'refused' )]
    public function testWhatIsWrongIsToldByField( string $method , array $body , string $field , string $says ) :void
    {
        try
        {
            $this->input()->{ $method }( $body ) ;
        }
        catch( LegalInvalidException $exception )
        {
            $this->assertSame( [ $field ] , array_keys( $exception->errors ) ) ;
            $this->assertStringContainsString( $says , $exception->errors[ $field ] ) ;

            return ;
        }

        $this->fail( 'It was taken.' ) ;
    }

    /**
     * @return iterable<string, array{string, array<array-key, mixed>, string, string}>
     */
    public static function refused() :iterable
    {
        $without = static fn( string $field ) :array => array_diff_key( self::CREATED , [ $field => true ] ) ;

        yield 'no name'                   => [ 'creation' , $without( 'name' )          , 'name'          , 'required' ] ;
        yield 'no act'                    => [ 'creation' , $without( 'agreementType' ) , 'agreementType' , 'required' ] ;
        yield 'a name in capitals'        => [ 'creation' , [ ...self::CREATED , 'name' => 'Terms' ]                 , 'name' , 'format' ] ;
        yield 'a name with a space'       => [ 'creation' , [ ...self::CREATED , 'name' => 'the terms' ]             , 'name' , 'format' ] ;
        yield 'a name with a line'        => [ 'creation' , [ ...self::CREATED , 'name' => "terms\n" ]               , 'name' , 'format' ] ;
        yield 'a name with a slash'       => [ 'creation' , [ ...self::CREATED , 'name' => 'terms/2' ]               , 'name' , 'format' ] ;
        yield 'a name too long'           => [ 'creation' , [ ...self::CREATED , 'name' => str_repeat( 'a' , 65 ) ]  , 'name' , '64' ] ;
        yield 'an unknown act'            => [ 'creation' , [ ...self::CREATED , 'agreementType' => 'sign' ]         , 'agreementType' , 'one of' ] ;
        yield 'an unknown type'           => [ 'creation' , [ ...self::CREATED , 'additionalType' => 'other' ]       , 'additionalType' , 'one of' ] ;
        yield 'no title by default'       => [ 'creation' , [ ...self::CREATED , 'alternateName' => [ 'en' => 'x' ] ] , 'alternateName.fr' , 'required' ] ;
        yield 'an empty title'            => [ 'creation' , [ ...self::CREATED , 'alternateName' => [ 'fr' => ' ' ] ] , 'alternateName.fr' , 'required' ] ;
        yield 'a title too long'          => [ 'creation' , [ ...self::CREATED , 'alternateName' => [ 'fr' => 'x' , 'en' => str_repeat( 'é' , 201 ) ] ] , 'alternateName.en' , '200' ] ;
        yield 'a default title too long'  => [ 'creation' , [ ...self::CREATED , 'alternateName' => [ 'fr' => str_repeat( 'é' , 201 ) ] ] , 'alternateName.fr' , '200' ] ;
        yield 'an unknown language'       => [ 'creation' , [ ...self::CREATED , 'alternateName' => [ 'fr' => 'x' , 'es' => 'y' ] ] , 'alternateName' , 'fr' ] ;
        yield 'a description too long'    => [ 'creation' , [ ...self::CREATED , 'description' => [ 'fr' => str_repeat( 'é' , 2_001 ) ] ] , 'description.fr' , '2000' ] ;
        yield 'roles that are not a list' => [ 'creation' , [ ...self::CREATED , 'roles' => '12' ]                   , 'roles' , 'array' ] ;
        yield 'a role without its key'    => [ 'creation' , [ ...self::CREATED , 'roles' => [ '12' , 13 ] ]          , 'roles.1' , 'string' ] ;
        yield 'too many roles'            => [ 'change'   , [ 'roles' => array_map( strval( ... ) , range( 1 , 51 ) ) ] , 'roles' , '50' ] ;
        yield 'people without the roles'  => [ 'change'   , [ 'users' => [ '42' ] ]                                  , 'roles' , 'sent with users' ] ;
        yield 'people that are no list'   => [ 'change'   , [ 'roles' => [] , 'users' => '42' ]                      , 'users' , 'array' ] ;
        yield 'people that are a table'   => [ 'change'   , [ 'roles' => [] , 'users' => [ 'a' => '42' ] ]           , 'users' , 'must be a list' ] ;
        yield 'people that are nothing'   => [ 'change'   , [ 'roles' => [] , 'users' => null ]                      , 'users' , 'must be a list' ] ;
        yield 'roles of nothing'          => [ 'change'   , [ 'roles' => null , 'users' => [] ]                      , 'roles' , 'must be a list' ] ;
        yield 'a person without a key'    => [ 'change'   , [ 'roles' => [] , 'users' => [ 42 ] ]                    , 'users.0' , 'string' ] ;
        yield 'too many people'           => [ 'change'   , [ 'roles' => [] , 'users' => array_map( strval( ... ) , range( 1 , 201 ) ) ] , 'users' , '200' ] ;
        yield 'a text that says it is closed' => [ 'change' , [ 'restricted' => false ]                              , 'restricted' , 'not expected' ] ;
        yield 'an unknown field'          => [ 'creation' , [ ...self::CREATED , 'retiredAt' => 'x' ]                , 'retiredAt' , 'not expected' ] ;

        yield 'a color by its name'       => [ 'change' , [ 'color' => 'green' ]       , 'color' , '#RRGGBB' ] ;
        yield 'a short color'             => [ 'change' , [ 'color' => '#2C5' ]        , 'color' , '#RRGGBB' ] ;
        yield 'a color without its sign'  => [ 'change' , [ 'color' => '22C55E' ]      , 'color' , '#RRGGBB' ] ;
        yield 'a color with a line'       => [ 'change' , [ 'color' => "#22C55E\n" ]   , 'color' , '#RRGGBB' ] ;
        yield 'a color with its opacity'  => [ 'change' , [ 'color' => '#22C55EFF' ]   , 'color' , '#RRGGBB' ] ;
        yield 'a color that is a number'  => [ 'change' , [ 'color' => 225500 ]        , 'color' , '#RRGGBB' ] ;
        yield 'a color that is a list'    => [ 'change' , [ 'color' => [ '#22C55E' ] ] , 'color' , '#RRGGBB' ] ;
        yield 'an empty color'            => [ 'change' , [ 'color' => '' ]            , 'color' , '#RRGGBB' ] ;
        yield 'an icon nobody writes'     => [ 'change' , [ 'icon' => '1048576' ]    , 'icon'  , 'not expected' ] ;
        yield 'a name that changes'       => [ 'change' , [ 'name' => 'terms' ]                     , 'name' , 'not expected' ] ;
        yield 'an act emptied'            => [ 'change' , [ 'agreementType' => null ]               , 'agreementType' , 'required' ] ;
        yield 'a default title left out'  => [ 'change' , [ 'alternateName' => [ 'en' => 'Terms' ] ] , 'alternateName.fr' , 'required' ] ;

        yield 'a headline without language' => [ 'draft' , [ 'headline' => 'Titre' ]                                  , 'headline' , 'array' ] ;
        yield 'a headline too long'       => [ 'draft' , [ 'headline' => [ 'en' => str_repeat( 'é' , 201 ) ] ]        , 'headline.en' , '200' ] ;
        yield 'a content too long'        => [ 'draft' , [ 'text' => [ 'fr' => str_repeat( 'é' , 100_001 ) ] ]        , 'text.fr' , '100000' ] ;
        yield 'a content with HTML'       => [ 'draft' , [ 'text' => [ 'fr' => '<script>alert( 1 )</script>' ] ]      , 'text.fr' , 'HTML' ] ;
        yield 'a content with a script'   => [ 'draft' , [ 'text' => [ 'en' => '[ici](javascript:alert)' ] ]          , 'text.en' , 'link' ] ;
        yield 'a summary too long'        => [ 'draft' , [ 'changeSummary' => [ 'fr' => str_repeat( 'é' , 2_001 ) ] ] , 'changeSummary.fr' , '2000' ] ;
        yield 'an unknown strategy'       => [ 'draft' , [ 'strategy' => 'now' ]                                      , 'strategy' , 'one of' ] ;
        yield 'a word for a yes'          => [ 'draft' , [ 'reviewRequired' => 'true' ]                               , 'reviewRequired' , 'true or false' ] ;
        yield 'a number for a yes'        => [ 'draft' , [ 'reviewRequired' => 0 ]                                    , 'reviewRequired' , 'true or false' ] ;
        yield 'a word to read in full'    => [ 'draft' , [ 'fullReadRequired' => 'true' ]                             , 'fullReadRequired' , 'true or false' ] ;
        yield 'a number to read in full'  => [ 'draft' , [ 'fullReadRequired' => 0 ]                                  , 'fullReadRequired' , 'true or false' ] ;
        yield 'a list to read in full'    => [ 'draft' , [ 'fullReadRequired' => [] ]                                 , 'fullReadRequired' , 'true or false' ] ;
        yield 'a draft and a wrong date'  => [ 'draft' , [ 'modified' => 7 ]                                          , 'modified' , 'string' ] ;
        yield 'a draft and its author'    => [ 'draft' , [ 'author' => '42' ]                                         , 'author' , 'not expected' ] ;
        yield 'a deadline without a zone' => [ 'draft' , [ 'deadline' => '2030-04-16T00:00:00' ]                      , 'deadline' , 'time zone' ] ;

        yield 'no date of the draft'      => [ 'publication' , []                                                        , 'modified' , 'required' ] ;
        yield 'a date of the draft, true' => [ 'publication' , [ 'modified' => true ]                                    , 'modified' , 'string' ] ;

        foreach( [ '2030-03-16' , '2030-02-31T00:00:00Z' , "2030-03-16T00:00:00Z\n" , '2030-03-16 00:00:00Z' , 'tomorrow' , '' , 5 , [] ] as $index => $date )
        {
            yield 'not a date, ' . $index => [ 'publication' , [ 'modified' => 'x' , 'validFrom' => $date ] , 'validFrom' , 'time zone' ] ;
        }

        yield 'a wrong end'               => [ 'publication' , [ 'modified' => 'x' , 'validThrough' => '2031-03-16' ]    , 'validThrough' , 'time zone' ] ;
        yield 'a misspelt end'            => [ 'publication' , [ 'modified' => 'x' , 'validTrough' => '2031-03-16T00:00:00Z' ] , 'validTrough' , 'not expected' ] ;

        yield 'no reason'                 => [ 'cancellation' , []                                                       , 'cancelledReason' , 'required' ] ;
        yield 'an answer to nothing'      => [ 'agreement' , array_diff_key( self::ANSWERED , [ 'document' => 1 ] )       , 'document' , 'required' ] ;
        yield 'an answer to a number'     => [ 'agreement' , [ ...self::ANSWERED , 'document' => 7 ]                      , 'document' , 'string' ] ;
        yield 'an answer, no version'     => [ 'agreement' , array_diff_key( self::ANSWERED , [ 'version' => 1 ] )        , 'version' , 'required' ] ;
        yield 'an answer, a wrong version' => [ 'agreement' , [ ...self::ANSWERED , 'version' => '3.5' ]                  , 'version' , 'integer' ] ;
        yield 'an answer, no language'    => [ 'agreement' , array_diff_key( self::ANSWERED , [ 'inLanguage' => 1 ] )     , 'inLanguage' , 'required' ] ;
        yield 'an answer in German'       => [ 'agreement' , [ ...self::ANSWERED , 'inLanguage' => 'de' ]                 , 'inLanguage' , 'one of' ] ;
        yield 'an answer for another'     => [ 'agreement' , [ ...self::ANSWERED , 'agent' => '77' ]                      , 'agent' , 'not expected' ] ;
        yield 'an answer and its date'    => [ 'agreement' , [ ...self::ANSWERED , 'startTime' => '2030-01-01T00:00:00Z' ] , 'startTime' , 'not expected' ] ;
        yield 'a reminder of nobody'      => [ 'reminding' , []                                                          , 'recipients' , 'required' ] ;
        yield 'a reminder of an empty list' => [ 'reminding' , [ 'recipients' => [] ]                                    , 'recipients' , 'required' ] ;
        yield 'a reminder without a list' => [ 'reminding' , [ 'recipients' => '4242' ]                                  , 'recipients' , 'array' ] ;
        yield 'a reminder of too many'    => [ 'reminding' , [ 'recipients' => array_map( strval( ... ) , range( 1 , 51 ) ) ] , 'recipients' , '50' ] ;
        yield 'a reminder of a number'    => [ 'reminding' , [ 'recipients' => [ '4242' , 43 ] ]                         , 'recipients.1' , 'string' ] ;
        yield 'a reminder of an empty key' => [ 'reminding' , [ 'recipients' => [ '' ] ]                                 , 'recipients.0' , 'required' ] ;
        yield 'a reminder with a message' => [ 'reminding' , [ 'recipients' => [ '4242' ] , 'message' => 'x' ]           , 'message' , 'not expected' ] ;
        yield 'a reason too long'         => [ 'cancellation' , [ 'cancelledReason' => str_repeat( 'é' , 2_001 ) ]       , 'cancelledReason' , '2000' ] ;
    }

    public function testEachRoleAndEachPersonIsKeptOnce() :void
    {
        $body = [ 'roles' => [ '12' , '12' , '13' ] , 'users' => [ '42' , '42' ] ] ;

        $this->assertSame( [ 'roles' => [ '12' , '13' ] , 'users' => [ '42' ] ] , $this->input()->change( $body ) ) ;
    }

    public function testEverythingWrongIsToldAtOnce() :void
    {
        try
        {
            $this->input()->draft( [ 'headline' => [ 'fr' => 7 ] , 'text' => [ 'fr' => '<b>x</b>' ] , 'deadline' => 'x' , 'other' => 1 ] ) ;
        }
        catch( LegalInvalidException $exception )
        {
            $this->assertEqualsCanonicalizing( [ 'headline.fr' , 'text.fr' , 'deadline' , 'other' ] , array_keys( $exception->errors ) ) ;

            return ;
        }

        $this->fail( 'It was taken.' ) ;
    }

    // =========================================================================
    // What the application sets
    // =========================================================================

    public function testTheLengthsAndTheLanguagesAreThoseOfTheApplication() :void
    {
        $input = new LegalInput( [ 'es' , 'pt' ] , maxTitle : 3 , maxText : 4 , maxSummary : 5 ) ;
        $body  = [ 'headline' => [ 'es' => 'abc' ] , 'text' => [ 'pt' => 'abcd' ] , 'changeSummary' => [ 'es' => 'abcde' ] ] ;

        $this->assertSame( $body , $input->draft( $body ) ) ;

        try
        {
            $input->draft( [ 'headline' => [ 'es' => 'abcd' ] , 'text' => [ 'pt' => 'abcde' ] , 'changeSummary' => [ 'es' => 'abcdef' ] ] ) ;
        }
        catch( LegalInvalidException $exception )
        {
            $this->assertEqualsCanonicalizing( [ 'headline.es' , 'text.pt' , 'changeSummary.es' ] , array_keys( $exception->errors ) ) ;
        }

        $this->expectException( LegalInvalidException::class ) ;
        $this->expectExceptionMessage( 'alternateName.es is required' ) ;

        $input->creation( [ ...self::CREATED , 'alternateName' => [ 'pt' => 'x' ] ] ) ;
    }

    /**
     * A text for the base role would reach only who holds it, where everybody is meant.
     */
    public function testTheBaseRoleIsRefusedWithTheRest() :void
    {
        $input = new LegalInput( [ 'fr' ] , baseRole : static fn() :string => '4' ) ;

        foreach( [ 'change' => [] , 'creation' => self::CREATED ] as $method => $body )
        {
            $this->assertSame( [ '12' ] , $input->{ $method }( [ ...$body , 'roles' => [ '12' ] ] )[ 'roles' ] ) ;

            try
            {
                $input->{ $method }( [ ...$body , 'roles' => [ '12' , '4' ] , 'other' => 1 ] ) ;

                $this->fail( 'It was taken.' ) ;
            }
            catch( LegalInvalidException $exception )
            {
                $this->assertEqualsCanonicalizing( [ 'roles' , 'other' ] , array_keys( $exception->errors ) ) ;
                $this->assertStringContainsString( 'base role' , $exception->errors[ 'roles' ] ) ;
            }
        }
    }

    /**
     * It is read in the base : not for a text that names no role.
     */
    public function testTheBaseRoleIsNotAskedForNothing() :void
    {
        $input = new LegalInput( [ 'fr' ] , baseRole : fn() => $this->fail( 'It was asked.' ) ) ;

        foreach( [ [] , [ 'roles' => null ] , [ 'roles' => [] ] ] as $body )
        {
            $this->assertSame( $body , $input->change( $body ) ) ;
        }
    }

    public function testNoRoleIsRefusedWhenTheBaseRoleIsNotKnown() :void
    {
        $body = [ 'roles' => [ '4' ] ] ;

        $this->assertSame( $body , new LegalInput( [ 'fr' ] , baseRole : static fn() :?string => null )->change( $body ) ) ;
        $this->assertSame( $body , $this->input()->change( $body ) ) ;
    }

    /**
     * Returns the checks, in French first.
     */
    private function input() :LegalInput
    {
        return new LegalInput( [ 'fr' , 'en' ] ) ;
    }
}
