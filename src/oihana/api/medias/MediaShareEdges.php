<?php

namespace oihana\api\medias ;

use oihana\arango\models\Edges ;
use oihana\arango\models\traits\edges\callbacks\OnDeleteVertex ;

/**
 * The edges of the shares of the media library, from a folder or a media to a user or a role.
 *
 * An end that goes takes its shares with it : connect {@see self::ON_DELETE_VERTEX} to the `afterDelete` signal of the
 * models of the folders, the media, the users and the roles. The other end is never touched.
 *
 * ```php
 * $folders->afterDelete?->connect( [ $shares , MediaShareEdges::ON_DELETE_VERTEX ] ) ;
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
class MediaShareEdges extends Edges
{
    use OnDeleteVertex ;
}
