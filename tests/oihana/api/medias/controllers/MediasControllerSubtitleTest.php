<?php

namespace tests\oihana\api\medias\controllers ;

use Closure ;
use LogicException ;
use ReflectionProperty ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\MediaCompanion ;
use oihana\api\medias\MediaSubtitler ;
use oihana\api\medias\MediaThumbnailer ;
use oihana\api\medias\controllers\MediasController ;
use oihana\api\medias\enums\MediaCompanionRole ;
use oihana\api\medias\enums\MediaNature ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaQuery ;
use oihana\api\medias\enums\MediaRejection ;
use oihana\api\medias\enums\MediaUploadField ;
use oihana\arango\enums\Arango ;
use oihana\enums\Output ;
use oihana\enums\http\HttpHeader ;
use oihana\enums\http\HttpMethod ;
use oihana\enums\http\HttpStatusCode ;
use oihana\files\enums\FileMimeType ;
use oihana\files\storage\DiskStorage ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;

use Psr\Http\Message\ResponseInterface as Response ;

use Slim\Psr7\UploadedFile ;

/**
 * Tests of the subtitles kept with a video, in {@see MediasController} : given in a language, read, replaced, taken away.
 *
 * @package tests\oihana\api\medias\controllers
 * @author  Marc Alcaraz
 */
#[CoversClass( MediasController::class )]
final class MediasControllerSubtitleTest extends MediasControllerTestCase
{
    /**
     * The languages of the subtitles.
     */
    private const string ENGLISH    = 'en'    ;
    private const string FRENCH     = 'fr'    ;
    private const string PORTUGUESE = 'pt-BR' ;

    /**
     * The key of the catalogue of the films.
     */
    private const string FILMS = 'films' ;

    /**
     * What a manager of the catalogue holds, and what a reader holds.
     */
    private const array MANAGER = [ 'catalogue.films' , 'manage.films' , 'upload.films' ] ;
    private const array READER  = [ 'catalogue.films' ] ;

    protected function setUp() :void
    {
        parent::setUp() ;

        $this->catalogues = new Catalogues( [ new Catalogue( self::FILMS , 'Films' , [ 'video/*' , 'image/*' , FileMimeType::PDF ] , 1048576 , maxPixels : 1000000 ) ] ) ;
    }

    /**
     * The controller, with the keepers of the subtitles and of the pictures.
     *
     * @param list<string> $granted
     */
    private function complete( array $granted = self::MANAGER ) :MediasController
    {
        $controller = $this->controller( $granted ) ;
        $options    =
        [
            MediasController::SUBTITLER   => new MediaSubtitler( $this->storages ) ,
            MediasController::THUMBNAILER => new MediaThumbnailer( $this->storages ) ,
        ] ;

        foreach ( $options as $name => $value )
        {
            new ReflectionProperty( MediasController::class , $name )->setValue( $controller , $value ) ;
        }

        return $controller ;
    }

    private function answered( mixed $response ) :Response
    {
        $this->assertInstanceOf( Response::class , $response ) ;

        return $response ;
    }

    /**
     * Asks the file of a video, or its subtitles.
     *
     * @param array<mixed> $query
     * @param list<string> $granted
     */
    private function content( string $key , array $query , array $granted = self::MANAGER , ?string $etag = null ) :Response
    {
        $request = $this->request( HttpMethod::GET , '/medias/' . $key . '/content' )->withQueryParams( $query ) ;

        if ( $etag !== null )
        {
            $request = $request->withHeader( HttpHeader::IF_NONE_MATCH , $etag ) ;
        }

        return $this->answered( $this->complete( $granted )->content( $request , $this->response() , [ Schema::ID => $key ] ) ) ;
    }

    /**
     * The hashes in the storage, sorted.
     *
     * @return list<string>
     */
    private function files() :array
    {
        $files = iterator_to_array( new DiskStorage( $this->root )->keys() , false ) ;

        sort( $files ) ;

        return $files ;
    }

    /**
     * Gives a video its subtitles.
     *
     * @param array<string, mixed> $form
     * @param list<string>         $granted
     */
    private function give( string $key , ?UploadedFile $file , array $form = [ Schema::IN_LANGUAGE => self::FRENCH ] , array $granted = self::MANAGER ) :Response
    {
        $request = $this->request( HttpMethod::POST , '/medias/' . $key . '/subtitles' )
                        ->withParsedBody( $form )
                        ->withUploadedFiles( $file === null ? [] : [ MediaUploadField::FILE => $file ] ) ;

        return $this->answered( $this->complete( $granted )->postSubtitle( $request , $this->response() , [ Schema::ID => $key ] ) ) ;
    }

    /**
     * Gives the picture of a video.
     */
    private function givePicture( string $key , UploadedFile $picture ) :Response
    {
        $request = $this->request( HttpMethod::POST , '/medias/' . $key . '/thumbnail' )->withUploadedFiles( [ MediaUploadField::THUMBNAIL => $picture ] ) ;

        return $this->answered( $this->complete()->postThumbnail( $request , $this->response() , [ Schema::ID => $key ] ) ) ;
    }

    /**
     * The hash of the subtitles of a video, by language, in the order of the record.
     *
     * @return array<string, string>
     */
    private function languages( string $key ) :array
    {
        return array_column( $this->subtitles( $key ) , Schema::SHA256 , Schema::IN_LANGUAGE ) ;
    }

    /**
     * The status and the reason of a refusal.
     *
     * @return array{ int , mixed }
     */
    private static function refusal( Response $response ) :array
    {
        return [ $response->getStatusCode() , self::json( $response )[ Output::REASON ] ?? null ] ;
    }

    /**
     * Sends a file, and returns the key of its record.
     */
    private function sent( string $file ) :string
    {
        $request = $this->request( HttpMethod::POST , '/medias' )
                        ->withParsedBody( [ MediaUploadField::CATALOGUE => self::FILMS ] )
                        ->withUploadedFiles( [ MediaUploadField::FILE => self::upload( $file ) ] ) ;

        $this->assertSame( HttpStatusCode::CREATED , $this->answered( $this->complete()->post( $request , $this->response() ) )->getStatusCode() ) ;

        $key = $this->records->records[ array_key_last( $this->records->records ) ?? 0 ][ Schema::_KEY ] ?? null ;

        $this->assertIsString( $key ) ;

        return $key ;
    }

    /**
     * What a caller is answered when he replaces the French subtitles of a video, then when he takes them away.
     *
     * @param list<string> $granted
     *
     * @return array{ int , int }
     */
    private function statuses( string $key , array $granted ) :array
    {
        return
        [
            $this->give( $key , $this->vtt( 'Bonsoir' ) , granted : $granted )->getStatusCode() ,
            $this->takeAway( $key , self::FRENCH , $granted )->getStatusCode() ,
        ] ;
    }

    /**
     * The subtitles of a video, as its record writes them.
     *
     * @return list<MediaCompanion>
     */
    private function subtitles( string $key ) :array
    {
        return MediaCompanion::of( (object) $this->records->find( $key ) , MediaCompanionRole::SUBTITLE ) ;
    }

    /**
     * Takes away the subtitles of a video in a language.
     *
     * @param list<string> $granted
     */
    private function takeAway( string $key , string $language , array $granted = self::MANAGER ) :Response
    {
        $request = $this->request( HttpMethod::DELETE , '/medias/' . $key . '/subtitles/' . $language ) ;

        return $this->answered( $this->complete( $granted )->deleteSubtitle( $request , $this->response() , [ Schema::ID => $key , Schema::IN_LANGUAGE => $language ] ) ) ;
    }

    /**
     * The temporary files left behind.
     *
     * @return list<string>
     */
    private static function temporaries() :array
    {
        return glob( sys_get_temp_dir() . '/uploaded*' ) ?: [] ;
    }

    /**
     * A file as a form sends it.
     */
    private static function upload( string $file , int $error = UPLOAD_ERR_OK ) :UploadedFile
    {
        return new UploadedFile( $file , basename( $file ) , 'application/octet-stream' , (int) filesize( $file ) , $error ) ;
    }

    /**
     * Subtitles as a form sends them.
     */
    private function vtt( string $text = 'Bonjour' , int $error = UPLOAD_ERR_OK ) :UploadedFile
    {
        return self::upload( $this->vttFile( $text ) , $error ) ;
    }

    /**
     * Writes subtitles in the directory of the test.
     */
    private function vttFile( string $text ) :string
    {
        $file = $this->work . '/' . bin2hex( random_bytes( 4 ) ) . '.vtt' ;

        file_put_contents( $file , "WEBVTT\n\n00:01.000 --> 00:04.000\n" . $text . "\n" ) ;

        return $file ;
    }

    /**
     * Subtitles during whose reception something else happens : what another request does between the reading of the record
     * and its writing.
     */
    private function vttDuring( Closure $happens ) :UploadedFile
    {
        $file = new class( $this->vttFile( 'Bonjour' ) ) extends UploadedFile
        {
            /**
             * What happens once the file is received.
             */
            public ?Closure $happens = null ;

            public function moveTo( $targetPath ) :void
            {
                parent::moveTo( $targetPath ) ;

                if ( $this->happens !== null )
                {
                    ( $this->happens )() ;
                }
            }
        } ;

        $file->happens = $happens ;

        return $file ;
    }

    // ------------------------------------------------------------------ given, replaced, taken away

    public function testAVideoIsGivenItsSubtitles() :void
    {
        $before   = self::temporaries() ;
        $key      = $this->sent( $this->mp4() ) ;
        $response = $this->give( $key , $this->vtt() ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;

        $subtitles = $this->subtitles( $key ) ;

        $this->assertCount( 1 , $subtitles ) ;
        $this->assertSame( [ FileMimeType::VTT , self::FRENCH , 'Français' ] , [ $subtitles[ 0 ]->encodingFormat , $subtitles[ 0 ]->inLanguage , $subtitles[ 0 ]->name ] ) ;
        $this->assertContains( $subtitles[ 0 ]->sha256 , $this->files() ) ;
        $this->assertCount( 2 , $this->files() , 'the video and its subtitles' ) ;
        $this->assertSame( $before , self::temporaries() ) ;
    }

    public function testTheAnswerIsTheRecordWithItsSubtitles() :void
    {
        $key = $this->sent( $this->mp4() ) ;

        $this->records->update( [ Arango::VALUE => $key , Arango::DOC => [ Schema::CONTENT_URL => 'https://api.example.org/medias/' . $key . '/content' ] ] ) ;

        $result    = self::json( $this->give( $key , $this->vtt() ) )[ Output::RESULT ] ?? null ;
        $subtitles = is_array( $result ) ? $result[ MediaProp::SUBTITLES ] ?? null : null ;

        $this->assertIsArray( $result ) ;
        $this->assertIsArray( $subtitles ) ;
        $this->assertSame( $key , $result[ Schema::_KEY ] ?? null ) ;
        $this->assertArrayNotHasKey( MediaProp::COMPANIONS , $result ) ;
        $this->assertSame( [ 'Français' => self::FRENCH ] , array_column( $subtitles , Schema::IN_LANGUAGE , Schema::NAME ) ) ;

        // The address it gives opens the file, and is kept for good.
        $address = array_column( $subtitles , Schema::CONTENT_URL )[ 0 ] ?? null ;

        $this->assertIsString( $address ) ;

        parse_str( (string) parse_url( $address , PHP_URL_QUERY ) , $query ) ;

        $response = $this->content( $key , $query ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
        $this->assertSame( 'private, max-age=31536000, immutable' , $response->getHeaderLine( HttpHeader::CACHE_CONTROL ) ) ;
    }

    public function testALanguageIsReplacedAndTheOthersStay() :void
    {
        $key = $this->sent( $this->mp4() ) ;

        $this->give( $key , $this->vtt() ) ;
        $this->give( $key , $this->vtt( 'Hello' ) , [ Schema::IN_LANGUAGE => self::ENGLISH ] ) ;

        $first = $this->languages( $key ) ;

        $this->assertSame( [ self::FRENCH , self::ENGLISH ] , array_keys( $first ) ) ;
        $this->assertSame( HttpStatusCode::OK , $this->give( $key , $this->vtt( 'Bonsoir' ) , [ Schema::IN_LANGUAGE => 'FR' , Schema::NAME => 'Version relue' ] )->getStatusCode() ) ;

        $second = $this->languages( $key ) ;

        $this->assertSame( [ self::ENGLISH , self::FRENCH ] , array_keys( $second ) ) ;
        $this->assertSame( $first[ self::ENGLISH ] , $second[ self::ENGLISH ] ) ;
        $this->assertNotSame( $first[ self::FRENCH ] , $second[ self::FRENCH ] ) ;
        $this->assertSame( 'Version relue' , $this->subtitles( $key )[ 1 ]->name ) ;
        $this->assertNotContains( $first[ self::FRENCH ] , $this->files() , 'the former ones are erased' ) ;
        $this->assertCount( 3 , $this->files() ) ;
    }

    public function testTheSameSubtitlesSentAgainAreKept() :void
    {
        $key = $this->sent( $this->mp4() ) ;

        $this->give( $key , $this->vtt() ) ;

        $this->assertSame( HttpStatusCode::OK , $this->give( $key , $this->vtt() )->getStatusCode() ) ;
        $this->assertContains( $this->languages( $key )[ self::FRENCH ] ?? null , $this->files() ) ;
    }

    public function testALanguageIsTakenAwayAndTheOthersStay() :void
    {
        $key = $this->sent( $this->mp4() ) ;

        $this->give( $key , $this->vtt() ) ;
        $this->give( $key , $this->vtt( 'Olá' ) , [ Schema::IN_LANGUAGE => self::PORTUGUESE ] ) ;

        $portuguese = $this->languages( $key )[ self::PORTUGUESE ] ;

        $this->assertSame( HttpStatusCode::NO_CONTENT , $this->takeAway( $key , 'pt-br' )->getStatusCode() , 'another spelling' ) ;
        $this->assertSame( [ self::FRENCH ] , array_keys( $this->languages( $key ) ) ) ;
        $this->assertNotContains( $portuguese , $this->files() ) ;

        $files = $this->files() ;

        $this->assertSame( HttpStatusCode::NO_CONTENT , $this->takeAway( $key , 'de'     )->getStatusCode() , 'a language it does not have' ) ;
        $this->assertSame( HttpStatusCode::NO_CONTENT , $this->takeAway( $key , 'french' )->getStatusCode() , 'not a language' ) ;
        $this->assertSame( [ [ self::FRENCH ] , $files ] , [ array_keys( $this->languages( $key ) ) , $this->files() ] ) ;
    }

    public function testSubtitlesAnotherVideoHoldsStay() :void
    {
        $one = $this->sent( $this->mp4() ) ;
        $two = $this->sent( $this->mp4( 'other' ) ) ;

        $this->give( $one , $this->vtt() ) ;
        $this->give( $two , $this->vtt() ) ;
        $this->takeAway( $one , self::FRENCH ) ;

        $this->assertSame( [] , $this->languages( $one ) ) ;
        $this->assertContains( $this->languages( $two )[ self::FRENCH ] ?? null , $this->files() ) ;
    }

    public function testThePictureAndTheSubtitlesDoNotEraseEachOther() :void
    {
        $key = $this->sent( $this->mp4() ) ;

        $this->give( $key , $this->vtt() ) ;

        $this->assertSame( HttpStatusCode::OK , $this->givePicture( $key , self::upload( $this->png() ) )->getStatusCode() ) ;

        $this->give( $key , $this->vtt( 'Hello' ) , [ Schema::IN_LANGUAGE => self::ENGLISH ] ) ;
        $this->takeAway( $key , self::FRENCH ) ;

        $roles = array_map( static fn( MediaCompanion $companion ) :string => $companion->role , MediaCompanion::of( (object) $this->records->find( $key ) ) ) ;

        $this->assertSame( [ MediaCompanionRole::THUMBNAIL , MediaCompanionRole::SUBTITLE ] , $roles ) ;
        $this->assertCount( 3 , $this->files() ) ;
    }

    // ------------------------------------------------------------------ read

    public function testTheSubtitlesOfALanguageAreRead() :void
    {
        $key = $this->sent( $this->mp4() ) ;

        $this->records->update( [ Arango::VALUE => $key , Arango::DOC => [ Schema::NAME => 'visite.mp4' ] ] ) ;
        $this->give( $key , $this->vtt() ) ;
        $this->give( $key , $this->vtt( 'Olá' ) , [ Schema::IN_LANGUAGE => self::PORTUGUESE ] ) ;

        $french     = $this->content( $key , [ MediaQuery::SUBTITLE => self::FRENCH ] , self::READER ) ;
        $portuguese = $this->content( $key , [ MediaQuery::SUBTITLE => 'pt-br' ] ) ;

        $this->assertSame( [ HttpStatusCode::OK , FileMimeType::VTT ] , [ $french->getStatusCode() , $french->getHeaderLine( HttpHeader::CONTENT_TYPE ) ] , 'who reads the video reads them' ) ;
        $this->assertStringContainsString( 'Bonjour' , (string) $french->getBody() ) ;
        $this->assertStringContainsString( 'filename="visite.fr.vtt"' , $french->getHeaderLine( HttpHeader::CONTENT_DISPOSITION ) ) ;
        $this->assertSame( '"' . $this->languages( $key )[ self::FRENCH ] . '"' , $french->getHeaderLine( HttpHeader::ETAG ) ) ;
        $this->assertSame( 'private, no-cache' , $french->getHeaderLine( HttpHeader::CACHE_CONTROL ) , 'without its version' ) ;
        $this->assertStringContainsString( 'Olá' , (string) $portuguese->getBody() ) ;
        $this->assertSame( FileMimeType::MP4 , $this->content( $key , [] )->getHeaderLine( HttpHeader::CONTENT_TYPE ) , 'the video stays itself' ) ;
    }

    public function testAnotherVersionStillSendsTheFileAndIsCheckedAgain() :void
    {
        $key = $this->sent( $this->mp4() ) ;

        $this->give( $key , $this->vtt() ) ;

        foreach ( [ '0000000000000000' , [ '0' ] ] as $version )
        {
            $response = $this->content( $key , [ MediaQuery::SUBTITLE => self::FRENCH , MediaQuery::VERSION => $version ] ) ;

            $this->assertSame( [ HttpStatusCode::OK , 'private, no-cache' ] , [ $response->getStatusCode() , $response->getHeaderLine( HttpHeader::CACHE_CONTROL ) ] ) ;
        }
    }

    public function testTheHashTheReaderHoldsAnswersNotModified() :void
    {
        $key = $this->sent( $this->mp4() ) ;

        $this->give( $key , $this->vtt() ) ;

        $response = $this->content( $key , [ MediaQuery::SUBTITLE => self::FRENCH ] , etag : '"' . $this->languages( $key )[ self::FRENCH ] . '"' ) ;

        $this->assertSame( [ HttpStatusCode::NOT_MODIFIED , '' ] , [ $response->getStatusCode() , (string) $response->getBody() ] ) ;
    }

    public function testALanguageTheVideoDoesNotHaveIsNotFound() :void
    {
        $key = $this->sent( $this->mp4() ) ;

        $this->give( $key , $this->vtt() ) ;

        foreach ( [ self::ENGLISH , 'french' , '' , [ self::FRENCH ] ] as $language )
        {
            $this->assertSame( HttpStatusCode::NOT_FOUND , $this->content( $key , [ MediaQuery::SUBTITLE => $language ] )->getStatusCode() ) ;
        }

        $this->assertSame( HttpStatusCode::NOT_FOUND , $this->content( $key , [ MediaQuery::SUBTITLE => self::FRENCH ] , [] )->getStatusCode() , 'who does not read the video' ) ;
    }

    public function testSubtitlesMissingInTheStorageAreAFailure() :void
    {
        $key = $this->sent( $this->mp4() ) ;

        $this->give( $key , $this->vtt() ) ;

        new DiskStorage( $this->root )->delete( $this->languages( $key )[ self::FRENCH ] ) ;

        $this->assertSame( HttpStatusCode::INTERNAL_SERVER_ERROR , $this->content( $key , [ MediaQuery::SUBTITLE => self::FRENCH ] )->getStatusCode() ) ;
        $this->assertSame( HttpStatusCode::OK , $this->content( $key , [] )->getStatusCode() , 'the video is not at fault' ) ;
    }

    // ------------------------------------------------------------------ at the same instant

    public function testTwoLanguagesSentAtTheSameInstantAreBothKept() :void
    {
        $key    = $this->sent( $this->mp4() ) ;
        $during = $this->vttDuring( function() use ( $key ) :void
        {
            $this->give( $key , $this->vtt( 'Hello' ) , [ Schema::IN_LANGUAGE => self::ENGLISH ] ) ;
        } ) ;

        $this->assertSame( HttpStatusCode::OK , $this->give( $key , $during )->getStatusCode() ) ;
        $this->assertSame( [ self::ENGLISH , self::FRENCH ] , array_keys( $this->languages( $key ) ) ) ;
    }

    public function testTheSameLanguageSentAtTheSameInstantLeavesNoFileBehind() :void
    {
        $key    = $this->sent( $this->mp4() ) ;
        $during = $this->vttDuring( function() use ( $key ) :void
        {
            $this->give( $key , $this->vtt( 'Bonsoir' ) ) ;
        } ) ;

        $this->give( $key , $during ) ;

        $this->assertCount( 1 , $this->subtitles( $key ) ) ;
        $this->assertCount( 2 , $this->files() , 'the file written in between is erased too' ) ;
    }

    public function testAVideoErasedMeanwhileKeepsNothing() :void
    {
        $key    = $this->sent( $this->mp4() ) ;
        $files  = $this->files() ;
        $during = $this->vttDuring( function() :void
        {
            $this->records->records = [] ;
        } ) ;

        $this->assertSame( HttpStatusCode::NOT_FOUND , $this->give( $key , $during )->getStatusCode() ) ;
        $this->assertSame( $files , $this->files() , 'the subtitles are not left alone in the storage' ) ;
    }

    // ------------------------------------------------------------------ refused

    public function testSubtitlesThatCannotBeUsedLeaveTheFormerOnes() :void
    {
        $before = self::temporaries() ;
        $key    = $this->sent( $this->mp4() ) ;

        $this->give( $key , $this->vtt() ) ;

        $kept    = [ $this->languages( $key ) , $this->files() ] ;
        $refused = [ HttpStatusCode::UNPROCESSABLE_ENTITY , MediaRejection::SUBTITLE ] ;

        $this->assertSame( $refused , self::refusal( $this->give( $key , self::upload( $this->pdf() ) ) ) , 'not subtitles' ) ;
        $this->assertSame( $refused , self::refusal( $this->give( $key , $this->vtt( 'Hello' ) , [] ) ) , 'without a language' ) ;
        $this->assertSame( $refused , self::refusal( $this->give( $key , $this->vtt( 'Hello' ) , [ Schema::IN_LANGUAGE => [ self::FRENCH ] ] ) ) , 'a list of languages' ) ;
        $this->assertSame( [ HttpStatusCode::UNPROCESSABLE_ENTITY , null ] , self::refusal( $this->give( $key , null ) ) , 'no file' ) ;
        $this->assertSame( HttpStatusCode::PAYLOAD_TOO_LARGE , $this->give( $key , $this->vtt( 'Hello' , UPLOAD_ERR_INI_SIZE ) )->getStatusCode() ) ;
        $this->assertSame( $kept , [ $this->languages( $key ) , $this->files() ] ) ;
        $this->assertSame( $before , self::temporaries() ) ;
    }

    public function testOnlyAVideoKeptHereTakesSubtitles() :void
    {
        $embedded = $this->sent( $this->mp4() ) ;

        $this->records->update( [ Arango::VALUE => $embedded , Arango::DOC => [ MediaProp::NATURE => MediaNature::EMBEDDED ] ] ) ;

        foreach ( [ 'an image' => $this->sent( $this->png() ) , 'a PDF' => $this->sent( $this->pdf() ) , 'a video of another site' => $embedded ] as $label => $key )
        {
            $this->assertSame( [ HttpStatusCode::UNPROCESSABLE_ENTITY , MediaRejection::SUBTITLE ] , self::refusal( $this->give( $key , $this->vtt() ) ) , $label ) ;
            $this->assertSame( [] , $this->subtitles( $key ) , $label ) ;
        }
    }

    public function testAVideoHasSoManyLanguagesAtMost() :void
    {
        $key       = $this->sent( $this->mp4() ) ;
        $languages = array_map( static fn( int $index ) :string => 'a' . chr( ord( 'a' ) + $index ) , range( 0 , MediaSubtitler::MAX_LANGUAGES - 1 ) ) ;

        $this->records->update
        ([
            Arango::VALUE => $key ,
            Arango::DOC   => [ MediaProp::COMPANIONS => array_map( static fn( string $language ) :array => new MediaCompanion( MediaCompanionRole::SUBTITLE , hash( 'sha256' , $language ) , inLanguage : $language )->toArray() , $languages ) ] ,
        ]) ;

        $this->assertSame( [ HttpStatusCode::UNPROCESSABLE_ENTITY , MediaRejection::SUBTITLE ] , self::refusal( $this->give( $key , $this->vtt() ) ) ) ;
        $this->assertSame( HttpStatusCode::OK , $this->give( $key , $this->vtt() , [ Schema::IN_LANGUAGE => $languages[ 0 ] ] )->getStatusCode() , 'one it has is replaced' ) ;
        $this->assertCount( MediaSubtitler::MAX_LANGUAGES , $this->subtitles( $key ) ) ;
    }

    public function testOnlyWhoMayChangeTheVideoChangesItsSubtitles() :void
    {
        $key = $this->sent( $this->mp4() ) ;

        $this->give( $key , $this->vtt() ) ;
        $this->records->update( [ Arango::VALUE => $key , Arango::DOC => [ Schema::OWNER => 'other' , Schema::AUTHOR => 'other' ] ] ) ;

        $kept = $this->languages( $key ) ;

        $this->assertSame( [ HttpStatusCode::FORBIDDEN , HttpStatusCode::FORBIDDEN ] , $this->statuses( $key , self::READER ) , 'who reads it only' ) ;
        $this->assertSame( [ HttpStatusCode::NOT_FOUND , HttpStatusCode::NOT_FOUND ] , $this->statuses( $key , [] ) , 'who does not read it' ) ;

        $this->records->update( [ Arango::VALUE => $key , Arango::DOC => [ MediaProp::TRASHED => '2027-01-10T08:00:00Z' ] ] ) ;

        $this->assertSame( [ HttpStatusCode::NOT_FOUND , HttpStatusCode::NOT_FOUND ] , $this->statuses( $key , self::MANAGER ) , 'in the trash' ) ;
        $this->assertSame( $kept , $this->languages( $key ) ) ;
    }

    public function testSubtitlesNeedTheirKeeper() :void
    {
        $this->expectException( LogicException::class ) ;

        $this->controller( self::MANAGER )->postSubtitle( $this->request( HttpMethod::POST , '/medias/1/subtitles' ) , $this->response() , [ Schema::ID => '1' ] ) ;
    }
}
