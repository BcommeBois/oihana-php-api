<?php

namespace oihana\api\input ;

use Somnambulist\Components\Validation\Factory ;

use oihana\api\exceptions\InvalidFieldsException ;
use oihana\api\rules\MarkdownRule ;
use oihana\enums\Char ;

use xyz\oihana\schema\constants\Oihana ;

use function org\iso\helpers\isIso8601DateTime ;

/**
 * Checks the body of a request, before it is written : what the checks of each domain share.
 *
 * A field that is not expected is refused, and what is wrong is told by field.
 *
 * ```php
 * return $this->check( $body ,
 * [
 *     ...$this->byLanguage( Schema::ALTERNATE_NAME , $this->text( 200 ) ) ,
 *     Schema::NAME => $this->text( self::MAX_NAME , required : true ) ,
 * ]) ;
 * ```
 *
 * @package oihana\api\input
 * @author  Marc Alcaraz
 */
abstract class BodyInput
{
    /**
     * Creates the checks.
     *
     * @param list<string> $languages The languages of the application.
     * @param int          $maxText   The most characters a content in Markdown holds, in each language.
     * @param bool         $medias    Whether a content in Markdown takes the images of the media library.
     */
    public function __construct( protected readonly array $languages , int $maxText = MarkdownRule::MAX_LENGTH , bool $medias = false )
    {
        $this->validator = new Factory() ;

        $this->validator->addRule( MarkdownRule::NAME , new MarkdownRule( $maxText , $medias ) ) ;
    }

    /**
     * What a color is made of : `#RRGGBB`.
     */
    public const string COLOR_PATTERN = '/^#[0-9a-fA-F]{6}\z/' ;

    /**
     * The most characters a short name holds.
     */
    public const int MAX_NAME = 64 ;

    /**
     * What a short name is made of : words in lowercase, joined by hyphens.
     */
    public const string NAME_PATTERN = '/^[a-z0-9]+(-[a-z0-9]+)*\z/' ;

    /**
     * The end of a date that tells its time zone.
     */
    private const string TIME_ZONE_PATTERN = '/(Z|[+-]\d{2}:?\d{2})\z/' ;

    /**
     * What checks the values.
     */
    private readonly Factory $validator ;

    /**
     * Returns the rules of a text by language.
     *
     * @param string       $field The name of the field.
     * @param list<string> $rules The rules of the text of each language.
     *
     * @return array<string, list<string>>
     */
    protected function byLanguage( string $field , array $rules ) :array
    {
        return
        [
            $field        => [ 'nullable' , 'array' , 'array_can_only_have_keys:' . implode( Char::COMMA , $this->languages ) ] ,
            $field . '.*' => $rules ,
        ] ;
    }

    /**
     * Checks the fields of a request. One it does not know is refused : a date whose name is misspelt would be lost.
     *
     * @param array<array-key, mixed>     $body   What the request tells.
     * @param array<string, list<string>> $rules  The rules of each field.
     * @param list<string>                $dates  The fields that hold a date, or nothing.
     * @param list<string>                $flags  The fields that hold true or false, or nothing.
     * @param array<string, string>       $errors What was already refused, by field.
     *
     * @return array<string, mixed>
     *
     * @throws InvalidFieldsException When a field is missing or refused.
     */
    protected function check( array $body , array $rules , array $dates = [] , array $flags = [] , array $errors = [] ) :array
    {
        $validation = $this->validator->validate( $body , $rules ) ;
        $errors     = [ ...$errors , ...$validation->errors()->firstOfAll( dotNotation : true ) ] ;

        foreach( $dates as $field )
        {
            $date = $body[ $field ] ?? null ;

            if( $date !== null && !self::isDate( $date ) )
            {
                $errors[ $field ] = sprintf( '%s must be a date with its time and its time zone' , $field ) ;
            }
        }

        foreach( $flags as $field )
        {
            if( !in_array( $body[ $field ] ?? null , [ null , true , false ] , true ) )
            {
                $errors[ $field ] = sprintf( '%s must be true or false' , $field ) ;
            }
        }

        $known = [ ...$rules , ...array_flip( [ ...$dates , ...$flags ] ) ] ;

        foreach( array_keys( array_diff_key( $body , $known ) ) as $field )
        {
            $errors[ $field ] = sprintf( '%s is not expected here' , $field ) ;
        }

        return $errors === [] ? $body : throw $this->refusal( $errors ) ;
    }

    /**
     * Refuses a color that is not written `#RRGGBB`. An empty one is refused too, where the rules would take it for none.
     *
     * @param array<array-key, mixed> $body What the request tells.
     *
     * @return array<string, string> The error, by field ; empty when the color suits, or when there is none.
     */
    protected static function colorErrors( array $body ) :array
    {
        $color = $body[ Oihana::COLOR ] ?? null ;

        return $color === null || ( is_string( $color ) && preg_match( self::COLOR_PATTERN , $color ) === 1 )
             ? []
             : [ Oihana::COLOR => Oihana::COLOR . ' must be written #RRGGBB' ] ;
    }

    /**
     * Whether a value is a date that tells its time and its time zone.
     *
     * @param mixed $value The value.
     *
     * @return bool
     */
    private static function isDate( mixed $value ) :bool
    {
        return is_string( $value )
            && preg_match( self::TIME_ZONE_PATTERN , $value ) === 1
            && isIso8601DateTime( $value , strict : true ) ;
    }

    /**
     * Returns the rules of a value taken from a list.
     *
     * @param array<array-key, mixed> $values   The values of the list.
     * @param bool                    $required Whether it is needed.
     *
     * @return list<string>
     */
    protected function oneOf( array $values , bool $required = false ) :array
    {
        return [ $required ? 'required' : 'nullable' , 'string' , 'in:' . implode( Char::COMMA , $values ) ] ;
    }

    /**
     * Returns the refusal of a request.
     *
     * @param array<string, string> $errors What is wrong, by field.
     *
     * @return InvalidFieldsException
     */
    protected function refusal( array $errors ) :InvalidFieldsException
    {
        return new InvalidFieldsException( $errors ) ;
    }

    /**
     * Returns the rules of a text that is not in Markdown.
     *
     * @param int  $max      The most characters it holds.
     * @param bool $required Whether it is needed.
     *
     * @return list<string>
     */
    protected function text( int $max , bool $required = false ) :array
    {
        return [ $required ? 'required' : 'nullable' , 'string' , 'max:' . $max ] ;
    }
}
