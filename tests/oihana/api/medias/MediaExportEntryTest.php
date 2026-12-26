<?php

namespace tests\oihana\api\medias ;

use InvalidArgumentException ;

use oihana\api\medias\MediaExportEntry ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

/**
 * Tests of {@see MediaExportEntry} : what an archive tells of a media, each value checked, nothing else read.
 *
 * @package tests\oihana\api\medias
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaExportEntry::class )]
final class MediaExportEntryTest extends TestCase
{
    use MediaArchiveFixtureTrait ;

    /**
     * What an archive tells of a video of another site.
     */
    private const array VIDEO =
    [
        'embedUrl'   => 'https://vimeo.com/76979871' ,
        'nature'     => 'embedded' ,
        'provenance' => 'uploaded' ,
        'source'     => [ 'name' => 'vimeo' , 'identifier' => '76979871' ] ,
    ] ;

    public function testAFileIsReadWithWhatItsRecordTells() :void
    {
        $usage = [ 'resource' => 'shows' , 'property' => 'image' , 'identifier' => 505 , 'position' => 2 ] ;
        $entry = new MediaExportEntry( self::told( 'one' , 'One' ,
        [
            'caption'     => [ 'fr' => 'Un' , 'en' => 'One' ] ,
            'dateCreated' => '2026-05-14T10:32:07+02:00' ,
            'expires'     => '2027-03-31T21:59:59Z' ,
            'folder'      => [ 'Shows' , 'Summer' ] ,
            'published'   => true ,
            'source'      => [ 'name' => 'shop' , 'identifier' => '42' , 'checksum' => 'abc' , 'other' => 'left' ] ,
            'usages'      => [ $usage , [ 'resource' => 'shows' , 'property' => 'image' , 'identifier' => 'S-204' ] ] ,
        ])) ;

        $this->assertSame
        (
            [ 'caption' => [ 'fr' => 'Un' , 'en' => 'One' ] , 'name' => 'One' , 'dateCreated' => '2026-05-14T10:32:07+02:00' , 'expires' => '2027-03-31T21:59:59Z' ] ,
            $entry->fields
        ) ;
        $this->assertSame( [ 'Shows' , 'Summer' ] , $entry->folder ) ;
        $this->assertSame( [ 'name' => 'shop' , 'identifier' => '42' , 'checksum' => 'abc' ] , array_replace( [ 'name' => null , 'identifier' => null , 'checksum' => null ] , (array) $entry->source ) ) ;
        $this->assertSame( [ $usage , [ 'resource' => 'shows' , 'property' => 'image' , 'identifier' => 'S-204' , 'position' => 0 ] ] , $entry->usages ) ;
        $this->assertSame( [ 'text/plain' , 'uploaded' , true , hash( 'sha256' , 'one' ) ] , [ $entry->mimeType , $entry->provenance , $entry->published , $entry->sha256 ] ) ;
        $this->assertSame( [ hash( 'sha256' , 'one' ) , 'One' ] , [ $entry->identity() , $entry->label() ] ) ;
    }

    public function testAMediaOfAnotherSiteIsKnownByItsIdentityThere() :void
    {
        $entry = new MediaExportEntry( [ ...self::VIDEO , 'duration' => 62.5 ] ) ;

        $this->assertSame( [ 'vimeo 76979871' , 'vimeo 76979871' ] , [ $entry->identity() , $entry->label() ] , 'its address is never shown' ) ;
        $this->assertSame( [ 'https://vimeo.com/76979871' , '' , '' ] , [ $entry->address , $entry->mimeType , $entry->sha256 ] ) ;
        $this->assertSame( [ 'duration' => 62.5 ] , $entry->facts->values ) ;
    }

    public function testNothingElseIsRead() :void
    {
        $entry = new MediaExportEntry( self::told( 'one' , 'One' , [ 'owner' => 'u42' , 'datePublished' => '2027-01-01T00:00:00Z' , 'closedIn' => '7' , 'storage' => 'disk' ] ) ) ;

        $this->assertSame( [ 'name' => 'One' ] , $entry->fields ) ;
        $this->assertFalse( $entry->published ) ;
    }

    public function testTheSizeOfAnImageIsMeasuredAgain() :void
    {
        $sides = [ 'width' => 20000 , 'height' => 10 ] ;

        $this->assertSame( [] , new MediaExportEntry( self::told( 'one' , 'One' , [ ...$sides , 'encodingFormat' => 'image/png' ] ) )->facts->values , 'larger than what is told of a video' ) ;
    }

    public function testThePhotoTellsWhatItsRecordShowedOnly() :void
    {
        $photo = [ 'encodingFormat' => 'image/jpeg' , 'exifData' => [ [ 'name' => 'copyright' , 'value' => 'Someone' ] ] , 'keywords' => 'larch' ] ;

        $this->assertSame
        (
            [ 'author' => 'keep' , 'camera' => 'drop' , 'caption' => 'drop' , 'dateCreated' => 'drop' , 'keywords' => 'keep' , 'location' => 'drop' ] ,
            new MediaExportEntry( self::told( 'one' , 'One' , $photo ) )->photoData
        ) ;

        $photo = [ 'encodingFormat' => 'image/jpeg' , 'exifData' => [ [ 'name' => 'model' , 'value' => 'Model One' ] ] , 'caption' => 'North' , 'contentLocation' => [ 'geo' => [] ] , 'dateCreated' => '2026-05-14' ] ;

        $this->assertSame
        (
            [ 'author' => 'drop' , 'camera' => 'keep' , 'caption' => 'keep' , 'dateCreated' => 'keep' , 'keywords' => 'drop' , 'location' => 'keep' ] ,
            new MediaExportEntry( self::told( 'one' , 'One' , $photo ) )->photoData
        ) ;
    }

    /**
     * @param array<string, mixed> $fields
     */
    #[DataProvider( 'unreadable' )]
    public function testAValueThatCannotBeReadIsRefused( array $fields , string $field ) :void
    {
        $this->expectException( InvalidArgumentException::class ) ;
        $this->expectExceptionMessage( $field ) ;

        new MediaExportEntry( self::told( 'one' , 'One' , $fields ) ) ;
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function unreadable() :array
    {
        $usage = [ 'resource' => 'shows' , 'property' => 'image' , 'identifier' => 505 ] ;

        return
        [
            'a media without a file'     => [ [ 'nature' => 'remote' ] , '"nature"' ] ,
            'no hash'                    => [ [ 'sha256' => null ] , '"sha256"' ] ,
            'a hash that makes a path'   => [ [ 'sha256' => '../../etc/passwd' ] , '"sha256"' ] ,
            'a hash and a line'          => [ [ 'sha256' => hash( 'sha256' , 'one' ) . "\n" ] , '"sha256"' ] ,
            'no type'                    => [ [ 'encodingFormat' => '' ] , '"encodingFormat"' ] ,
            'a provenance not known'     => [ [ 'provenance' => 'stolen' ] , '"provenance"' ] ,
            'a name no text'             => [ [ 'name' => 5 ] , '"name"' ] ,
            'a caption no language'      => [ [ 'caption' => [ 'french' => 'Un' ] ] , '"caption"' ] ,
            'a date not one'             => [ [ 'expires' => 'soon' ] , '"expires"' ] ,
            'a folder not a path'        => [ [ 'folder' => 'Shows' ] , '"folder"' ] ,
            'a folder without a name'    => [ [ 'folder' => [ 'Shows' , '' ] ] , '"folder"' ] ,
            'a folder with a space'      => [ [ 'folder' => [ ' Shows' ] ] , '"folder"' ] ,
            'a folder no list'           => [ [ 'folder' => [ 'a' => 'Shows' ] ] , '"folder"' ] ,
            'a source without a name'    => [ [ 'source' => [ 'identifier' => '42' ] ] , '"source"' ] ,
            'a source with an empty one' => [ [ 'source' => [ 'name' => 'shop' , 'identifier' => ' ' ] ] , '"source"' ] ,
            'a source with a table'      => [ [ 'source' => [ 'name' => 'shop' , 'identifier' => '42' , 'checksum' => [] ] ] , '"checksum"' ] ,
            'pictures no list'           => [ [ 'companions' => 'picture' ] , '"companions"' ] ,
            'a picture without a hash'   => [ [ 'companions' => [ [ 'role' => 'thumbnail' ] ] ] , '"companions"' ] ,
            'a picture that is a path'   => [ [ 'companions' => [ [ 'role' => 'thumbnail' , 'sha256' => '../a' , 'encodingFormat' => 'image/webp' , 'contentSize' => 1 ] ] ] , '"' ] ,
            'exif no list'               => [ [ 'exifData' => 'Model One' ] , '"exifData"' ] ,
            'a length not one'           => [ [ 'duration' => 'long' ] , 'duration' ] ,
            'usages no list'             => [ [ 'usages' => 'shows' ] , '"usages"' ] ,
            'a usage no table'           => [ [ 'usages' => [ 'shows' ] ] , '"usages"' ] ,
            'a usage of nothing'         => [ [ 'usages' => [ [ ...$usage , 'identifier' => null ] ] ] , '"usages"' ] ,
            'a usage of no type'         => [ [ 'usages' => [ [ ...$usage , 'resource' => '' ] ] ] , '"resource"' ] ,
            'a usage of no property'     => [ [ 'usages' => [ [ ...$usage , 'property' => '' ] ] ] , '"property"' ] ,
            'a place not a number'       => [ [ 'usages' => [ [ ...$usage , 'position' => 'first' ] ] ] , '"usages"' ] ,
        ] ;
    }

    public function testAMediaOfAnotherSiteTellsItsAddressAndItsSource() :void
    {
        foreach ( [ 'embedUrl' , 'source' ] as $field )
        {
            try
            {
                new MediaExportEntry( array_diff_key( self::VIDEO , [ $field => true ] ) ) ;
                $this->fail( $field ) ;
            }
            catch ( InvalidArgumentException $exception )
            {
                $this->assertStringContainsString( $field , $exception->getMessage() ) ;
            }
        }
    }

    public function testAnIdentityIsReadInAnObjectToo() :void
    {
        $this->assertSame( 'vimeo 42' , MediaExportEntry::identityOf( (object) [ 'name' => 'vimeo' , 'identifier' => '42' ] ) ) ;
        $this->assertSame( ''         , MediaExportEntry::identityOf( [ 'name' => 'vimeo' ] ) ) ;
        $this->assertSame( ''         , MediaExportEntry::identityOf( null ) ) ;
    }
}
