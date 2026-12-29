<?php

namespace tests\oihana\api\webhooks ;

use oihana\api\webhooks\ZitadelEvent ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\TestWith ;
use PHPUnit\Framework\TestCase ;

/**
 * An event read as Zitadel sends it, and as a template may write it.
 */
#[CoversClass( ZitadelEvent::class )]
final class ZitadelEventTest extends TestCase
{
    /**
     * The body Zitadel sends.
     */
    private const array BODY =
    [
        'aggregateID'   => 'account-1' ,
        'aggregateType' => 'user' ,
        'resourceOwner' => 'organization-1' ,
        'instanceID'    => 'instance-1' ,
        'version'       => 'v2' ,
        'sequence'      => 42 ,
        'event_type'    => 'user.locked' ,
        'created_at'    => '2026-12-29T13:05:02.123456789Z' ,
        'userID'        => 'author-1' ,
    ] ;

    public function testTheBodyOfZitadelIsRead() :void
    {
        $event = $this->event( self::BODY ) ;

        $this->assertSame( 'account-1'   , $event?->aggregateId , 'The account, not the author.' ) ;
        $this->assertSame( 'user.locked' , $event->type ) ;
        $this->assertSame( 'instance-1:user:account-1:42' , $event->id ) ;
        $this->assertSame( '2026-12-29T13:05:02.123456789Z' , $event->createdAt ) ;
        $this->assertSame( 1798549502 , $event->date()?->getTimestamp() ) ;
        $this->assertSame( date_default_timezone_get() , $event->date()->getTimezone()->getName() ) ;
    }

    #[TestWith([ 'aggregateID' , 'account-2'  ])]
    #[TestWith([ 'instanceID'  , 'instance-2' ])]
    #[TestWith([ 'sequence'    , 43           ])]
    public function testAnotherEventHasAnotherId( string $field , string|int $value ) :void
    {
        $this->assertNotSame( $this->event( self::BODY )?->id , $this->event( [ $field => $value ] + self::BODY )?->id ) ;
    }

    public function testTheNumberOfTheEventIsKeptWhenThereIsOne() :void
    {
        $this->assertSame( 'evt-1' , $this->event( [ 'id' => 'evt-1' ] + self::BODY )?->id ) ;
    }

    public function testNothingTellsAnEventWithoutItsRank() :void
    {
        $this->assertNull( $this->event( array_diff_key( self::BODY , [ 'sequence' => true ] ) )?->id ) ;
    }

    public function testTheNamesOfATemplateAreRead() :void
    {
        $event = $this->event( [ 'aggregate_id' => 7 , 'eventType' => 'user.locked' , 'creationDate' => '2026-12-29T13:05:02Z' ] ) ;

        $this->assertSame( '7' , $event?->aggregateId ) ;
        $this->assertSame( 'user.locked' , $event->type ) ;
        $this->assertSame( 1798549502 , $event->date()?->getTimestamp() ) ;
    }

    #[TestWith([ 'not json'                 ])]
    #[TestWith([ '"text"'                   ])]
    #[TestWith([ '{}'                       ])]
    #[TestWith([ '{"aggregateID":""}'       ])]
    #[TestWith([ '{"aggregateID":["a","b"]}' ])]
    public function testABodyThatNamesNoAccountIsNoEvent( string $body ) :void
    {
        $this->assertNull( ZitadelEvent::fromBody( $body ) ) ;
    }

    public function testADateThatCannotBeReadIsNone() :void
    {
        $this->assertNull( new ZitadelEvent( 'account-1' )->date() ) ;
        $this->assertNull( new ZitadelEvent( 'account-1' , createdAt : 'some day' )->date() ) ;
    }

    /**
     * Reads a body.
     *
     * @param array<string, mixed> $body The fields.
     *
     * @return ZitadelEvent|null The event.
     */
    private function event( array $body ) :?ZitadelEvent
    {
        return ZitadelEvent::fromBody( (string) json_encode( $body ) ) ;
    }
}
