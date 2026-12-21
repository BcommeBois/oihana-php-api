<?php

namespace tests\oihana\api\medias ;

use RuntimeException ;
use Stringable ;

use oihana\api\mail\EmailTemplateRenderer ;
use oihana\api\mail\MailerService ;
use oihana\api\medias\MediaShareNotifier ;
use oihana\api\medias\MediaShares ;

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
 * Tests of {@see MediaShareNotifier} : the mail that tells a user a folder or a media is shared with him.
 *
 * The fixture : the folder « Decks » (200) and the media `deck.jpg` (100042), shared by Lea Dubois ; the users Paul
 * (4711, with an address) and Zoe (4713, without one) ; the role `sellers`. The template prints each variable on a line.
 *
 * @package tests\oihana\api\medias
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaShareNotifier::class )]
final class MediaShareNotifierTest extends TestCase
{
    private const string NOW = '2027-01-12T08:00:00.000Z' ;

    private const string TEMPLATE = <<<'TWIG'
        sharer={{ sharerName }}
        object={{ objectLabel }} {{ objectName }}
        role={{ roleLabel }}
        access={{ access }}
        expires={{ expiresOn }}
        message={{ message }}
        open={{ openUrl }}
        to={{ firstName }} {{ lastName }} {{ email }}
        company={{ companyName }}
        TWIG ;

    private MediaSharesModel $edges ;

    /**
     * The emails sent.
     *
     * @var list<Email>
     */
    private array $sent = [] ;

    /**
     * The lines logged.
     *
     * @var list<string>
     */
    private array $logged = [] ;

    private MediaShares $shares ;

    protected function setUp() :void
    {
        $this->edges  = new MediaSharesModel() ;
        $this->sent   = [] ;
        $this->logged = [] ;

        $this->shares = new MediaShares
        (
            $this->edges ,
            [
                'folder' => new MediaShareEndsModel( [ '200' => [ 'name' => 'Decks' , 'catalogue' => 'posters' ] ] ) ,
                'media'  => new MediaShareEndsModel( [ '100042' => [ 'name' => 'deck.jpg' , 'catalogue' => 'posters' , 'owner' => '73005' , 'trashed' => null ] ] ) ,
                'user'   => new MediaShareEndsModel
                ([
                    '73005' => [ 'givenName' => 'Lea'  , 'familyName' => 'Dubois' , 'status' => 'active' ] ,
                    '4711'  => [ 'givenName' => 'Paul' , 'familyName' => 'Martin' , 'status' => 'active' , 'email' => 'paul@example.org' ] ,
                    '4713'  => [ 'givenName' => 'Zoe'  , 'familyName' => 'Roux'   , 'status' => 'active' ] ,
                ]) ,
                'role'   => new MediaShareEndsModel( [ 'sellers' => [ 'name' => 'Sellers' ] ] ) ,
            ] ,
            [ 'folder' => 'medias_folders' , 'media' => 'medias' , 'user' => 'users' , 'role' => 'roles' ] ,
            new MediaShareEndsModel() ,
            static fn() :string => self::NOW
        ) ;
    }

    /**
     * The notifier, with a mailer that keeps what it sends — or fails.
     */
    private function notifier( bool $failing = false ) :MediaShareNotifier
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
                $this->logged[] = $level . ' ' . $message ;
            }
        } ;

        $renderer = new EmailTemplateRenderer( new Environment( new ArrayLoader( [ 'media-share.html' => self::TEMPLATE ] ) , [ 'autoescape' => 'html' ] ) ) ;

        return new MediaShareNotifier
        (
            mailer    : new MailerService( $mailer , $renderer , 'noreply@example.org' ) ,
            shares    : $this->shares ,
            openUrl   : 'https://app.example.org/medias/shared/{share}' ,
            timezone  : 'Europe/Paris' ,
            variables : [ 'companyName' => 'Acme' ] ,
            logger    : $logger
        ) ;
    }

    /**
     * Shares an object as Lea, the author read as the model of the shares joins it.
     *
     * @param array<string, mixed> $rights
     */
    private function share( string $type , string $key , string $recipientType , string $recipient , array $rights = [ 'role' => 'view' ] ) :object
    {
        $object = $this->shares->object( $type , $key ) ;

        $this->assertIsObject( $object ) ;

        $share = $this->shares->create( $type , $object , $recipientType , $recipient , $rights , '73005' ) ;

        $this->edges->edges[ $share->_key ][ 'author' ] = (object) [ '_key' => '73005' , 'givenName' => 'Lea' , 'familyName' => 'Dubois' ] ;

        $share = $this->shares->get( $share->_key ) ;

        $this->assertIsObject( $share ) ;

        return $share ;
    }

    public function testTheMailSaysWhoSharesWhatWithWhichRoleUntilWhen() :void
    {
        $share = $this->share( 'folder' , '200' , 'user' , '4711' , [ 'role' => 'contribute' , 'canShare' => true , 'expires' => '2027-03-31T22:00:00Z' ] ) ;

        $this->assertTrue( $this->notifier()->notify( $share , 'The <b>photos</b> of the site' ) ) ;
        $this->assertCount( 1 , $this->sent ) ;

        $email = $this->sent[ 0 ] ;
        $html  = (string) $email->getHtmlBody() ;

        $this->assertSame( 'Lea Dubois a partagé « Decks » avec vous' , $email->getSubject() ) ;
        $this->assertSame( 'paul@example.org' , $email->getTo()[ 0 ]->getAddress() ) ;
        $this->assertSame( 'Paul Martin' , $email->getTo()[ 0 ]->getName() ) ;

        $this->assertStringContainsString( 'sharer=Lea Dubois' , $html ) ;
        $this->assertStringContainsString( 'object=le dossier Decks' , $html ) ;
        $this->assertStringContainsString( 'role=Contribuer' , $html ) ;
        $this->assertStringContainsString( 'access=Vous pouvez ouvrir et télécharger ses fichiers, en ajouter et modifier les vôtres. Vous pouvez aussi partager ce dossier.' , $html ) ;
        $this->assertStringContainsString( 'expires=1 avril 2027' , $html , 'the end, on the day of the timezone given' ) ;
        $this->assertStringContainsString( 'message=The &lt;b&gt;photos&lt;/b&gt; of the site' , $html , 'the words are escaped' ) ;
        $this->assertStringContainsString( 'open=https://app.example.org/medias/shared/' . $share->_key , $html ) ;
        $this->assertStringContainsString( 'to=Paul Martin paul@example.org' , $html ) ;
        $this->assertStringContainsString( 'company=Acme' , $html ) ;
    }

    public function testTheShareKeepsTheDateTheMailLeft() :void
    {
        $share = $this->share( 'media' , '100042' , 'user' , '4711' ) ;

        $this->notifier()->notify( $share ) ;

        $this->assertSame( '2027-01-12T08:00:00Z' , $this->edges->edges[ $share->_key ][ 'notified' ] ) ;
        $this->assertSame( 'sent' , $this->edges->edges[ $share->_key ][ 'mailStatus' ] ) ;
    }

    public function testAMailWithoutEndNorMessageLeavesThemEmpty() :void
    {
        $this->notifier()->notify( $this->share( 'media' , '100042' , 'user' , '4711' ) , '   ' ) ;

        $html = (string) $this->sent[ 0 ]->getHtmlBody() ;

        $this->assertStringContainsString( "object=le fichier deck.jpg\n" , $html ) ;
        $this->assertStringContainsString( "role=Voir\n" , $html ) ;
        $this->assertStringContainsString( "expires=\n" , $html ) ;
        $this->assertStringContainsString( "message=\n" , $html ) ;
    }

    public function testNoMailLeavesForARoleNorForAUserWithoutAnAddress() :void
    {
        $notifier = $this->notifier() ;

        $this->assertFalse( $notifier->notify( $this->share( 'folder' , '200' , 'role' , 'sellers' ) ) ) ;
        $this->assertFalse( $notifier->notify( $this->share( 'folder' , '200' , 'user' , '4713' ) ) ) ;
        $this->assertSame( [] , $this->sent ) ;
        $this->assertSame( [ 'failed' , 'failed' ] , array_values( array_column( $this->edges->edges , 'mailStatus' ) ) ) ;
    }

    public function testAMailThatDoesNotLeaveIsLoggedAndKeepsNoDate() :void
    {
        $share = $this->share( 'folder' , '200' , 'user' , '4711' ) ;

        $this->assertFalse( $this->notifier( failing : true )->notify( $share ) ) ;
        $this->assertArrayNotHasKey( 'notified' , $this->edges->edges[ $share->_key ] ) ;
        $this->assertSame( 'failed' , $this->edges->edges[ $share->_key ][ 'mailStatus' ] ) ;
        $this->assertCount( 1 , $this->logged ) ;
        $this->assertStringStartsWith( 'warning The mail of the share "' . $share->_key . '" did not leave : SMTP is down.' , $this->logged[ 0 ] ) ;
    }

    public function testTheLinkNamesTheShare() :void
    {
        $this->assertSame( 'https://app.example.org/medias/shared/9001' , $this->notifier()->linkOf( '9001' ) ) ;
    }
}
