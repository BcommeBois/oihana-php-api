<?php

namespace oihana\api\medias\exceptions ;

use RuntimeException ;

/**
 * A site says that it has no such media, or that it does not let another site play it. A site that does not answer says
 * nothing of the kind : this exception is not thrown then.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\exceptions
 */
class MediaEmbedNotFoundException extends RuntimeException
{
}
