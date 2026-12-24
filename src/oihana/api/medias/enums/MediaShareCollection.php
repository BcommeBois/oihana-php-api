<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * The collections the state of a share link is read in, by the keys of the list given to
 * {@see \oihana\api\medias\helpers\mediaShareLinkStateExpression()}.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaShareCollection
{
    use ConstantsTrait ;

    /**
     * The folders.
     */
    public const string FOLDER = MediaShareObject::FOLDER ;

    /**
     * The media.
     */
    public const string MEDIA = MediaShareObject::MEDIA ;

    /**
     * The edges of the shares, from an object to a recipient.
     */
    public const string SHARE = 'share' ;

    /**
     * The users.
     */
    public const string USER = MediaShareRecipient::USER ;
}
