<?php

namespace tests\oihana\api\medias ;

use Imagick ;
use ImagickPixel ;
use InvalidArgumentException ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\MediaCompanion ;
use oihana\api\medias\MediaCopier ;
use oihana\api\medias\MediaCopiesRun ;
use oihana\api\medias\MediaCopy ;
use oihana\api\medias\MediaSize ;
use oihana\api\medias\Storages ;
use oihana\api\medias\diagnosis\OrphanFile ;
use oihana\api\medias\enums\MediaCompanionRole ;
use oihana\api\medias\enums\MediaCopies ;
use oihana\api\medias\enums\MediaNature ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaRejection ;
use oihana\api\medias\exceptions\MediaRejectedException ;
use oihana\arango\enums\Arango ;
use oihana\files\enums\ImageFit ;
use oihana\files\enums\ImageFormat ;
use oihana\files\enums\ImageMimeType ;
use oihana\files\storage\DiskStorage ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use function oihana\files\deleteDirectory ;

/**
 * The copies of the images : made from the original, upright, fitted, never larger, in the format the reader accepts,
 * kept by the hash of what made them ; made in a run, and pruned.
 */
#[CoversClass( MediaCopier::class )]
#[CoversClass( MediaCopy::class )]
#[CoversClass( MediaCopiesRun::class )]
final class MediaCopierTest extends TestCase
{
    use PhotoFixtureTrait ;

    private RoomStorage $copies ;

    private string $directory ;

    private MediaCopiesModel $model ;

    private DiskStorage $originals ;

    protected function setUp() :void
    {
        $this->directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'oihana-media-copier-' . bin2hex( random_bytes( 4 ) ) ;

        mkdir( $this->directory . '/storage' , 0777 , true ) ;
        mkdir( $this->directory . '/copies'  , 0777 , true ) ;

        $this->model     = new MediaCopiesModel() ;
        $this->originals = new DiskStorage( $this->directory . '/storage' ) ;
        $this->copies    = new RoomStorage( new DiskStorage( $this->directory . '/copies' ) , free : 1_000_000_000 , total : 2_000_000_000 ) ;
    }

    protected function tearDown() :void
    {
        if ( is_dir( $this->directory ) )
        {
            deleteDirectory( $this->directory ) ;
        }
    }

    /**
     * A catalogue of photos : a square thumb of 50, a medium of 200 wide.
     *
     * @param list<string> $formats
     */
    private static function photos( string $copies = MediaCopies::DEMAND , array $formats = [ ImageFormat::WEBP ] , int $quality = 80 , string $key = 'photos' ) :Catalogue
    {
        return new Catalogue
        (
            $key ,
            'Photos' ,
            [ 'image/*' ] ,
            10_000_000 ,
            maxPixels : 40_000_000 ,
            sizes     :
            [
                new MediaSize( 'thumb'  , 50 , 50 , ImageFit::COVER ) ,
                new MediaSize( 'medium' , 200 ) ,
            ] ,
            copies    : $copies ,
            formats   : $formats ,
            quality   : $quality
        ) ;
    }

    private function copier( ?Catalogue $catalogue = null , ?int $minFreeBytes = null , ?Catalogue ...$others ) :MediaCopier
    {
        return new MediaCopier
        (
            new Catalogues( array_values( array_filter( [ $catalogue ?? self::photos() , ...$others ] ) ) ) ,
            new Storages( [ 'disk' => $this->originals ] , [ 'disk' => $this->copies ] , minFreeBytes : $minFreeBytes === null ? [] : [ 'disk' => $minFreeBytes ] ) ,
            $this->model ,
            temporary : $this->directory
        ) ;
    }

    /**
     * Stores an image, and gives its hash.
     */
    private function storeImage( int $width , int $height , string $color = 'white' , string $format = 'jpeg' ) :string
    {
        $image = new Imagick() ;
        $image->newImage( $width , $height , new ImagickPixel( $color ) ) ;
        $image->setImageFormat( $format ) ;

        return $this->storeFile( $image->getImageBlob() ) ;
    }

    private function storeFile( string $content ) :string
    {
        $file = $this->directory . '/' . bin2hex( random_bytes( 4 ) ) ;
        file_put_contents( $file , $content ) ;

        $sha256 = hash( 'sha256' , $content ) ;
        $this->originals->put( $sha256 , $file ) ;

        return $sha256 ;
    }

    private function record( string $key , string $sha256 , string $catalogue = 'photos' , string $mimeType = ImageMimeType::JPEG , ?string $trashed = null ) :void
    {
        $this->model->records[] =
        [
            Schema::_KEY            => $key ,
            Schema::ENCODING_FORMAT => $mimeType ,
            Schema::SHA256          => $sha256 ,
            MediaProp::CATALOGUE    => $catalogue ,
            MediaProp::NATURE       => MediaNature::HOSTED ,
            MediaProp::STORAGE      => 'disk' ,
            MediaProp::TRASHED      => $trashed ,
        ] ;
    }

    /**
     * @return array{0: int, 1: int, 2: string}
     */
    private static function measure( string $path ) :array
    {
        $image = new Imagick( $path ) ;

        return [ $image->getImageWidth() , $image->getImageHeight() , strtolower( $image->getImageFormat() ) ] ;
    }

    /**
     * @return list<string>
     */
    private function copyKeys() :array
    {
        return array_values( [ ...$this->copies->keys() ] ) ;
    }

    public function testACopyIsMadeInTheFirstFormatOfTheCatalogue() :void
    {
        $sha256 = $this->storeImage( 800 , 600 ) ;
        $copier = $this->copier() ;

        $copy = $copier->copy( self::photos() , 'disk' , $sha256 , ImageMimeType::JPEG , 'medium' ) ;

        $this->assertSame( 'disk'               , $copy->storage  ) ;
        $this->assertSame( ImageFormat::WEBP    , $copy->format   ) ;
        $this->assertSame( ImageMimeType::WEBP  , $copy->mimeType ) ;
        $this->assertSame( $copier->key( $sha256 , new MediaSize( 'medium' , 200 ) , ImageFormat::WEBP , 80 ) , $copy->key ) ;
        $this->assertNotNull( $copy->path ) ;
        $this->assertSame( [ 200 , 150 , 'webp' ] , self::measure( $copy->path ) ) ;
        $this->assertSame( [ $copy->key ] , $this->copyKeys() ) ;
        $this->assertFileDoesNotExist( $this->directory . '/storage/' . $copy->key ) ;
    }

    public function testACopyIsMadeOnce() :void
    {
        $sha256 = $this->storeImage( 800 , 600 ) ;
        $copier = $this->copier() ;

        $first  = $copier->copy( self::photos() , 'disk' , $sha256 , ImageMimeType::JPEG , 'medium' ) ;
        $second = $copier->copy( self::photos() , 'disk' , $sha256 , ImageMimeType::JPEG , 'medium' ) ;

        $this->assertSame( $first->key , $second->key ) ;
        $this->assertCount( 1 , $this->copyKeys() ) ;
        $this->assertSame( [] , glob( $this->directory . '/' . MediaCopier::TEMPORARY_PREFIX . '*' ) , 'no temporary file is left' ) ;
    }

    public function testTheBytesOfACopyAreReadOnceItIsMadeAndNeverMakeIt() :void
    {
        $sha256 = $this->storeImage( 800 , 600 ) ;
        $copier = $this->copier() ;

        $this->assertNull( $copier->bytesOf( self::photos() , 'disk' , $sha256 , ImageMimeType::JPEG , 'medium' ) , 'not made yet' ) ;
        $this->assertSame( [] , $this->copyKeys() , 'and not made to be weighed' ) ;

        $copy = $copier->copy( self::photos() , 'disk' , $sha256 , ImageMimeType::JPEG , 'medium' ) ;

        $this->assertNotNull( $copy->path ) ;
        $this->assertSame( filesize( $copy->path ) , $copier->bytesOf( self::photos() , 'disk' , $sha256 , ImageMimeType::JPEG , 'medium' ) ) ;
        $this->assertNull( $copier->bytesOf( self::photos() , 'disk' , $sha256 , ImageMimeType::JPEG , 'thumb' ) , 'another size, not made' ) ;

        unlink( $copy->path ) ;

        $this->assertNull( $copier->bytesOf( self::photos() , 'disk' , $sha256 , ImageMimeType::JPEG , 'medium' ) , 'gone since' ) ;
    }

    public function testTheBytesOfACopyAreThoseOfTheFirstFormatOfTheCatalogue() :void
    {
        $sha256    = $this->storeImage( 800 , 600 ) ;
        $catalogue = self::photos( formats : [ ImageFormat::WEBP , ImageFormat::JPEG ] ) ;
        $copier    = $this->copier( $catalogue ) ;

        $copier->copy( $catalogue , 'disk' , $sha256 , ImageMimeType::JPEG , 'medium' , 'image/jpeg' ) ;

        $this->assertNull( $copier->bytesOf( $catalogue , 'disk' , $sha256 , ImageMimeType::JPEG , 'medium' ) , 'the JPEG copy does not count' ) ;

        $webp = $copier->copy( $catalogue , 'disk' , $sha256 , ImageMimeType::JPEG , 'medium' , 'image/webp' ) ;

        $this->assertNotNull( $webp->path ) ;
        $this->assertSame( filesize( $webp->path ) , $copier->bytesOf( $catalogue , 'disk' , $sha256 , ImageMimeType::JPEG , 'medium' ) ) ;
    }

    public function testAMediaWithoutSuchACopyHasNoBytesOfIt() :void
    {
        $sha256 = $this->storeImage( 80 , 60 ) ;
        $copier = $this->copier() ;

        $copier->copy( self::photos() , 'disk' , $sha256 , ImageMimeType::JPEG , 'thumb' ) ;

        $this->assertNull( $copier->bytesOf( self::photos()                     , 'disk'    , $sha256 , ImageMimeType::JPEG , 'huge'  ) , 'a size the catalogue does not declare' ) ;
        $this->assertNull( $copier->bytesOf( self::photos()                     , 'disk'    , $sha256 , 'application/pdf'   , 'thumb' ) , 'not an image' ) ;
        $this->assertNull( $copier->bytesOf( self::photos( MediaCopies::NONE )  , 'disk'    , $sha256 , ImageMimeType::JPEG , 'thumb' ) , 'a catalogue without copies' ) ;
        $this->assertNull( $copier->bytesOf( self::photos()                     , 'nowhere' , $sha256 , ImageMimeType::JPEG , 'thumb' ) , 'a storage that keeps no copies' ) ;
    }

    public function testCoverFillsTheBoxAndContainNeverMakesAnImageLarger() :void
    {
        $large  = $this->storeImage( 800 , 600 ) ;
        $small  = $this->storeImage( 120 , 90  ) ;
        $copier = $this->copier() ;

        $thumb  = $copier->copy( self::photos() , 'disk' , $large , ImageMimeType::JPEG , 'thumb'  ) ;
        $medium = $copier->copy( self::photos() , 'disk' , $small , ImageMimeType::JPEG , 'medium' ) ;

        $this->assertNotNull( $thumb->path ) ;
        $this->assertNotNull( $medium->path ) ;
        $this->assertSame( [ 50  , 50 , 'webp' ] , self::measure( $thumb->path  ) ) ;
        $this->assertSame( [ 120 , 90 , 'webp' ] , self::measure( $medium->path ) ) ;
    }

    public function testACopyIsUprightAndTellsNothingOfThePhoto() :void
    {
        $sha256 = $this->storeFile( (string) file_get_contents( self::phonePhoto( $this->directory , 6 ) ) ) ;

        $copy = $this->copier( self::photos( formats : [ ImageFormat::JPEG ] ) )->copy( self::photos( formats : [ ImageFormat::JPEG ] ) , 'disk' , $sha256 , ImageMimeType::JPEG , 'medium' ) ;

        $this->assertNotNull( $copy->path ) ;

        $image = new Imagick( $copy->path ) ;

        $this->assertSame( [ 20 , 40 ] , [ $image->getImageWidth() , $image->getImageHeight() ] , 'the sideways photo of 40 × 20, upright' ) ;
        $this->assertSame( [] , $image->getImageProperties( 'exif:*' ) ) ;
        $this->assertNotContains( 'iptc' , array_keys( $image->getImageProfiles( '*' , false ) ) ) ;
    }

    public function testTheFormatIsTheFirstOfTheCatalogueTheReaderAccepts() :void
    {
        $sha256    = $this->storeImage( 800 , 600 ) ;
        $catalogue = self::photos( formats : [ ImageFormat::WEBP , ImageFormat::JPEG ] ) ;
        $copier    = $this->copier( $catalogue ) ;

        $this->assertSame( ImageFormat::WEBP , $copier->copy( $catalogue , 'disk' , $sha256 , ImageMimeType::JPEG , 'thumb' , 'image/avif,image/webp,*/*;q=0.8' )->format ) ;
        $this->assertSame( ImageFormat::JPEG , $copier->copy( $catalogue , 'disk' , $sha256 , ImageMimeType::JPEG , 'thumb' , 'image/jpeg'                      )->format ) ;
        $this->assertSame( ImageFormat::WEBP , $copier->copy( $catalogue , 'disk' , $sha256 , ImageMimeType::JPEG , 'thumb' , ''                                )->format , 'no Accept takes anything' ) ;
    }

    public function testAReaderWhoAcceptsNoFormatOfTheCatalogueGetsJpegOrPngForATransparentImage() :void
    {
        $opaque      = $this->storeImage( 800 , 600 ) ;
        $transparent = $this->storeImage( 800 , 600 , 'transparent' , 'png' ) ;
        $copier      = $this->copier() ;

        $jpeg = $copier->copy( self::photos() , 'disk' , $opaque      , ImageMimeType::JPEG , 'thumb' , 'image/gif' ) ;
        $png  = $copier->copy( self::photos() , 'disk' , $transparent , ImageMimeType::PNG  , 'thumb' , 'image/gif' ) ;

        $this->assertSame( [ ImageFormat::JPEG , ImageMimeType::JPEG ] , [ $jpeg->format , $jpeg->mimeType ] ) ;
        $this->assertSame( [ ImageFormat::PNG  , ImageMimeType::PNG  ] , [ $png->format  , $png->mimeType  ] ) ;
        $this->assertSame( $jpeg->key , $copier->copy( self::photos() , 'disk' , $opaque , ImageMimeType::JPEG , 'thumb' , 'image/gif' )->key , 'the fallback made is read again' ) ;
    }

    public function testAJpegCopyTheCatalogueMakesNeverTurnsATransparentImageIntoAJpegFallback() :void
    {
        $transparent = $this->storeImage( 800 , 600 , 'transparent' , 'png' ) ;
        $catalogue   = self::photos( formats : [ ImageFormat::WEBP , ImageFormat::JPEG ] ) ;
        $copier      = $this->copier( $catalogue ) ;

        $jpeg     = $copier->copy( $catalogue , 'disk' , $transparent , ImageMimeType::PNG , 'thumb' , 'image/jpeg' ) ;
        $fallback = $copier->copy( $catalogue , 'disk' , $transparent , ImageMimeType::PNG , 'thumb' , 'image/gif'  ) ;

        $this->assertSame( ImageFormat::JPEG , $jpeg->format , 'a reader of JPEG gets the JPEG the catalogue makes' ) ;
        $this->assertSame( ImageFormat::PNG  , $fallback->format , 'the fallback keeps the transparency' ) ;
        $this->assertSame( ImageFormat::PNG  , $copier->copy( $catalogue , 'disk' , $transparent , ImageMimeType::PNG , 'thumb' , 'image/gif' )->format , 'the fallback made is read again' ) ;
    }

    public function testAJpegCopyTheCatalogueMakesStillGivesTheJpegFallbackOfAnOpaqueImage() :void
    {
        $opaque    = $this->storeImage( 800 , 600 ) ;
        $catalogue = self::photos( formats : [ ImageFormat::WEBP , ImageFormat::JPEG ] ) ;
        $copier    = $this->copier( $catalogue ) ;

        $jpeg = $copier->copy( $catalogue , 'disk' , $opaque , ImageMimeType::JPEG , 'thumb' , 'image/jpeg' ) ;

        $this->assertSame( $jpeg->key , $copier->copy( $catalogue , 'disk' , $opaque , ImageMimeType::JPEG , 'thumb' , 'image/gif' )->key ) ;
    }

    public function testTheKeyChangesWithWhatMakesTheCopy() :void
    {
        $copier = $this->copier() ;
        $sha256 = str_repeat( 'a' , 64 ) ;
        $size   = new MediaSize( 'medium' , 200 ) ;
        $key    = $copier->key( $sha256 , $size , ImageFormat::WEBP , 80 ) ;

        $this->assertMatchesRegularExpression( '/^[0-9a-f]{64}$/' , $key ) ;
        $this->assertNotSame( $key , $copier->key( str_repeat( 'b' , 64 ) , $size , ImageFormat::WEBP , 80 ) ) ;
        $this->assertNotSame( $key , $copier->key( $sha256 , new MediaSize( 'medium' , 300 ) , ImageFormat::WEBP , 80 ) ) ;
        $this->assertNotSame( $key , $copier->key( $sha256 , new MediaSize( 'medium' , 200 , 200 ) , ImageFormat::WEBP , 80 ) ) ;
        $this->assertNotSame( $key , $copier->key( $sha256 , new MediaSize( 'medium' , 200 , null , ImageFit::COVER ) , ImageFormat::WEBP , 80 ) ) ;
        $this->assertNotSame( $key , $copier->key( $sha256 , $size , ImageFormat::JPEG , 80 ) ) ;
        $this->assertNotSame( $key , $copier->key( $sha256 , $size , ImageFormat::WEBP , 81 ) ) ;
    }

    public function testASizeTheCatalogueDoesNotDeclareIsUnknown() :void
    {
        $sha256 = $this->storeImage( 80 , 60 ) ;

        $this->assertRejected( MediaRejection::UNKNOWN_SIZE , fn() => $this->copier()->copy( self::photos() , 'disk' , $sha256 , ImageMimeType::JPEG , 'huge' ) ) ;
        $this->assertSame( [] , $this->copyKeys() ) ;
    }

    public function testAMediaThatIsNotAnImageWithPixelsHasNoCopy() :void
    {
        $this->assertRejected( MediaRejection::UNKNOWN_SIZE , fn() => $this->copier()->copy( self::photos() , 'disk' , str_repeat( 'a' , 64 ) , ImageMimeType::SVG , 'thumb' ) ) ;
        $this->assertRejected( MediaRejection::UNKNOWN_SIZE , fn() => $this->copier()->copy( self::photos() , 'disk' , str_repeat( 'a' , 64 ) , 'application/pdf' , 'thumb' ) ) ;
    }

    public function testACatalogueWhoseCopiesAreNoneHasNoCopy() :void
    {
        $sha256 = $this->storeImage( 80 , 60 ) ;

        $this->assertRejected( MediaRejection::UNKNOWN_SIZE , fn() => $this->copier()->copy( self::photos( MediaCopies::NONE ) , 'disk' , $sha256 , ImageMimeType::JPEG , 'thumb' ) ) ;
    }

    public function testNoCopyEntersAStorageShortOfRoom() :void
    {
        $sha256 = $this->storeImage( 800 , 600 ) ;

        $this->copies->free = 1_000 ;

        try
        {
            $this->copier( minFreeBytes : 1_000 )->copy( self::photos() , 'disk' , $sha256 , ImageMimeType::JPEG , 'medium' ) ;
            $this->fail( 'A copy entered a storage short of room.' ) ;
        }
        catch ( MediaRejectedException $rejection )
        {
            $this->assertSame( MediaRejection::STORAGE_FULL , $rejection->reason ) ;
            $this->assertSame( 'photos' , $rejection->catalogue ) ;
            $this->assertStringContainsString( 'copies' , $rejection->getMessage() ) ;
        }

        $this->assertSame( [] , $this->copyKeys() ) ;
        $this->assertSame( [] , glob( $this->directory . '/' . MediaCopier::TEMPORARY_PREFIX . '*' ) ) ;
    }

    public function testACatalogueWithCopiesNeedsAStorageOfCopies() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;
        $this->expectExceptionMessage( 'cache' ) ;

        new MediaCopier( new Catalogues( [ self::photos() ] ) , new Storages( [ 'disk' => $this->originals ] ) , $this->model ) ;
    }

    public function testACatalogueWithoutCopiesNeedsNoStorageOfCopies() :void
    {
        $copier = new MediaCopier( new Catalogues( [ self::photos( MediaCopies::NONE ) ] ) , new Storages( [ 'disk' => $this->originals ] ) , $this->model ) ;

        $this->assertEquals( new MediaCopiesRun() , $copier->makeAll() ) ;
    }

    public function testARunMakesTheMissingCopiesOfTheCataloguesUpload() :void
    {
        $photo   = $this->storeImage( 800 , 600 ) ;
        $trashed = $this->storeImage( 600 , 800 ) ;
        $other   = $this->storeImage( 300 , 300 ) ;

        $this->record( '1' , $photo ) ;
        $this->record( '2' , $trashed , trashed : '2027-01-01T00:00:00Z' ) ;
        $this->record( '3' , $other , catalogue : 'demand' ) ;
        $this->record( '4' , str_repeat( 'c' , 64 ) , mimeType : ImageMimeType::SVG ) ;

        $copier = $this->copier( self::photos( MediaCopies::UPLOAD , [ ImageFormat::WEBP , ImageFormat::JPEG ] ) , null , self::photos( key : 'demand' ) ) ;

        $run = $copier->makeAll() ;

        $this->assertEquals( new MediaCopiesRun( made : 8 ) , $run , '2 records × 2 sizes × 2 formats ; not the catalogue demand, not the SVG' ) ;
        $this->assertCount( 8 , $this->copyKeys() ) ;
        $this->assertEquals( new MediaCopiesRun( present : 8 ) , $copier->makeAll() ) ;
        $this->assertSame( [ Schema::_KEY , Schema::ENCODING_FORMAT , Schema::SHA256 , MediaProp::CATALOGUE , MediaProp::COMPANIONS , MediaProp::STORAGE ] , array_keys( (array) $this->model->streams[ 0 ][ Arango::QUERY_FIELDS ] ) ) ;
    }

    public function testARunOfOneCatalogueMakesItsCopiesWhateverItsMoment() :void
    {
        $this->record( '3' , $this->storeImage( 300 , 300 ) , catalogue : 'demand' ) ;

        $run = $this->copier( self::photos( MediaCopies::UPLOAD ) , null , self::photos( key : 'demand' ) )->makeAll( 'demand' ) ;

        $this->assertEquals( new MediaCopiesRun( made : 2 ) , $run ) ;
    }

    public function testARunReportsTheCopiesItCannotMakeAndGoesOn() :void
    {
        $this->record( '1' , str_repeat( 'd' , 64 ) ) ;
        $this->record( '2' , $this->storeImage( 800 , 600 ) ) ;

        $run = $this->copier( self::photos( MediaCopies::UPLOAD ) )->makeAll() ;

        $this->assertSame( [ 2 , 0 ] , [ $run->made , $run->present ] ) ;
        $this->assertCount( 2 , $run->failures ) ;
        $this->assertStringStartsWith( '1 · photos · thumb · webp : ' , $run->failures[ 0 ] ) ;
    }

    public function testARunOfACatalogueWithoutCopiesIsRefused() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        $this->copier( self::photos( MediaCopies::NONE ) )->makeAll( 'photos' ) ;
    }

    public function testThePruneRemovesTheCopiesNoRecordExpects() :void
    {
        $kept   = $this->storeImage( 800 , 600 ) ;
        $purged = $this->storeImage( 600 , 800 ) ;

        $this->record( '1' , $kept ) ;
        $this->record( '2' , $purged ) ;

        $copier = $this->copier() ;

        $expected = $copier->copy( self::photos() , 'disk' , $kept , ImageMimeType::JPEG , 'thumb' ) ;
        $fallback = $copier->copy( self::photos() , 'disk' , $kept , ImageMimeType::JPEG , 'thumb' , 'image/gif' ) ;
        $orphan   = $copier->copy( self::photos() , 'disk' , $purged , ImageMimeType::JPEG , 'thumb' ) ;
        $removed  = $this->copier( self::photos( quality : 60 ) )->copy( self::photos( quality : 60 ) , 'disk' , $kept , ImageMimeType::JPEG , 'thumb' ) ;

        array_pop( $this->model->records ) ;

        $listed = $copier->prune() ;

        $this->assertEqualsCanonicalizing( [ $orphan->key , $removed->key ] , array_map( static fn( OrphanFile $copy ) :string => $copy->key , $listed ) ) ;
        $this->assertSame( 'disk' , $listed[ 0 ]->storage ) ;
        $this->assertCount( 4 , $this->copyKeys() , 'a listing removes nothing' ) ;

        $copier->prune( true ) ;

        $this->assertEqualsCanonicalizing( [ $expected->key , $fallback->key ] , $this->copyKeys() ) ;
    }

    public function testAMediaThatIsNotAnImageIsCopiedFromThePictureKeptWithIt() :void
    {
        $pdf     = $this->storeFile( '%PDF-1.7' ) ;
        $picture = $this->storeImage( 905 , 1280 , format : 'webp' ) ;

        $this->record( '1' , $pdf , mimeType : 'application/pdf' ) ;
        $this->record( '2' , $pdf , mimeType : 'application/pdf' ) ;

        $this->model->records[ 0 ][ MediaProp::COMPANIONS ] =
        [
            [ MediaCompanion::ROLE => MediaCompanionRole::THUMBNAIL , Schema::SHA256 => $picture , Schema::ENCODING_FORMAT => ImageMimeType::WEBP ] ,
        ] ;

        $copier = $this->copier( self::photos( MediaCopies::UPLOAD ) ) ;

        $this->assertEquals( new MediaCopiesRun( made : 2 ) , $copier->makeAll() , 'the second PDF has no picture, and no copy' ) ;

        $copy = $copier->copy( self::photos() , 'disk' , $picture , ImageMimeType::WEBP , 'thumb' ) ;

        $this->assertContains( $copy->key , $this->copyKeys() ) ;
        $this->assertSame( [] , $copier->prune() , 'the copies of the picture are expected' ) ;

        $this->model->records[ 0 ][ MediaProp::COMPANIONS ] = null ;

        $this->assertCount( 2 , $copier->prune() , 'the picture gone, its copies are not expected any more' ) ;
    }

    public function testAMediaOfAnotherSiteIsCopiedFromThePictureKeptWithIt() :void
    {
        $this->model->records[] =
        [
            Schema::_KEY          => '1' ,
            MediaProp::CATALOGUE  => 'photos' ,
            MediaProp::NATURE     => MediaNature::EMBEDDED ,
            MediaProp::STORAGE    => 'disk' ,
            MediaProp::COMPANIONS =>
            [
                [ MediaCompanion::ROLE => MediaCompanionRole::THUMBNAIL , Schema::SHA256 => $this->storeImage( 1280 , 720 , format : 'webp' ) , Schema::ENCODING_FORMAT => ImageMimeType::WEBP ] ,
            ] ,
        ] ;

        $copier = $this->copier( self::photos( MediaCopies::UPLOAD ) ) ;

        $this->assertEquals( new MediaCopiesRun( made : 2 ) , $copier->makeAll() ) ;
        $this->assertSame( [] , $copier->prune() , 'its copies are expected' ) ;
        $this->assertSame( [ 'doc.storage != null' ] , $this->model->streams[ 0 ][ Arango::CONDITIONS ] ?? null ) ;
    }

    /**
     * Asserts that a call refuses, for a reason.
     */
    private function assertRejected( string $reason , callable $call ) :void
    {
        try
        {
            $call() ;
            $this->fail( 'The call was not refused.' ) ;
        }
        catch ( MediaRejectedException $rejection )
        {
            $this->assertSame( $reason , $rejection->reason ) ;
            $this->assertSame( 'photos' , $rejection->catalogue ) ;
        }
    }
}
