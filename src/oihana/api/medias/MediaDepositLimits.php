<?php

namespace oihana\api\medias ;

use InvalidArgumentException ;

/**
 * The most a share link takes, when it lets a visitor send files into a folder
 * ({@see \oihana\api\medias\enums\MediaShareRole::DEPOSIT}).
 *
 * They bound every link of the library : who makes one may ask for less, never for more. A catalogue that takes smaller
 * files keeps its own limit.
 *
 * ```php
 * new MediaDepositLimits() ;                                 // 20 MiB a file, 200 files and 2 GiB a link
 * new MediaDepositLimits( maxFiles : 50 )->maxFiles ;        // 50
 * ```
 *
 * {@see MediaShareLinks} takes them only where a {@see MediaScanner} examines the files sent : without them, no link takes
 * any.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final readonly class MediaDepositLimits
{
    /**
     * Creates the limits.
     *
     * @param int $maxBytes      The largest file, in bytes.
     * @param int $maxFiles      The most files a link takes.
     * @param int $maxTotalBytes The most bytes a link takes, all its files together.
     *
     * @throws InvalidArgumentException If one is not positive, or a link has no room for the largest file.
     */
    public function __construct
    (
        public int $maxBytes      = self::MAX_BYTES ,
        public int $maxFiles      = self::MAX_FILES ,
        public int $maxTotalBytes = self::MAX_TOTAL_BYTES
    )
    {
        if ( $maxBytes < 1 || $maxFiles < 1 )
        {
            throw new InvalidArgumentException( sprintf( 'A link takes at least one file of one byte, %d files of %d bytes given.' , $maxFiles , $maxBytes ) ) ;
        }

        if ( $maxTotalBytes < $maxBytes )
        {
            throw new InvalidArgumentException( sprintf( 'A link must have room for its largest file : %d bytes in all, %d for one file.' , $maxTotalBytes , $maxBytes ) ) ;
        }
    }

    /**
     * The largest file, by default : 20 MiB.
     */
    public const int MAX_BYTES = 20 * 1024 ** 2 ;

    /**
     * The most files a link takes, by default.
     */
    public const int MAX_FILES = 200 ;

    /**
     * The most bytes a link takes, by default : 2 GiB.
     */
    public const int MAX_TOTAL_BYTES = 2 * 1024 ** 3 ;
}
