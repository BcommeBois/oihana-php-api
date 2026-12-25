<?php

namespace tests\oihana\api\medias ;

use oihana\api\medias\MediaDepositNotifier ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use function oihana\files\deleteDirectory ;

/**
 * Tests of {@see MediaDepositNotifier} : the one mail that tells who made a share link of the files it received.
 *
 * Lea (73005) made the link `9001` to « Decks », Jane Doe sends files by it.
 *
 * @package tests\oihana\api\medias
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaDepositNotifier::class )]
final class MediaDepositNotifierTest extends TestCase
{
    use MediaDepositsFixtureTrait ,
        MediaShareLinkMailsTrait ;

    protected function setUp() :void
    {
        $this->openRoom() ;

        $this->ends[ 'user' ]->documents[ '73005' ][ 'email' ] = 'lea@example.org' ;

        $this->now = '2027-01-12T09:00:00Z' ;
    }

    protected function tearDown() :void
    {
        deleteDirectory( $this->files ) ;
    }

    /**
     * Keeps a file received at half past eight, half an hour ago.
     *
     * @param array<string, mixed> $fields
     */
    private function keep( string $status , ?string $reason = null , array $fields = [] ) :void
    {
        $key = 'd' . count( $this->waiting->deposits ) ;

        $this->waiting->deposits[ $key ] =
        [
            '_key'        => $key ,
            'status'      => $status ,
            'reason'      => $reason ,
            'link'        => '9001' ,
            'owner'       => '73005' ,
            'catalogue'   => 'posters' ,
            'isPartOf'    => '200' ,
            'depositedBy' => 'jane.doe@example.org' ,
            'created'     => '2027-01-12T08:30:00Z' ,
            ...$fields ,
        ] ;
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

    private function tell() :int
    {
        return $this->depositNotifier( $this->room() , $this->links , $this->shares )->run() ;
    }

    /**
     * How many deposits were told.
     */
    private function told() :int
    {
        return count( array_filter( $this->waiting->deposits , static fn( array $deposit ) :bool => ( $deposit[ 'notified' ] ?? null ) !== null ) ) ;
    }

    public function testOneMailTellsAllTheFilesOfALink() :void
    {
        for ( $i = 0 ; $i < 11 ; $i++ )
        {
            $this->keep( 'admitted' ) ;
        }

        $this->keep( 'refused' , 'infected' ) ;

        $this->assertSame( 1 , $this->tell() ) ;
        $this->assertSame( [ 'lea@example.org' , 'Lea Dubois' ] , [ $this->sent[ 0 ]->getTo()[ 0 ]->getAddress() , $this->sent[ 0 ]->getTo()[ 0 ]->getName() ] ) ;
        $this->assertSame( '12 fichiers déposés dans « Decks »' , $this->sent[ 0 ]->getSubject() ) ;
        $this->assertSame
        (
            [
                'Lea Dubois' ,
                'jane.doe@example.org' ,
                'Decks' ,
                'jane.doe@example.org a déposé 12 fichiers dans le dossier « Decks ».' ,
                '11 sont dans le dossier. 1 contient un virus : il est refusé.' ,
                'Vous recevez ce courriel car vous avez créé le lien qui a reçu ces fichiers.' ,
                'https://app.example.org/posters?folder=200' ,
                'Acme' ,
            ] ,
            $this->parts()
        ) ;
        $this->assertSame( 12 , $this->told() ) ;
        $this->assertSame( 0 , $this->tell() , 'once' ) ;
        $this->assertSame( [] , $this->logged ) ;
    }

    /**
     * @return array<string, array{string, string|null, string}>
     */
    public static function outcomes() :array
    {
        return
        [
            'in the folder' => [ 'admitted' , null             , '1 est dans le dossier.' ] ,
            'held'          => [ 'held'     , 'unexamined'     , '1 est bloqué, car il n’a pas pu être examiné : un responsable du dossier doit l’accepter ou le supprimer.' ] ,
            'waits'         => [ 'pending'  , 'catalogueFull'  , '1 attend de pouvoir entrer dans le dossier.' ] ,
            'infected'      => [ 'refused'  , 'infected'       , '1 contient un virus : il est refusé.' ] ,
            'refused'       => [ 'refused'  , 'typeNotAllowed' , '1 est refusé.' ] ,
        ] ;
    }

    #[DataProvider( 'outcomes' )]
    public function testWhatBecomesOfAFileIsTold( string $status , ?string $reason , string $told ) :void
    {
        $this->keep( $status , $reason ) ;

        $this->assertSame( 1 , $this->tell() ) ;
        $this->assertSame( '1 fichier déposé dans « Decks »' , $this->sent[ 0 ]->getSubject() ) ;
        $this->assertSame( [ 'jane.doe@example.org a déposé 1 fichier dans le dossier « Decks ».' , $told ] , array_slice( $this->parts() , 3 , 2 ) ) ;
    }

    public function testTheMailWaitsForTheLastFile() :void
    {
        $this->keep( 'admitted' ) ;
        $this->keep( 'admitted' , fields : [ 'created' => '2027-01-12T08:50:00Z' ] ) ;

        $this->assertSame( [ 0 , 0 ] , [ $this->tell() , $this->told() ] , 'ten minutes, not more' ) ;

        $this->now = '2027-01-12T09:00:01Z' ;

        $this->assertSame( 1 , $this->tell() ) ;
        $this->assertStringContainsString( '2 fichiers' , (string) $this->sent[ 0 ]->getSubject() ) ;
    }

    public function testTheMailWaitsForTheExaminations() :void
    {
        $this->keep( 'admitted' ) ;
        $this->keep( 'pending' ) ;

        foreach ( [ null , 'examining' , 'examinationFailed' ] as $reason )
        {
            $this->waiting->deposits[ 'd1' ][ 'reason' ] = $reason ;

            $this->assertSame( [ 0 , 0 ] , [ $this->tell() , $this->told() ] , $reason ?? 'never examined' ) ;
        }
    }

    public function testEachLinkHasItsMail() :void
    {
        $this->keep( 'admitted' ) ;
        $this->keep( 'admitted' , fields : [ 'link' => '9002' ] ) ;
        $this->keep( 'pending'  , fields : [ 'link' => '9003' ] ) ;

        $this->assertSame( [ 2 , 2 ] , [ $this->tell() , $this->told() ] ) ;
    }

    public function testAClosedFolderIsNamedToWhoManagesItOnly() :void
    {
        $this->keep( 'admitted' , fields : [ 'isPartOf' => '221' ] ) ;
        $this->tell() ;

        $this->assertSame( '1 fichier déposé par un de vos liens' , $this->sent[ 0 ]->getSubject() ) ;
        $this->assertSame( [ '' , 'jane.doe@example.org a déposé 1 fichier par un de vos liens de partage.' , '' ] , [ $this->parts()[ 2 ] ?? null , $this->parts()[ 3 ] ?? null , $this->parts()[ 6 ] ?? null ] ) ;

        $this->enter( '73005' ) ;
        $this->keep( 'admitted' , fields : [ 'isPartOf' => '221' ] ) ;
        $this->tell() ;

        $this->assertSame( '1 fichier déposé dans « Oaks »' , $this->sent[ 1 ]->getSubject() ) ;
    }

    public function testAFolderGoneIsNotNamed() :void
    {
        $this->keep( 'pending' , 'folderGone' , [ 'isPartOf' => '999' ] ) ;

        $this->assertSame( 1 , $this->tell() ) ;
        $this->assertSame( '1 fichier déposé par un de vos liens' , $this->sent[ 0 ]->getSubject() ) ;
    }

    public function testNobodyToTellIsNotTriedAgain() :void
    {
        $this->keep( 'admitted' , fields : [ 'owner' => '79999' ] ) ;
        $this->assertSame( [ 0 , 1 , [] ] , [ $this->tell() , $this->told() , $this->logged ] , 'the account is gone' ) ;

        $this->ends[ 'user' ]->documents[ '73005' ][ 'status' ] = 'disabled' ;
        $this->keep( 'admitted' ) ;
        $this->assertSame( [ 0 , 2 , [] ] , [ $this->tell() , $this->told() , $this->logged ] ) ;

        $this->ends[ 'user' ]->documents[ '73005' ] = [ 'givenName' => 'Lea' , 'status' => 'active' ] ;
        $this->keep( 'admitted' ) ;
        $this->assertSame( [ 0 , 3 ] , [ $this->tell() , $this->told() ] ) ;
        $this->assertStringContainsString( 'has no address' , $this->logged[ 0 ] ?? '' ) ;
        $this->assertSame( [] , $this->sent ) ;
    }

    public function testAMailThatDoesNotLeaveIsTriedAgainForADay() :void
    {
        $this->mailDown = true ;

        $this->keep( 'admitted' ) ;

        $this->assertSame( [ 0 , 0 ] , [ $this->tell() , $this->told() ] ) ;
        $this->assertStringNotContainsString( 'm.durand@example.org' , implode( ' ' , $this->logged ) ) ;

        $this->mailDown = false ;

        $this->assertSame( [ 1 , 1 ] , [ $this->tell() , $this->told() ] , 'it leaves at the next run' ) ;

        $this->mailDown = true ;

        $this->keep( 'admitted' ) ;

        $this->now = '2027-01-13T08:30:01Z' ;

        $this->assertSame( [ 0 , 2 ] , [ $this->tell() , $this->told() ] ) ;
        $this->assertStringContainsString( 'given up' , implode( ' ' , $this->logged ) ) ;
    }
}
