<?php

namespace tests\oihana\api\medias ;

use stdClass ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\MediaHeldReader ;
use oihana\api\medias\MediaSize ;
use oihana\api\medias\enums\MediaRelation ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;
use oihana\auth\CapabilityEnforcerInterface ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use Psr\Log\AbstractLogger ;

use Stringable ;

use xyz\oihana\schema\auth\Role ;

/**
 * The media of the records another record holds, read once that record is : the icon of the teams of a person, and of the
 * badges of these teams.
 *
 * @package tests\oihana\api\medias
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaHeldReader::class )]
final class MediaHeldReaderTest extends TestCase
{
    private MediaHeldModel $badges ;

    private MediaHeldModel $teams ;

    /**
     * What was logged.
     *
     * @var list<string>
     */
    private array $logs = [] ;

    protected function setUp() :void
    {
        $this->teams  = new MediaHeldModel( [ '7' => self::icon( '42' ) , '8' => null , '9' => self::icon( '43' , 'secrets' ) ] ) ;
        $this->badges = new MediaHeldModel( [ '7' => self::icon( '44' ) , '21' => self::icon( '45' ) ] ) ;
    }

    /**
     * @return array<string, mixed>
     */
    private static function icon( string $key , string $catalogue = 'icons' ) :array
    {
        return
        [
            '_key'           => $key ,
            'name'           => 'Leaf' ,
            'catalogue'      => $catalogue ,
            'nature'         => 'hosted' ,
            'encodingFormat' => 'image/png' ,
            'sha256'         => str_repeat( 'a' , 64 ) ,
            'width'          => 640 ,
            'height'         => 640 ,
            'contentUrl'     => "https://api.example.org/medias/$key/content" ,
            'datePublished'  => '2026-01-02T10:00:00Z' ,
            'expires'        => null ,
        ] ;
    }

    private function reader( bool $enforced = true , ?string $publicUrl = null ) :MediaHeldReader
    {
        $enforcer = $this->createStub( CapabilityEnforcerInterface::class ) ;

        $enforcer->method( 'has' )->willReturnCallback
        (
            static fn( string $userId , string $object , string $capability ) :bool => $userId === 'u42' && $object === '/medias' && $capability === 'catalogue.icons'
        ) ;

        $logger = new class( $this->logs ) extends AbstractLogger
        {
            /**
             * @param list<string> $logs
             */
            public function __construct( private array &$logs )
            {
            }

            /**
             * @param mixed        $level
             * @param array<mixed> $context
             */
            public function log( $level , string|Stringable $message , array $context = [] ) :void
            {
                $this->logs[] = (string) $message ;
            }
        } ;

        return new MediaHeldReader
        (
            new Catalogues
            ([
                new Catalogue( 'icons'   , 'Icons'   , [ 'image/*' ] , 1024 , public : true , maxPixels : 1000 , sizes : [ new MediaSize( 'thumb' , 160 , 160 ) ] ) ,
                new Catalogue( 'secrets' , 'Secrets' , [ 'image/*' ] , 1024 , maxPixels : 1000 ) ,
            ]) ,
            '/medias' ,
            $enforced ? $enforcer : null ,
            $publicUrl ,
            $logger
        ) ;
    }

    /**
     * @return array{ 'teams' : MediaHeldModel , 'teams.badges' : MediaHeldModel }
     */
    private function models() :array
    {
        return [ 'teams' => $this->teams , 'teams.badges' => $this->badges ] ;
    }

    private static function person() :stdClass
    {
        return (object)
        [
            '_key'  => '1' ,
            'teams' =>
            [
                (object) [ '_key' => '7' , 'badges' => [ [ '_key' => '21' ] , [ '_key' => '22' ] ] ] ,
                (object) [ '_key' => '8' , 'badges' => [ [ '_key' => '21' ] ] ] ,
            ] ,
        ] ;
    }

    public function testTheRecordsHeldAtEachPathReceiveTheirIcon() :void
    {
        $person = self::person() ;

        $this->reader()->show( $person , $this->models() , 'icon' , 'u42' ) ;

        $this->assertSame( '42' , $person->teams[ 0 ]->icon[ '_key' ] ) ;
        $this->assertObjectHasProperty( 'icon' , $person->teams[ 1 ] ) ;
        $this->assertNull( $person->teams[ 1 ]->icon , 'it has none' ) ;
        $this->assertSame( '45' , $person->teams[ 0 ]->badges[ 0 ][ 'icon' ][ '_key' ] , 'the badge 7 is not the team 7' ) ;
        $this->assertSame( '45' , $person->teams[ 1 ]->badges[ 0 ][ 'icon' ][ '_key' ] , 'the same badge in another team' ) ;
        $this->assertArrayHasKey( 'icon' , $person->teams[ 0 ]->badges[ 1 ] ) ;
        $this->assertNull( $person->teams[ 0 ]->badges[ 1 ][ 'icon' ] , 'its record is gone' ) ;
        $this->assertObjectNotHasProperty( 'icon' , $person , 'the record itself is left as it is' ) ;
    }

    public function testAnIconHasItsShortForm() :void
    {
        $person = self::person() ;

        $this->reader( publicUrl : 'https://api.example.org/files' )->show( $person , $this->models() , 'icon' , 'u42' ) ;

        $icon = $person->teams[ 0 ]->icon ;

        ksort( $icon ) ;

        $this->assertSame( [ '_key' , 'contentUrl' , 'encodingFormat' , 'thumbnail' ] , array_keys( $icon ) ) ;
        $this->assertStringContainsString( 'https://api.example.org/files/42' , (string) json_encode( $icon[ 'thumbnail' ] , JSON_UNESCAPED_SLASHES ) , 'it is read without a token' ) ;
    }

    /**
     * What is read is asked once by model, for a list of records too : the number of persons does not count.
     */
    public function testEachModelIsReadOnce() :void
    {
        $persons = [ self::person() , self::person() , (object) [ '_key' => '2' , 'teams' => [ (object) [ '_key' => '9' ] ] ] ] ;

        $this->reader()->show( $persons , $this->models() , 'icon' , 'u42' ) ;

        $this->assertCount( 1 , $this->teams->calls ) ;
        $this->assertCount( 1 , $this->badges->calls ) ;

        $this->assertSame
        (
            [
                Arango::CONDITIONS   => [ 'doc._key IN @' . MediaHeldReader::BIND_KEYS ] ,
                Arango::BINDS        => [ MediaRelation::BIND => [ 'icons' ] , MediaHeldReader::BIND_KEYS => [ '7' , '8' , '9' ] ] ,
                Arango::LIMIT        => 3 ,
                Arango::QUERY_FIELDS => [ '_key' => Filter::DEFAULT , 'icon' => Filter::EDGE ] ,
            ] ,
            $this->teams->calls[ 0 ]
        ) ;

        $this->assertSame( '42' , $persons[ 1 ]->teams[ 0 ]->icon[ '_key' ] ) ;
        $this->assertNull( $persons[ 2 ]->teams[ 0 ]->icon , 'its catalogue is not read by the person' ) ;
    }

    public function testAModelNamedAtTwoPathsIsReadOnce() :void
    {
        $record = [ 'teams' => [ [ '_key' => '7' ] ] , 'service' => [ 'team' => [ '_key' => '8' ] , 'first' => (object) [ '_key' => '7' ] ] ] ;

        $this->reader()->show( $record , [ 'teams' => $this->teams , 'service.team' => $this->teams , 'service.first' => $this->teams ] , 'icon' , 'u42' ) ;

        $this->assertCount( 1 , $this->teams->calls ) ;
        $this->assertSame( [ '7' , '8' ] , $this->teams->calls[ 0 ][ Arango::BINDS ][ MediaHeldReader::BIND_KEYS ] ) ;
        $this->assertSame( '42' , $record[ 'teams' ][ 0 ][ 'icon' ][ '_key' ] , 'an array' ) ;
        $this->assertSame( '42' , $record[ 'service' ][ 'first' ]->icon[ '_key' ] , 'one object' ) ;
        $this->assertNull( $record[ 'service' ][ 'team' ][ 'icon' ] ) ;
    }

    public function testARecordOfItsClassReceivesItsIcon() :void
    {
        $person = (object) [ 'teams' => [ new Role( [ '_key' => '7' , 'name' => 'editor' ] ) ] ] ;

        $this->reader()->show( $person , $this->models() , 'icon' , 'u42' ) ;

        $this->assertSame( '42' , $person->teams[ 0 ]->icon[ '_key' ] ) ;
    }

    /**
     * @return array<string, array{ mixed }>
     */
    public static function withoutRecords() :array
    {
        return
        [
            'nothing'                => [ null ] ,
            'a number'               => [ 3 ] ,
            'an empty list'          => [ [] ] ,
            'a record without teams' => [ (object) [ '_key' => '1' ] ] ,
            'no team'                => [ (object) [ '_key' => '1' , 'teams' => [] ] ] ,
            'teams that are keys'    => [ (object) [ '_key' => '1' , 'teams' => [ '7' , '8' ] ] ] ,
            'a team without a key'   => [ (object) [ '_key' => '1' , 'teams' => [ [ 'name' => 'editor' ] ] ] ] ,
        ] ;
    }

    #[DataProvider( 'withoutRecords' )]
    public function testWithoutARecordNothingIsReadNorChanged( mixed $result ) :void
    {
        $before = serialize( $result ) ;

        $this->reader()->show( $result , $this->models() , 'icon' , 'u42' ) ;

        $this->assertSame( $before , serialize( $result ) ) ;
        $this->assertSame( [] , [ ...$this->teams->calls , ...$this->badges->calls ] ) ;
    }

    /**
     * Who reads no catalogue is answered as when there is no icon, without a query.
     */
    public function testWhoReadsNoCatalogueSeesNoIcon() :void
    {
        foreach ( [ [ true , 'u7' ] , [ true , null ] , [ false , 'u42' ] ] as [ $enforced , $userId ] )
        {
            $person = self::person() ;

            $this->reader( $enforced )->show( $person , $this->models() , 'icon' , $userId ) ;

            $this->assertObjectHasProperty( 'icon' , $person->teams[ 0 ] ) ;
            $this->assertNull( $person->teams[ 0 ]->icon ) ;
        }

        $this->assertSame( [] , $this->teams->calls ) ;
        $this->assertSame( [] , $this->logs ) ;
    }

    /**
     * An icon never keeps the record of a person from being shown.
     */
    public function testAReadingThatFailsLeavesTheIconsOut() :void
    {
        $this->badges->down = true ;

        $person = self::person() ;

        $this->reader()->show( $person , $this->models() , 'icon' , 'u42' ) ;

        $this->assertNull( $person->teams[ 0 ]->icon ) ;
        $this->assertNull( $person->teams[ 0 ]->badges[ 0 ][ 'icon' ] ) ;
        $this->assertCount( 1 , $this->logs ) ;
        $this->assertStringContainsString( '"icon"' , $this->logs[ 0 ] ) ;
        $this->assertStringContainsString( 'the base does not answer' , $this->logs[ 0 ] ) ;
        $this->assertStringNotContainsString( 'lea@example.com' , $this->logs[ 0 ] , 'an address is not written whole' ) ;
    }
}
