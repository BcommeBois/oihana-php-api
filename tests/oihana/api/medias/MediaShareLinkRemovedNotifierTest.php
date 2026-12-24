<?php

namespace tests\oihana\api\medias ;

use oihana\api\init\AfterResponse ;
use oihana\api\medias\MediaShareLinkRemovedNotifier ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

/**
 * Tests of {@see MediaShareLinkRemovedNotifier} : the mail that tells who made a share link that someone else removed it.
 *
 * Lea (73005) made the links, Paul (73006) removes them ; {@see MediaShareLinksFixtureTrait} says what they open.
 *
 * @package tests\oihana\api\medias
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaShareLinkRemovedNotifier::class )]
final class MediaShareLinkRemovedNotifierTest extends TestCase
{
    use MediaShareLinkMailsTrait ,
        MediaShareLinksFixtureTrait ;

    protected function setUp() :void
    {
        $this->openLinks() ;

        $this->ends[ 'user' ]->documents[ '73005' ][ 'email' ] = 'lea@example.org' ;
        $this->ends[ 'user' ]->documents[ '73006' ][ 'email' ] = 'paul@example.org' ;
    }

    /**
     * Tells Lea that a link is removed, by Paul unless said otherwise.
     */
    private function notify( object $link , string $actor = '73006' ) :void
    {
        $this->linkRemovedNotifier( $this->links , $this->shares )->notify( $link , $actor ) ;
    }

    /**
     * What the last mail says, in the order of its template.
     *
     * @return list<string>
     */
    private function parts() :array
    {
        $mail = $this->sent[ count( $this->sent ) - 1 ] ?? null ;

        return $mail === null ? [] : explode( '|' , (string) $mail->getHtmlBody() ) ;
    }

    public function testWhoMadeTheLinkIsTold() :void
    {
        $this->notify( $this->link( fields : [ 'name' => 'Oak Street' ] ) ) ;

        $this->assertCount( 1 , $this->sent ) ;
        $this->assertSame( 'lea@example.org' , $this->sent[ 0 ]->getTo()[ 0 ]->getAddress() ) ;
        $this->assertSame( 'Lea Dubois' , $this->sent[ 0 ]->getTo()[ 0 ]->getName() ) ;
        $this->assertSame( 'Votre lien « Oak Street » a été supprimé' , $this->sent[ 0 ]->getSubject() ) ;
        $this->assertSame
        (
            [
                'Lea Dubois' ,
                'Paul Martin' ,
                'Decks' ,
                'Paul Martin a supprimé le lien de partage « Oak Street », que vous aviez créé vers le dossier « Decks ».' ,
                'Son adresse ne fonctionne plus.' ,
                'Vous recevez ce courriel car vous avez créé ce lien.' ,
                '' ,
                'Votre lien « Oak Street » a été supprimé' ,
                'Acme' ,
            ] ,
            $this->parts()
        ) ;
        $this->assertSame( [] , $this->logged ) ;
    }

    /**
     * @return array<string, array{string, string, array<string, mixed>, string, string}>
     */
    public static function links() :array
    {
        return
        [
            'a folder' =>
            [
                'folder' ,
                '200' ,
                [] ,
                'Votre lien vers « Decks » a été supprimé' ,
                'Paul Martin a supprimé un lien de partage que vous aviez créé vers le dossier « Decks ».' ,
            ] ,
            'a media' =>
            [
                'media' ,
                '100042' ,
                [] ,
                'Votre lien vers « deck.jpg » a été supprimé' ,
                'Paul Martin a supprimé un lien de partage que vous aviez créé vers le fichier « deck.jpg ».' ,
            ] ,
            'a personal link' =>
            [
                'folder' ,
                '200' ,
                [ 'email' => 'jane.doe@example.org' ] ,
                'Votre lien pour jane.doe@example.org a été supprimé' ,
                'Paul Martin a supprimé le lien de partage que vous aviez créé pour jane.doe@example.org vers le dossier « Decks ».' ,
            ] ,
            'a named media' =>
            [
                'media' ,
                '100042' ,
                [ 'name' => 'The deck' ] ,
                'Votre lien « The deck » a été supprimé' ,
                'Paul Martin a supprimé le lien de partage « The deck », que vous aviez créé vers le fichier « deck.jpg ».' ,
            ] ,
            'personal and named' =>
            [
                'folder' ,
                '200' ,
                [ 'name' => 'Jane' , 'email' => 'jane.doe@example.org' ] ,
                'Votre lien « Jane » a été supprimé' ,
                'Paul Martin a supprimé le lien de partage « Jane », que vous aviez créé vers le dossier « Decks ».' ,
            ] ,
        ] ;
    }

    /**
     * @param array<string, mixed> $fields
     */
    #[DataProvider( 'links' )]
    public function testALinkIsToldByItsNameItsRecipientOrWhatItOpens( string $type , string $key , array $fields , string $subject , string $change ) :void
    {
        $this->notify( $this->link( $type , $key , $fields ) ) ;

        $this->assertSame( $subject , $this->sent[ 0 ]->getSubject() ) ;
        $this->assertSame( $change , $this->parts()[ 3 ] ?? null ) ;
    }

    public function testWhatIsGoneIsLeftOut() :void
    {
        $plain    = $this->link() ;
        $named    = $this->link( fields : [ 'name' => 'Oak Street' ] ) ;
        $personal = $this->link( fields : [ 'email' => 'jane.doe@example.org' ] ) ;

        unset( $this->ends[ 'folder' ]->documents[ '200' ] ) ;

        $this->notify( $plain ) ;

        $this->assertSame( 'Un de vos liens de partage a été supprimé' , $this->sent[ 0 ]->getSubject() ) ;
        $this->assertSame( [ '' , 'Paul Martin a supprimé un lien de partage que vous aviez créé.' ] , array_slice( $this->parts() , 2 , 2 ) ) ;

        $this->notify( $named ) ;

        $this->assertSame( 'Paul Martin a supprimé le lien de partage « Oak Street », que vous aviez créé.' , $this->parts()[ 3 ] ?? null ) ;

        $this->notify( $personal ) ;

        $this->assertSame( 'Paul Martin a supprimé le lien de partage que vous aviez créé pour jane.doe@example.org.' , $this->parts()[ 3 ] ?? null ) ;
    }

    public function testAClosedFolderIsNamedToWhoManagesItOnly() :void
    {
        $share = $this->enter( '73005' ) ;
        $link  = $this->linkToPrices() ;

        $this->notify( $link ) ;

        $this->assertSame( 'Prices' , $this->parts()[ 2 ] ?? null ) ;

        unset( $this->edges->edges[ $share ] ) ;

        $this->notify( $link ) ;

        $this->assertSame( '' , $this->parts()[ 2 ] ?? null ) ;
        $this->assertStringNotContainsString( 'Prices' , (string) $this->sent[ 1 ]->getHtmlBody() ) ;
        $this->assertStringNotContainsString( 'Prices' , (string) $this->sent[ 1 ]->getSubject() ) ;
    }

    public function testNobodyIsToldOfWhatHeDidNorOnceHisAccountIsClosed() :void
    {
        $link = $this->link() ;

        $this->notify( $link , '73005' ) ;

        $this->ends[ 'user' ]->documents[ '73005' ][ 'status' ] = 'disabled' ;

        $this->notify( $link ) ;

        unset( $this->ends[ 'user' ]->documents[ '73005' ] ) ;

        $this->notify( $link ) ;
        $this->notify( (object) [ '_key' => '9009' ] ) ;

        $this->assertSame( [] , $this->sent ) ;
        $this->assertSame( [] , $this->logged ) ;
    }

    public function testAnAuthorWithoutAnAddressIsLogged() :void
    {
        unset( $this->ends[ 'user' ]->documents[ '73005' ][ 'email' ] ) ;

        $this->notify( $this->link() ) ;

        $this->assertSame( [] , $this->sent ) ;
        $this->assertSame( [ 'warning Who made the share link "9001" has no address : he is not told that it is removed.' ] , $this->logged ) ;
    }

    public function testWhoIsGoneIsNamedByHisKey() :void
    {
        $this->notify( $this->link() , '73999' ) ;

        $this->assertSame( '73999' , $this->parts()[ 1 ] ?? null ) ;
    }

    public function testAMailThatFailsIsLoggedWithoutTheAddresses() :void
    {
        $this->mailDown = true ;

        $this->notify( $this->link() ) ;

        $this->assertSame( [] , $this->sent ) ;
        $this->assertCount( 1 , $this->logged ) ;
        $this->assertStringContainsString( 'share link "9001"' , $this->logged[ 0 ] ) ;
        $this->assertStringNotContainsString( 'm.durand@example.org' , $this->logged[ 0 ] ) ;
    }

    public function testTheMailWaitsForTheResponseWhenItCan() :void
    {
        $afterResponse = new AfterResponse( release : static function() :void {} ) ;

        $this->linkRemovedNotifier( $this->links , $this->shares , $afterResponse )->notify( $this->link() , '73006' ) ;

        $this->assertSame( [] , $this->sent ) ;

        $afterResponse->run() ;

        $this->assertCount( 1 , $this->sent ) ;
    }
}
