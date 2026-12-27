<?php

namespace oihana\api\controllers\auth\traits ;

use LogicException ;
use Throwable ;

use oihana\api\auth\AccountPhotos ;
use oihana\api\medias\controllers\traits\MediaPortraitTrait ;
use oihana\enums\http\HttpStatusCode ;
use oihana\enums\Output ;

use Psr\Http\Message\ResponseInterface as Response ;
use Psr\Http\Message\ServerRequestInterface as Request ;

/**
 * Leaves the photo a user has in Zitadel aside, or takes it back ({@see AccountPhotos}), whoever asks : the user himself, or
 * who manages his account. The controller decides first whether the caller may.
 *
 * The class that uses it is a controller, and calls `initializeAccountPhotos()` and `initializeMediaPortraits()` from its
 * constructor.
 *
 * @package oihana\api\controllers\auth\traits
 * @author  Marc Alcaraz
 */
trait AccountPhotoWriteTrait
{
    use AccountPhotosTrait ,
        MediaPortraitTrait ;

    /**
     * The key of the body : whether the photo of the account may be shown.
     */
    public const string ACCOUNT_KEY = 'account' ;

    /**
     * Reads the choice in the body, and keeps it : `{ "account" : false }` leaves the photo of the account aside,
     * `{ "account" : true }` takes it back. That of the media library is not touched, and goes first.
     *
     * @param Request|null  $request  The request.
     * @param Response|null $response The response.
     * @param string        $user     The key of the user.
     *
     * @return mixed The photo to show from now on, or null ; `422` when the body does not tell the choice.
     *
     * @throws Throwable
     */
    protected function chooseAccountPhoto( ?Request $request , ?Response $response , string $user ) :mixed
    {
        $photos = $this->accountPhotos ?? throw new LogicException( sprintf( 'The controller %s changes the choice of a user : it needs the photo of the accounts.' , static::class ) ) ;

        $body  = $request?->getParsedBody() ;
        $shown = is_array( $body ) ? ( $body[ self::ACCOUNT_KEY ] ?? null ) : null ;

        if ( !is_bool( $shown ) )
        {
            return $this->fail
            (
                $request ,
                $response ,
                HttpStatusCode::UNPROCESSABLE_ENTITY ,
                sprintf( 'The body must tell "%s", true or false.' , self::ACCOUNT_KEY ) ,
                [ Output::ERRORS => [ self::ACCOUNT_KEY => 'must be true or false' ] ]
            ) ;
        }

        $photos->hide( $user , !$shown ) ;

        return $this->success( $request , $response , $this->mediaPortraits?->of( $user ) ) ;
    }
}
