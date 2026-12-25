<?php

namespace tests\oihana\api\medias ;

use oihana\api\medias\MediaSecurity ;
use oihana\api\medias\MediaShareLinkNotifier ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

/**
 * Tests of {@see MediaShareLinkNotifier} : the mails to the recipient of a personal share link.
 *
 * {@see MediaShareLinksFixtureTrait} says what there is, {@see MediaShareLinkMailsTrait} what the templates print.
 *
 * @package tests\oihana\api\medias
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaShareLinkNotifier::class )]
final class MediaShareLinkNotifierTest extends TestCase
{
    use MediaShareLinkMailsTrait ,
        MediaShareLinksFixtureTrait ;

    protected function setUp() :void
    {
        $this->openLinks() ;
    }

    /**
     * Makes a personal link as Lea, its author read as the model of the links joins it.
     *
     * @param array<string, mixed> $fields
     */
    private function personal( string $type = 'folder' , string $key = '200' , array $fields = [] ) :object
    {
        $this->link( $type , $key , [ 'email' => 'jane.doe@example.org' , ...$fields ] ) ;

        $this->records->links[ '9001' ][ 'author' ] = (object) [ '_key' => '73005' , 'givenName' => 'Lea' , 'familyName' => 'Dubois' ] ;

        $link = $this->links->get( '9001' ) ;

        $this->assertIsObject( $link ) ;

        return $link ;
    }

    public function testTheInvitationSaysWhoSharesWhatAndHoldsTheLink() :void
    {
        $link = $this->personal( fields : [ 'expires' => '2027-03-31T22:00:00Z' ] ) ;

        $this->assertTrue( $this->linkNotifier( $this->links )->invite( $link , 'The <b>plans</b>' ) ) ;
        $this->assertCount( 1 , $this->sent ) ;

        $html = (string) $this->sent[ 0 ]->getHtmlBody() ;

        $this->assertSame( 'jane.doe@example.org' , $this->sent[ 0 ]->getTo()[ 0 ]->getAddress() ) ;
        $this->assertSame( 'Lea Dubois a partagé « Decks » avec vous' , $this->sent[ 0 ]->getSubject() ) ;
        $this->assertStringContainsString( "sharer=Lea Dubois\nobject=le dossier Decks\naccess=Vous pouvez ouvrir et télécharger ses fichiers.\n" , $html ) ;
        $this->assertStringContainsString( "expires=1 avril 2027\n" , $html , 'on the day of the timezone given' ) ;
        $this->assertStringContainsString( "message=The &lt;b&gt;plans&lt;/b&gt;\n" , $html , 'the words are escaped' ) ;
        $this->assertStringContainsString( 'open=https://app.example.org/l/' . $this->tokenOf( $link ) . "\nto=jane.doe@example.org\ncompany=Acme\n" , $html ) ;

        $served = $this->links->present( [ $this->links->get( '9001' ) ?? $link ] , null )[ 0 ] ?? [] ;

        $this->assertSame( [ 'sent' , '2027-01-12T08:00:00Z' ] , [ $served[ 'mailStatus' ] ?? null , $served[ 'notified' ] ?? null ] ) ;
    }

    public function testTheInvitationSaysWhatTheLinkLetsDo() :void
    {
        foreach
        (
            [
                [ 'folder' , '200'    , [ 'canDownload' => false ] , 'Vous pouvez ouvrir ses fichiers, sans les télécharger.' ] ,
                [ 'folder' , '200'    , [ 'maxDownloads' => 3 ]    , 'Vous pouvez ouvrir et télécharger ses fichiers. Nombre de téléchargements possibles : 3.' ] ,
                [ 'media'  , '100042' , []                         , 'Vous pouvez l’ouvrir et le télécharger.' ] ,
                [ 'media'  , '100042' , [ 'canDownload' => false ] , 'Vous pouvez l’ouvrir, sans le télécharger.' ] ,
            ]
            as [ $type , $key , $fields , $access ]
        )
        {
            $this->openLinks() ;
            $this->sent = [] ;

            $this->assertTrue( $this->linkNotifier( $this->links )->invite( $this->personal( $type , $key , $fields ) ) ) ;
            $this->assertStringContainsString( 'access=' . $access . "\n" , (string) $this->sent[ 0 ]->getHtmlBody() ) ;
        }
    }

    public function testTheInvitationSaysWhatTheCatalogueLetsDo() :void
    {
        $link = $this->personal( fields : [ 'maxDownloads' => 3 ] ) ;

        $this->secure( new MediaSecurity( [ 'link' , 'code' , 'closed' ] , canDownload : false ) ) ;

        $this->assertTrue( $this->linkNotifier( $this->links )->invite( $link ) ) ;
        $this->assertStringContainsString( "access=Vous pouvez ouvrir ses fichiers, sans les télécharger.\n" , (string) $this->sent[ 0 ]->getHtmlBody() , 'nor told its downloads' ) ;
    }

    public function testTheMailOfTheCodeNamesNothingOfTheLink() :void
    {
        $this->assertTrue( $this->linkNotifier( $this->links )->sendCode( $this->personal() , '482913' , 900 ) ) ;

        $this->assertSame( "code=482913\nminutes=15\nto=jane.doe@example.org\nobject=\nsharer=\ncompany=Acme\n" , (string) $this->sent[ 0 ]->getHtmlBody() ) ;
        $this->assertStringNotContainsString( '482913' , (string) $this->sent[ 0 ]->getSubject() ) ;
        $this->assertNull( $this->records->links[ '9001' ][ 'mailStatus' ] ?? null , 'the invitation keeps its own state' ) ;
    }

    public function testAMailThatDoesNotLeaveIsLoggedWithoutItsCode() :void
    {
        $this->mailDown = true ;

        $link     = $this->personal() ;
        $notifier = $this->linkNotifier( $this->links ) ;

        $this->assertFalse( $notifier->sendCode( $link , '482913' , 900 ) ) ;
        $this->assertFalse( $notifier->invite( $link ) ) ;
        $this->assertSame( 'failed' , $this->records->links[ '9001' ][ 'mailStatus' ] ?? null ) ;
        $this->assertSame
        (
            [
                'warning The mail "media-share-code" of the share link "9001" did not leave : SMTP is down for <m•••@example.org>.' ,
                'warning The mail "media-share-link" of the share link "9001" did not leave : SMTP is down for <m•••@example.org>.' ,
            ] ,
            $this->logged
        ) ;
    }

    public function testNoMailLeavesForALinkWithoutARecipient() :void
    {
        $link     = $this->link() ;
        $notifier = $this->linkNotifier( $this->links ) ;

        $this->assertFalse( $notifier->invite( $link ) ) ;
        $this->assertFalse( $notifier->sendCode( $link , '482913' , 900 ) ) ;
        $this->assertSame( [] , $this->sent ) ;
    }

    public function testNoInvitationLeavesForWhatIsNoLongerThere() :void
    {
        $link = $this->personal() ;

        unset( $this->ends[ 'folder' ]->documents[ '200' ] ) ;

        $this->assertFalse( $this->linkNotifier( $this->links )->invite( $link ) ) ;
        $this->assertSame( 'failed' , $this->records->links[ '9001' ][ 'mailStatus' ] ?? null ) ;
    }

    public function testTheInvitationToSendFilesSaysSo() :void
    {
        $this->takeDeposits() ;

        $this->assertTrue( $this->linkNotifier( $this->links )->invite( $this->personal( fields : [ 'role' => 'deposit' ] ) ) ) ;
        $this->assertSame( 'Lea Dubois vous invite à déposer des fichiers dans « Decks »' , $this->sent[ 0 ]->getSubject() ) ;
        $this->assertStringContainsString( "access=Vous pouvez y déposer des fichiers. Vous ne verrez pas ceux qu’il contient.\ndeposit=yes\n" , (string) $this->sent[ 0 ]->getHtmlBody() ) ;
    }
}
