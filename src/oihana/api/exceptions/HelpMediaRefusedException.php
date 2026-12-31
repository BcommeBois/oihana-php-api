<?php

namespace oihana\api\exceptions ;

use Exception ;

use oihana\medias\enums\MediaLinkField ;
use oihana\medias\exceptions\MediaRejectedException ;

use xyz\oihana\schema\help\HelpGuide ;

/**
 * A media the content of a help guide names, and cannot : it does not exist, the guides do not take it, or they would hold too many.
 * A route answers `422`, with the reason, the property and the key of the media.
 *
 * ```php
 * try
 * {
 *     $register->write( 'from-basket-to-quote' , $fields , $modified , $userKey ) ;
 * }
 * catch( HelpMediaRefusedException $exception )
 * {
 *     $exception->reason ;   // 'unknownMedia'
 *     $exception->property ; // 'medias', or 'icons' for an icon among the words
 *     $exception->media ;    // '100042'
 * }
 * ```
 *
 * @package oihana\api\exceptions
 * @author  Marc Alcaraz
 */
class HelpMediaRefusedException extends Exception
{
    /**
     * Creates the refusal.
     *
     * @param MediaRejectedException $rejection What the media library says.
     * @param string                 $property  The property of the guide that refuses the media.
     */
    public function __construct( MediaRejectedException $rejection , public readonly string $property = HelpGuide::MEDIAS )
    {
        parent::__construct( $rejection->getMessage() , previous : $rejection ) ;

        $media = $rejection->details[ MediaLinkField::MEDIA ] ?? null ;

        $this->media  = is_string( $media ) ? $media : null ;
        $this->reason = $rejection->reason ;
    }

    /**
     * The key of the media ; null when none is at fault : there are too many.
     */
    public readonly ?string $media ;

    /**
     * Why : one of {@see \oihana\medias\enums\MediaRejection}.
     */
    public readonly string $reason ;
}
