<?php

namespace tests\oihana\api\legal ;

use oihana\api\legal\LegalReminderMailer ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

/**
 * The mail that names the texts that wait for a person.
 *
 * @package tests\oihana\api\legal
 * @author  Marc Alcaraz
 */
#[CoversClass( LegalReminderMailer::class )]
final class LegalReminderMailerTest extends TestCase
{
    protected function setUp() :void
    {
        $this->mailbox = new LegalMailbox() ;
    }

    /**
     * What leaves.
     */
    private LegalMailbox $mailbox ;

    public function testAMailNamesEveryTextThatWaits() :void
    {
        $mailer = new LegalReminderMailer( $this->mailbox , 'https://app.example.org' , timezone : 'Europe/Paris' , variables : [ 'companyName' => 'Acme' ] ) ;

        $mailer->send( $this->person() ,
        [
            $this->text( 'Vos données' , [ 'changeSummary' => 'une durée' ]                                       , known : true  ) ,
            $this->text( 'Règles'      , [ 'changeSummary' => 'un mot' , 'deadline' => '2030-04-15T22:00:00Z' ] , known : false ) ,
        ]) ;

        $this->assertSame
        (
            [
                'to'        => 'ada@example.org' ,
                'subject'   => "2 textes à lire dans l'application" ,
                'template'  => 'legal-reminder' ,
                'variables' =>
                [
                    'companyName' => 'Acme' ,
                    'documents'   =>
                    [
                        [ 'deadline' => ''              , 'summary' => 'une durée' , 'title' => 'Vos données' ] ,
                        [ 'deadline' => '16 avril 2030' , 'summary' => ''          , 'title' => 'Règles'      ] , // they never read it : all of it is new
                    ] ,
                    'email'       => 'ada@example.org' ,
                    'firstName'   => 'Ada' ,
                    'lastName'    => 'Byron' ,
                    'openUrl'     => 'https://app.example.org' ,
                ] ,
                'toName'    => 'Ada Byron' ,
            ] ,
            $this->mailbox->mails[ 0 ]
        ) ;
    }

    public function testASingleTextAndAPersonWithoutAName() :void
    {
        new LegalReminderMailer( $this->mailbox , 'https://app.example.org' )->send( (object) [ 'email' => 'ada@example.org' ] , [ $this->text( 'Règles' ) ] ) ;

        $mail = $this->mailbox->mails[ 0 ] ;

        $this->assertSame( "1 texte à lire dans l'application" , $mail[ 'subject' ] ) ;
        $this->assertNull( $mail[ 'toName' ] ) ;
        $this->assertSame( '' , $mail[ 'variables' ][ 'firstName' ] ) ;
    }

    public function testTheWordsAreThoseOfTheApplication() :void
    {
        $mailer = new LegalReminderMailer( $this->mailbox , 'https://app.example.org' , 'other' , 'One text' , '%d texts' , 'en_US' , 'UTC' ) ;
        $text   = $this->text( 'Terms' , [ 'deadline' => '2030-04-16T00:00:00Z' ] ) ;

        $mailer->send( $this->person() , [ $text ] ) ;
        $mailer->send( $this->person() , [ $text , $text , $text ] ) ;

        [ $one , $three ] = $this->mailbox->mails ;

        $this->assertSame( [ 'other' , 'One text' , '3 texts' ] , [ $one[ 'template' ] , $one[ 'subject' ] , $three[ 'subject' ] ] ) ;
        $this->assertSame( 'April 16, 2030' , $one[ 'variables' ][ 'documents' ][ 0 ][ 'deadline' ] ) ;
    }

    /**
     * Returns a person.
     */
    private function person() :object
    {
        return (object) [ 'email' => 'ada@example.org' , 'givenName' => 'Ada' , 'familyName' => 'Byron' ] ;
    }

    /**
     * Returns a text that waits.
     *
     * @param array<string, mixed> $version
     */
    private function text( string $title , array $version = [] , bool $known = false ) :object
    {
        return (object) [ 'alternateName' => $title , 'agreement' => $known ? (object) [ 'version' => 1 ] : null , 'currentVersion' => (object) $version ] ;
    }
}
