<?php

namespace oihana\api\medias\exceptions ;

use RuntimeException ;

/**
 * The codes that open the personal share links can be neither kept nor counted : the cache does not answer. No code is
 * sent nor checked without it — a code whose wrong tries are not counted could be guessed.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\exceptions
 */
class MediaShareCodesUnavailableException extends RuntimeException
{
}
