<?php

namespace oihana\api\medias ;

use InvalidArgumentException ;

use oihana\api\medias\enums\MediaScanVerdict ;
use oihana\enums\Char ;

/**
 * What an examiner says of a file : its verdict, and the name of what it found or of what kept it from examining the file.
 *
 * ```php
 * $scan = $scanner->scan( '/tmp/upload-7f3a' ) ;
 *
 * $scan->isClean() ; // false
 * $scan->verdict   ; // 'infected'
 * $scan->threat    ; // 'Win.Test.Sample-1'
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final readonly class MediaScan
{
    /**
     * Creates the result of an examination.
     *
     * @param string      $verdict One of {@see MediaScanVerdict}.
     * @param string|null $threat  The name the examiner gives to what it found, or to what stopped it ; null for a clean file.
     *
     * @throws InvalidArgumentException If the verdict is not known, a clean file has a name of threat, or another has none.
     */
    public function __construct
    (
        public string  $verdict ,
        public ?string $threat = null
    )
    {
        if ( !MediaScanVerdict::includes( $verdict , true ) )
        {
            throw new InvalidArgumentException( sprintf( 'The verdict "%s" is not one of %s.' , $verdict , implode( ', ' , MediaScanVerdict::getAll() ) ) ) ;
        }

        if ( ( $verdict === MediaScanVerdict::CLEAN ) !== ( ( $threat ?? Char::EMPTY ) === Char::EMPTY ) )
        {
            throw new InvalidArgumentException( 'A clean file has no threat, and any other names what was found.' ) ;
        }
    }

    /**
     * Whether the whole file was examined and nothing was found : the only one that lets it in.
     *
     * @return bool
     */
    public function isClean() :bool
    {
        return $this->verdict === MediaScanVerdict::CLEAN ;
    }
}
