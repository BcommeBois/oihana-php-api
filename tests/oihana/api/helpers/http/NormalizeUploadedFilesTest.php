<?php

namespace tests\oihana\api\helpers\http ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\TestCase ;

use ReflectionProperty ;

use Slim\Psr7\UploadedFile ;

use function oihana\api\helpers\http\normalizeUploadedFiles ;

/**
 * The files of a `PUT` or a `PATCH`, parsed by `request_parse_body()` in the `$_FILES`
 * structure, turned into the PSR-7 tree a controller reads.
 */
#[CoversFunction( 'oihana\api\helpers\http\normalizeUploadedFiles' )]
final class NormalizeUploadedFilesTest extends TestCase
{
    public function testASingleFileBecomesAnUploadedFile() :void
    {
        $files = normalizeUploadedFiles
        ([
            'photo' => [ 'name' => 'front.jpg' , 'type' => 'image/jpeg' , 'tmp_name' => '/tmp/phpA1' , 'error' => UPLOAD_ERR_OK , 'size' => 1024 , 'full_path' => 'front.jpg' ] ,
        ]) ;

        $photo = $files[ 'photo' ] ?? null ;

        $this->assertInstanceOf( UploadedFile::class , $photo ) ;
        $this->assertSame( 'front.jpg'  , $photo->getClientFilename()  ) ;
        $this->assertSame( 'image/jpeg' , $photo->getClientMediaType() ) ;
        $this->assertSame( 1024         , $photo->getSize()            ) ;
        $this->assertSame( UPLOAD_ERR_OK , $photo->getError()          ) ;
        $this->assertSame( '/tmp/phpA1' , $photo->getFilePath()        ) ;
    }

    /**
     * 🚨 A file not created as a SAPI upload is moved with `rename()`, without the check of
     * `move_uploaded_file()` that the path really is an upload of this request.
     */
    public function testEveryFileIsASapiUpload() :void
    {
        $files = normalizeUploadedFiles
        ([
            'photo' => [ 'name' => 'front.jpg' , 'type' => 'image/jpeg' , 'tmp_name' => '/tmp/phpA1' , 'error' => UPLOAD_ERR_OK , 'size' => 1024 ] ,
        ]) ;

        $this->assertTrue( new ReflectionProperty( UploadedFile::class , 'sapi' )->getValue( $files[ 'photo' ] ) ) ;
    }

    public function testAListFieldBecomesAListOfFiles() :void
    {
        $files = normalizeUploadedFiles
        ([
            'photos' =>
            [
                'name'     => [ 'front.jpg'  , 'back.jpg'   ] ,
                'type'     => [ 'image/jpeg' , 'image/jpeg' ] ,
                'tmp_name' => [ '/tmp/phpA1' , '/tmp/phpB2' ] ,
                'error'    => [ UPLOAD_ERR_OK , UPLOAD_ERR_OK ] ,
                'size'     => [ 1024 , 2048 ] ,
            ] ,
        ]) ;

        $photos = $files[ 'photos' ] ?? null ;

        $this->assertIsArray( $photos ) ;
        $this->assertCount( 2 , $photos ) ;
        $this->assertInstanceOf( UploadedFile::class , $photos[ 0 ] ) ;
        $this->assertInstanceOf( UploadedFile::class , $photos[ 1 ] ) ;
        $this->assertSame( 'front.jpg' , $photos[ 0 ]->getClientFilename() ) ;
        $this->assertSame( 'back.jpg'  , $photos[ 1 ]->getClientFilename() ) ;
        $this->assertSame( 2048        , $photos[ 1 ]->getSize()           ) ;
    }

    public function testNamedKeysAreKept() :void
    {
        $files = normalizeUploadedFiles
        ([
            'sides' =>
            [
                'name'     => [ 'front' => 'front.jpg'  , 'back' => 'back.jpg'   ] ,
                'type'     => [ 'front' => 'image/jpeg' , 'back' => 'image/jpeg' ] ,
                'tmp_name' => [ 'front' => '/tmp/phpA1' , 'back' => '/tmp/phpB2' ] ,
                'error'    => [ 'front' => UPLOAD_ERR_OK , 'back' => UPLOAD_ERR_OK ] ,
                'size'     => [ 'front' => 1024 , 'back' => 2048 ] ,
            ] ,
        ]) ;

        $sides = $files[ 'sides' ] ?? null ;

        $this->assertIsArray( $sides ) ;
        $this->assertSame( [ 'front' , 'back' ] , array_keys( $sides ) ) ;
        $this->assertInstanceOf( UploadedFile::class , $sides[ 'back' ] ) ;
        $this->assertSame( 'back.jpg' , $sides[ 'back' ]->getClientFilename() ) ;
    }

    public function testNestedFieldsAreUnfoldedAtAnyDepth() :void
    {
        $files = normalizeUploadedFiles
        ([
            'gallery' =>
            [
                'name'     => [ 0 => [ 'photo' => 'front.jpg'  ] ] ,
                'type'     => [ 0 => [ 'photo' => 'image/jpeg' ] ] ,
                'tmp_name' => [ 0 => [ 'photo' => '/tmp/phpA1' ] ] ,
                'error'    => [ 0 => [ 'photo' => UPLOAD_ERR_OK ] ] ,
                'size'     => [ 0 => [ 'photo' => 1024 ] ] ,
            ] ,
        ]) ;

        $photo = $files[ 'gallery' ][ 0 ][ 'photo' ] ?? null ;

        $this->assertInstanceOf( UploadedFile::class , $photo ) ;
        $this->assertSame( 'front.jpg' , $photo->getClientFilename() ) ;
    }

    /**
     * An empty file field still reaches the controller, carrying its error : the controller
     * tells « no file sent » from « no such field ».
     */
    public function testAFileInErrorKeepsItsError() :void
    {
        $files = normalizeUploadedFiles
        ([
            'photo' => [ 'name' => '' , 'type' => '' , 'tmp_name' => '' , 'error' => UPLOAD_ERR_NO_FILE , 'size' => 0 ] ,
        ]) ;

        $photo = $files[ 'photo' ] ?? null ;

        $this->assertInstanceOf( UploadedFile::class , $photo ) ;
        $this->assertSame( UPLOAD_ERR_NO_FILE , $photo->getError() ) ;
    }

    public function testAnErrorThatIsNotAnIntegerReadsAsNoFile() :void
    {
        $files = normalizeUploadedFiles
        ([
            'photo' => [ 'name' => 'front.jpg' , 'tmp_name' => '/tmp/phpA1' , 'error' => 'broken' ] ,
        ]) ;

        $photo = $files[ 'photo' ] ?? null ;

        $this->assertInstanceOf( UploadedFile::class , $photo ) ;
        $this->assertSame( UPLOAD_ERR_NO_FILE , $photo->getError() ) ;
        $this->assertNull( $photo->getClientMediaType() ) ;
        $this->assertNull( $photo->getSize() ) ;
    }

    public function testAnEntryThatIsNotAnArrayIsSkipped() :void
    {
        $this->assertSame( [] , normalizeUploadedFiles( [ 'photo' => 'front.jpg' ] ) ) ;
    }

    public function testNoFileGivesAnEmptyTree() :void
    {
        $this->assertSame( [] , normalizeUploadedFiles( [] ) ) ;
    }

    public function testATreeAlreadyUnfoldedIsWalkedAsItIs() :void
    {
        $files = normalizeUploadedFiles
        ([
            'sides' =>
            [
                'front' => [ 'name' => 'front.jpg' , 'type' => 'image/jpeg' , 'tmp_name' => '/tmp/phpA1' , 'error' => UPLOAD_ERR_OK , 'size' => 1024 ] ,
            ] ,
        ]) ;

        $front = $files[ 'sides' ][ 'front' ] ?? null ;

        $this->assertInstanceOf( UploadedFile::class , $front ) ;
        $this->assertSame( 'front.jpg' , $front->getClientFilename() ) ;
    }
}
