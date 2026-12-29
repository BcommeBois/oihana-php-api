<?php

namespace oihana\api\auth\traits ;

use Throwable ;

use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;
use oihana\arango\models\Documents ;

use org\schema\constants\Schema ;

/**
 * What the security alerts about an account share : they read the account, and name it in an email.
 *
 * The class that uses it has `$accountUrl`, the address of the page of an account, and `$logger`.
 *
 * @package oihana\api\auth\traits
 * @author  Marc Alcaraz
 */
trait AccountAlertTrait
{
    /**
     * The format of a date in an email.
     */
    public const string DATE_FORMAT = 'd/m/Y H:i' ;

    /**
     * What stands for the key of the account in the address of its page.
     */
    public const string USER_ID_PLACEHOLDER = '{userId}' ;

    /**
     * The address of the page of an account in the application.
     *
     * @param string $userKey The key of the account.
     *
     * @return string The address.
     */
    protected function accountPage( string $userKey ) :string
    {
        return str_replace( self::USER_ID_PLACEHOLDER , rawurlencode( $userKey ) , $this->accountUrl ) ;
    }

    /**
     * Puts a text on one line : a name typed by someone must not add lines to the email.
     *
     * @param mixed $value The text ; anything else gives an empty one.
     *
     * @return string The text on one line, trimmed.
     */
    protected function line( mixed $value ) :string
    {
        return is_string( $value ) ? trim( (string) preg_replace( '/[\p{C}\p{Z}]+/u' , ' ' , $value ) ) : '' ;
    }

    /**
     * The first name and the name of an account.
     *
     * @param object|null $account The account, if it was read.
     *
     * @return string The full name, empty when nothing is known.
     */
    protected function name( ?object $account ) :string
    {
        return trim( $this->text( $account , Schema::GIVEN_NAME ) . ' ' . $this->text( $account , Schema::FAMILY_NAME ) ) ;
    }

    /**
     * Reads a few fields of a document ; a failure is logged, and reads as nothing.
     *
     * @param Documents    $model  The model.
     * @param string       $key    The field the document is looked for by.
     * @param string       $value  Its value.
     * @param list<string> $fields The fields to read.
     *
     * @return object|null The document, or `null`.
     */
    protected function read( Documents $model , string $key , string $value , array $fields ) :?object
    {
        try
        {
            $document = $model->get
            ([
                Arango::KEY          => $key ,
                Arango::QUERY_FIELDS => array_fill_keys( $fields , Filter::DEFAULT ) ,
                Arango::VALUE        => $value ,
            ]) ;
        }
        catch( Throwable $exception )
        {
            $this->logger?->error( 'A security alert cannot read a document : ' . $exception->getMessage() ) ;
            return null ;
        }

        return is_object( $document ) ? $document : null ;
    }

    /**
     * A text field of a document, on one line.
     *
     * @param object|null $document The document.
     * @param string      $field    The name of the field.
     *
     * @return string The text, empty when there is none.
     */
    protected function text( ?object $document , string $field ) :string
    {
        return $this->line( $document->{ $field } ?? null ) ;
    }
}
