<?php

namespace oihana\api\help ;

use oihana\api\exceptions\InvalidFieldsException ;
use oihana\api\input\BodyInput ;
use oihana\api\rules\MarkdownRule ;
use oihana\api\search\SearchQuestion ;
use oihana\enums\Char ;

use org\schema\constants\Schema ;

use xyz\oihana\schema\help\HelpGuide ;
use xyz\oihana\schema\help\HelpUnansweredSearch ;

/**
 * Checks what a request tells of a help guide, before {@see HelpRegister} writes it.
 *
 * It checks the shape : the languages, the lengths, the Markdown, the lists. What a guide needs to be published is checked by the
 * register, which a draft may still lack.
 *
 * The pages of the application (`places`) are words it does not know : it checks how they are written, not what they mean.
 *
 * ```php
 * $input = new HelpInput( [ 'fr' , 'en' ] ) ;
 *
 * $input->draft( [ 'text' => [ 'fr' => '## Ouvrez le panier' ] ] ) ; // the same
 * $input->draft( [ 'text' => [ 'fr' => '<b>Non</b>'          ] ] ) ; // throws : [ 'text.fr' => 'text.fr must not hold HTML' ]
 * ```
 *
 * @package oihana\api\help
 * @author  Marc Alcaraz
 */
class HelpInput extends BodyInput
{
    /**
     * Creates the checks.
     *
     * @param list<string> $languages      The languages of the application.
     * @param int          $maxTitle       The most characters a title holds, in each language.
     * @param int          $maxText        The most characters a content holds, in each language.
     * @param int          $maxDescription The most characters the sentence that presents a guide holds, in each language.
     * @param bool         $medias         Whether a content takes the images of the media library. The register and the reader then
     *                                     need {@see HelpMedias}, which checks and shows them.
     */
    public function __construct
    (
        array                $languages ,
        private readonly int $maxTitle       = self::MAX_TITLE ,
        int                  $maxText        = MarkdownRule::MAX_LENGTH ,
        private readonly int $maxDescription = self::MAX_DESCRIPTION ,
        bool                 $medias         = false
    )
    {
        parent::__construct( $languages , $maxText , $medias ) ;
    }

    /**
     * The field that names the guides to sort, in their new order.
     */
    public const string GUIDES = 'guides' ;

    /**
     * The most characters the sentence that presents a guide holds, when nothing says otherwise.
     */
    public const int MAX_DESCRIPTION = 500 ;

    /**
     * How many guides a subject is sorted with, at most.
     */
    public const int MAX_GUIDES = 500 ;

    /**
     * The most characters one of the other words holds.
     */
    public const int MAX_KEYWORD = 50 ;

    /**
     * How many other words a guide has in each language, at most.
     */
    public const int MAX_KEYWORDS = 30 ;

    /**
     * How many pages a guide is about, at most.
     */
    public const int MAX_PLACES = 50 ;

    /**
     * How many profiles a guide is for, at most.
     */
    public const int MAX_PROFILES = 50 ;

    /**
     * How many roles a guide is for, at most.
     */
    public const int MAX_ROLES = 50 ;

    /**
     * The most characters a title holds, when nothing says otherwise.
     */
    public const int MAX_TITLE = 200 ;

    /**
     * How many people a guide is for, at most, besides its profiles and its roles.
     */
    public const int MAX_USERS = 200 ;

    /**
     * What the name of a page is made of : letters and digits, joined by dots, hyphens or underscores.
     */
    public const string PLACE_PATTERN = '/^[A-Za-z0-9]+([._-][A-Za-z0-9]+)*\z/' ;

    /**
     * The names a guide cannot take : they are the address of something else, `/help/order` and `/help/searches`.
     */
    public const array RESERVED_NAMES = [ 'order' , 'searches' ] ;

    /**
     * Checks what is told of a guide that exists, not what it says.
     *
     * @param array<array-key, mixed> $body What the request tells.
     *
     * @return array<string, mixed> The fields taken.
     *
     * @throws InvalidFieldsException When a field is refused.
     */
    public function change( array $body ) :array
    {
        $rules = $this->settings() ;

        if( array_key_exists( HelpGuide::ABOUT , $body ) )
        {
            $rules[ HelpGuide::ABOUT ] = $this->text( self::MAX_NAME , required : true ) ; // it is changed, not emptied
        }

        $rules[ HelpGuide::OUTDATED        ] = [ 'nullable' , 'array' ] ; // the register checks the languages
        $rules[ HelpGuide::OUTDATED . '.*' ] = $this->text( self::MAX_NAME , required : true ) ;

        $errors = [ ...self::settingsErrors( $body ) , ...self::listErrors( HelpGuide::OUTDATED , $body[ HelpGuide::OUTDATED ] ?? null ) ] ;

        return self::tidied( $this->check( $body , $rules , errors : $errors ) ) ;
    }

    /**
     * Checks what is told of a new guide. It may already say something : that is its first draft.
     *
     * @param array<array-key, mixed> $body What the request tells.
     *
     * @return array<string, mixed> The fields taken, its name among them.
     *
     * @throws InvalidFieldsException When a field is missing or refused.
     */
    public function creation( array $body ) :array
    {
        $rules =
        [
            ...$this->settings() ,
            ...$this->contents() ,
            HelpGuide::ABOUT => $this->text( self::MAX_NAME , required : true ) ,
            Schema::NAME     =>
            [
                ...$this->text( self::MAX_NAME , required : true ) ,
                'regex:' . self::NAME_PATTERN ,
                'not_in:' . implode( Char::COMMA , self::RESERVED_NAMES ) ,
            ] ,
        ] ;

        $errors = [ ...self::settingsErrors( $body ) , ...self::keywordsErrors( $body ) ] ;

        return self::tidied( $this->check( $body , $rules , errors : $errors ) ) ;
    }

    /**
     * Checks what is told of a draft. It may still lack what a guide needs to be published.
     *
     * @param array<array-key, mixed> $body What the request tells.
     *
     * @return array<string, mixed> The fields taken ; `modified` is the date of the draft that was shown, absent when there was none.
     *
     * @throws InvalidFieldsException When a field is refused.
     */
    public function draft( array $body ) :array
    {
        $rules = [ ...$this->contents() , Schema::MODIFIED => [ 'nullable' , 'string' ] ] ;

        return self::tidied( $this->check( $body , $rules , errors : self::keywordsErrors( $body ) ) ) ;
    }

    /**
     * Checks what is told to sort the guides of a subject.
     *
     * @param array<array-key, mixed> $body What the request tells.
     *
     * @return array<string, mixed> The fields taken : `about`, the subject, and `guides`, the names of all its guides in order.
     *
     * @throws InvalidFieldsException When a field is missing or refused, or when a guide is named twice.
     */
    public function ordering( array $body ) :array
    {
        $guides = $body[ self::GUIDES ] ?? null ;
        $errors = self::listErrors( self::GUIDES , $guides ) ;

        if( $errors === [] && is_array( $guides ) && count( array_unique( $guides , SORT_REGULAR ) ) < count( $guides ) )
        {
            $errors[ self::GUIDES ] = self::GUIDES . ' must name each guide once' ;
        }

        return $this->check
        (
            $body ,
            [
                HelpGuide::ABOUT     => $this->text( self::MAX_NAME , required : true ) ,
                self::GUIDES         => [ 'required' , 'array' , 'max:' . self::MAX_GUIDES ] ,
                self::GUIDES . '.*'  => $this->text( self::MAX_NAME , required : true ) ,
            ] ,
            errors : $errors
        ) ;
    }

    /**
     * Checks what is told to publish a guide.
     *
     * @param array<array-key, mixed> $body What the request tells.
     *
     * @return array<string, mixed> The fields taken : `modified`, the date of the draft that was shown, absent when there was none.
     *
     * @throws InvalidFieldsException When a field is refused.
     */
    public function publication( array $body ) :array
    {
        return $this->check( $body , [ Schema::MODIFIED => [ 'nullable' , 'string' ] ] ) ;
    }

    /**
     * Checks what is told of a search that no guide answers.
     *
     * @param array<array-key, mixed> $body What the request tells.
     *
     * @return array<string, mixed> The fields taken : `search`, what somebody typed.
     *
     * @throws InvalidFieldsException When it is missing or too long.
     */
    public function search( array $body ) :array
    {
        return $this->check( $body , [ HelpUnansweredSearch::SEARCH => $this->text( SearchQuestion::MAX_LENGTH , required : true ) ] ) ;
    }

    /**
     * Refuses the readers that are not told whole : one list alone, or something else than a list.
     *
     * Two people who each send one list could empty both, and open a guide nobody wanted to open. The profiles may be left out : the
     * register refuses it when the guide has some ({@see \oihana\api\audience\AudienceRegister::chosen()}).
     *
     * @param array<array-key, mixed> $body What the request tells.
     *
     * @return array<string, string> The errors, by field.
     */
    private static function audienceErrors( array $body ) :array
    {
        $errors = [] ;
        $told   = array_values( array_filter( HelpRegister::AUDIENCE_FIELDS , static fn( string $field ) :bool => array_key_exists( $field , $body ) ) ) ;

        if( $told === [] )
        {
            return [] ;
        }

        foreach( HelpRegister::AUDIENCE_FIELDS as $field )
        {
            if( !in_array( $field , $told , true ) )
            {
                $errors += $field === HelpGuide::PROFILES ? [] : [ $field => sprintf( '%s must be sent with %s' , $field , $told[ 0 ] ) ] ;
            }
            else if( !is_array( $body[ $field ] ) || !array_is_list( $body[ $field ] ) )
            {
                $errors[ $field ] = $field . ' must be a list' ;
            }
        }

        return $errors ;
    }

    /**
     * Returns the rules of what a guide says.
     *
     * @return array<string, list<string>>
     */
    private function contents() :array
    {
        return
        [
            ...$this->byLanguage( Schema::ALTERNATE_NAME , $this->text( $this->maxTitle       ) ) ,
            ...$this->byLanguage( Schema::DESCRIPTION    , $this->text( $this->maxDescription ) ) ,
            ...$this->byLanguage( Schema::KEYWORDS       , [ 'nullable' , 'array' , 'max:' . self::MAX_KEYWORDS ] ) ,
            ...$this->byLanguage( Schema::TEXT           , [ 'nullable' , MarkdownRule::NAME ] ) ,
            Schema::KEYWORDS . '.*.*' => $this->text( self::MAX_KEYWORD , required : true ) ,
        ] ;
    }

    /**
     * Refuses other words that are not a list, language by language.
     *
     * @param array<array-key, mixed> $body What the request tells.
     *
     * @return array<string, string> The errors, by field.
     */
    private static function keywordsErrors( array $body ) :array
    {
        $errors   = [] ;
        $keywords = $body[ Schema::KEYWORDS ] ?? null ;

        foreach( is_array( $keywords ) ? $keywords : [] as $language => $words )
        {
            $errors += self::listErrors( Schema::KEYWORDS . Char::DOT . $language , $words ) ;
        }

        return $errors ;
    }

    /**
     * Refuses a table where a list is expected.
     *
     * @param string $field The name of the field.
     * @param mixed  $value Its value. What is not a table is left to the rules.
     *
     * @return array<string, string> The error, by field ; empty when the value suits.
     */
    private static function listErrors( string $field , mixed $value ) :array
    {
        return is_array( $value ) && !array_is_list( $value ) ? [ $field => $field . ' must be a list' ] : [] ;
    }

    /**
     * Returns the rules of what belongs to a guide, whatever it says.
     *
     * @return array<string, list<string>>
     */
    private function settings() :array
    {
        return
        [
            HelpGuide::ABOUT           => $this->text( self::MAX_NAME ) ,
            HelpGuide::COLOR           => [ 'nullable' ] , // colorErrors() checks it
            HelpGuide::PLACES          => [ 'nullable' , 'array' , 'max:' . self::MAX_PLACES ] ,
            HelpGuide::PLACES . '.*'   => [ ...$this->text( self::MAX_NAME , required : true ) , 'regex:' . self::PLACE_PATTERN ] ,
            HelpGuide::PROFILES        => [ 'nullable' , 'array' , 'max:' . self::MAX_PROFILES ] , // audienceErrors() checks the rest
            HelpGuide::PROFILES . '.*' => $this->text( self::MAX_NAME , required : true ) ,
            HelpGuide::ROLES           => [ 'nullable' , 'array' , 'max:' . self::MAX_ROLES ] , // audienceErrors() checks the rest
            HelpGuide::ROLES . '.*'    => $this->text( self::MAX_NAME , required : true ) ,
            HelpGuide::USERS           => [ 'nullable' , 'array' , 'max:' . self::MAX_USERS ] , // audienceErrors() checks the rest
            HelpGuide::USERS . '.*'    => $this->text( self::MAX_NAME , required : true ) ,
            Schema::POSITION           => [ 'nullable' ] , // settingsErrors() checks it
        ] ;
    }

    /**
     * Refuses what the rules cannot tell of a guide : its color, its pages, its readers and its place in its subject.
     *
     * @param array<array-key, mixed> $body What the request tells.
     *
     * @return array<string, string> The errors, by field.
     */
    private static function settingsErrors( array $body ) :array
    {
        $position = $body[ Schema::POSITION ] ?? null ;
        $errors   =
        [
            ...self::audienceErrors( $body ) ,
            ...self::colorErrors( $body ) ,
            ...self::listErrors( HelpGuide::PLACES , $body[ HelpGuide::PLACES ] ?? null ) ,
        ] ;

        if( array_key_exists( Schema::POSITION , $body ) && ( !is_int( $position ) || $position < 1 ) )
        {
            $errors[ Schema::POSITION ] = Schema::POSITION . ' must be a whole number above 0' ;
        }

        return $errors ;
    }

    /**
     * Keeps each page, each reader and each word once.
     *
     * @param array<string, mixed> $fields The fields taken.
     *
     * @return array<string, mixed>
     */
    private static function tidied( array $fields ) :array
    {
        $once = static fn( array $words ) :array => array_values( array_unique( array_map( trim( ... ) , $words ) ) ) ;

        foreach( [ HelpGuide::PLACES , ...HelpRegister::AUDIENCE_FIELDS ] as $field )
        {
            if( isset( $fields[ $field ] ) )
            {
                $fields[ $field ] = $once( $fields[ $field ] ) ;
            }
        }

        if( isset( $fields[ Schema::KEYWORDS ] ) )
        {
            $fields[ Schema::KEYWORDS ] = array_map
            (
                static fn( ?array $words ) :?array => $words === null ? null : $once( $words ) ,
                $fields[ Schema::KEYWORDS ]
            ) ;
        }

        return $fields ;
    }
}
