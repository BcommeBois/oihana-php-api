<?php

namespace oihana\api\medias\controllers\traits ;

use stdClass ;

use Casbin\Exceptions\CasbinException ;

use oihana\api\medias\enums\MediaCapability ;
use oihana\api\medias\enums\MediaNature ;
use oihana\api\medias\enums\MediaProp ;
use oihana\auth\enums\CapabilityAction ;

use org\schema\constants\Schema ;

use Psr\Http\Message\ServerRequestInterface as Request ;

use function oihana\api\medias\helpers\mediaHasPixels ;
use function oihana\api\medias\helpers\mediaThumbnail ;

/**
 * How the controllers of the media library present the records a caller reads : the position of a photo out of them
 * without the capability to read it ({@see hideLocation()}), the copies of an image in them ({@see thumbnails()}).
 *
 * The class that uses it uses {@see CatalogueRuleTrait} too : the register of the catalogues, and `granted()`.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\controllers\traits
 */
trait MediaPresentationTrait
{
    /**
     * Takes the position of a photo, `contentLocation`, out of the records a caller reads — unless the caller holds
     * `FIELDS:` {@see MediaCapability::LOCATION_READ}. The capability is checked only when a record holds a position.
     *
     * @param Request|null $request The request.
     * @param mixed        $result  A record, a list of records, or anything else, left as it is.
     *
     * @return void
     *
     * @throws CasbinException When the capability cannot be checked.
     */
    protected function hideLocation( ?Request $request , mixed $result ) :void
    {
        $located = array_filter
        (
            is_array( $result ) ? $result : [ $result ] ,
            static fn( mixed $media ) :bool => $media instanceof stdClass && property_exists( $media , Schema::CONTENT_LOCATION )
        ) ;

        if ( $located === [] || $this->granted( $request , MediaCapability::LOCATION_READ , CapabilityAction::FIELDS ) )
        {
            return ;
        }

        foreach ( $located as $media )
        {
            unset( $media->{ Schema::CONTENT_LOCATION } ) ;
        }
    }

    /**
     * Prepares the records a caller reads : the position out of them ({@see hideLocation()}), the copies in
     * ({@see thumbnails()}).
     *
     * @param Request|null $request The request.
     * @param mixed        $result  A record, a list of records, or anything else, left as it is.
     *
     * @return void
     *
     * @throws CasbinException When the capability cannot be checked.
     */
    protected function present( ?Request $request , mixed $result ) :void
    {
        $this->hideLocation( $request , $result ) ;
        $this->thumbnails( $result ) ;
    }

    /**
     * Adds to the records their copies, `thumbnail` ({@see mediaThumbnail()}) : for a hosted image of a catalogue that
     * makes copies, read with its address and its dimensions. Nothing is read on the disk.
     *
     * @param mixed $result A record, a list of records, or anything else, left as it is.
     *
     * @return void
     */
    protected function thumbnails( mixed $result ) :void
    {
        foreach ( is_array( $result ) ? $result : [ $result ] as $media )
        {
            if ( !$media instanceof stdClass || ( $media->{ MediaProp::NATURE } ?? null ) !== MediaNature::HOSTED )
            {
                continue ;
            }

            $catalogue  = $media->{ MediaProp::CATALOGUE       } ?? null ;
            $mimeType   = $media->{ Schema::ENCODING_FORMAT    } ?? null ;
            $contentUrl = $media->{ Schema::CONTENT_URL        } ?? null ;
            $width      = $media->{ Schema::WIDTH              } ?? null ;
            $height     = $media->{ Schema::HEIGHT             } ?? null ;
            $rules      = is_string( $catalogue ) ? $this->catalogues->get( $catalogue ) : null ;

            if
            (
                $rules === null || !$rules->hasCopies()
                || !is_string( $mimeType ) || !mediaHasPixels( $mimeType )
                || !is_string( $contentUrl )
                || !is_int( $width ) || !is_int( $height ) || $width <= 0 || $height <= 0
            )
            {
                continue ;
            }

            $media->{ Schema::THUMBNAIL } = mediaThumbnail( $rules , $contentUrl , $width , $height ) ;
        }
    }
}
