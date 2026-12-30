<?php

namespace oihana\api\controllers\traits ;

use Throwable ;

use oihana\api\exceptions\InvalidFieldsException ;
use oihana\arango\enums\Arango ;
use oihana\medias\controllers\traits\MediaPropertyWriteTrait ;
use oihana\medias\enums\MediaFieldType ;
use oihana\medias\exceptions\MediaRejectedException ;

use org\schema\constants\Schema ;

use Psr\Http\Message\ResponseInterface as Response ;
use Psr\Http\Message\ServerRequestInterface as Request ;

use xyz\oihana\schema\constants\Oihana ;

/**
 * Writes the icon of a thing with its other fields, where the icon is a link to a media.
 *
 * The media is checked before anything is written, and linked once the thing is : a refused icon leaves the thing as it was.
 *
 * ```php
 * $icon   = $this->takeIcon( $body ) ;               // out of the body, which keeps the fields alone
 * $fields = $this->input->change( $body ) ;
 *
 * $this->checkIcon( $request , $name , $icon ) ;     // throws before anything is written
 * $this->register->change( $name , $fields ) ;
 * $this->linkIcon( $request , $name , $icon ) ;
 * ```
 *
 * The parent of the controller answers the other refusals : {@see AnswerRefusalTrait}. The options are those of
 * {@see MediaPropertyWriteTrait}, that the controller initializes ; without them, the icon is left in the body.
 *
 * @package oihana\api\controllers\traits
 * @author  Marc Alcaraz
 */
trait IconWriteTrait
{
    use MediaPropertyWriteTrait ;

    /**
     * Does what a route asks, and answers the refusals, that of an icon among them.
     *
     * @param Request|null     $request  The request.
     * @param Response|null    $response The response.
     * @param callable():mixed $work     What the route does.
     *
     * @return mixed
     *
     * @throws Throwable When the base cannot be read or written.
     */
    protected function answer( ?Request $request , ?Response $response , callable $work ) :mixed
    {
        try
        {
            return parent::answer( $request , $response , $work ) ;
        }
        catch( MediaRejectedException $rejection )
        {
            return $this->rejectMedia( $request , $response , Oihana::ICON , $rejection ) ;
        }
    }

    /**
     * Checks the icon a request names, before anything is written.
     *
     * @param Request|null         $request The request.
     * @param string|null          $key     The key of the thing ; `null` for one about to be created.
     * @param array<string, mixed> $icon    What {@see self::takeIcon()} gave.
     *
     * @return void
     *
     * @throws MediaRejectedException When the media would be refused.
     * @throws Throwable              When the base cannot be read.
     */
    private function checkIcon( ?Request $request , ?string $key , array $icon ) :void
    {
        [ $attacher , $resource ] = $icon === [] ? [ null , null ] : $this->mediaLinks() ;

        $attacher?->assertReplaceable
        (
            $resource ,
            $key ,
            Oihana::ICON ,
            $icon[ Oihana::ICON ][ Arango::VALUE ] ,
            catalogues : $this->mediaRelationCatalogues( $request )
        ) ;
    }

    /**
     * Links the icon a request names to its thing, just written, or takes it out.
     *
     * @param Request|null         $request The request.
     * @param string               $key     The key of the thing.
     * @param array<string, mixed> $icon    What {@see self::takeIcon()} gave.
     *
     * @return void
     *
     * @throws MediaRejectedException When the media left since it was checked. The rest of the thing is written.
     * @throws Throwable              When the base cannot be read or written.
     */
    private function linkIcon( ?Request $request , string $key , array $icon ) :void
    {
        $this->linkMedias( $request , [ Arango::RELATIONS => $icon ] , (object) [ Schema::_KEY => $key ] ) ;
    }

    /**
     * Takes the icon out of the body of a request : it is a link to a media, not a field of the thing. Without the options of the
     * icon, the body is left as it is, and the field is refused with the unknown ones.
     *
     * @param array<array-key, mixed> $body What the request tells (by reference).
     *
     * @return array<string, mixed> The icon, as {@see MediaPropertyWriteTrait} writes it ; empty when the request names none.
     *
     * @throws InvalidFieldsException When it is neither a key nor null.
     */
    private function takeIcon( array &$body ) :array
    {
        if( $this->mediaResource === null || !array_key_exists( Oihana::ICON , $body ) )
        {
            return [] ;
        }

        $media = $body[ Oihana::ICON ] ;

        unset( $body[ Oihana::ICON ] ) ;

        if( $media !== null && !is_int( $media ) && ( !is_string( $media ) || $media === '' ) )
        {
            throw new InvalidFieldsException([ Oihana::ICON => sprintf( self::MEDIA_RULE , Oihana::ICON ) ]) ;
        }

        return
        [
            Oihana::ICON =>
            [
                Arango::TYPE  => MediaFieldType::MEDIA ,
                Arango::VALUE => $media === null ? null : (string) $media ,
            ] ,
        ] ;
    }
}
