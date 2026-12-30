<?php

namespace tests\oihana\api\input ;

use oihana\api\exceptions\InvalidFieldsException ;
use oihana\api\input\BodyInput ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

/**
 * What the checks of each domain share.
 *
 * @package tests\oihana\api\input
 * @author  Marc Alcaraz
 */
#[CoversClass( BodyInput::class )]
#[CoversClass( InvalidFieldsException::class )]
final class BodyInputTest extends TestCase
{
    /**
     * Returns the checks of a sheet : a title by language, a kind, a color, a date and a flag.
     */
    private static function input() :BodyInput
    {
        return new class( [ 'fr' , 'en' ] ) extends BodyInput
        {
            /**
             * @param array<string, mixed> $body
             *
             * @return array<string, mixed>
             */
            public function sheet( array $body ) :array
            {
                return $this->check
                (
                    $body ,
                    [
                        ...$this->byLanguage( 'title' , $this->text( 5 ) ) ,
                        'color' => [ 'nullable' ] ,
                        'kind'  => $this->oneOf( [ 'a' , 'b' ] , required : true ) ,
                    ] ,
                    dates  : [ 'since' ] ,
                    flags  : [ 'open' ] ,
                    errors : self::colorErrors( $body )
                ) ;
            }
        } ;
    }

    public function testWhatSuitsIsGivenBack() :void
    {
        $body = [ 'kind' => 'a' , 'title' => [ 'fr' => 'Titre' ] , 'color' => '#22C55E' , 'since' => '2030-01-01T00:00:00Z' , 'open' => true ] ;

        $this->assertSame( $body , self::input()->sheet( $body ) ) ;
        $this->assertSame( [ 'kind' => 'b' , 'open' => null ] , self::input()->sheet( [ 'kind' => 'b' , 'open' => null ] ) ) ;
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider( 'refused' )]
    public function testWhatIsWrongIsToldByField( array $body , string $field ) :void
    {
        try
        {
            self::input()->sheet( [ 'kind' => 'a' , ...$body ] ) ;
        }
        catch( InvalidFieldsException $exception )
        {
            $this->assertSame( [ $field ] , array_keys( $exception->errors ) ) ;
            $this->assertSame( $exception->errors[ $field ] , $exception->getMessage() ) ;
            return ;
        }

        $this->fail( $field . ' was taken.' ) ;
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function refused() :iterable
    {
        yield 'a text too long'          => [ [ 'title' => [ 'fr' => 'Un titre' ] ] , 'title.fr' ] ;
        yield 'a language not taken'     => [ [ 'title' => [ 'xx' => 'x' ] ]        , 'title'    ] ;
        yield 'a value out of the list'  => [ [ 'kind'  => 'c' ]                    , 'kind'     ] ;
        yield 'a missing value'          => [ [ 'kind'  => null ]                   , 'kind'     ] ;
        yield 'a color that is not one'  => [ [ 'color' => 'green' ]                , 'color'    ] ;
        yield 'an empty color'           => [ [ 'color' => '' ]                     , 'color'    ] ;
        yield 'a day without its hour'   => [ [ 'since' => '2030-01-01' ]           , 'since'    ] ;
        yield 'a flag that is a text'    => [ [ 'open'  => 'true' ]                 , 'open'     ] ;
        yield 'a field nobody expects'   => [ [ 'other' => 1 ]                      , 'other'    ] ;
    }
}
