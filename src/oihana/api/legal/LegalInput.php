<?php

namespace oihana\api\legal ;

use Somnambulist\Components\Validation\Factory ;

use oihana\api\exceptions\LegalInvalidException ;
use oihana\api\rules\MarkdownRule ;
use oihana\enums\Char ;

use org\schema\constants\Schema ;

use xyz\oihana\schema\constants\LegalAgreementType ;
use xyz\oihana\schema\constants\LegalDocumentType ;
use xyz\oihana\schema\constants\LegalStrategy ;
use xyz\oihana\schema\legal\LegalAgreement ;
use xyz\oihana\schema\legal\LegalDocument ;
use xyz\oihana\schema\legal\LegalDocumentVersion ;

use function org\iso\helpers\isIso8601DateTime ;

/**
 * Checks what a request tells of a text people read or accept, before {@see LegalRegister} writes it.
 *
 * It checks the shape : the languages, the lengths, the Markdown, the dates. What a version needs to be published is checked by
 * the register, which a draft may still lack.
 *
 * A date tells its time zone : `2030-03-16T00:00:00+01:00`. A day alone would start at another hour than the one its author had
 * in mind.
 *
 * ```php
 * $input = new LegalInput( [ 'fr' , 'en' ] ) ;
 *
 * $input->draft( [ 'headline' => [ 'fr' => 'Vos données' ] ] ) ; // the same
 * $input->draft( [ 'text'     => [ 'fr' => '<b>Non</b>'  ] ] ) ; // throws : [ 'text.fr' => 'text.fr must not hold HTML' ]
 * ```
 *
 * @package oihana\api\legal
 * @author  Marc Alcaraz
 */
class LegalInput
{
    /**
     * Creates the checks.
     *
     * @param list<string>                  $languages  The languages of the application. A text needs its title in the first one.
     * @param int                           $maxTitle   The most characters a title holds, in each language.
     * @param int                           $maxText    The most characters a content holds, in each language.
     * @param int                           $maxSummary The most characters a summary of the changes, a description or a reason
     *                                                  holds, in each language.
     * @param callable():(string|null)|null $baseRole   Returns the key of the role every role inherits from, asked only when a text
     *                                                  names some roles : a text is refused for it. `null` to refuse none.
     */
    public function __construct
    (
        private readonly array $languages ,
        private readonly int   $maxTitle   = self::MAX_TITLE ,
        int                    $maxText    = MarkdownRule::MAX_LENGTH ,
        private readonly int   $maxSummary = self::MAX_SUMMARY ,
        ?callable              $baseRole   = null
    )
    {
        $this->baseRole  = $baseRole ;
        $this->validator = new Factory() ;

        $this->validator->addRule( MarkdownRule::NAME , new MarkdownRule( $maxText ) ) ;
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
     * How many persons are reminded at once, at most.
     */
    public const int MAX_RECIPIENTS = 50 ;

    /**
     * The most characters a search in the texts holds. Each word is searched in contents that may be very long.
     */
    public const int MAX_SEARCH = 100 ;

    /**
     * The most characters a summary of the changes holds, when nothing says otherwise.
     */
    public const int MAX_SUMMARY = 2_000 ;

    /**
     * The most characters a title holds, when nothing says otherwise.
     */
    public const int MAX_TITLE = 200 ;

    /**
     * What a short name is made of : words in lowercase, joined by hyphens.
     */
    public const string NAME_PATTERN = '/^[a-z0-9]+(-[a-z0-9]+)*\z/' ;

    /**
     * The field that names the persons to remind.
     */
    public const string RECIPIENTS = 'recipients' ;

    /**
     * The end of a date that tells its time zone.
     */
    private const string TIME_ZONE_PATTERN = '/(Z|[+-]\d{2}:?\d{2})\z/' ;

    /**
     * Returns the key of the base role, if any.
     *
     * @var callable():(string|null)|null
     */
    private $baseRole ;

    /**
     * What checks the values.
     */
    private readonly Factory $validator ;

    /**
     * Checks what a person tells when they answer to a text : its name, the version and the language they were shown.
     *
     * @param array<array-key, mixed> $body What the request tells.
     *
     * @return array<string, mixed> The fields taken.
     *
     * @throws LegalInvalidException When a field is missing or refused.
     */
    public function agreement( array $body ) :array
    {
        return $this->check( $body ,
        [
            LegalAgreement::DOCUMENT    => $this->text( self::MAX_NAME , required : true ) ,
            LegalAgreement::IN_LANGUAGE => $this->oneOf( $this->languages , required : true ) ,
            LegalAgreement::VERSION     => [ 'required' , 'integer' ] ,
        ]) ;
    }

    /**
     * Checks what is told of the cancellation of a version.
     *
     * @param array<array-key, mixed> $body What the request tells.
     *
     * @return array<string, mixed> The fields taken.
     *
     * @throws LegalInvalidException When a field is refused.
     */
    public function cancellation( array $body ) :array
    {
        return $this->check( $body ,
        [
            LegalDocumentVersion::CANCELLED_REASON => $this->text( $this->maxSummary , required : true ) ,
        ]) ;
    }

    /**
     * Checks what is told of a text that exists.
     *
     * @param array<array-key, mixed> $body What the request tells.
     *
     * @return array<string, mixed> The fields taken.
     *
     * @throws LegalInvalidException When a field is refused.
     */
    public function change( array $body ) :array
    {
        // What a text cannot do without is changed, not emptied.
        $needed = array_intersect_key( $this->needed() , $body ) ;

        if( array_key_exists( Schema::ALTERNATE_NAME , $body ) )
        {
            $needed += $this->title() ;
        }

        return $this->check( $body , [ ...$this->told() , ...$needed ] , errors : $this->toldErrors( $body ) ) ;
    }

    /**
     * Checks what is told of a new text.
     *
     * @param array<array-key, mixed> $body What the request tells.
     *
     * @return array<string, mixed> The fields taken, its name among them.
     *
     * @throws LegalInvalidException When a field is missing or refused.
     */
    public function creation( array $body ) :array
    {
        return $this->check
        (
            $body ,
            [
                ...$this->told() ,
                ...$this->needed() ,
                ...$this->title() ,
                Schema::NAME => [ ...$this->text( self::MAX_NAME , required : true ) , 'regex:' . self::NAME_PATTERN ] ,
            ] ,
            errors : $this->toldErrors( $body )
        ) ;
    }

    /**
     * Checks what is told of a draft. It may still lack what a version needs.
     *
     * @param array<array-key, mixed> $body What the request tells.
     *
     * @return array<string, mixed> The fields taken.
     *
     * @throws LegalInvalidException When a field is refused.
     */
    public function draft( array $body ) :array
    {
        return $this->check
        (
            $body ,
            [
                ...$this->byLanguage( LegalDocumentVersion::CHANGE_SUMMARY , $this->text( $this->maxSummary ) ) ,
                ...$this->byLanguage( Schema::HEADLINE                     , $this->text( $this->maxTitle   ) ) ,
                ...$this->byLanguage( Schema::TEXT                         , [ 'nullable' , MarkdownRule::NAME ] ) ,
                LegalDocumentVersion::STRATEGY => $this->oneOf( LegalStrategy::getAll() ) ,
            ] ,
            dates : [ LegalDocumentVersion::DEADLINE ] ,
            flags : [ LegalDocumentVersion::FULL_READ_REQUIRED , LegalDocumentVersion::REVIEW_REQUIRED ]
        ) ;
    }

    /**
     * Checks what is told to publish a draft.
     *
     * @param array<array-key, mixed> $body What the request tells.
     *
     * @return array<string, mixed> The fields taken : `modified`, the date of the draft that was shown, and the dates of the
     *                              version.
     *
     * @throws LegalInvalidException When a field is missing or refused.
     */
    public function publication( array $body ) :array
    {
        return $this->check
        (
            $body ,
            [ Schema::MODIFIED => [ 'required' , 'string' ] ] ,
            dates : [ LegalDocumentVersion::VALID_FROM , LegalDocumentVersion::VALID_THROUGH ]
        ) ;
    }

    /**
     * Checks whom somebody asks to remind.
     *
     * @param array<array-key, mixed> $body What the request tells.
     *
     * @return array<string, mixed> The fields taken : `recipients`, the keys of the accounts.
     *
     * @throws LegalInvalidException When nobody is named, when too many are, or when a field is refused.
     */
    public function reminding( array $body ) :array
    {
        return $this->check( $body ,
        [
            self::RECIPIENTS        => [ 'required' , 'array' , 'max:' . self::MAX_RECIPIENTS ] ,
            self::RECIPIENTS . '.*' => [ 'required' , 'string' ] ,
        ]) ;
    }

    /**
     * Returns the rules of a text by language.
     *
     * @param string       $field The name of the field.
     * @param list<string> $rules The rules of the text of each language.
     *
     * @return array<string, list<string>>
     */
    private function byLanguage( string $field , array $rules ) :array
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
     * @throws LegalInvalidException When a field is missing or refused.
     */
    private function check( array $body , array $rules , array $dates = [] , array $flags = [] , array $errors = [] ) :array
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

        return $errors === [] ? $body : throw new LegalInvalidException( $errors ) ;
    }

    /**
     * Refuses a color that is not written `#RRGGBB`. An empty one is refused too, where the rules would take it for none.
     *
     * @param array<array-key, mixed> $body What the request tells.
     *
     * @return array<string, string> The error, by field ; empty when the color suits, or when there is none.
     */
    private static function colorErrors( array $body ) :array
    {
        $color = $body[ LegalDocument::COLOR ] ?? null ;

        return $color === null || ( is_string( $color ) && preg_match( self::COLOR_PATTERN , $color ) === 1 )
             ? []
             : [ LegalDocument::COLOR => LegalDocument::COLOR . ' must be written #RRGGBB' ] ;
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
     * Returns the rules of what a text cannot do without, its title aside.
     *
     * @return array<string, list<string>>
     */
    private function needed() :array
    {
        return
        [
            LegalDocument::AGREEMENT_TYPE => $this->oneOf( LegalAgreementType::getAll() , required : true ) ,
            Schema::ALTERNATE_NAME        => [ 'required' , ...array_slice( $this->told()[ Schema::ALTERNATE_NAME ] , 1 ) ] ,
        ] ;
    }

    /**
     * Returns the rules of a value taken from a list.
     *
     * @param array<array-key, mixed> $values   The values of the list.
     * @param bool                    $required Whether it is needed.
     *
     * @return list<string>
     */
    private function oneOf( array $values , bool $required = false ) :array
    {
        return [ $required ? 'required' : 'nullable' , 'string' , 'in:' . implode( Char::COMMA , $values ) ] ;
    }

    /**
     * Refuses the base role among the roles of a text.
     *
     * Every role inherits what the base role allows, but a text looks at the roles given to the account itself : a text for the
     * base role would reach only the accounts that hold it, where its author means everybody.
     *
     * @param array<array-key, mixed> $body What the request tells.
     *
     * @return array<string, string> The error, by field ; empty when the roles suit.
     */
    private function rolesErrors( array $body ) :array
    {
        $roles = $body[ LegalDocument::ROLES ] ?? null ;

        if( $this->baseRole === null || !is_array( $roles ) || $roles === [] )
        {
            return [] ;
        }

        $base = ( $this->baseRole )() ;

        return $base !== null && in_array( $base , $roles , true )
             ? [ LegalDocument::ROLES => LegalDocument::ROLES . ' must not hold the base role : leave it empty for everybody' ]
             : [] ;
    }

    /**
     * Returns the rules of a text that is not in Markdown.
     *
     * @param int  $max      The most characters it holds.
     * @param bool $required Whether it is needed.
     *
     * @return list<string>
     */
    private function text( int $max , bool $required = false ) :array
    {
        return [ $required ? 'required' : 'nullable' , 'string' , 'max:' . $max ] ;
    }

    /**
     * Returns the rule of the title in the first language.
     *
     * @return array<string, list<string>>
     */
    private function title() :array
    {
        return [ Schema::ALTERNATE_NAME . Char::DOT . $this->languages[ 0 ] => $this->text( $this->maxTitle , required : true ) ] ;
    }

    /**
     * Returns the rules of what may be told of a text, its name aside.
     *
     * @return array<string, list<string>>
     */
    private function told() :array
    {
        return
        [
            ...$this->byLanguage( Schema::ALTERNATE_NAME , $this->text( $this->maxTitle   ) ) ,
            ...$this->byLanguage( Schema::DESCRIPTION    , $this->text( $this->maxSummary ) ) ,
            LegalDocument::AGREEMENT_TYPE => $this->oneOf( LegalAgreementType::getAll() ) ,
            LegalDocument::COLOR          => [ 'nullable' ] , // colorErrors() checks it
            LegalDocument::ROLES          => [ 'nullable' , 'array' ] ,
            LegalDocument::ROLES . '.*'   => [ 'required' , 'string' ] ,
            Schema::ADDITIONAL_TYPE       => $this->oneOf( LegalDocumentType::getAll() ) ,
        ] ;
    }

    /**
     * Refuses what the rules cannot tell of a text : its color and its roles.
     *
     * @param array<array-key, mixed> $body What the request tells.
     *
     * @return array<string, string> The errors, by field.
     */
    private function toldErrors( array $body ) :array
    {
        return [ ...self::colorErrors( $body ) , ...$this->rolesErrors( $body ) ] ;
    }
}
