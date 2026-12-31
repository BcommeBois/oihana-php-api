<?php

namespace tests\oihana\api\controllers\contact ;

use InvalidArgumentException ;
use RuntimeException ;

use oihana\api\contact\ContactImage ;
use oihana\api\contact\ContactInput ;
use oihana\api\contact\ContactMailer ;
use oihana\api\controllers\contact\ContactController ;
use oihana\enums\http\RequestAttribute ;
use oihana\medias\enums\MediaScanVerdict ;
use oihana\medias\MediaScan ;
use oihana\middleware\rateLimit\InMemoryRateLimitStore ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\RequiresPhpExtension ;
use PHPUnit\Framework\TestCase ;

use Psr\Http\Message\ResponseInterface ;

use Slim\Psr7\Factory\ServerRequestFactory ;
use Slim\Psr7\Response ;

use Symfony\Component\Mailer\Exception\TransportException ;

use tests\oihana\api\contact\ContactAccounts ;
use tests\oihana\api\contact\ContactMailbox ;
use tests\oihana\api\contact\ContactPictureTrait ;
use tests\oihana\api\contact\ContactScanner ;
use tests\oihana\api\contact\ContactUpload ;
use tests\oihana\api\controllers\ControllerContainer ;

/**
 * The route that writes to the administrators : one mail leaves, or none, and the answer tells the truth.
 *
 * @package tests\oihana\api\controllers\contact
 * @author  Marc Alcaraz
 */
#[CoversClass( ContactController::class )]
#[RequiresPhpExtension( 'imagick' )]
final class ContactControllerTest extends TestCase
{
    use ContactPictureTrait ;

    protected function setUp() :void
    {
        $this->box      = new ContactMailbox() ;
        $this->scanner  = new ContactScanner() ;
        $this->accounts = new ContactAccounts
        ([
            'sub-alice' => (object) [ '_key' => '42' , 'email' => 'alice@example.com' , 'givenName' => 'Alice' , 'familyName' => 'Durand' ] ,
            'sub-paul'  => (object) [ '_key' => '43' , 'email' => 'paul@example.com'  , 'givenName' => 'Paul'  , 'familyName' => 'Martin' ] ,
        ]) ;

        $this->options =
        [
            ContactController::COUNTERS    => new InMemoryRateLimitStore() ,
            ContactController::IMAGE       => new ContactImage( $this->scanner ) ,
            ContactController::INPUT       => new ContactInput( [ 'fr' , 'en' ] ) ,
            ContactController::MAILER      => $this->mailer( [ 'help@example.org' ] ) ,
            ContactController::USERS_MODEL => $this->accounts ,
        ] ;
    }

    private const array BODY = [ 'kind' => 'problem' , 'message' => 'Bonjour' ] ;

    private ContactAccounts $accounts ;

    private ContactMailbox $box ;

    /**
     * The options of the controller.
     *
     * @var array<string, mixed>
     */
    private array $options ;

    private ContactScanner $scanner ;

    public function testAMessageLeavesWithTheNameOfItsAccount() :void
    {
        $response = $this->post( [ ...self::BODY , 'lang' => 'fr' , 'context' => [ 'page' => '/help' ] ] ) ;

        $this->assertSame( [ 204 , '' ] , [ $response->getStatusCode() , (string) $response->getBody() ] ) ;
        $this->assertCount( 1 , $this->box->mails ) ;
        $this->assertSame( 'Acme — Problème signalé par Alice Durand' , $this->box->mails[ 0 ]->getSubject() ) ;
        $this->assertSame( 'alice@example.com' , $this->box->mails[ 0 ]->getReplyTo()[ 0 ]->getAddress() ) ;
        $this->assertEqualsCanonicalizing( [ '_key' , 'email' , 'familyName' , 'givenName' , 'name' ] , array_keys( $this->accounts->asked[ 'queryFields' ] ) , 'nothing else of the account is read' ) ;
    }

    /**
     * A machine has no account of a person, and neither does an unknown token.
     */
    public function testOnlyAPersonWrites() :void
    {
        foreach( [ null , '' , 'sub-service' ] as $identifier )
        {
            $this->assertSame( 403 , $this->post( self::BODY , $identifier )->getStatusCode() ) ;
        }

        $this->assertSame( [] , $this->box->mails ) ;
    }

    public function testAFieldRefusedIsNamed() :void
    {
        $response = $this->post( [ 'kind' => 'other' , 'to' => 'paul@example.com' ] ) ;

        $this->assertSame( 422 , $response->getStatusCode() ) ;
        $this->assertEqualsCanonicalizing( [ 'kind' , 'message' , 'to' ] , array_keys( self::read( $response )[ 'errors' ] ) ) ;
        $this->assertSame( [] , $this->box->mails ) ;
    }

    public function testTheSixthMessageWaits() :void
    {
        $this->post( [] ) ; // a message refused does not count

        for( $sent = 1 ; $sent <= 5 ; $sent++ )
        {
            $this->assertSame( 204 , $this->post( self::BODY )->getStatusCode() ) ;
        }

        $response = $this->post( self::BODY ) ;

        $this->assertSame( [ 429 , 'rate_limited' ] , [ $response->getStatusCode() , self::read( $response )[ 'reason' ] ?? null ] ) ;
        $this->assertGreaterThan( 0 , (int) $response->getHeaderLine( 'Retry-After' ) ) ;
        $this->assertLessThanOrEqual( 3600 , (int) $response->getHeaderLine( 'Retry-After' ) ) ;

        $this->assertSame( 204 , $this->post( self::BODY , 'sub-paul' )->getStatusCode() , 'each person has their own count' ) ;
        $this->assertCount( 6 , $this->box->mails ) ;
    }

    public function testTheLimitIsThatOfTheApplication() :void
    {
        $this->options[ ContactController::LIMIT ] = 1 ;

        $this->assertSame( [ 204 , 429 ] , [ $this->post( self::BODY )->getStatusCode() , $this->post( self::BODY )->getStatusCode() ] ) ;

        foreach( [ 0 , -1 , '3' ] as $limit )
        {
            $this->options[ ContactController::COUNTERS ] = new InMemoryRateLimitStore() ;
            $this->options[ ContactController::LIMIT    ] = $limit ;

            $this->assertSame( [ 204 , 204 ] , [ $this->post( self::BODY )->getStatusCode() , $this->post( self::BODY )->getStatusCode() ] ) ;
        }
    }

    public function testAMailThatDoesNotLeaveIsTold() :void
    {
        $this->box->onSend = static fn() => throw new TransportException( '550 alice' ) ;

        $response = $this->post( self::BODY ) ;

        $this->assertSame( [ 502 , 'email_not_sent' ] , [ $response->getStatusCode() , self::read( $response )[ 'reason' ] ] ) ;
        $this->assertStringNotContainsString( '550' , (string) $response->getBody() ) ;
    }

    public function testNobodyReceivesOrNothingSends() :void
    {
        $this->options[ ContactController::MAILER ] = $this->mailer( [] ) ;
        $this->assertSame( [ 503 , 'contact_unavailable' ] , $this->refused( $this->picture( 20 , 20 ) ) ) ;

        $this->options[ ContactController::MAILER ] = new ContactMailer( null , [ 'help@example.org' ] ) ;
        $this->assertSame( [ 503 , 'mailer_not_configured' ] , $this->refused( $this->picture( 20 , 20 ) ) ) ;

        $this->assertSame( 0 , $this->scanner->examined , 'nothing is examined for a message nobody receives' ) ;
    }

    public function testAnImageLeavesWithTheMessageAndItsFileGoes() :void
    {
        $upload   = $this->upload( $this->picture( 2880 , 1800 ) ) ;
        $response = $this->post( [ ...self::BODY , 'context' => [ 'page' => '/customers/1234' ] ] , files : [ 'file' => $upload ] ) ;

        $this->assertSame( 204 , $response->getStatusCode() ) ;

        $attachments = $this->box->mails[ 0 ]->getAttachments() ;

        $this->assertCount( 1 , $attachments ) ;
        $this->assertStringEndsWith( '-customers-1234.jpg' , (string) $attachments[ 0 ]->getFilename() ) ;
        $this->assertSame( 1920 , $this->opened( $attachments[ 0 ]->getBody() )->getImageWidth() ) ;

        $this->assertNotNull( $upload->movedTo ) ;
        $this->assertFileDoesNotExist( $upload->movedTo ) ;
    }

    /**
     * The message waits with its image : it never leaves alone.
     */
    public function testAnImageRefusedKeepsTheMessageFromLeaving() :void
    {
        $picture = fn() :string => $this->picture( 20 , 20 ) ;

        $this->assertSame( [ 415 , 'typeNotAllowed'  ] , $this->refused( $this->file( 'a program' ) ) ) ;
        $this->assertSame( [ 422 , 'empty'           ] , $this->refused( $this->file( '' ) ) ) ;
        $this->assertSame( [ 422 , 'unreadableImage' ] , $this->refused( $this->file( substr( (string) file_get_contents( $picture() ) , 0 , 20 ) ) ) ) ;

        $this->scanner->says = new MediaScan( MediaScanVerdict::INFECTED , 'Win.Test.Sample-1' ) ;
        $this->assertSame( [ 422 , 'infected' ] , $this->refused( $picture() ) ) ;

        $this->scanner->works = false ;
        $this->assertSame( [ 503 , 'scannerUnavailable' ] , $this->refused( $picture() ) ) ;

        $this->options[ ContactController::IMAGE ] = new ContactImage( maxBytes : 10 ) ;
        $this->assertSame( [ 413 , 'tooLarge' ] , $this->refused( $picture() ) ) ;

        $this->assertSame( [] , $this->box->mails ) ;
        $this->assertSame( 204 , $this->post( self::BODY )->getStatusCode() , 'these refusals do not count' ) ;
    }

    public function testAFilePhpCouldNotReceiveIsTold() :void
    {
        $send = fn( int $error ) :ResponseInterface => $this->post( self::BODY , files : [ 'file' => new ContactUpload( $this->file( '' ) , 'capture.png' , 'image/png' , 0 , $error ) ] ) ;

        $this->assertSame( [ 413 , 'tooLarge' ] , [ $send( UPLOAD_ERR_INI_SIZE )->getStatusCode() , self::read( $send( UPLOAD_ERR_INI_SIZE ) )[ 'reason' ] ] ) ;
        $this->assertSame( 400 , $send( UPLOAD_ERR_PARTIAL )->getStatusCode() ) ;
        $this->assertSame( [] , $this->box->mails ) ;

        $this->assertSame( 204 , $send( UPLOAD_ERR_NO_FILE )->getStatusCode() , 'a form whose image was left empty' ) ;
        $this->assertSame( [] , $this->box->mails[ 0 ]->getAttachments() ) ;
    }

    public function testOneImageUnderItsNameAndNothingElse() :void
    {
        $upload = fn() :ContactUpload => $this->upload( $this->picture( 20 , 20 ) ) ;

        foreach( [ 'photo' => [ 'photo' => $upload() ] , 'file' => [ 'file' => [ $upload() , $upload() ] ] , 'other' => [ 'file' => $upload() , 'other' => $upload() ] ] as $field => $files )
        {
            $response = $this->post( self::BODY , files : $files ) ;

            $this->assertSame( [ 422 , [ $field ] ] , [ $response->getStatusCode() , array_keys( self::read( $response )[ 'errors' ] ) ] ) ;
        }

        $this->assertSame( [] , $this->box->mails ) ;
    }

    public function testAnotherFailureIsLeftToTheApplication() :void
    {
        $this->box->onSend = static fn() => throw new RuntimeException( 'disk full' ) ;

        $this->expectExceptionMessage( 'disk full' ) ;

        $this->post( self::BODY ) ;
    }

    public function testWhatItNeedsIsAsked() :void
    {
        foreach( [ ContactController::COUNTERS , ContactController::IMAGE , ContactController::INPUT , ContactController::MAILER ] as $option )
        {
            try
            {
                new ContactController( ControllerContainer::create( [] ) , array_diff_key( $this->options , [ $option => null ] ) ) ;
                $this->fail( $option ) ;
            }
            catch( InvalidArgumentException $exception )
            {
                $this->assertStringContainsString( 'needs' , $exception->getMessage() ) ;
            }
        }
    }

    /**
     * @param list<string> $recipients
     */
    private function mailer( array $recipients ) :ContactMailer
    {
        return new ContactMailer( $this->box->service() , $recipients , variables : [ 'companyName' => 'Acme' ] ) ;
    }

    /**
     * Sends a message.
     *
     * @param array<string, mixed> $body
     * @param array<string, mixed> $files
     */
    private function post( array $body , ?string $identifier = 'sub-alice' , array $files = [] ) :ResponseInterface
    {
        $request = new ServerRequestFactory()->createServerRequest( 'POST' , 'https://api.example.org/contact' )
            ->withAttribute( RequestAttribute::USER_ID , $identifier )
            ->withParsedBody( $body )
            ->withUploadedFiles( $files ) ;

        $response = new ContactController( ControllerContainer::create( [] ) , $this->options )->post( $request , new Response() ) ;

        $this->assertInstanceOf( ResponseInterface::class , $response ) ;

        return $response ;
    }

    /**
     * @return array<string, mixed>
     */
    private static function read( ResponseInterface $response ) :array
    {
        return (array) json_decode( (string) $response->getBody() , true ) ;
    }

    /**
     * Sends a message with an image that is refused, checks that its file goes, and returns the status and the reason.
     *
     * @return array{int, mixed}
     */
    private function refused( string $file ) :array
    {
        $upload   = $this->upload( $file ) ;
        $response = $this->post( self::BODY , files : [ 'file' => $upload ] ) ;

        if( $upload->movedTo !== null )
        {
            $this->assertFileDoesNotExist( $upload->movedTo ) ;
        }

        return [ $response->getStatusCode() , self::read( $response )[ 'reason' ] ?? null ] ;
    }

    private function upload( string $file ) :ContactUpload
    {
        return new ContactUpload( $file , 'capture.png' , 'image/png' , (int) filesize( $file ) ) ;
    }
}
