<?php

namespace oihana\api\medias\controllers\traits ;

use LogicException ;

use oihana\api\medias\enums\MediaProvenance ;
use oihana\api\medias\enums\MediaRefusal ;
use oihana\api\medias\enums\MediaRejection ;
use oihana\api\medias\enums\MediaUploadField ;
use oihana\enums\http\HttpStatusCode ;
use oihana\enums\Output ;

use Psr\Http\Message\ResponseInterface as Response ;
use Psr\Http\Message\ServerRequestInterface as Request ;
use Psr\Http\Message\UploadedFileInterface ;

/**
 * How a file of a form is received, whoever sends it : a user, into the media library ({@see MediaUploadTrait}), or a
 * visitor, by a share link ({@see MediaShareDepositTrait}).
 *
 * The class that uses it answers with `fail()`, as every controller does.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\controllers\traits
 */
trait MediaReceiveTrait
{
    /**
     * Answers a file PHP could not receive : `413` when it is larger than what PHP takes ({@see MediaRejection::TOO_LARGE}),
     * `400` when only a part of it came ({@see MediaRefusal::PARTIAL}), `500` else.
     *
     * @param Request|null  $request  The request.
     * @param Response|null $response The response.
     * @param int           $error    The error, one of the `UPLOAD_ERR_*` constants.
     *
     * @return mixed The response ; null without one.
     */
    protected function refuseUpload( ?Request $request , ?Response $response , int $error ) :mixed
    {
        return match ( $error )
        {
            UPLOAD_ERR_INI_SIZE ,
            UPLOAD_ERR_FORM_SIZE => $this->fail( $request , $response , HttpStatusCode::PAYLOAD_TOO_LARGE , 'The file is larger than what the server takes.' , [ Output::REASON => MediaRejection::TOO_LARGE ] ) ,
            UPLOAD_ERR_PARTIAL   => $this->fail( $request , $response , HttpStatusCode::BAD_REQUEST , 'The file was only partly received.' , [ Output::REASON => MediaRefusal::PARTIAL ] ) ,
            default              => $this->fail( $request , $response , HttpStatusCode::INTERNAL_SERVER_ERROR , sprintf( 'The file could not be received (error %d).' , $error ) ) ,
        } ;
    }

    /**
     * Makes the temporary file a file sent is moved to. The caller removes it.
     *
     * @return string Its path.
     *
     * @throws LogicException When it cannot be made.
     */
    protected static function temporaryFile() :string
    {
        $temporary = tempnam( sys_get_temp_dir() , MediaProvenance::UPLOADED ) ;

        return $temporary === false ? throw new LogicException( 'No temporary file can be made to receive a media.' ) : $temporary ;
    }

    /**
     * Returns the file a form holds under a name.
     *
     * @param Request|null $request The request.
     * @param string       $field   The name, one of {@see MediaUploadField}.
     *
     * @return UploadedFileInterface|null Null when the form holds none, or several.
     */
    protected static function uploadedFile( ?Request $request , string $field ) :?UploadedFileInterface
    {
        $file = $request?->getUploadedFiles()[ $field ] ?? null ;

        return $file instanceof UploadedFileInterface && $file->getError() !== UPLOAD_ERR_NO_FILE ? $file : null ;
    }
}
