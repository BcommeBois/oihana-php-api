<?php

namespace tests\oihana\api\controllers\auth ;

use InvalidArgumentException ;

use oihana\api\auth\AccountPhotos ;
use oihana\api\controllers\auth\UsersImageController ;
use oihana\api\controllers\auth\traits\AccountPhotoWriteTrait ;
use oihana\api\medias\MediaCopier ;
use oihana\api\medias\MediaPortraits ;
use oihana\api\medias\controllers\traits\MediaPortraitTrait ;
use oihana\api\medias\controllers\traits\MediaPortraitWriteTrait ;
use oihana\api\medias\enums\MediaRelation ;
use oihana\arango\enums\Arango ;
use oihana\arango\models\Documents ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\CoversTrait ;

use Psr\Http\Message\ResponseInterface as Response ;

use tests\oihana\api\auth\AccountUsersModel ;
use tests\oihana\api\controllers\ControllerContainer ;
use tests\oihana\api\medias\MediaCopiesModel ;
use tests\oihana\api\medias\PortraitTestCase ;

/**
 * Tests of {@see UsersImageController} : the photo of a user, read by anyone, changed by who stands above him.
 *
 * Lea (`u42`, key 7) calls. Paul (`u43`, key 12) is a seller of level 10.
 *
 * @package tests\oihana\api\controllers\auth
 * @author  Marc Alcaraz
 */
#[CoversClass( UsersImageController::class )]
#[CoversTrait( AccountPhotoWriteTrait::class )]
#[CoversTrait( MediaPortraitTrait::class )]
#[CoversTrait( MediaPortraitWriteTrait::class )]
final class UsersImageControllerTest extends PortraitTestCase
{
    /**
     * Builds the controller.
     *
     * @param int                $level      The level of Lea.
     * @param bool               $superadmin Whether the user whose photo changes holds the superadmin role.
     * @param AccountPhotos|null $photos     The photo of the accounts.
     */
    private function images( int $level = 100 , bool $superadmin = false , ?AccountPhotos $photos = null ) :UsersImageController
    {
        $roles = $this->createStub( Documents::class ) ;
        $users = $this->createStub( Documents::class ) ;

        $roles->method( 'get' )->willReturn( (object) [ Schema::_KEY => '1' ] ) ;

        $users->method( 'get' )->willReturnCallback
        (
            static fn( array $init = [] ) :?object => match ( $init[ Arango::VALUE ] ?? null )
            {
                '7' , 'u42' => (object) [ Schema::_KEY => '7'  , 'identifier' => 'u42' , 'roles' => [ (object) [ 'level' => $level ] ] ] ,
                '12'        => (object) [ Schema::_KEY => '12' , 'identifier' => 'u43' , 'roles' => [ (object) [ 'level' => 10     ] ] ] ,
                default     => null ,
            }
        ) ;

        return new UsersImageController
        (
            ControllerContainer::create( [ MediaPortraits::class => $this->portraits ] ) ,
            [
                UsersImageController::ACCOUNT_PHOTOS => $photos ,
                UsersImageController::CATALOGUES     => $this->catalogues ,
                UsersImageController::COPIER         => new MediaCopier( $this->catalogues , $this->storages , new MediaCopiesModel() , temporary : $this->work ) ,
                UsersImageController::ROLES_MODEL    => $roles ,
                UsersImageController::STORAGES       => $this->storages ,
                UsersImageController::USER_HAS_ROLES => new RoleBonds( $superadmin ? 1 : 0 ) ,
                UsersImageController::USERS_MODEL    => $users ,
                MediaRelation::PORTRAITS             => MediaPortraits::class ,
            ]
        ) ;
    }

    /**
     * Asks for the file of a photo.
     *
     * @param array<string, string> $query
     * @param array<string, string> $headers
     */
    private function read( string $id , array $query = [] , array $headers = [] ) :Response
    {
        $request = $this->request( 'GET' , '/users/' . $id . '/image' )->withQueryParams( $query ) ;

        foreach ( $headers as $name => $value )
        {
            $request = $request->withHeader( $name , $value ) ;
        }

        $response = $this->images()->get( $request , $this->response() , [ 'id' => $id ] ) ;

        $this->assertInstanceOf( Response::class , $response ) ;

        return $response ;
    }

    /**
     * Sends a photo, or takes it out without a file.
     */
    private function change( string $id , ?string $file = null , int $level = 100 , bool $superadmin = false ) :Response
    {
        $controller = $this->images( $level , $superadmin ) ;
        $request    = $this->request( $file === null ? 'DELETE' : 'POST' , '/users/' . $id . '/image' ) ;
        $args       = [ 'id' => $id ] ;

        $response = $file === null
                  ? $controller->delete( $request , $this->response() , $args )
                  : $controller->post( $request->withUploadedFiles( [ 'file' => self::sent( $file ) ] ) , $this->response() , $args ) ;

        $this->assertInstanceOf( Response::class , $response ) ;

        return $response ;
    }

    public function testAPhotoIsGivenThenTakenOut() :void
    {
        $response = $this->change( '12' , $this->photo() ) ;
        $image    = self::json( $response )[ 'result' ] ?? null ;

        $this->assertSame( 200 , $response->getStatusCode() , (string) $response->getBody() ) ;
        $this->assertIsArray( $image ) ;
        $this->assertSame( self::USERS . '/12/image' , $image[ 'contentUrl' ] ?? null ) ;
        $this->assertSame( '7' , $this->records->records[ 0 ][ 'author' ] ?? null , 'who sent it' ) ;
        $this->assertStringNotContainsString( 'lea-martin' , (string) json_encode( $this->records->records ) , 'the name of the file may name someone : it is not kept' ) ;

        $response = $this->change( '12' ) ;

        $this->assertSame( 200 , $response->getStatusCode() ) ;
        $this->assertArrayHasKey( 'result' , self::json( $response ) ) ;
        $this->assertNull( self::json( $response )[ 'result' ] ) ;
        $this->assertSame( 200 , $this->change( '12' )->getStatusCode() , 'taken out twice' ) ;
        $this->assertSame( [] , $this->records->records ) ;
    }

    /**
     * Lea needs a level above that of Paul, and nobody but a superadmin changes his own photo.
     */
    public function testWhoMayChangeAPhoto() :void
    {
        foreach ( [ $this->photo() , null ] as $file )
        {
            $this->assertSame( 403 , $this->change( '12' , $file , 10 )->getStatusCode() , 'the same level' ) ;
            $this->assertSame( 403 , $this->change( '12' , $file , superadmin : true )->getStatusCode() , 'a superadmin' ) ;
            $this->assertSame( 404 , $this->change( '99' , $file )->getStatusCode() , 'nobody' ) ;
        }

        $this->assertSame( [] , $this->records->records ) ;
        $this->assertSame( 200 , $this->change( '7' , $this->photo() , 10 , true )->getStatusCode() , 'his own' ) ;
    }

    /**
     * Lea takes out the photo of Paul : without this, that of his account would take its place.
     */
    public function testWhoMayLeaveThePhotoOfAnAccountAside() :void
    {
        $users   = new AccountUsersModel( [ '12' => [ '_key' => '12' ] , '7' => [ '_key' => '7' ] ] ) ;
        $photos  = new AccountPhotos( $users ) ;
        $answers = [] ;

        foreach ( [ [ '12' , 10 , false ] , [ '12' , 100 , true ] , [ '99' , 100 , false ] , [ '12' , 100 , false ] , [ '7' , 10 , true ] ] as [ $id , $level , $superadmin ] )
        {
            $request  = $this->request( 'PATCH' , '/users/' . $id . '/image' )->withParsedBody( [ 'account' => false ] ) ;
            $response = $this->images( $level , $superadmin , $photos )->patch( $request , $this->response() , [ 'id' => $id ] ) ;

            $this->assertInstanceOf( Response::class , $response ) ;

            $answers[] = $response->getStatusCode() ;
        }

        $this->assertSame( [ 403 , 403 , 404 , 200 , 200 ] , $answers , 'the same level, a superadmin, nobody, Paul, herself' ) ;
        $this->assertSame( [ [ '12' , [ 'accountImageHidden' => true ] ] , [ '7' , [ 'accountImageHidden' => true ] ] ] , $users->written ) ;
    }

    public function testAFormWithoutAPhotoIsRefused() :void
    {
        $controller = $this->images() ;
        $request    = $this->request( 'POST' , '/users/12/image' ) ;

        foreach ( [ 422 => [] , 413 => [ 'file' => self::sent( $this->photo() , UPLOAD_ERR_INI_SIZE ) ] , 415 => [ 'file' => self::sent( $this->pdf() ) ] ] as $status => $files )
        {
            $response = $controller->post( $request->withUploadedFiles( $files ) , $this->response() , [ 'id' => '12' ] ) ;

            $this->assertInstanceOf( Response::class , $response ) ;
            $this->assertSame( $status , $response->getStatusCode() , (string) $response->getBody() ) ;
        }

        $this->assertSame( [] , $this->records->records ) ;
    }

    /**
     * What the caller is told of a photo refused : why.
     */
    public function testThePhotoRefusedTellsItsReason() :void
    {
        $response = $this->change( '12' , $this->photo( width : 5 ) ) ;

        $this->assertSame( [ 422 , 'notAdmitted' ] , [ $response->getStatusCode() , self::json( $response )[ 'reason' ] ?? null ] ) ;

        $this->portraits = new MediaPortraits( $this->attacher , $this->recorder() , $this->releaser() , $this->purger() , $this->records , $this->catalogues , $this->users , self::USERS , 'portrait' ) ;

        $response = $this->change( '12' , $this->photo() ) ;

        $this->assertSame( [ 422 , 'unknownProperty' ] , [ $response->getStatusCode() , self::json( $response )[ 'reason' ] ?? null ] , 'never 404 : Paul is there' ) ;
    }

    public function testThePhotoIsReadByWhoeverAsks() :void
    {
        $this->change( '12' , $this->photo() ) ;

        foreach ( [ 'small' => 8 , 'medium' => 16 ] as $size => $width )
        {
            $response = $this->read( '12' , [ 'size' => $size ] ) ;
            $image    = getimagesizefromstring( (string) $response->getBody() ) ;

            $this->assertSame( 200 , $response->getStatusCode() , $size ) ;
            $this->assertIsArray( $image ) ;
            $this->assertSame( $width , $image[ 0 ] , $size ) ;
            $this->assertStringNotContainsString( 'public' , $response->getHeaderLine( 'Cache-Control' ) , 'for signed-in people only' ) ;
        }

        $this->assertSame( 422 , $this->read( '12' , [ 'size' => 'huge' ] )->getStatusCode() ) ;
    }

    /**
     * The file sent may hold where the photo was taken : without a size, the largest copy answers.
     */
    public function testTheFileSentIsNeverServed() :void
    {
        $this->change( '12' , $this->photo() ) ;

        $image = getimagesizefromstring( (string) $this->read( '12' )->getBody() ) ;

        $this->assertIsArray( $image ) ;
        $this->assertSame( 16 , $image[ 0 ] , 'not the 20 pixels of the file sent' ) ;
    }

    public function testAPersonWithoutAPhotoAnswersAsNobody() :void
    {
        $answers = array_map( fn( string $id ) :array => [ $this->read( $id )->getStatusCode() , (string) $this->read( $id )->getBody() ] , [ '12' , '99' ] ) ;

        $this->assertSame( 404 , $answers[ 0 ][ 0 ] ) ;
        $this->assertSame( $answers[ 0 ] , $answers[ 1 ] ) ;
    }

    public function testNothingIsAnsweredWithoutAResponse() :void
    {
        $this->assertNull( $this->images()->get( $this->request( 'GET' , '/users/12/image' ) , null , [ 'id' => '12' ] ) ) ;
    }

    public function testTheControllerNeedsWhatReadsAFile() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        new UsersImageController( ControllerContainer::create() , [ MediaRelation::PORTRAITS => $this->portraits ] ) ;
    }

    public function testTheOptionIsWhatHoldsThePhotos() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        new UsersImageController( ControllerContainer::create() , [ MediaRelation::PORTRAITS => $this->catalogues ] ) ;
    }
}
