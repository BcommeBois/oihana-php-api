<?php

namespace tests\oihana\api\medias ;

/**
 * How a model in memory gives a document : as an object of its class, the way `AQL::SCHEMA` makes a model read it. The
 * base answers arrays : what a document holds stays an array.
 *
 * @package tests\oihana\api\medias
 * @author  Marc Alcaraz
 */
trait ReadsDocuments
{
    /**
     * Gives a document as the model reads it.
     *
     * @param array<array-key, mixed> $document The document, or some of its fields.
     */
    private function document( array $document ) :object
    {
        $schema = $this->schema ;

        return $schema === null ? (object) $document : new $schema( array_map( self::stored( ... ) , $document ) ) ;
    }

    /**
     * Gives a value as the base answers it : an object is an array.
     */
    private static function stored( mixed $value ) :mixed
    {
        return is_array( $value ) || is_object( $value ) ? array_map( self::stored( ... ) , (array) $value ) : $value ;
    }
}
