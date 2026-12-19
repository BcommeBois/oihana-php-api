<?php

namespace oihana\api\medias\helpers ;

use function oihana\files\formatFileSize ;

/**
 * Returns what a listing of the console shows of a trash : the count of its media, and the bytes of their files when it
 * holds one.
 *
 * ```php
 * echo mediaTrashLabel( 0 , 0 ) ;       // 0
 * echo mediaTrashLabel( 3 , 9437184 ) ; // 3 (9 MB)
 * ```
 *
 * @param int $count The count of the media in the trash.
 * @param int $bytes The bytes of their files.
 *
 * @return string
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaTrashLabel( int $count , int $bytes ) :string
{
    return $count > 0 ? sprintf( '%d (%s)' , $count , formatFileSize( $bytes ) ) : (string) $count ;
}
