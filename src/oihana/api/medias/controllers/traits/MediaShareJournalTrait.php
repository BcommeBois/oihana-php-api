<?php

namespace oihana\api\medias\controllers\traits ;

use Casbin\Exceptions\CasbinException ;

use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaShareField ;
use oihana\api\medias\enums\MediaShareObject ;
use oihana\api\medias\enums\MediaShareRecipient ;
use oihana\api\medias\enums\MediaShareRole ;
use oihana\api\medias\MediaShareRights ;
use oihana\api\medias\MediaShares ;
use oihana\enums\Char ;
use oihana\enums\http\HttpStatusCode ;
use oihana\exceptions\BindException ;

use org\schema\constants\Schema ;

use Psr\Http\Message\ServerRequestInterface as Request ;

use function oihana\api\medias\helpers\mediaManageCapability ;

/**
 * Who reads the journal of a share, or of the folder or the media it is made on : one rule for the route of the journal
 * and for the `can` of the shares served.
 *
 * The journal of a share (`GET /medias/shares/{id}/events`) is read by whoever reads the journal of its object, by the
 * author of the share, and by the owner of a media shared to be seen. Its recipient never reads it ; a share to a role
 * has none.
 *
 * The class that uses it uses {@see CatalogueRuleTrait} and {@see MediaAccountTrait}, and holds a {@see MediaShares} in
 * `$shares`.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\controllers\traits
 */
trait MediaShareJournalTrait
{
    /**
     * Tells what the caller may read of the journal of an object.
     *
     * @param Request|null $request The request.
     * @param object       $object  The folder or the media.
     * @param string       $type    Its type, one of {@see MediaShareObject}.
     * @param bool         $author  Whether the caller made the link read.
     *
     * @return array{0: bool, 1: bool, 2: ?string}|int What he reads : the names, the addresses, and the closed folder he
     *                                               administers without reading it ; else the status of the refusal.
     *
     * @throws BindException
     * @throws CasbinException
     */
    protected function readerOf( ?Request $request , object $object , string $type , bool $author ) :array|int
    {
        $catalogue = $object->{ MediaProp::CATALOGUE } ?? null ;
        $capable   = is_string( $catalogue ) && $this->granted( $request , mediaManageCapability( $catalogue ) ) ;
        $reads     = $this->reads( $request , $object , $type ) ;

        if ( $author || ( $reads && $this->accessOf( $request , $object , $type , $capable )->transfers() ) )
        {
            return [ true , $capable , null ] ;
        }

        $closed = $type === MediaShareObject::FOLDER
               && MediaShareRights::keyOf( $object->{ MediaProp::CLOSED_IN } ?? null ) === MediaShareRights::keyOf( $object )
               && $this->administersClosed( $request ) ;

        if ( $closed )
        {
            return [ false , false , MediaShareRights::keyOf( $object ) ] ;
        }

        return $reads ? HttpStatusCode::FORBIDDEN : HttpStatusCode::NOT_FOUND ;
    }

    /**
     * Tells whether the caller reads the journal of a share : the `can.events` of a share served.
     *
     * The objects, and what the caller may on each, are read once for all the shares of a list : give the same arrays
     * to each call.
     *
     * @param Request|null                                           $request The request.
     * @param object                                                 $share   The share.
     * @param array<string, object|null>                             $objects The objects already read, by type and
     *                                                                        key.
     * @param array<string, bool>                                    $owners  Whether the caller owns each object.
     * @param array<string, array{0: bool, 1: bool, 2: ?string}|int> $readers What the caller reads of the journal of
     *                                                                        each object.
     *
     * @return bool
     *
     * @throws BindException
     * @throws CasbinException
     */
    protected function readsJournalOf( ?Request $request , object $share , array &$objects = [] , array &$owners = [] , array &$readers = [] ) :bool
    {
        $recipient = $this->shares->recipientOf( $share ) ;
        $end       = $this->shares->objectOf( $share ) ;

        if ( $recipient === null || $end === null || $recipient[ 0 ] !== MediaShareRecipient::USER || $recipient[ 1 ] === $this->account( $request ) )
        {
            return false ;
        }

        $id = implode( Char::SLASH , $end ) ;

        if ( !array_key_exists( $id , $objects ) )
        {
            $objects[ $id ] = $this->shares->object( $end[ 0 ] , $end[ 1 ] ) ;
        }

        return $objects[ $id ] !== null && is_array( $this->shareReader( $request , $share , $end[ 0 ] , $objects[ $id ] , $owners , $readers ) ) ;
    }

    /**
     * Tells what the caller may read of the journal of a share, as {@see readerOf()} does of its object : the author of
     * the share, and the owner of a media shared to be seen, read it as an author does. Its recipient and a share to a
     * role are told apart by the route.
     *
     * @param Request|null                                           $request The request.
     * @param object                                                 $share   The share.
     * @param string                                                 $type    The type of its object, one of
     *                                                                        {@see MediaShareObject}.
     * @param object                                                 $object  Its object.
     * @param array<string, bool>                                    $owners  Whether the caller owns each object,
     *                                                                        kept between calls.
     * @param array<string, array{0: bool, 1: bool, 2: ?string}|int> $readers What the caller reads of the journal of
     *                                                                        each object, kept between calls.
     *
     * @return array{0: bool, 1: bool, 2: ?string}|int What he reads ; else the status of the refusal.
     *
     * @throws BindException
     * @throws CasbinException
     */
    protected function shareReader( ?Request $request , object $share , string $type , object $object , array &$owners = [] , array &$readers = [] ) :array|int
    {
        $author = MediaShareRights::keyOf( $share->{ Schema::AUTHOR } ?? null ) ;

        if ( $author !== Char::EMPTY && $author === $this->account( $request ) )
        {
            return $this->readerOf( $request , $object , $type , true ) ;
        }

        $id = $type . Char::SLASH . MediaShareRights::keyOf( $object ) ;

        if ( ( $share->{ MediaShareField::ROLE } ?? null ) === MediaShareRole::VIEW )
        {
            $owners[ $id ] ??= $this->accessOf( $request , $object , $type , false )->possesses() ;

            if ( $owners[ $id ] )
            {
                return $this->readerOf( $request , $object , $type , true ) ;
            }
        }

        return $readers[ $id ] ??= $this->readerOf( $request , $object , $type , false ) ;
    }
}
