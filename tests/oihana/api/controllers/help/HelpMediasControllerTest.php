<?php

namespace tests\oihana\api\controllers\help ;

use Imagick ;
use InvalidArgumentException ;

use oihana\api\controllers\help\HelpController ;
use oihana\api\controllers\help\HelpGuidesController ;
use oihana\api\controllers\help\HelpMediasController ;
use oihana\api\controllers\help\HelpRevisionsController ;
use oihana\api\help\HelpInput ;
use oihana\api\help\HelpReader ;
use oihana\arango\models\Documents ;
use oihana\auth\CapabilityEnforcerInterface ;
use oihana\auth\PermissionSubjectResolverInterface ;
use oihana\medias\enums\MediaRejection ;
use oihana\medias\MediaCopier ;

use PHPUnit\Framework\Attributes\CoversClass ;

use Psr\Http\Message\ResponseInterface as Response ;

use tests\oihana\api\controllers\ControllerContainer ;
use tests\oihana\api\help\HelpMediasTestCase ;
use tests\oihana\api\medias\MediaCopiesModel ;

/**
 * The images of the help guides through the routes. Marie writes the guides, and reads the catalogue `help` ; Paul reads the guides,
 * and no catalogue.
 *
 * @package tests\oihana\api\controllers\help
 * @author  Marc Alcaraz
 */
#[CoversClass( HelpController::class )]
#[CoversClass( HelpGuidesController::class )]
#[CoversClass( HelpMediasController::class )]
#[CoversClass( HelpRevisionsController::class )]
final class HelpMediasControllerTest extends HelpMediasTestCase
{
    public function testAnImageFollowsItsGuide() :void
    {
        $created = $this->call( HelpGuidesController::class , 'post' , 'marie' , body : [ 'name' => self::GUIDE , 'about' => 'selling' , ...self::says( '1' ) ] ) ;

        $this->assertSame( 201 , $created->getStatusCode() ) ;
        $this->assertSame( [ 404 , 200 ] , $this->statuses( '1' ) ) ;

        $this->publish() ;
        $this->assertSame( [ 200 , 200 ] , $this->statuses( '1' ) ) ;

        $this->register->unpublish( self::GUIDE , 'marie' ) ;
        $this->assertSame( [ 404 , 200 ] , $this->statuses( '1' ) ) ;

        // Never one the guide does not name, even for who reads its catalogue.
        $this->assertSame( [ 404 , 404 ] , $this->statuses( '2' ) ) ;
        $this->assertSame( [ 404 , 404 ] , $this->statuses( '' ) ) ;
        $this->assertSame( 404 , $this->file( '1' , 'marie' , guide : 'unknown' )->getStatusCode() ) ;
    }

    public function testAnImageThrownAwayIsNotFound() :void
    {
        $this->online( '1' ) ;

        $this->records->records[ 0 ][ 'trashed' ] = '2030-01-01T00:00:00Z' ;

        $this->assertSame( [ 404 , 404 ] , $this->statuses( '1' ) ) ;
    }

    public function testTheAddressesOfAGuideAreThoseOfTheRoute() :void
    {
        $this->online( '1' , '4' ) ;

        [ $image , $drawing ] = self::json( $this->call( HelpGuidesController::class , 'get' , 'paul' ) )[ 'result' ][ 'medias' ] ;

        $copy = $this->follow( $image[ 'thumbnail' ][ 0 ][ 'contentUrl' ] ) ;

        $this->assertSame( [ 200 , 'private, max-age=31536000, immutable' ] , [ $copy->getStatusCode() , $copy->getHeaderLine( 'Cache-Control' ) ] ) ;
        $this->assertSame( 5 , self::widthOf( $copy ) ) ;

        // Without a size, the largest copy : never the file that was sent.
        $largest = $this->follow( $image[ 'contentUrl' ] ) ;

        $this->assertSame( [ 200 , 10 ] , [ $largest->getStatusCode() , self::widthOf( $largest ) ] ) ;

        $svg = $this->follow( $drawing[ 'contentUrl' ] ) ;

        $this->assertSame( [ 200 , 'image/svg+xml' , 'private, max-age=31536000, immutable' ] , [ $svg->getStatusCode() , $svg->getHeaderLine( 'Content-Type' ) , $svg->getHeaderLine( 'Cache-Control' ) ] ) ;
        $this->assertStringContainsString( '<svg' , (string) $svg->getBody() ) ;
    }

    public function testASizeThatDoesNotExistIsRefused() :void
    {
        $this->online( '1' ) ;

        $refused = $this->file( '1' , 'paul' , [ 'size' => 'huge' ] ) ;

        $this->assertSame( [ 422 , MediaRejection::UNKNOWN_SIZE ] , [ $refused->getStatusCode() , self::json( $refused )[ 'reason' ] ] ) ;
        $this->assertNull( $this->helpController( HelpMediasController::class )->get( $this->request( 'GET' , '/help' , 'paul' ) ) ) ;
    }

    public function testAnImageThatIsRefusedTellsWhichAndWhy() :void
    {
        $this->online( '1' ) ;

        $patch = fn( string $who , string ...$medias ) :Response => $this->call( HelpRevisionsController::class , 'patchDraft' , $who , body : self::says( ...$medias ) ) ;

        $unknown = $patch( 'marie' , '1' , '404' ) ;
        $full    = $patch( 'marie' , '1' , '2' , '3' , '4' ) ;
        $closed  = $patch( 'paul'  , '1' , '2' ) ;
        $created = $this->call( HelpGuidesController::class , 'post' , 'marie' , body : [ 'name' => 'x' , 'about' => 'selling' , ...self::says( '5' ) ] ) ;

        $told = static fn( Response $response ) :array => [ $response->getStatusCode() , ...array_intersect_key( self::json( $response ) , array_flip( [ 'reason' , 'property' , 'media' ] ) ) ] ;

        $this->assertEquals( [ 422 , 'reason' => MediaRejection::UNKNOWN_MEDIA , 'property' => 'medias' , 'media' => '404' ] , $told( $unknown ) ) ;
        $this->assertEquals( [ 422 , 'reason' => MediaRejection::PROPERTY_FULL , 'property' => 'medias'                    ] , $told( $full    ) ) ;
        $this->assertEquals( [ 422 , 'reason' => MediaRejection::UNKNOWN_MEDIA , 'property' => 'medias' , 'media' => '2'   ] , $told( $closed  ) ) ;
        $this->assertEquals( [ 422 , 'reason' => MediaRejection::UNKNOWN_MEDIA , 'property' => 'medias' , 'media' => '5'   ] , $told( $created ) ) ;

        $this->assertNull( $this->guides->rows[ self::GUIDE ][ 'draft' ] ) ;
        $this->assertSame( 200 , $patch( 'marie' , '1' , '2' )->getStatusCode() ) ;
    }

    public function testTheControllerNeedsWhatReadsAFile() :void
    {
        $reader  = new HelpReader( $this->guides , $this->revisions , 'users.model' , 'fr' ) ;
        $refused = 0 ;

        foreach( [ [ HelpMediasController::COPIER => null ] , [ HelpMediasController::STORAGES => null ] , [ HelpController::READER => $reader ] ] as $options )
        {
            try
            {
                $this->helpController( HelpMediasController::class , $options ) ;
            }
            catch( InvalidArgumentException )
            {
                $refused++ ;
            }
        }

        $this->assertSame( 3 , $refused ) ;
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    /**
     * Calls a route of the guide.
     *
     * @param class-string<HelpController> $class
     * @param array<string, string>        $args
     * @param array<string, mixed>|null    $body
     * @param array<string, string>        $query
     */
    private function call( string $class , string $method , string $who , array $args = [] , ?array $body = null , array $query = [] ) :Response
    {
        $request = $this->request( 'GET' , 'https://api.example.org/help' , $who )->withQueryParams( $query )->withParsedBody( $body ) ;

        return $this->helpController( $class )->{ $method }( $request , $this->response() , [ 'id' => self::GUIDE , ...$args ] ) ;
    }

    /**
     * Builds a controller of the guides.
     *
     * @param class-string<HelpController> $class
     * @param array<string, mixed>         $options
     */
    private function helpController( string $class , array $options = [] ) :HelpController
    {
        $enforcer = $this->createStub( CapabilityEnforcerInterface::class ) ;
        $resolver = $this->createStub( PermissionSubjectResolverInterface::class ) ;
        $users    = static::getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'get' ])->getStub() ;

        $enforcer->method( 'enforceObjectAction' )->willReturnCallback( static fn( string $who ) :bool => $who === 'marie' ) ;
        $enforcer->method( 'has' )->willReturnCallback( static fn( string $who , string $object , string $capability ) :bool => [ $who , $object , $capability ] === [ 'marie' , '/medias' , 'catalogue.help' ] ) ;
        $resolver->method( 'resolve' )->willReturn( [ 'object' => '/help/:id/draft' , 'action' => 'GET' ] ) ;
        $users->method( 'get' )->willReturnCallback( static fn( array $init ) :object => (object) [ '_key' => $init[ 'value' ] , 'roles' => [] ] ) ;

        return new $class
        (
            ControllerContainer::create( [ CapabilityEnforcerInterface::class => $enforcer , PermissionSubjectResolverInterface::class => $resolver ] ) ,
            [
                HelpController::INPUT          => new HelpInput( [ 'fr' , 'en' ] , medias : true ) ,
                HelpController::LANGUAGES      => [ 'fr' , 'en' ] ,
                HelpController::PERMISSION     => 'help.draft:get' ,
                HelpController::READER         => $this->reader ,
                HelpController::REGISTER       => $this->register ,
                HelpController::USERS_MODEL    => $users ,
                HelpMediasController::COPIER   => new MediaCopier( $this->catalogues , $this->storages , new MediaCopiesModel() , temporary : $this->work ) ,
                HelpMediasController::STORAGES => $this->storages ,
                ...$options ,
            ]
        ) ;
    }

    /**
     * Asks for the file of a media of a guide.
     *
     * @param array<string, string> $query
     */
    private function file( string $media , string $who , array $query = [] , string $guide = self::GUIDE ) :Response
    {
        return $this->call( HelpMediasController::class , 'get' , $who , [ 'id' => $guide , 'media' => $media ] , query : $query ) ;
    }

    /**
     * Asks, as Paul, for the file an address leads to.
     */
    private function follow( string $address ) :Response
    {
        [ $path , $query ] = [ ...explode( '?' , $address ) , '' ] ;

        parse_str( $query , $params ) ;

        $this->assertStringStartsWith( self::URL . '/' . self::GUIDE . '/medias/' , $path ) ;

        return $this->file( basename( $path ) , 'paul' , $params ) ;
    }

    /**
     * Puts online a guide with some media.
     */
    private function online( string ...$medias ) :void
    {
        $this->register->create( self::GUIDE , [ 'about' => 'selling' , ...self::says( ...$medias ) ] , 'marie' ) ;
        $this->publish() ;
    }

    /**
     * Returns the status of the file of a media, for Paul then for Marie.
     *
     * @return array{int, int}
     */
    private function statuses( string $media ) :array
    {
        return [ $this->file( $media , 'paul' )->getStatusCode() , $this->file( $media , 'marie' )->getStatusCode() ] ;
    }

    /**
     * Returns the width of the image an answer holds.
     */
    private static function widthOf( Response $response ) :int
    {
        $image = new Imagick() ;

        $image->readImageBlob( (string) $response->getBody() ) ;

        return $image->getImageWidth() ;
    }
}
