<?php

namespace oihana\api\medias\controllers\traits ;


use Casbin\Exceptions\CasbinException ;

use oihana\api\medias\enums\MediaCapability ;
use oihana\auth\enums\CapabilityAction ;

use org\schema\constants\Schema ;

use Psr\Http\Message\ServerRequestInterface as Request ;

use function oihana\api\medias\helpers\mediaPublications ;
use function oihana\api\medias\helpers\mediaThumbnails ;

/**
 * How the controllers of the media library present the records a caller reads : the position of a photo out of them
 * without the capability to read it ({@see hideLocation()}), the copies of an image and the public addresses of a
 * published media in them ({@see thumbnails()}), and what the publication of each gives now ({@see mediaPublications()}).
 *
 * The class that uses it uses {@see CatalogueRuleTrait} too : the register of the catalogues, and `granted()`.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\controllers\traits
 */
trait MediaPresentationTrait
{
    /**
     * The absolute address of the route that reads a file without a token — `https://api.example.org/files` — ; null
     * keeps every address with a token ({@see mediaThumbnails()}).
     */
    protected ?string $publicUrl = null ;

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
            static fn( mixed $media ) :bool => is_object( $media ) && array_key_exists( Schema::CONTENT_LOCATION , get_object_vars( $media ) )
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
     * ({@see thumbnails()}), what their publication gives now ({@see mediaPublications()}).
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

        mediaPublications( $this->catalogues , $result ) ;
    }

    /**
     * Adds to the records their copies, `thumbnail`, and to a published media its public addresses
     * ({@see mediaThumbnails()}).
     *
     * @param mixed $result A record, a list of records, or anything else, left as it is.
     *
     * @return void
     */
    protected function thumbnails( mixed $result ) :void
    {
        mediaThumbnails( $this->catalogues , $result , $this->publicUrl ) ;
    }
}
