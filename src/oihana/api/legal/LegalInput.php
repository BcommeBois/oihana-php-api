<?php

namespace oihana\api\legal ;

use oihana\api\exceptions\LegalInvalidException ;
use oihana\api\input\BodyInput ;
use oihana\api\rules\MarkdownRule ;
use oihana\enums\Char ;

use org\schema\constants\Schema ;

use xyz\oihana\schema\constants\LegalAgreementType ;
use xyz\oihana\schema\constants\LegalDocumentType ;
use xyz\oihana\schema\constants\LegalStrategy ;
use xyz\oihana\schema\legal\LegalAgreement ;
use xyz\oihana\schema\legal\LegalDocument ;
use xyz\oihana\schema\legal\LegalDocumentVersion ;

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
class LegalInput extends BodyInput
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
        array                  $languages ,
        private readonly int   $maxTitle   = self::MAX_TITLE ,
        int                    $maxText    = MarkdownRule::MAX_LENGTH ,
        private readonly int   $maxSummary = self::MAX_SUMMARY ,
        ?callable              $baseRole   = null
    )
    {
        parent::__construct( $languages , $maxText ) ;

        $this->baseRole = $baseRole ;
    }

    /**
     * How many persons are reminded at once, at most.
     */
    public const int MAX_RECIPIENTS = 50 ;

    /**
     * How many roles a text is for, at most.
     */
    public const int MAX_ROLES = 50 ;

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
     * How many people a text is for, at most, besides its roles.
     */
    public const int MAX_USERS = 200 ;

    /**
     * The field that names the persons to remind.
     */
    public const string RECIPIENTS = 'recipients' ;

    /**
     * Returns the key of the base role, if any.
     *
     * @var callable():(string|null)|null
     */
    private $baseRole ;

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

        return self::tidied( $this->check( $body , [ ...$this->told() , ...$needed ] , errors : $this->toldErrors( $body ) ) ) ;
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
        $rules =
        [
            ...$this->told() ,
            ...$this->needed() ,
            ...$this->title() ,
            Schema::NAME => [ ...$this->text( self::MAX_NAME , required : true ) , 'regex:' . self::NAME_PATTERN ] ,
        ] ;

        return self::tidied( $this->check( $body , $rules , errors : $this->toldErrors( $body ) ) ) ;
    }

    /**
     * Checks what is told of a draft. It may still lack what a version needs.
     *
     * @param array<array-key, mixed> $body What the request tells.
     *
     * @return array<string, mixed> The fields taken ; `modified` is the date of the draft that was shown, absent when there was none.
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
                Schema::MODIFIED               => [ 'nullable' , 'string' ] ,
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
     * Returns the refusal of a request about a text.
     *
     * @param array<string, string> $errors What is wrong, by field.
     *
     * @return LegalInvalidException
     */
    protected function refusal( array $errors ) :LegalInvalidException
    {
        return new LegalInvalidException( $errors ) ;
    }

    /**
     * Refuses the people that are not told with the roles : both lists tell who a text is for.
     *
     * The roles may come alone, as before a text could name people : {@see LegalRegister} refuses them when the text names some.
     *
     * @param array<array-key, mixed> $body What the request tells.
     *
     * @return array<string, string> The errors, by field.
     */
    private static function audienceErrors( array $body ) :array
    {
        $errors = [] ;

        if( array_key_exists( LegalDocument::USERS , $body ) )
        {
            if( !array_key_exists( LegalDocument::ROLES , $body ) )
            {
                $errors[ LegalDocument::ROLES ] = sprintf( '%s must be sent with %s' , LegalDocument::ROLES , LegalDocument::USERS ) ;
            }

            foreach( [ LegalDocument::ROLES , LegalDocument::USERS ] as $field )
            {
                $list = $body[ $field ] ?? null ;

                if( array_key_exists( $field , $body ) && ( !is_array( $list ) || !array_is_list( $list ) ) )
                {
                    $errors[ $field ] = $field . ' must be a list' ;
                }
            }
        }

        return $errors ;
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
     * Keeps each role and each person once.
     *
     * @param array<string, mixed> $fields The fields taken.
     *
     * @return array<string, mixed>
     */
    private static function tidied( array $fields ) :array
    {
        foreach( [ LegalDocument::ROLES , LegalDocument::USERS ] as $field )
        {
            if( isset( $fields[ $field ] ) )
            {
                $fields[ $field ] = array_values( array_unique( $fields[ $field ] ) ) ;
            }
        }

        return $fields ;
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
            LegalDocument::ROLES          => [ 'nullable' , 'array' , 'max:' . self::MAX_ROLES ] ,
            LegalDocument::ROLES . '.*'   => [ 'required' , 'string' ] ,
            LegalDocument::USERS          => [ 'nullable' , 'array' , 'max:' . self::MAX_USERS ] , // audienceErrors() checks the rest
            LegalDocument::USERS . '.*'   => $this->text( self::MAX_NAME , required : true ) ,
            Schema::ADDITIONAL_TYPE       => $this->oneOf( LegalDocumentType::getAll() ) ,
        ] ;
    }

    /**
     * Refuses what the rules cannot tell of a text : its color, and who it is for.
     *
     * @param array<array-key, mixed> $body What the request tells.
     *
     * @return array<string, string> The errors, by field.
     */
    private function toldErrors( array $body ) :array
    {
        return [ ...self::colorErrors( $body ) , ...self::audienceErrors( $body ) , ...$this->rolesErrors( $body ) ] ;
    }
}
