<?php

namespace tests\oihana\api\medias ;

use InvalidArgumentException ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\embeds\MediaEmbeds ;
use oihana\api\medias\embeds\Vimeo ;
use oihana\api\medias\embeds\YouTube ;
use oihana\api\medias\enums\MediaDuplicates ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaRejection ;
use oihana\api\medias\exceptions\MediaRejectedException ;
use oihana\api\medias\MediaAttacher ;
use oihana\api\medias\MediaFolders ;
use oihana\api\medias\MediaMover ;
use oihana\api\medias\MediaProperties ;
use oihana\api\medias\MediaResource ;
use oihana\api\medias\MediaResources ;
use oihana\api\medias\MediaShareLinks ;
use oihana\api\medias\MediaShareLinkSigner ;
use oihana\api\medias\MediaShares ;
use oihana\api\medias\MediaTypes ;
use oihana\api\medias\Storages ;
use oihana\api\medias\enums\MediaConfig ;
use oihana\api\medias\enums\MediaNature ;
use oihana\api\medias\enums\MediaSource ;
use oihana\files\enums\ImageMimeType ;
use oihana\files\enums\SvgThreat ;
use oihana\files\storage\Storage ;
use oihana\models\interfaces\GetModel ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use xyz\oihana\schema\medias\VideoObject ;

/**
 * Tests of {@see MediaMover}.
 *
 * The photo `100042` of `chantiers` — a catalogue that keeps the position — goes to `library`, public, which asks
 * before keeping the position.
 *
 * @package tests\oihana\api\medias
 * @author  Marc Alcaraz
 */
final class MediaMoverTest extends TestCase
{
    private const int MEGA = 1048576 ;

    private const int PIXELS = 40000000 ;

    private Catalogues $catalogues ;

    private MediaFoldersModel $folders ;

    private MediaLinksModel $links ;

    private MediaMoverModel $model ;

    private MediaProperties $properties ;

    protected function setUp() :void
    {
        $this->catalogues = new Catalogues
        ([
            new Catalogue( 'chantiers' , 'Chantiers' , [ 'image/*' ] , self::MEGA , maxPixels : self::PIXELS , photoData : [ 'location' => 'keep' ] ) ,
            new Catalogue( 'library'   , 'Library'   , [ 'image/*' ] , self::MEGA , public : true , maxPixels : self::PIXELS , duplicates : MediaDuplicates::REUSE , photoData : [ 'location' => 'ask' ] ) ,
            new Catalogue( 'private'   , 'Private'   , [ 'image/*' ] , self::MEGA , maxPixels : self::PIXELS , photoData : [ 'location' => 'drop' , 'author' => 'drop' , 'dateCreated' => 'drop' ] ) ,
            new Catalogue( 'files'     , 'Files'     , [ 'application/pdf' ] , self::MEGA ) ,
            new Catalogue( 'closed'    , 'Closed'    , [ 'image/*' ] , self::MEGA , maxPixels : self::PIXELS , active : false ) ,
            new Catalogue( 'tiny'      , 'Tiny'      , [ 'image/*' ] , 1000 , maxPixels : self::PIXELS ) ,
            new Catalogue( 'lowres'    , 'Lowres'    , [ 'image/*' ] , self::MEGA , maxPixels : 1000 ) ,
            new Catalogue( 'full'      , 'Full'      , [ 'image/*' ] , 3000 , maxPixels : self::PIXELS , maxTotalBytes : 3000 ) ,
            new Catalogue( 'unique'    , 'Unique'    , [ 'image/*' ] , self::MEGA , maxPixels : self::PIXELS , duplicates : MediaDuplicates::REFUSE ) ,
            new Catalogue( 'twins'     , 'Twins'     , [ 'image/*' ] , self::MEGA , maxPixels : self::PIXELS , duplicates : MediaDuplicates::ALLOW ) ,
        ]) ;

        $this->model   = new MediaMoverModel() ;
        $this->folders = new MediaFoldersModel() ;
        $this->links   = new MediaLinksModel() ;

        $this->model->records[ '100042' ] =
        [
            Schema::NAME             => 'Façade nord' ,
            Schema::CAPTION          => 'Written by hand' ,
            Schema::CONTENT_LOCATION => [ Schema::GEO => [ Schema::LATITUDE => 43.6 , Schema::LONGITUDE => 1.44 ] ] ,
            Schema::CONTENT_SIZE     => 2048 ,
            Schema::DATE_CREATED     => '2027-03-03T09:12:40+01:00' ,
            Schema::DATE_PUBLISHED   => '2027-03-04T10:00:00Z' ,
            Schema::ENCODING_FORMAT  => 'image/webp' ,
            Schema::EXIF_DATA        =>
            [
                [ Schema::NAME => 'author' , Schema::VALUE => 'A. Martin' ] ,
                [ Schema::NAME => 'make'   , Schema::VALUE => 'Camera'    ] ,
            ] ,
            Schema::HEIGHT           => 600 ,
            Schema::IS_PART_OF       => '9001' ,
            Schema::SHA256           => 'a1' ,
            Schema::WIDTH            => 800 ,
            MediaProp::CATALOGUE     => 'chantiers' ,
            MediaProp::PUBLISHED_BY  => 'u42' ,
            MediaProp::TRASHED       => null ,
        ] ;

        $this->properties = new MediaProperties
        (
            new MediaPropertiesModel() ,
            new MediaResources( [ new MediaResource( 'shops' , 'places' , 'models:shops' , '/shops' ) ] ) ,
            $this->catalogues
        ) ;

        $this->properties->create( [ 'resource' => 'shops' , 'name' => 'photos'  , 'catalogues' => [ 'chantiers' , 'library' ] ] ) ;
        $this->properties->create( [ 'resource' => 'shops' , 'name' => 'banners' , 'catalogues' => [ 'chantiers' ] ] ) ;
    }

    private function link( string $property ) :void
    {
        $this->links->edges[ 'e-' . $property ] =
        [
            Schema::_KEY            => 'e-' . $property ,
            Schema::_FROM           => 'places/7' ,
            Schema::_TO             => 'medias/100042' ,
            Schema::ADDITIONAL_TYPE => 'shops' ,
            'property'              => $property ,
            'position'              => 0 ,
            'origin'                => 'manual' ,
        ] ;
    }

    private function mover() :MediaMover
    {
        return new MediaMover
        (
            $this->catalogues ,
            $this->model ,
            new MediaFolders( $this->folders ) ,
            new MediaAttacher( $this->links , $this->createStub( GetModel::class ) , $this->properties , 'medias' ) ,
            $this->properties
        ) ;
    }

    private function refused( string $catalogue , ?string $folder = null ) :MediaRejectedException
    {
        try
        {
            $this->mover()->move( '100042' , $catalogue , $folder ) ;
        }
        catch ( MediaRejectedException $rejection )
        {
            $this->assertSame( [] , $this->model->updates , 'nothing written' ) ;
            return $rejection ;
        }

        $this->fail( 'The move to "' . $catalogue . '" should be refused.' ) ;
    }

    public function testTheMediaMovesWithItsKeyToTheRootOfTheTarget() :void
    {
        $fields = $this->mover()->move( '100042' , 'library' ) ;
        $record = $this->model->records[ '100042' ] ;

        $this->assertSame( 'library' , $record[ MediaProp::CATALOGUE ] ) ;
        $this->assertNull( $record[ Schema::IS_PART_OF ] , 'its folder of chantiers is not one of library' ) ;
        $this->assertSame( 'a1' , $record[ Schema::SHA256 ] , 'the same file' ) ;
        $this->assertSame( [ MediaProp::CATALOGUE => 'library' , Schema::IS_PART_OF => null , MediaProp::ANCESTORS => [] ] , $fields , 'a public target keeps its publication, ask keeps the position' ) ;
        $this->assertSame( '2027-03-04T10:00:00Z' , $record[ Schema::DATE_PUBLISHED ] ) ;
        $this->assertNotNull( $record[ Schema::CONTENT_LOCATION ] ) ;
    }

    public function testTheSharesOfAMediaThatMovesAreRemoved() :void
    {
        $edges = new MediaSharesModel() ;

        $edges->edges[ '9001' ] = [ Schema::_KEY => '9001' , Schema::_FROM => 'medias/100042' , Schema::_TO => 'users/4711'    , MediaProp::CATALOGUE => 'chantiers' ] ;
        $edges->edges[ '9002' ] = [ Schema::_KEY => '9002' , Schema::_FROM => 'medias/100042' , Schema::_TO => 'roles/sellers' , MediaProp::CATALOGUE => 'chantiers' ] ;
        $edges->edges[ '9003' ] = [ Schema::_KEY => '9003' , Schema::_FROM => 'medias/100043' , Schema::_TO => 'users/4711'    , MediaProp::CATALOGUE => 'chantiers' ] ;

        $ends   = new MediaShareEndsModel() ;
        $shares = new MediaShares
        (
            $edges ,
            [ 'folder' => $ends , 'media' => $ends , 'user' => $ends , 'role' => $ends ] ,
            [ 'folder' => 'medias_folders' , 'media' => 'medias' , 'user' => 'users' , 'role' => 'roles' ] ,
            $ends
        ) ;

        $mover = new MediaMover
        (
            $this->catalogues ,
            $this->model ,
            new MediaFolders( $this->folders ) ,
            new MediaAttacher( $this->links , $this->createStub( GetModel::class ) , $this->properties , 'medias' ) ,
            $this->properties ,
            shares : $shares
        ) ;

        $mover->move( '100042' , 'library' ) ;

        $this->assertSame( [ '9003' ] , array_map( strval( ... ) , array_keys( $edges->edges ) ) , 'those of another media stay' ) ;
    }

    public function testTheMediaMovesIntoAFolderOfTheTarget() :void
    {
        $folder = $this->folders->add( 'Facades' , 'library' ) ;

        $this->mover()->move( '100042' , 'library' , $folder ) ;

        $this->assertSame( $folder , $this->model->records[ '100042' ][ Schema::IS_PART_OF ] ) ;
        $this->assertSame( [ $folder ] , $this->model->records[ '100042' ][ MediaProp::ANCESTORS ] , 'its path : a folder at the root' ) ;
    }

    public function testATargetThatDropsADataOfThePhotoClearsItButNeverTheTextsOfAPerson() :void
    {
        $this->mover()->move( '100042' , 'private' ) ;

        $record = $this->model->records[ '100042' ] ;

        $this->assertNull( $record[ Schema::CONTENT_LOCATION ] ) ;
        $this->assertNull( $record[ Schema::DATE_CREATED ] ) ;
        $this->assertSame( [ [ Schema::NAME => 'make' , Schema::VALUE => 'Camera' ] ] , $record[ Schema::EXIF_DATA ] , 'the author goes, the camera stays' ) ;
        $this->assertSame( 'Written by hand' , $record[ Schema::CAPTION ] ) ;
    }

    public function testATargetThatIsNotPublicEndsThePublication() :void
    {
        $this->mover()->move( '100042' , 'private' ) ;

        $this->assertNull( $this->model->records[ '100042' ][ Schema::DATE_PUBLISHED ] ) ;
        $this->assertNull( $this->model->records[ '100042' ][ MediaProp::PUBLISHED_BY ] ) ;
    }

    public function testAMediaLeavesAnArchivedCatalogue() :void
    {
        $this->model->records[ '100042' ][ MediaProp::CATALOGUE ] = 'closed' ;

        $this->mover()->move( '100042' , 'library' ) ;

        $this->assertSame( 'library' , $this->model->records[ '100042' ][ MediaProp::CATALOGUE ] ) ;
    }

    public function testCheckWritesNothing() :void
    {
        $media = $this->mover()->check( '100042' , 'library' ) ;

        $this->assertSame( '100042' , $media->{ Schema::_KEY } ) ;
        $this->assertSame( [] , $this->model->updates ) ;
    }

    public function testAMediaThatIsNotThereOrInTheTrashIsNotMoved() :void
    {
        $this->model->records[ '100042' ][ MediaProp::TRASHED ] = '2027-03-05T10:00:00Z' ;

        $this->assertSame( MediaRejection::UNKNOWN_MEDIA , $this->refused( 'library' )->reason ) ;
    }

    public function testTheTargetMustBeDeclaredOpenAndAnother() :void
    {
        $this->assertSame( MediaRejection::UNKNOWN_CATALOGUE  , $this->refused( 'nowhere'   )->reason ) ;
        $this->assertSame( MediaRejection::ARCHIVED_CATALOGUE , $this->refused( 'closed'    )->reason ) ;
        $this->assertSame( MediaRejection::SAME_CATALOGUE     , $this->refused( 'chantiers' )->reason ) ;
    }

    public function testTheFileMustBeOneTheTargetTakes() :void
    {
        $this->assertSame( MediaRejection::TYPE_NOT_ALLOWED , $this->refused( 'files'  )->reason ) ;
        $this->assertSame( MediaRejection::TOO_LARGE        , $this->refused( 'tiny'   )->reason ) ;
        $this->assertSame( MediaRejection::TOO_MANY_PIXELS  , $this->refused( 'lowres' )->reason ) ;
    }

    public function testAMediaOfATypeTheMediaLibraryNoLongerTakesDoesNotMove() :void
    {
        $mover = new MediaMover
        (
            $this->catalogues ,
            $this->model ,
            new MediaFolders( $this->folders ) ,
            types : MediaTypes::fromConfig( [ MediaConfig::TYPES => [ 'application/pdf' ] ] , [] )
        ) ;

        try
        {
            $mover->move( '100042' , 'library' ) ;
            $this->fail( 'The media moved.' ) ;
        }
        catch ( MediaRejectedException $exception )
        {
            $this->assertSame( MediaRejection::TYPE_NOT_ALLOWED , $exception->reason ) ;
            $this->assertSame( 'The media library does not take the type "image/webp".' , $exception->getMessage() ) ;
        }

        $this->assertSame( 'chantiers' , $this->model->records[ '100042' ][ MediaProp::CATALOGUE ] , 'it stays where it is' ) ;
    }

    public function testATargetThatHoldsTheFileRefusesItAndNamesItsRecord() :void
    {
        $this->model->records[ '7' ] = [ MediaProp::CATALOGUE => 'unique' , Schema::SHA256 => 'a1' , MediaProp::TRASHED => null ] ;
        $this->model->records[ '8' ] = [ MediaProp::CATALOGUE => 'library' , Schema::SHA256 => 'a1' , MediaProp::TRASHED => null ] ;
        $this->model->records[ '9' ] = [ MediaProp::CATALOGUE => 'twins' , Schema::SHA256 => 'a1' , MediaProp::TRASHED => null ] ;

        $refuse = $this->refused( 'unique' ) ;
        $reuse  = $this->refused( 'library' ) ;

        $this->assertSame( [ MediaRejection::DUPLICATE , [ MediaMover::MEDIA => '7' ] ] , [ $refuse->reason , $refuse->details ] ) ;
        $this->assertSame( [ MediaRejection::DUPLICATE , [ MediaMover::MEDIA => '8' ] ] , [ $reuse->reason  , $reuse->details  ] , 'never merged' ) ;

        $this->mover()->move( '100042' , 'twins' ) ;

        $this->assertSame( 'twins' , $this->model->records[ '100042' ][ MediaProp::CATALOGUE ] , 'allow : a record more on the same file' ) ;
    }

    public function testATargetWithoutRoomRefusesIt() :void
    {
        $this->model->records[ '5' ] = [ MediaProp::CATALOGUE => 'full' , Schema::CONTENT_SIZE => 1000 , MediaProp::TRASHED => '2027-03-01T00:00:00Z' ] ;

        $this->assertSame( MediaRejection::CATALOGUE_FULL , $this->refused( 'full' )->reason , 'its trash takes room too' ) ;
    }

    public function testAFolderOfAnotherCatalogueIsRefused() :void
    {
        $folder = $this->folders->add( 'Facades' , 'chantiers' ) ;

        $this->expectException( InvalidArgumentException::class ) ;

        $this->mover()->move( '100042' , 'library' , $folder ) ;
    }

    public function testALinkWhosePropertyDoesNotTakeTheTargetRefusesItWithItsUsages() :void
    {
        $this->link( 'photos' ) ;
        $this->link( 'banners' ) ;

        $rejection = $this->refused( 'library' ) ;
        $usages    = $rejection->details[ MediaMover::USAGES ] ?? [] ;

        $this->assertSame( MediaRejection::NOT_ADMITTED , $rejection->reason ) ;
        $this->assertIsArray( $usages ) ;
        $this->assertSame( [ 'banners' ] , array_map( static fn( object $link ) :mixed => $link->property ?? null , $usages ) , 'photos takes library' ) ;
    }

    /**
     * The move of the media `100042`, turned into a SVG that is or is not on its storage, to `icons`, which names the SVG :
     * `image/*` does not take it.
     */
    private function moverOfASvg( ?string $content ) :MediaMover
    {
        $stream = fopen( 'php://memory' , 'r+' ) ;

        $this->assertIsResource( $stream ) ;

        fwrite( $stream , $content ?? '' ) ;
        rewind( $stream ) ;

        $storage = $this->createStub( Storage::class ) ;

        $storage->method( 'has'  )->willReturn( $content !== null ) ;
        $storage->method( 'open' )->willReturn( $stream ) ;
        $storage->method( 'path' )->willReturn( null ) ;

        $this->model->records[ '100042' ] =
        [
            ...$this->model->records[ '100042' ] ,
            Schema::ENCODING_FORMAT => ImageMimeType::SVG ,
            MediaProp::NATURE       => MediaNature::HOSTED ,
            MediaProp::STORAGE      => 'disk' ,
        ] ;

        $catalogues = new Catalogues( [ new Catalogue( 'icons' , 'Icons' , [ ImageMimeType::SVG ] , self::MEGA , public : true ) ] ) ;

        return new MediaMover( $catalogues , $this->model , new MediaFolders( $this->folders ) , storages : new Storages( [ 'disk' => $storage ] ) ) ;
    }

    /**
     * @return array<string, array{0: ?string, 1: list<string>}>
     */
    public static function unsafeDrawings() :array
    {
        return
        [
            'an event and a script'  => [ '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"><script/></svg>' , [ SvgThreat::EVENT , SvgThreat::SCRIPT ] ] ,
            'a file that is missing' => [ null , [ SvgThreat::UNREADABLE ] ] ,
        ] ;
    }

    /**
     * @param list<string> $threats
     */
    #[DataProvider( 'unsafeDrawings' )]
    public function testASvgThatIsNotSafeStaysWhereItIs( ?string $content , array $threats ) :void
    {
        try
        {
            $this->moverOfASvg( $content )->move( '100042' , 'icons' ) ;
            $this->fail( 'The SVG moved.' ) ;
        }
        catch ( MediaRejectedException $rejection )
        {
            $this->assertSame( [ MediaRejection::UNSAFE_SVG , 'icons' , [ 'threats' => $threats ] ] , [ $rejection->reason , $rejection->catalogue , $rejection->details ] ) ;
        }

        $this->assertSame( [] , $this->model->updates , 'nothing written' ) ;
    }

    public function testASafeSvgMoves() :void
    {
        $this->moverOfASvg( '<svg xmlns="http://www.w3.org/2000/svg"><path d="M0 0h4"/></svg>' )->move( '100042' , 'icons' ) ;

        $this->assertSame( 'icons' , $this->model->records[ '100042' ][ MediaProp::CATALOGUE ] ) ;
    }

    public function testTheKeysOfACatalogueAreThoseOutOfTheTrashOfTheTypesGiven() :void
    {
        $this->model->records[ '2' ] = [ MediaProp::CATALOGUE => 'chantiers' , Schema::ENCODING_FORMAT => 'image/png' , MediaProp::TRASHED => null ] ;
        $this->model->records[ '3' ] = [ MediaProp::CATALOGUE => 'chantiers' , Schema::ENCODING_FORMAT => 'image/png' , MediaProp::TRASHED => '2027-03-01T00:00:00Z' ] ;
        $this->model->records[ '4' ] = [ MediaProp::CATALOGUE => 'library'   , Schema::ENCODING_FORMAT => 'image/png' , MediaProp::TRASHED => null ] ;

        $this->assertSame( [ '100042' , '2' ] , $this->mover()->keys( 'chantiers' ) ) ;
        $this->assertSame( [ '2' ] , $this->mover()->keys( 'chantiers' , [ 'image/png' ] ) ) ;
    }

    public function testTheShareLinksOfAMediaThatMovesAreRemoved() :void
    {
        $records = new MediaShareLinksModel() ;
        $ends    = new MediaShareEndsModel() ;

        $records->links =
        [
            '9001' => [ Schema::_KEY => '9001' , 'additionalType' => 'media'  , 'object' => '100042' ] ,
            '9002' => [ Schema::_KEY => '9002' , 'additionalType' => 'folder' , 'object' => '100042' ] ,
            '9003' => [ Schema::_KEY => '9003' , 'additionalType' => 'media'  , 'object' => '100043' ] ,
        ] ;

        $shares = new MediaShares
        (
            new MediaSharesModel() ,
            [ 'folder' => $ends , 'media' => $ends , 'user' => $ends , 'role' => $ends ] ,
            [ 'folder' => 'medias_folders' , 'media' => 'medias' , 'user' => 'users' , 'role' => 'roles' ] ,
            $ends
        ) ;

        $mover = new MediaMover
        (
            $this->catalogues ,
            $this->model ,
            new MediaFolders( $this->folders ) ,
            new MediaAttacher( $this->links , $this->createStub( GetModel::class ) , $this->properties , 'medias' ) ,
            $this->properties ,
            links : new MediaShareLinks( $records , $shares , $this->catalogues , new MediaShareLinkSigner() )
        ) ;

        $mover->move( '100042' , 'library' ) ;

        $this->assertSame( [ '9002' , '9003' ] , array_map( strval( ... ) , array_keys( $records->links ) ) , 'those of a folder and of another media stay' ) ;
    }

    /**
     * Records a video of YouTube in `chantiers`, and returns the mover.
     */
    private function moverOfAVideo( MediaEmbeds $embeds = new MediaEmbeds() ) :MediaMover
    {
        $this->model->records[ '100042' ] = self::video( 'chantiers' ) ;

        $catalogues = new Catalogues
        ([
            ...$this->catalogues->values() ,
            new Catalogue( 'videos' , 'Videos' , [ 'video/*' ] , self::MEGA , duplicates : MediaDuplicates::REFUSE , maxTotalBytes : self::MEGA , embeds : [ YouTube::NAME ] ) ,
        ]) ;

        return new MediaMover( $catalogues , $this->model , new MediaFolders( $this->folders ) , embeds : $embeds ) ;
    }

    /**
     * @return array<string, mixed>
     */
    private static function video( string $catalogue ) :array
    {
        return
        [
            Schema::ADDITIONAL_TYPE => VideoObject::getSchemaType() ,
            MediaProp::CATALOGUE    => $catalogue ,
            MediaProp::NATURE       => MediaNature::EMBEDDED ,
            MediaProp::SOURCE       => [ MediaSource::NAME => YouTube::NAME , MediaSource::IDENTIFIER => 'jNQXAC9IVRw' ] ,
            MediaProp::TRASHED      => null ,
        ] ;
    }

    /**
     * A catalogue full of files takes a media of another site : it weighs nothing here.
     */
    public function testAMediaOfAnotherSiteMovesWhereItsSiteIsTaken() :void
    {
        $mover = $this->moverOfAVideo() ;

        $this->model->records[ '5' ] = [ MediaProp::CATALOGUE => 'videos' , Schema::CONTENT_SIZE => 2 * self::MEGA , MediaProp::TRASHED => null ] ;

        $mover->move( '100042' , 'videos' ) ;

        $this->assertSame( 'videos' , $this->model->records[ '100042' ][ MediaProp::CATALOGUE ] ) ;
    }

    public function testAMediaOfAnotherSiteIsRefusedWhereItsSiteIsNot() :void
    {
        foreach ( [ 'library' => new MediaEmbeds() , 'videos' => new MediaEmbeds( [ Vimeo::NAME ] ) ] as $target => $embeds )
        {
            try
            {
                $this->moverOfAVideo( $embeds )->move( '100042' , $target ) ;
                $this->fail( $target ) ;
            }
            catch ( MediaRejectedException $rejection )
            {
                $this->assertSame( MediaRejection::EMBED_NOT_ALLOWED , $rejection->reason , $target ) ;
            }
        }

        $this->assertSame( [] , $this->model->updates ) ;
    }

    public function testATargetThatHoldsTheSameVideoRefusesItAndNamesItsRecord() :void
    {
        $mover = $this->moverOfAVideo() ;

        $this->model->records[ '8' ] = self::video( 'videos' ) ;

        try
        {
            $mover->move( '100042' , 'videos' ) ;
            $this->fail( 'The video is there already.' ) ;
        }
        catch ( MediaRejectedException $rejection )
        {
            $this->assertSame( [ MediaRejection::DUPLICATE , [ MediaMover::MEDIA => '8' ] ] , [ $rejection->reason , $rejection->details ] ) ;
        }
    }

    public function testTheKeysOfTheVideosNameThoseOfAnotherSite() :void
    {
        $this->model->records[ '2' ] = self::video( 'chantiers' ) ;

        $this->assertSame( [ '2' ] , $this->mover()->keys( 'chantiers' , [ 'video/*' ] ) ) ;
        $this->assertSame( []      , $this->mover()->keys( 'chantiers' , [ 'video/mp4' ] ) ) ;
    }

    /**
     * Moves the media `100042` to a catalogue that publishes its files at once, and returns what is written of its
     * publication.
     *
     * @param array<string, mixed> $changes What differs from a photo that is not published.
     *
     * @return array{0: mixed, 1: mixed}
     */
    private function publishedAtOnce( array $changes = [] , ?string $account = 'u42' , ?string $folder = null ) :array
    {
        $this->catalogues = new Catalogues( [ new Catalogue( 'icons' , 'Icons' , [ 'image/*' ] , self::MEGA , public : true , maxPixels : self::PIXELS , photoData : [ 'location' => 'keep' ] , autoPublish : true ) ] ) ;

        $this->model->records[ '100042' ] = [ ...$this->model->records[ '100042' ] , MediaProp::NATURE => MediaNature::HOSTED , Schema::DATE_PUBLISHED => null , MediaProp::PUBLISHED_BY => null , ...$changes ] ;

        $this->mover()->move( '100042' , 'icons' , $folder , $account ) ;

        return [ $this->model->records[ '100042' ][ Schema::DATE_PUBLISHED ] , $this->model->records[ '100042' ][ MediaProp::PUBLISHED_BY ] ] ;
    }

    public function testATargetThatPublishesAtOncePublishesTheMediaThatMoves() :void
    {
        [ $date , $account ] = $this->publishedAtOnce() ;

        $this->assertIsString( $date ) ;
        $this->assertSame( 'u42' , $account ) ;
        $this->assertCount( 1 , $this->model->updates , 'written with the move' ) ;
    }

    public function testFromTheConsoleNobodyIsNamed() :void
    {
        [ $date , $account ] = $this->publishedAtOnce( account : null ) ;

        $this->assertIsString( $date ) ;
        $this->assertNull( $account ) ;
    }

    /**
     * A person moves it, after having seen it.
     */
    public function testAFileReceivedByAShareLinkIsPublishedOnceSomeoneMovesIt() :void
    {
        $this->assertIsString( $this->publishedAtOnce( [ MediaProp::PROVENANCE => 'deposited' ] )[ 0 ] ) ;
    }

    public function testAMediaAlreadyPublishedKeepsItsDate() :void
    {
        $this->assertSame( [ '2026-01-02T10:00:00Z' , '73012' ] , $this->publishedAtOnce( [ Schema::DATE_PUBLISHED => '2026-01-02T10:00:00Z' , MediaProp::PUBLISHED_BY => '73012' ] ) ) ;
    }

    public function testAMediaWhoseRightsHaveEndedMovesUnpublished() :void
    {
        $this->assertSame( [ null , null ] , $this->publishedAtOnce( [ Schema::EXPIRES => '2001-01-01' ] ) ) ;
    }

    public function testAMediaThatGoesToAClosedFolderMovesUnpublished() :void
    {
        $folder = $this->folders->add( 'Prices' , 'icons' ) ;

        $this->folders->update( [ 'value' => $folder , 'doc' => [ MediaProp::CLOSED_IN => $folder ] ] ) ;

        $this->assertSame( [ null , null ] , $this->publishedAtOnce( folder : $folder ) ) ;
    }

    public function testAMediaThatLeavesAClosedFolderIsPublished() :void
    {
        $this->assertIsString( $this->publishedAtOnce( [ MediaProp::CLOSED_IN => '9001' ] )[ 0 ] ) ;
    }

    public function testAMoveThatEndsThePublicationOfAMediaUsedIsConfirmed() :void
    {
        $this->properties->create( [ 'resource' => 'shops' , 'name' => 'covers' , 'catalogues' => [ 'chantiers' , 'twins' ] ] ) ;
        $this->link( 'covers' ) ;

        $rejection = $this->refused( 'twins' ) ;

        $this->assertSame( MediaRejection::USED , $rejection->reason ) ;
        $this->assertSame( [ 'count' => 1 ] , $rejection->details ) ;

        $this->mover()->move( '100042' , 'twins' , confirmed : true ) ;

        $this->assertSame( 'twins' , $this->model->records[ '100042' ][ MediaProp::CATALOGUE ] ) ;
        $this->assertCount( 1 , $this->links->edges , 'the link stays' ) ;
    }

    public function testAMoveThatKeepsAMediaShownIsNotConfirmed() :void
    {
        $this->link( 'photos' ) ;

        $this->mover()->move( '100042' , 'library' ) ;

        $this->assertSame( 'library' , $this->model->records[ '100042' ][ MediaProp::CATALOGUE ] , 'a public target keeps its publication' ) ;

        $this->properties->change( 'shops.photos' , [ 'catalogues' => [ 'library' , 'twins' ] ] ) ;

        $this->model->records[ '100042' ][ Schema::DATE_PUBLISHED ] = null ;

        $this->mover()->move( '100042' , 'twins' ) ;

        $this->assertSame( 'twins' , $this->model->records[ '100042' ][ MediaProp::CATALOGUE ] , 'it was not published' ) ;
    }

    public function testAMoveIntoAClosedFolderHidesAMediaUsed() :void
    {
        $folder = $this->folders->add( 'Contracts' , 'library' ) ;

        $this->folders->update( [ 'value' => $folder , 'doc' => [ MediaProp::CLOSED => true , MediaProp::CLOSED_IN => $folder ] ] ) ;

        $this->link( 'photos' ) ;

        $this->assertSame( MediaRejection::USED , $this->refused( 'library' , $folder )->reason ) ;

        $this->properties->change( 'shops.photos' , [ 'required' => true ] ) ;

        $this->expectExceptionObject( new MediaRejectedException( MediaRejection::REQUIRED_PROPERTY , '' , 'Used 1 time(s) by a property that needs its media (shops.photos) : replace it there first.' ) ) ;

        $this->mover()->move( '100042' , 'library' , $folder , confirmed : true ) ;
    }
}
