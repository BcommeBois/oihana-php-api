<?php

namespace oihana\api\medias\exceptions ;

use RuntimeException ;

/**
 * The examiner of the files says nothing of a file : it does not answer, it breaks off, or it fails. It is not a verdict : the
 * file waits, and is examined again later.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\exceptions
 */
class MediaScannerUnavailableException extends RuntimeException
{
}
