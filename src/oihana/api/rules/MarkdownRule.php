<?php

namespace oihana\api\rules ;

use Somnambulist\Components\Validation\Rule ;

use oihana\api\enums\MarkdownThreat ;

use function oihana\api\helpers\markdown\getMarkdownThreats ;

/**
 * Validates a text in Markdown that other people will read : one text, or one by language.
 *
 * It refuses HTML, the images and the links to an address that is not taken ({@see getMarkdownThreats()}), and a text that is too
 * long. The message tells which.
 *
 * With `medias`, the images of the media library are taken, written `![description](/medias/100042)` : the rule does not tell whether
 * the media exists.
 *
 * It does not tell which languages are taken, nor that a text is missing : a language may be `null`, and an empty text passes.
 *
 * ```php
 * $validator->addRule( MarkdownRule::NAME , new MarkdownRule() ) ;
 *
 * $validator->validate( [ 'text' => [ 'en' => '## Kept' ]     ] , [ 'text' => MarkdownRule::NAME ] )->passes() ; // true
 * $validator->validate( [ 'text' => [ 'en' => '<b>Kept</b>' ] ] , [ 'text' => MarkdownRule::NAME ] )->passes() ; // false
 * ```
 *
 * @package oihana\api\rules
 * @author  Marc Alcaraz
 */
class MarkdownRule extends Rule
{
    /**
     * Creates the rule.
     *
     * @param int  $maxLength The most characters a text holds, in each language.
     * @param bool $medias    Whether the images of the media library are taken.
     */
    public function __construct( int $maxLength = self::MAX_LENGTH , private readonly bool $medias = false )
    {
        $this->params[ self::PARAM_MAX_LENGTH ] = $maxLength ;
    }

    /**
     * The most characters a text holds, when nothing says otherwise.
     */
    public const int MAX_LENGTH = 100_000 ;

    /**
     * The rule name.
     */
    public const string NAME = 'markdown' ;

    /**
     * The name of the parameter that tells the most characters a text holds, in the messages.
     */
    public const string PARAM_MAX_LENGTH = 'maxLength' ;

    /**
     * What is told of an image that is not one of the media library, where those are taken.
     */
    private const string MESSAGE_MEDIA = ':attribute holds an image that is not written ![description](/medias/123)' ;

    /**
     * What is told when the value is neither a text nor a text by language.
     */
    private const string MESSAGE_TYPE = ':attribute must be a text, or a text by language' ;

    /**
     * What is told when a text is too long.
     */
    private const string MESSAGE_TOO_LONG = ':attribute must not exceed :maxLength characters' ;

    /**
     * What is told of each {@see MarkdownThreat}.
     */
    private const array MESSAGES =
    [
        MarkdownThreat::HTML  => ':attribute must not hold HTML' ,
        MarkdownThreat::IMAGE => ':attribute must not hold an image' ,
        MarkdownThreat::LINK  => ':attribute holds a link that does not start with https://, mailto:, tel:, / or #' ,
    ] ;

    /**
     * The message of the last value checked.
     *
     * @var string
     */
    protected string $message = self::MESSAGE_TYPE ;

    /**
     * Validates a text, or each text of a map by language.
     *
     * @param mixed $value The value to validate.
     *
     * @return bool True when every text is taken.
     */
    public function check( mixed $value ) :bool
    {
        foreach( is_array( $value ) || is_object( $value ) ? (array) $value : [ $value ] as $text )
        {
            $refusal = $text === null ? null : $this->refusalOf( $text ) ;

            if( $refusal !== null )
            {
                $this->message = $refusal ;
                return false ;
            }
        }

        return true ;
    }

    /**
     * Tells why a text is refused.
     *
     * @param mixed $text The text.
     *
     * @return string|null The message, or null when the text is taken.
     */
    private function refusalOf( mixed $text ) :?string
    {
        if( !is_string( $text ) )
        {
            return self::MESSAGE_TYPE ;
        }

        // The length first : a text far too long is not read.
        if( mb_strlen( $text ) > $this->params[ self::PARAM_MAX_LENGTH ] )
        {
            return self::MESSAGE_TOO_LONG ;
        }

        $threat = getMarkdownThreats( $text , $this->medias )[ 0 ] ?? null ;

        return match( true )
        {
            $threat === null                                   => null ,
            $threat === MarkdownThreat::IMAGE && $this->medias => self::MESSAGE_MEDIA ,
            default                                            => self::MESSAGES[ $threat ] ,
        } ;
    }
}
