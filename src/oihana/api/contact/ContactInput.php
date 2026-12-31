<?php

namespace oihana\api\contact ;

use oihana\api\enums\ContactContext ;
use oihana\api\enums\ContactField ;
use oihana\api\enums\ContactKind ;
use oihana\api\exceptions\InvalidFieldsException ;
use oihana\api\input\BodyInput ;
use oihana\enums\Char ;

use function oihana\api\helpers\urls\isSafeRedirectPath ;

/**
 * Checks what a request tells of a message to the administrators.
 *
 * A field it does not know is refused : nobody chooses who receives the message, nor signs it with another name.
 *
 * ```php
 * $input = new ContactInput( [ 'fr' , 'en' ] ) ;
 *
 * $input->message( [ 'kind' => 'question' , 'message' => 'How do I redo an invoice ?' ] ) ; // a ContactMessage
 * $input->message( [ 'kind' => 'question' , 'to'      => 'paul@example.com'           ] ) ; // throws : message, to
 * ```
 *
 * The fields of a form are texts, as those of a JSON body : both are checked the same way.
 *
 * @package oihana\api\contact
 * @author  Marc Alcaraz
 */
class ContactInput extends BodyInput
{
    /**
     * Creates the checks.
     *
     * @param list<string> $languages  The languages of the application.
     * @param int          $maxMessage The most characters a message holds.
     * @param int          $maxContext The most characters each thing the application tells holds.
     */
    public function __construct
    (
        array                $languages ,
        private readonly int $maxMessage = self::MAX_MESSAGE ,
        private readonly int $maxContext = self::MAX_CONTEXT
    )
    {
        parent::__construct( $languages ) ;
    }

    /**
     * The most characters each thing the application tells holds, when nothing says otherwise.
     */
    public const int MAX_CONTEXT = 300 ;

    /**
     * The most characters a message holds, when nothing says otherwise.
     */
    public const int MAX_MESSAGE = 5000 ;

    /**
     * What does not hold on one line : a line break, a tab, any control character.
     */
    private const string CONTROL_PATTERN = '/[\x00-\x1F\x7F]|\x{2028}|\x{2029}/u' ;

    /**
     * Checks a message.
     *
     * @param array<array-key, mixed> $body What the request tells.
     *
     * @return ContactMessage The message. What the application tells and that says nothing is left out.
     *
     * @throws InvalidFieldsException When a field is missing or refused.
     */
    public function message( array $body ) :ContactMessage
    {
        $text = $body[ ContactField::MESSAGE ] ?? null ;

        if( is_string( $text ) )
        {
            // A form writes a line break with two characters, which would count twice.
            $body[ ContactField::MESSAGE ] = trim( str_replace( [ "\r\n" , "\r" ] , "\n" , $text ) ) ;
        }

        $names  = implode( Char::COMMA , ContactContext::getAll() ) ;
        $fields = $this->check
        (
            $body ,
            [
                ContactField::KIND           => $this->oneOf( ContactKind::getAll() , required : true ) ,
                ContactField::MESSAGE        => $this->text( $this->maxMessage , required : true ) ,
                ContactField::LANG           => $this->oneOf( $this->languages ) ,
                ContactField::CONTEXT        => [ 'nullable' , 'array' , 'array_can_only_have_keys:' . $names ] ,
                ContactField::CONTEXT . '.*' => $this->text( $this->maxContext ) ,
            ] ,
            errors : self::textErrors( $body )
        ) ;

        return new ContactMessage
        (
            kind    : $fields[ ContactField::KIND    ] ,
            message : $fields[ ContactField::MESSAGE ] ,
            context : self::told( $fields[ ContactField::CONTEXT ] ?? null ) ,
            lang    : ( $fields[ ContactField::LANG ] ?? null ) ?: null
        ) ;
    }

    /**
     * Refuses what the rules cannot tell : a text that is not UTF-8, which a form lets through, something told on several lines,
     * and a page that is not a path of the application.
     *
     * @param array<array-key, mixed> $body What the request tells.
     *
     * @return array<string, string> The errors, by field.
     */
    private static function textErrors( array $body ) :array
    {
        $errors  = [] ;
        $context = $body[ ContactField::CONTEXT ] ?? null ;
        $message = $body[ ContactField::MESSAGE ] ?? null ;

        if( is_string( $message ) && !mb_check_encoding( $message , 'UTF-8' ) )
        {
            $errors[ ContactField::MESSAGE ] = ContactField::MESSAGE . ' must be a text in UTF-8' ;
        }

        foreach( self::told( $context ) as $name => $value )
        {
            $field = ContactField::CONTEXT . Char::DOT . $name ;

            if( preg_match( self::CONTROL_PATTERN , $value ) !== 0 ) // false when it is not UTF-8
            {
                $errors[ $field ] = $field . ' must be a text on one line' ;
            }
            else if( $name === ContactContext::PAGE && !isSafeRedirectPath( $value ) )
            {
                $errors[ $field ] = $field . ' must be a path of the application' ;
            }
        }

        return $errors ;
    }

    /**
     * Keeps what the application tells and that says something, without the spaces around it.
     *
     * @param mixed $context What the request tells. What is not a table tells nothing.
     *
     * @return array<string, string>
     */
    private static function told( mixed $context ) :array
    {
        $texts = array_filter( is_array( $context ) ? $context : [] , is_string( ... ) ) ;

        return array_filter( array_map( trim( ... ) , $texts ) , static fn( string $text ) :bool => $text !== Char::EMPTY ) ;
    }
}
