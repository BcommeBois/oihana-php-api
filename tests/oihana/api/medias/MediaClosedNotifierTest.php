<?php

namespace tests\oihana\api\medias ;

use RuntimeException ;
use Stringable ;

use oihana\api\init\AfterResponse ;
use oihana\api\mail\EmailTemplateRenderer ;
use oihana\api\mail\MailerService ;
use oihana\api\medias\enums\MediaClosedChange ;
use oihana\api\medias\MediaClosedNotifier ;
use oihana\api\medias\MediaShares ;
use oihana\arango\enums\Arango ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Psr\Log\AbstractLogger ;

use Symfony\Component\Mailer\Envelope ;
use Symfony\Component\Mailer\MailerInterface ;
use Symfony\Component\Mime\Email ;
use Symfony\Component\Mime\RawMessage ;

use Twig\Environment ;
use Twig\Loader\ArrayLoader ;

/**
 * Tests of {@see MediaClosedNotifier} : the mails that tell those who manage a closed folder what an administrator who
 * does not read it did.
 *
 * The folder « Contracts » (200) is managed by Paul (4711, with an address), Zoe (4713, without one) and Lea (73005), who
 * administers the closed folders.
 *
 * @package tests\oihana\api\medias
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaClosedNotifier::class )]
final class MediaClosedNotifierTest extends TestCase
{
    /**
     * The lines logged.
     *
     * @var list<string>
     */
    private array $logged = [] ;

    /**
     * The emails sent.
     *
     * @var list<Email>
     */
    private array $sent = [] ;

    private MediaShares $shares ;

    protected function setUp() :void
    {
        $edges = new MediaSharesModel() ;

        $this->shares = new MediaShares
        (
            $edges ,
            [
                'folder' => new MediaShareEndsModel( [ '200' => [ 'name' => 'Contracts' ] ] ) ,
                'media'  => new MediaShareEndsModel() ,
                'user'   => new MediaShareEndsModel
                ([
                    '73005' => [ 'givenName' => 'Lea'  , 'familyName' => 'Dubois' , 'status' => 'active' , 'email' => 'lea@example.org'  ] ,
                    '4711'  => [ 'givenName' => 'Paul' , 'familyName' => 'Martin' , 'status' => 'active' , 'email' => 'paul@example.org' ] ,
                    '4713'  => [ 'givenName' => 'Zoe'  , 'familyName' => 'Roux'   , 'status' => 'active' ] ,
                ]) ,
                'role'   => new MediaShareEndsModel() ,
            ] ,
            [ 'folder' => 'medias_folders' , 'media' => 'medias' , 'user' => 'users' , 'role' => 'roles' ] ,
            new MediaShareEndsModel() ,
            static fn() :string => '2027-01-12T08:00:00.000Z'
        ) ;

        foreach ( [ '4711' , '4713' , '73005' ] as $user )
        {
            $edges->insert( [ Arango::DOC => [ Schema::_FROM => 'medias_folders/200' , Schema::_TO => 'users/' . $user , 'role' => 'manage' , 'expires' => null ] ] ) ;
        }
    }

    /**
     * The notifier, with a mailer that keeps what it sends — or fails.
     */
    private function notifier( bool $failing = false , ?AfterResponse $afterResponse = null ) :MediaClosedNotifier
    {
        $sent   = &$this->sent ;
        $logged = &$this->logged ;

        $mailer = new class( $sent , $failing ) implements MailerInterface
        {
            /**
             * @param list<Email> $sent
             */
            public function __construct( private array &$sent , private readonly bool $failing )
            {
            }

            public function send( RawMessage $message , ?Envelope $envelope = null ) :void
            {
                if ( $this->failing )
                {
                    throw new RuntimeException( 'SMTP is down.' ) ;
                }

                if ( $message instanceof Email )
                {
                    $this->sent[] = $message ;
                }
            }
        } ;

        $logger = new class( $logged ) extends AbstractLogger
        {
            /**
             * @param list<string> $logged
             */
            public function __construct( private array &$logged )
            {
            }

            /**
             * @param array<mixed> $context
             */
            public function log( $level , string|Stringable $message , array $context = [] ) :void
            {
                $this->logged[] = (string) $message ;
            }
        } ;

        $template = '{{ firstName }} {{ lastName }}|{{ actorName }}|{{ objectName }}|{{ change|raw }}|{{ openUrl }}|{{ companyName }}' ;

        return new MediaClosedNotifier
        (
            mailer        : new MailerService( $mailer , new EmailTemplateRenderer( new Environment( new ArrayLoader( [ 'media-closed.html' => $template ] ) ) ) , 'noreply@example.org' ) ,
            shares        : $this->shares ,
            openUrl       : 'https://app.example.org/shared/{share}' ,
            variables     : [ 'companyName' => 'Acme' ] ,
            logger        : $logger ,
            afterResponse : $afterResponse
        ) ;
    }

    /**
     * The shares of those who manage the folder.
     *
     * @return list<object>
     */
    private function managers() :array
    {
        return $this->shares->managers( [ '200' ] )[ '200' ] ?? [] ;
    }

    /**
     * The texts of the emails sent, together.
     */
    private function texts() :string
    {
        return implode( PHP_EOL , array_map( static fn( Email $mail ) :string => (string) $mail->getHtmlBody() , $this->sent ) ) ;
    }

    public function testThoseWhoManageTheFolderAreToldButWhoDidIt() :void
    {
        $this->notifier()->notify( MediaClosedChange::ADDED , 'Contracts' , $this->managers() , '73005' , '4713' , 'contribute' ) ;

        $this->assertCount( 1 , $this->sent ) ;
        $this->assertSame( 'paul@example.org' , $this->sent[ 0 ]->getTo()[ 0 ]->getAddress() ) ;
        $this->assertStringContainsString( '« Contracts »' , (string) $this->sent[ 0 ]->getSubject() ) ;

        $parts = explode( '|' , (string) $this->sent[ 0 ]->getHtmlBody() ) ;

        $this->assertSame( [ 'Paul Martin' , 'Lea Dubois' , 'Contracts' ] , array_slice( $parts , 0 , 3 ) ) ;
        $this->assertStringContainsString( 'à Zoe Roux (Contribuer)' , $parts[ 3 ] ) ;
        $this->assertStringStartsWith( 'https://app.example.org/shared/90' , $parts[ 4 ] ) ;

        $this->assertCount( 1 , $this->logged , 'Zoe has no address' ) ;
        $this->assertStringContainsString( 'has no address' , $this->logged[ 0 ] ) ;
    }

    public function testWhoIsRemovedIsToldWithoutALink() :void
    {
        $managers = $this->managers() ;

        $this->notifier()->notify( MediaClosedChange::REMOVED , 'Contracts' , $managers , '73005' , '4711' , 'manage' ) ;

        $this->assertCount( 1 , $this->sent ) ;

        $parts = explode( '|' , (string) $this->sent[ 0 ]->getHtmlBody() ) ;

        $this->assertStringContainsString( 'a retiré à Paul Martin' , $parts[ 3 ] ) ;
        $this->assertSame( '' , $parts[ 4 ] ) ;
    }

    public function testAMailThatFailsIsLoggedOnly() :void
    {
        $this->notifier( true )->notify( MediaClosedChange::EMPTIED , 'Contracts' , $this->managers() , '73005' , count : 3 ) ;

        $this->assertSame( [] , $this->sent ) ;
        $this->assertStringContainsString( 'SMTP is down.' , implode( PHP_EOL , $this->logged ) ) ;
    }

    public function testNobodyToTellSendsNothing() :void
    {
        $this->notifier()->notify( MediaClosedChange::EMPTIED , 'Contracts' , [] , '73005' , count : 3 ) ;

        $this->assertSame( [] , $this->sent ) ;
        $this->assertSame( [] , $this->logged ) ;
    }

    public function testTheMailsWaitForTheResponseWhenTheyCan() :void
    {
        $afterResponse = new AfterResponse( release : static fn() :bool => true ) ;

        $this->notifier( afterResponse : $afterResponse )->notify( MediaClosedChange::EMPTIED , 'Contracts' , $this->managers() , '73005' , count : 3 ) ;

        $this->assertSame( [] , $this->sent ) ;

        $afterResponse->run() ;

        $this->assertStringContainsString( '(3)' , $this->texts() ) ;
    }
}
