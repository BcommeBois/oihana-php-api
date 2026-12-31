<?php

namespace tests\oihana\api\contact ;

use oihana\api\contact\ContactInput ;
use oihana\api\contact\ContactMessage ;
use oihana\api\exceptions\InvalidFieldsException ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

/**
 * What a message may tell, and what is refused.
 *
 * @package tests\oihana\api\contact
 * @author  Marc Alcaraz
 */
#[CoversClass( ContactInput::class )]
#[CoversClass( ContactMessage::class )]
final class ContactInputTest extends TestCase
{
    public function testAWholeMessageIsTaken() :void
    {
        $context = [ 'page' => '/customers/1234?tab=2' , 'search' => 'ristourne' , 'version' => '0.4.0' , 'commit' => '1ae39786' , 'browser' => 'Chrome 143' , 'device' => 'Windows · 1440 × 900' , 'reference' => '1234567890' ] ;

        $message = $this->message( [ 'kind' => 'question' , 'message' => "Bonjour,\n\nComment faire ?" , 'lang' => 'fr' , 'context' => $context ] ) ;

        $this->assertSame( [ 'question' , "Bonjour,\n\nComment faire ?" , 'fr' , $context ] , [ $message->kind , $message->message , $message->lang , $message->context ] ) ;
    }

    public function testEachKindIsTakenWithItsMessageAlone() :void
    {
        foreach( [ 'access' , 'data' , 'problem' , 'question' ] as $kind )
        {
            $message = $this->message( [ 'kind' => $kind , 'message' => 'Bonjour' ] ) ;

            $this->assertSame( [ $kind , null , [] ] , [ $message->kind , $message->lang , $message->context ] ) ;
        }
    }

    /**
     * A form writes a line break with two characters : 5 000 characters stay 5 000.
     */
    public function testTheLineBreaksOfAFormCountOnce() :void
    {
        $text = rtrim( str_repeat( "é\r\n" , 2500 ) ) ;

        $this->assertSame( rtrim( str_repeat( "é\n" , 2500 ) ) , $this->message( [ 'kind' => 'problem' , 'message' => $text ] )->message ) ;
        $this->assertSame( [ 'message' ] , $this->refused( [ 'kind' => 'problem' , 'message' => str_repeat( 'é' , 5001 ) ] ) ) ;
    }

    public function testWhatTellsNothingIsLeftOut() :void
    {
        foreach( [ null , [] , '' , [ 'page' => null , 'search' => '' , 'version' => '  ' ] ] as $context )
        {
            $this->assertSame( [] , $this->message( [ 'kind' => 'problem' , 'message' => 'Bonjour' , 'lang' => null , 'context' => $context ] )->context ) ;
        }

        $this->assertSame( [ 'page' => '/help' ] , $this->message( [ 'kind' => 'problem' , 'message' => 'Bonjour' , 'context' => [ 'page' => ' /help ' ] ] )->context ) ;
    }

    public function testWhatIsMissingIsRefused() :void
    {
        $this->assertSame( [ 'kind' , 'message' ] , $this->refused( [] ) ) ;
        $this->assertSame( [ 'message' ] , $this->refused( [ 'kind' => 'problem' , 'message' => " \n " ] ) ) ;
        $this->assertSame( [ 'kind' ] , $this->refused( [ 'kind' => 'other' , 'message' => 'Bonjour' ] ) ) ;
        $this->assertSame( [ 'kind' ] , $this->refused( [ 'kind' => [ 'problem' ] , 'message' => 'Bonjour' ] ) ) ;
        $this->assertSame( [ 'message' ] , $this->refused( [ 'kind' => 'problem' , 'message' => [ 'Bonjour' ] ] ) ) ;
        $this->assertSame( [ 'lang' ] , $this->refused( [ 'kind' => 'problem' , 'message' => 'Bonjour' , 'lang' => 'es' ] ) ) ;
    }

    /**
     * Nobody chooses who receives the message, nor signs it with another name.
     */
    public function testAFieldThatIsNotExpectedIsRefused() :void
    {
        foreach( [ 'to' , 'email' , 'emails' , 'replyTo' , 'from' , 'name' , 'subject' ] as $field )
        {
            $this->assertSame( [ $field ] , $this->refused( [ 'kind' => 'problem' , 'message' => 'Bonjour' , $field => 'paul@example.com' ] ) ) ;
        }

        $this->assertSame( [ 'context' ] , $this->refused( [ 'kind' => 'problem' , 'message' => 'Bonjour' , 'context' => [ 'user' => 'Paul' ] ] ) ) ;
    }

    public function testWhatIsToldHoldsOnOneShortLine() :void
    {
        $context = fn( array $context ) :array => $this->refused( [ 'kind' => 'problem' , 'message' => 'Bonjour' , 'context' => $context ] ) ;

        $this->assertSame( [ 'context.device'  ] , $context( [ 'device'  => "Windows\nBcc: paul@example.com" ] ) ) ;
        $this->assertSame( [ 'context.browser' ] , $context( [ 'browser' => "Chrome\u{2028}143" ] ) ) ;
        $this->assertSame( [ 'context.search'  ] , $context( [ 'search'  => str_repeat( 'é' , 301 ) ] ) ) ;
        $this->assertSame( [ 'context.version' ] , $context( [ 'version' => [ '0.4.0' ] ] ) ) ;
        $this->assertSame( [ 'context.search'  ] , $context( [ 'search'  => "\xE9" ] ) ) ;
    }

    /**
     * The mail links to the page : it never leaves the application.
     */
    public function testAPageOfAnotherSiteIsRefused() :void
    {
        foreach( [ 'https://site.example' , '//site.example' , '/\\site.example' , "/\t/site.example" , 'help' , 'javascript:alert(1)' ] as $page )
        {
            $this->assertSame( [ 'context.page' ] , $this->refused( [ 'kind' => 'problem' , 'message' => 'Bonjour' , 'context' => [ 'page' => $page ] ] ) , $page ) ;
        }
    }

    public function testATextThatIsNotUtf8IsRefused() :void
    {
        $this->assertSame( [ 'message' ] , $this->refused( [ 'kind' => 'problem' , 'message' => "Probl\xE8me" ] ) ) ;
    }

    public function testTheLimitsAreThoseOfTheApplication() :void
    {
        $input = new ContactInput( [ 'fr' ] , maxMessage : 10 , maxContext : 5 ) ;

        $this->assertSame( 'Bonjour' , $input->message( [ 'kind' => 'problem' , 'message' => 'Bonjour' ] )->message ) ;

        try
        {
            $input->message( [ 'kind' => 'problem' , 'message' => 'Bonjour à tous' , 'context' => [ 'page' => '/customers' ] ] ) ;
            $this->fail( 'both are too long' ) ;
        }
        catch( InvalidFieldsException $exception )
        {
            $this->assertEqualsCanonicalizing( [ 'message' , 'context.page' ] , array_keys( $exception->errors ) ) ;
        }
    }

    /**
     * @param array<array-key, mixed> $body
     */
    private function message( array $body ) :ContactMessage
    {
        return new ContactInput( [ 'fr' , 'en' ] )->message( $body ) ;
    }

    /**
     * Returns the fields a message is refused for.
     *
     * @param array<array-key, mixed> $body
     *
     * @return list<string>
     */
    private function refused( array $body ) :array
    {
        try
        {
            $this->message( $body ) ;
        }
        catch( InvalidFieldsException $exception )
        {
            return array_keys( $exception->errors ) ;
        }

        return [] ;
    }
}
