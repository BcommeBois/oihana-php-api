<?php

namespace oihana\api\commands\tests\traits ;

use Random\RandomException ;

use xyz\oihana\schema\constants\Oihana as Prop ;

use function oihana\core\accessors\getKeyValue ;

/**
 * Reads the answers a live test command receives : the HTTP envelopes and the
 * database rows.
 *
 * A live command never trusts the shape it is handed. The HTTP envelopes come back
 * as associative arrays, the database rows as objects, a refusal as an error
 * envelope where a list was expected — and a reader that misses one of these
 * shapes answers `null` on everything it carries, silently : the step then fails
 * saying nothing, or passes for the wrong reason.
 *
 * These readers used to be copied from one command to the next, and the copies had
 * started to drift apart. They are stated once here.
 *
 * @package oihana\api\commands\tests\traits
 * @author  Marc Alcaraz
 */
trait ApiTestReadersTrait
{
    /**
     * One field of a row, whatever shape it came back in.
     *
     * 🚨 **Both shapes, and that is the whole reason this method exists.** The
     * database hands its rows back as objects while the HTTP envelopes come back as
     * associative arrays ; an accessor reading only one of the two answers `null` on
     * everything the other one carries. Four runs were once spent on that silence :
     * forty articles were found, and not one of their fields could be read.
     *
     * The field is a single name, never a dotted path.
     *
     * @param mixed  $row   An array, an object, or anything else — which carries no field.
     * @param string $field The name of the field.
     *
     * @return mixed The value, or `null` when the row carries none.
     */
    protected function fieldOf( mixed $row , string $field ) :mixed
    {
        return is_array( $row ) || is_object( $row ) ? getKeyValue( $row , $field ) : null ;
    }

    /**
     * The lines of a document, as an answer carries them.
     *
     * 🔑 **A write answers the whole document**, a read of the lines answers the bare
     * list : both are read here, so the unwrapping is stated once.
     *
     * 🚨 **The fallback is a list, never anything else.** An error envelope —
     * `{ status , code , message , details }` — is an associative array carrying no
     * `documentLines`, and taking its values for lines turned a refusal into « four
     * lines » : the guard that prints the body never fired, and a failing step said
     * nothing at all.
     *
     * @param mixed $answer A document carrying its lines, or the bare list of the lines.
     *
     * @return array<int,mixed> The lines, or an empty list.
     */
    protected function linesOf( mixed $answer ) :array
    {
        $lines = $this->fieldOf( $answer , Prop::DOCUMENT_LINES ) ;

        if ( $lines === null )
        {
            $lines = is_array( $answer ) && array_is_list( $answer ) ? $answer : [] ;
        }

        return is_array( $lines ) ? array_values( $lines ) : [] ;
    }

    /**
     * A number, when the value is one.
     *
     * @param mixed $value
     *
     * @return float|null The number, or `null` when the value is not numeric.
     */
    protected function numberOf( mixed $value ) :?float
    {
        return is_numeric( $value ) ? (float) $value : null ;
    }

    /**
     * A numeric `_key`, well above the real ones so nothing collides.
     *
     * The dedicated routes constrain their segments to digits, so a fixture must wear
     * one too.
     *
     * @return string
     *
     * @throws RandomException
     */
    protected function numericKey() :string
    {
        return (string) random_int( 900000000000 , 999999999999 ) ;
    }

    /**
     * A text, when the value is one — the empty string otherwise, so a comparison
     * never has to guard.
     *
     * @param mixed $value
     *
     * @return string The text, an integer written as text, or `''`.
     */
    protected function textOf( mixed $value ) :string
    {
        return is_string( $value ) || is_int( $value ) ? (string) $value : '' ;
    }
}
