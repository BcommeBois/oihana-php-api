<?php

namespace tests\oihana\api\medias\controllers ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\controllers\MediaAttachmentsController ;
use oihana\api\medias\controllers\MediasController ;
use oihana\api\medias\enums\MediaDuplicates ;
use oihana\api\medias\enums\MediaRejection ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;

use Psr\Http\Message\ResponseInterface as Response ;

use Slim\Psr7\UploadedFile ;

use xyz\oihana\schema\medias\ImageObject ;

/**
 * Tests of {@see MediasController::post()} : the sending of a file into a catalogue.
 *
 * @package tests\oihana\api\medias\controllers
 * @author  Marc Alcaraz
 */
#[CoversClass( MediasController::class )]
final class MediasControllerPostTest extends MediasControllerTestCase
{
    /**
     * Sends a form.
     *
     * @param list<string>         $granted The capabilities of the caller.
     * @param array<string, mixed> $form    The fields of the form.
     * @param string|null          $file    The file sent under `file`.
     * @param int                  $error   The error PHP gives the file.
     */
    private function send( array $granted , array $form , ?string $file , int $error = UPLOAD_ERR_OK ) :Response
    {
        $request = $this->request( 'POST' , '/medias' )->withParsedBody( $form ) ;

        if ( $file !== null )
        {
            $request = $request->withUploadedFiles
            ([
                'file' => new UploadedFile( $file , basename( $file ) , 'application/octet-stream' , (int) filesize( $file ) , $error ) ,
            ]) ;
        }

        $response = $this->controller( $granted )->post( $request , $this->response() ) ;

        $this->assertInstanceOf( Response::class , $response ) ;

        return $response ;
    }

    /**
     * The temporary files the controller made, left in the temporary directory.
     *
     * @return list<string>
     */
    private static function temporaries() :array
    {
        return glob( sys_get_temp_dir() . '/uploaded*' ) ?: [] ;
    }

    public function testAFileEntersItsCatalogueAndItsRecordIsReturned() :void
    {
        $before = self::temporaries() ;

        $response = $this->send( [ 'upload.posters' ] , [ 'catalogue' => 'posters' , 'name' => ' Spring fair ' , 'caption' => '' ] , $this->png() ) ;
        $result   = self::json( $response )[ 'result' ] ?? null ;

        $this->assertSame( 201 , $response->getStatusCode() ) ;
        $this->assertIsArray( $result ) ;
        $this->assertSame( 'Spring fair'                    , $result[ 'name'           ] ) ;
        $this->assertSame( 'posters'                        , $result[ 'catalogue'      ] ) ;
        $this->assertSame( 'uploaded'                       , $result[ 'provenance'     ] ) ;
        $this->assertSame( 'image/png'                      , $result[ 'encodingFormat' ] ) ;
        $this->assertSame( ImageObject::getSchemaType() , $result[ 'additionalType' ] ) ;
        $this->assertArrayNotHasKey( 'caption' , $result , 'an empty field is not written' ) ;
        $this->assertSame( $before , self::temporaries() , 'the temporary file is removed' ) ;
    }

    public function testTheRuleReuseAnswersTheRecordThatAlreadyHeldTheFile() :void
    {
        $file = $this->png() ;
        $copy = $this->work . '/copy.png' ;

        copy( $file , $copy ) ;

        $first  = $this->send( [ 'upload.posters' ] , [ 'catalogue' => 'posters' ] , $file ) ;
        $second = $this->send( [ 'upload.posters' ] , [ 'catalogue' => 'posters' ] , $copy ) ;

        $this->assertSame( 201 , $first->getStatusCode()  ) ;
        $this->assertSame( 200 , $second->getStatusCode() ) ;
        $this->assertSame( self::json( $first )[ 'result' ] , self::json( $second )[ 'result' ] ) ;
        $this->assertCount( 1 , $this->records->records ) ;
    }

    public function testWithoutTheCapabilityOfTheCatalogueTheSendingIsForbidden() :void
    {
        $response = $this->send( [ 'upload.invoices' , 'catalogue.posters' ] , [ 'catalogue' => 'posters' ] , $this->png() ) ;

        $this->assertSame( 403 , $response->getStatusCode() , 'reading a catalogue is not sending into it' ) ;
        $this->assertSame( [] , $this->records->records ) ;
    }

    public function testACatalogueThatDoesNotExistAnswersAsAForbiddenOne() :void
    {
        $this->assertRefused( 403 , 'upload' , $this->send( [] , [ 'catalogue' => 'archives' ] , $this->png() ) ) ;
    }

    public function testWithoutAnAuthenticatedUserTheSendingIsForbidden() :void
    {
        $request = $this->request( 'POST' , '/medias' , null )->withParsedBody( [ 'catalogue' => 'posters' ] ) ;

        $response = $this->controller( [ 'upload.posters' ] )->post( $request , $this->response() ) ;

        $this->assertInstanceOf( Response::class , $response ) ;
        $this->assertSame( 403 , $response->getStatusCode() ) ;
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function unreadableForms() :array
    {
        return
        [
            'no catalogue'                 => [ [ 'name' => 'Spring fair' ] ] ,
            'a catalogue that is not text' => [ [ 'catalogue' => [ 'posters' ] ] ] ,
            'a field a media does not take' => [ [ 'catalogue' => 'posters' , 'license' => 'CC-BY' ] ] ,
            'a field the media writes'     => [ [ 'catalogue' => 'posters' , 'sha256' => 'abc' ] ] ,
            'a field that is not text'     => [ [ 'catalogue' => 'posters' , 'keywords' => [ 'fair' ] ] ] ,
        ] ;
    }

    /**
     * @param array<string, mixed> $form
     */
    #[DataProvider( 'unreadableForms' )]
    public function testAFormThatCannotBeReadIsRefused( array $form ) :void
    {
        $this->assertSame( 422 , $this->send( [ 'upload.posters' ] , $form , $this->png() )->getStatusCode() ) ;
        $this->assertSame( [] , $this->records->records ) ;
    }

    public function testAFormWithoutAFileIsRefused() :void
    {
        $this->assertSame( 422 , $this->send( [ 'upload.posters' ] , [ 'catalogue' => 'posters' ] , null )->getStatusCode() ) ;
        $this->assertSame( 422 , $this->send( [ 'upload.posters' ] , [ 'catalogue' => 'posters' ] , $this->png() , UPLOAD_ERR_NO_FILE )->getStatusCode() ) ;
    }

    public function testAFileLargerThanWhatPhpTakesIsTooLarge() :void
    {
        $this->assertRefused( 413 , 'tooLarge' , $this->send( [ 'upload.posters' ] , [ 'catalogue' => 'posters' ] , $this->png() , UPLOAD_ERR_INI_SIZE ) ) ;
        $this->assertRefused( 413 , 'tooLarge' , $this->send( [ 'upload.posters' ] , [ 'catalogue' => 'posters' ] , $this->png() , UPLOAD_ERR_FORM_SIZE ) ) ;
    }

    public function testAFilePartlyReceivedIsToldToBeSentAgain() :void
    {
        $this->assertRefused( 400 , 'partial' , $this->send( [ 'upload.posters' ] , [ 'catalogue' => 'posters' ] , $this->png() , UPLOAD_ERR_PARTIAL ) ) ;
    }

    public function testATypeTheCatalogueDoesNotTakeIsUnsupportedAndTheTemporaryFileIsRemoved() :void
    {
        $before   = self::temporaries() ;
        $response = $this->send( [ 'upload.posters' ] , [ 'catalogue' => 'posters' ] , $this->pdf() ) ;

        $this->assertSame( 415 , $response->getStatusCode() ) ;
        $this->assertSame( 'typeNotAllowed' , self::json( $response )[ 'reason' ] ?? null ) ;
        $this->assertSame( $before , self::temporaries() ) ;
    }

    public function testAnSvgThatCarriesCodeIsUnprocessableAndTheAnswerTellsWhy() :void
    {
        $this->catalogues = new Catalogues( [ new Catalogue( 'icons' , 'Icons' , [ 'image/svg+xml' ] , 1048576 ) ] ) ;

        $before  = self::temporaries() ;
        $trapped = $this->work . '/trapped.svg' ;
        $safe    = $this->work . '/safe.svg' ;

        file_put_contents( $trapped , '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"><image href="https://example.org/a.png"/></svg>' ) ;
        file_put_contents( $safe    , '<svg xmlns="http://www.w3.org/2000/svg"><path d="M0 0h4"/></svg>' ) ;

        $refused = $this->send( [ 'upload.icons' ] , [ 'catalogue' => 'icons' ] , $trapped ) ;
        $answer  = self::json( $refused ) ;

        $this->assertSame( 422 , $refused->getStatusCode() ) ;
        $this->assertSame( [ 'unsafeSvg' , [ 'event' , 'externalReference' ] ] , [ $answer[ 'reason' ] ?? null , $answer[ 'threats' ] ?? null ] ) ;
        $this->assertSame( $before , self::temporaries() ) ;
        $this->assertSame( [] , $this->records->records ) ;

        $this->assertSame( 201 , $this->send( [ 'upload.icons' ] , [ 'catalogue' => 'icons' ] , $safe )->getStatusCode() ) ;
    }

    /**
     * The name the client gives the file tells the type of a text ; the record keeps the name of the form, and the file is
     * saved under it, with the extension of its type.
     */
    public function testTheNameOfTheFileSentTellsTheTypeOfAText() :void
    {
        $this->catalogues = new Catalogues( [ new Catalogue( 'docs' , 'Docs' , [ 'text/csv' , 'text/markdown' ] , 1048576 ) ] ) ;

        $readme = $this->work . '/README.md' ;
        $script = $this->work . '/index.js' ;

        foreach ( [ $readme , $script ] as $file )
        {
            file_put_contents( $file , "import { a } from 'b' ;\nexport default a ;\n" ) ;
        }

        $response = $this->send( [ 'upload.docs' ] , [ 'catalogue' => 'docs' , 'name' => 'README' ] , $readme ) ;
        $result   = self::json( $response )[ 'result' ] ?? null ;

        $this->assertSame( 201 , $response->getStatusCode() ) ;
        $this->assertIsArray( $result ) ;
        $this->assertSame( [ 'README' , 'text/markdown' ] , [ $result[ 'name' ] ?? null , $result[ 'encodingFormat' ] ?? null ] ) ;
        $this->assertSame( 415 , $this->send( [ 'upload.docs' ] , [ 'catalogue' => 'docs' , 'name' => 'README' ] , $script )->getStatusCode() , 'the same content, sent as a script' ) ;
    }

    public function testTheRuleRefuseAnswersAConflict() :void
    {
        $file = $this->pdf() ;
        $copy = $this->work . '/copy.pdf' ;

        copy( $file , $copy ) ;

        $this->send( [ 'upload.datasheets' ] , [ 'catalogue' => 'datasheets' ] , $file ) ;

        $response = $this->send( [ 'upload.datasheets' ] , [ 'catalogue' => 'datasheets' ] , $copy ) ;

        $this->assertSame( 409 , $response->getStatusCode() ) ;
        $this->assertSame( 'duplicate' , self::json( $response )[ 'reason' ] ?? null ) ;
    }

    public function testAnEmptyFileIsUnprocessable() :void
    {
        $empty = $this->work . '/empty.pdf' ;

        touch( $empty ) ;

        $response = $this->send( [ 'upload.invoices' ] , [ 'catalogue' => 'invoices' ] , $empty ) ;

        $this->assertSame( 422 , $response->getStatusCode() ) ;
        $this->assertSame( 'empty' , self::json( $response )[ 'reason' ] ?? null ) ;
    }

    public function testEveryReasonOfRefusalHasItsStatus() :void
    {
        $this->assertEqualsCanonicalizing( array_values( MediaRejection::getAll() ) , array_keys( MediaAttachmentsController::REJECTION_STATUS ) ) ;
        $this->assertSame( [] , array_diff_key( MediasController::REJECTION_STATUS , MediaAttachmentsController::REJECTION_STATUS ) ) ;
    }

    public function testNoRoomAnswersInsufficientStorage() :void
    {
        $this->assertSame( 507 , MediasController::REJECTION_STATUS[ MediaRejection::CATALOGUE_FULL ] ) ;
        $this->assertSame( 507 , MediasController::REJECTION_STATUS[ MediaRejection::STORAGE_FULL   ] ) ;
    }

    /**
     * What the sender tells of a video is read in the texts of the form, and written in its record ; the answer gives it.
     */
    public function testWhatIsToldOfAVideoEntersItsRecord() :void
    {
        $this->catalogues = new Catalogues( [ new Catalogue( 'films' , 'Films' , [ 'video/*' ] , 1048576 , duplicates : MediaDuplicates::REUSE ) ] ) ;

        $told     = [ 'duration' => '192.4' , 'width' => '1920' , 'height' => '1080' , 'peaks' => '[0.061,0.42,1]' , 'numberOfPages' => '3' ] ;
        $file     = $this->mp4() ;
        $copy     = $this->work . '/copy.mp4' ;
        $expected = [ 'duration' => 192.4 , 'height' => 1080 , 'peaks' => [ 0.06 , 0.42 , 1.0 ] , 'width' => 1920 ] ;

        copy( $file , $copy ) ;

        $response = $this->send( [ 'upload.films' ] , [ 'catalogue' => 'films' , ...$told ] , $file ) ;
        $result   = self::json( $response )[ 'result' ] ?? null ;
        $record   = $this->records->records[ 0 ] ?? [] ;

        $this->assertSame( 201 , $response->getStatusCode() ) ;
        $this->assertIsArray( $result ) ;
        $this->assertSame( 192.4 , $result[ 'duration' ] ?? null ) ;
        $this->assertEquals( $expected , array_intersect_key( $record , [ ...$expected , 'numberOfPages' => 0 ] ) , 'a video has no page' ) ;

        $again = $this->send( [ 'upload.films' ] , [ 'catalogue' => 'films' , 'duration' => '5' ] , $copy ) ;

        $this->assertSame( 200 , $again->getStatusCode() ) ;
        $this->assertSame( [ $record ] , $this->records->records , 'the record reused stays as it is' ) ;
    }

    /**
     * An image is measured : what the form tells of its size changes nothing.
     */
    public function testTheSizeOfAnImageIsMeasuredWhateverTheFormTells() :void
    {
        $response = $this->send( [ 'upload.posters' ] , [ 'catalogue' => 'posters' , 'width' => '9999' , 'height' => '9999' , 'duration' => '12' ] , $this->png() ) ;
        $record   = $this->records->records[ 0 ] ?? [] ;

        $this->assertSame( 201 , $response->getStatusCode() ) ;
        $this->assertSame( [ 20 , 10 ] , [ $record[ 'width' ] ?? null , $record[ 'height' ] ?? null ] ) ;
        $this->assertNull( $record[ 'duration' ] ?? null ) ;
    }

    public function testAValueToldThatCannotBeReadIsNamed() :void
    {
        $response = $this->send( [ 'upload.posters' ] , [ 'catalogue' => 'posters' , 'duration' => 'long' ] , $this->png() ) ;

        $this->assertSame( 422 , $response->getStatusCode() , 'even for an image, that has no duration' ) ;
        $this->assertStringContainsString( 'duration' , (string) $response->getBody() ) ;
        $this->assertSame( [] , $this->records->records ) ;
    }
}
