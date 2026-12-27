<?php

namespace oihana\api\medias\controllers\traits ;

use LogicException ;
use Throwable ;

use oihana\api\medias\MediaPortraits ;
use oihana\api\medias\controllers\MediaAttachmentsController ;
use oihana\api\medias\enums\MediaRejection ;
use oihana\api\medias\enums\MediaUploadField ;
use oihana\api\medias\exceptions\MediaRejectedException ;
use oihana\enums\http\HttpStatusCode ;
use oihana\enums\Output ;

use Psr\Http\Message\ResponseInterface as Response ;
use Psr\Http\Message\ServerRequestInterface as Request ;

/**
 * Receives and takes out the photo of a person ({@see MediaPortraits}), whoever asks : the person himself, or who manages his
 * account. The controller decides first whether the caller may.
 *
 * The answer is the photo to show from now on, as in the record of the person ; null without one.
 *
 * The class that uses it is a controller, and calls `initializeAccounts()` and `initializeMediaPortraits()` from its
 * constructor.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\controllers\traits
 */
trait MediaPortraitWriteTrait
{
    use MediaAccountTrait  ,
        MediaPortraitTrait ,
        MediaReceiveTrait  ;

    /**
     * Takes out the photo of a person.
     *
     * @param Request|null  $request  The request.
     * @param Response|null $response The response.
     * @param string        $person   The key of the person.
     *
     * @return mixed The answer.
     *
     * @throws Throwable
     */
    protected function clearPortrait( ?Request $request , ?Response $response , string $person ) :mixed
    {
        try
        {
            $this->portraits()->clear( $person , $this->account( $request ) ) ;
        }
        catch ( MediaRejectedException $rejection )
        {
            return $this->portraitRejected( $request , $response , $rejection ) ;
        }

        return $this->success( $request , $response , $this->portraits()->of( $person ) ) ;
    }

    /**
     * Receives the photo of a person : a `multipart/form-data` form with one file under `file`. The rest of the form is left
     * aside.
     *
     * @param Request|null  $request  The request.
     * @param Response|null $response The response.
     * @param string        $person   The key of the person.
     *
     * @return mixed The answer : `422` without a file, `413` when it is too heavy, `415` when it is not of a type the catalogue takes.
     *
     * @throws Throwable
     */
    protected function receivePortrait( ?Request $request , ?Response $response , string $person ) :mixed
    {
        $file = self::uploadedFile( $request , MediaUploadField::FILE ) ;

        if ( $file === null )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , sprintf( 'The form must hold one file under "%s".' , MediaUploadField::FILE ) ) ;
        }

        if ( $file->getError() !== UPLOAD_ERR_OK )
        {
            return $this->refuseUpload( $request , $response , $file->getError() ) ;
        }

        $temporary = self::temporaryFile() ;

        try
        {
            $file->moveTo( $temporary ) ;

            $this->portraits()->replace( $person , $temporary , $this->account( $request ) , $this->service() ) ;
        }
        catch ( MediaRejectedException $rejection )
        {
            return $this->portraitRejected( $request , $response , $rejection ) ;
        }
        finally
        {
            if ( is_file( $temporary ) )
            {
                unlink( $temporary ) ;
            }
        }

        return $this->success( $request , $response , $this->portraits()->of( $person ) ) ;
    }

    /**
     * Answers a photo refused : its reason, and what details it.
     */
    private function portraitRejected( ?Request $request , ?Response $response , MediaRejectedException $rejection ) :mixed
    {
        // A `404` would say that the person is not there.
        $status = $rejection->reason === MediaRejection::UNKNOWN_PROPERTY
                ? HttpStatusCode::UNPROCESSABLE_ENTITY
                : MediaAttachmentsController::REJECTION_STATUS[ $rejection->reason ] ?? HttpStatusCode::UNPROCESSABLE_ENTITY ;

        return $this->fail( $request , $response , $status , $rejection->getMessage() , [ Output::REASON => $rejection->reason , ...$rejection->details ] ) ;
    }

    /**
     * Returns the photo of the persons.
     *
     * @throws LogicException When the controller was not given it.
     */
    private function portraits() :MediaPortraits
    {
        return $this->mediaPortraits ?? throw new LogicException( sprintf( 'The controller %s changes the photo of a person : it needs what holds them.' , static::class ) ) ;
    }
}
