<?php

namespace tests\oihana\api\medias ;

use ArrayObject ;
use RuntimeException ;
use Stringable ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\MediaAttacher ;
use oihana\api\medias\MediaProperties ;
use oihana\api\medias\MediaPurger ;
use oihana\api\medias\MediaReleaser ;
use oihana\api\medias\MediaResource ;
use oihana\api\medias\MediaResources ;
use oihana\api\medias\Storages ;
use oihana\api\medias\enums\MediaNature ;
use oihana\api\medias\enums\MediaOnRemove ;
use oihana\api\medias\enums\MediaProp ;
use oihana\arango\enums\Arango ;
use oihana\files\storage\DiskStorage ;
use oihana\models\interfaces\GetModel ;
use oihana\models\interfaces\UpdateModel ;
use oihana\signals\notices\Payload ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Psr\Log\AbstractLogger ;

use function oihana\files\deleteDirectory ;
use function oihana\files\storage\hashPath ;

/**
 * Tests of {@see MediaReleaser} : which media leave the media library with their resource, and how.
 *
 * The type `visits` has three galleries : `icons` keeps its media, `photos` sends them to the trash, `papers` erases them.
 * The media 1, 2 and 3 are files of the catalogue `posters`, whose trash lasts 30 days.
 *
 * @package tests\oihana\api\medias
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaReleaser::class )]
final class MediaReleaserTest extends TestCase
{
    private MediaAttacher $attacher ;

    private MediaLinksModel $links ;

    /**
     * What the logger was told.
     *
     * @var ArrayObject<int, string>
     */
    private ArrayObject $logged ;

    private MediaRecordsModel $medias ;

    private MediaProperties $properties ;

    /**
     * The root of the disk storage.
     */
    private string $root ;

    private MediaResource $visits ;

    protected function setUp() :void
    {
        $this->root   = sys_get_temp_dir() . '/media-releaser-' . bin2hex( random_bytes( 6 ) ) ;
        $this->links  = new MediaLinksModel() ;
        $this->logged = new ArrayObject() ;
        $this->medias = new MediaRecordsModel() ;
        $this->visits = new MediaResource( 'visits' , 'events' , 'models:visits' , '/visits' ) ;

        mkdir( $this->root , 0700 , true ) ;

        $this->properties = new MediaProperties( new MediaPropertiesModel() , new MediaResources( [ $this->visits ] ) , self::catalogues() ) ;

        foreach ( [ 'icons' => MediaOnRemove::KEEP , 'papers' => MediaOnRemove::PURGE , 'photos' => MediaOnRemove::TRASH ] as $name => $rule )
        {
            $this->properties->create( [ 'resource' => 'visits' , 'name' => $name , 'catalogues' => [ 'posters' ] , 'max' => 5 , 'onRemove' => $rule ] ) ;
        }

        $this->attacher = new MediaAttacher( $this->links , $this->medias , $this->properties , 'medias' ) ;

        foreach ( [ '1' , '2' , '3' ] as $key )
        {
            $file = $this->root . '/' . $key . '.tmp' ;

            file_put_contents( $file , 'file ' . $key ) ;

            $sha256 = (string) hash_file( 'sha256' , $file ) ;

            new DiskStorage( $this->root )->put( $sha256 , $file ) ;

            $this->medias->records[] =
            [
                Schema::_KEY            => $key ,
                Schema::CONTENT_SIZE    => 6 ,
                Schema::ENCODING_FORMAT => 'application/pdf' ,
                Schema::SHA256          => $sha256 ,
                MediaProp::CATALOGUE    => 'posters' ,
                MediaProp::NATURE       => MediaNature::HOSTED ,
                MediaProp::STORAGE      => 'disk' ,
                MediaProp::TRASHED      => null ,
            ] ;
        }
    }

    protected function tearDown() :void
    {
        deleteDirectory( $this->root ) ;
    }

    private static function catalogues() :Catalogues
    {
        return new Catalogues( [ new Catalogue( 'posters' , 'Posters' , [ 'application/pdf' ] , 1048576 , trashDays : 30 ) ] ) ;
    }

    /**
     * Returns a value of the record of a media ; null when it is gone.
     */
    private function record( string $key , string $field ) :mixed
    {
        return $this->medias->find( $key )[ $field ] ?? null ;
    }

    /**
     * Builds the service.
     */
    private function releaser( ( GetModel&UpdateModel )|null $medias = null ) :MediaReleaser
    {
        $logger = new class( $this->logged ) extends AbstractLogger
        {
            /**
             * @param ArrayObject<int, string> $logged
             */
            public function __construct( private readonly ArrayObject $logged )
            {
            }

            /**
             * @param mixed        $level
             * @param array<mixed> $context
             */
            public function log( $level , string|Stringable $message , array $context = [] ) :void
            {
                $this->logged->append( (string) $message ) ;
            }
        } ;

        return new MediaReleaser
        (
            $this->attacher ,
            $this->properties ,
            $medias ?? $this->medias ,
            new MediaPurger( self::catalogues() , new Storages( [ 'disk' => new DiskStorage( $this->root ) ] ) , $this->medias , attacher : $this->attacher ) ,
            self::catalogues() ,
            $logger
        ) ;
    }

    /**
     * Whether the file of a hash is on the disk.
     */
    private function stored( mixed $sha256 ) :bool
    {
        return is_string( $sha256 ) && is_file( $this->root . '/' . hashPath( $sha256 ) ) ;
    }

    public function testTheMediaSentForAResourceLeaveWithItAsTheirPropertySays() :void
    {
        $paper = $this->record( '3' , Schema::SHA256 ) ;

        $this->attacher->attach( $this->visits , '12' , 'icons'  , '1' , own : true ) ;
        $this->attacher->attach( $this->visits , '12' , 'photos' , '2' , own : true ) ;
        $this->attacher->attach( $this->visits , '12' , 'papers' , '3' , own : true ) ;

        $this->assertTrue( $this->stored( $paper ) ) ;
        $this->assertSame( 3 , $this->releaser()->forget( $this->visits , new Payload( 'delete' , (object) [ '_key' => '12' ] ) ) ) ;

        $this->assertSame( [] , $this->links->edges ) ;
        $this->assertNull( $this->record( '1' , MediaProp::TRASHED ) , 'the icon stays' ) ;
        $this->assertNotNull( $this->record( '1' , Schema::_KEY ) ) ;
        $this->assertIsString( $this->record( '2' , MediaProp::TRASHED ) , 'the photo is in the trash' ) ;
        $this->assertIsString( $this->record( '2' , MediaProp::PURGE_DATE ) ) ;
        $this->assertNull( $this->record( '2' , MediaProp::TRASHED_BY ) , 'nobody is known' ) ;
        $this->assertNull( $this->record( '3' , Schema::_KEY ) , 'the paper is erased' ) ;
        $this->assertFalse( $this->stored( $paper ) , 'its file too' ) ;
        $this->assertCount( 0 , $this->logged ) ;
    }

    public function testAMediaChosenInTheMediaLibraryStays() :void
    {
        $this->attacher->attach( $this->visits , '12' , 'photos' , '1' ) ;
        $this->attacher->attach( $this->visits , '12' , 'papers' , '2' ) ;

        $former = $this->attacher->detachResource( $this->visits , '12' ) ;

        foreach ( $former as $link )
        {
            unset( $link->own ) ;
        }

        $this->assertSame( [] , $this->releaser()->release( $former ) , 'a link written before `own` says nothing' ) ;

        $this->attacher->attach( $this->visits , '12' , 'papers' , '2' ) ;

        $this->assertSame( [] , $this->releaser()->release( $this->attacher->detachResource( $this->visits , '12' ) ) ) ;
        $this->assertCount( 3 , $this->medias->records ) ;
    }

    public function testAMediaAnotherResourceUsesStaysUntilItIsTheLast() :void
    {
        $this->attacher->attach( $this->visits , '12' , 'photos' , '1' , own : true ) ;
        $this->attacher->attach( $this->visits , '14' , 'icons'  , '1' ) ;

        $removed = $this->attacher->detachResource( $this->visits , '12' ) ;

        $this->assertSame( [] , $this->releaser()->release( $removed ) ) ;

        $this->links->gone = [ 'events/14' ] ;

        $this->assertSame( [ 1 => MediaOnRemove::TRASH ] , $this->releaser()->release( $removed , 'u42' ) , 'the link of a resource that is gone is no use' ) ;
        $this->assertSame( 'u42' , $this->record( '1' , MediaProp::TRASHED_BY ) ) ;
    }

    public function testOfTwoRulesTheMediaGoesToTheTrash() :void
    {
        $this->attacher->attach( $this->visits , '12' , 'papers' , '1' , own : true ) ;
        $this->attacher->attach( $this->visits , '12' , 'photos' , '1' , own : true ) ;

        $removed = $this->attacher->detachResource( $this->visits , '12' ) ;

        $this->assertSame( [ 1 => MediaOnRemove::TRASH ] , $this->releaser()->releasable( $removed ) ) ;
        $this->assertSame( [ 1 => MediaOnRemove::TRASH ] , $this->releaser()->releasable( array_reverse( $removed ) ) , 'whatever their order' ) ;
        $this->assertNull( $this->record( '1' , MediaProp::TRASHED ) , 'only told' ) ;
    }

    public function testAMediaOfTheTrashKeepsItsDayAndIsStillErased() :void
    {
        $this->attacher->attach( $this->visits , '12' , 'photos' , '1' , own : true ) ;
        $this->attacher->attach( $this->visits , '12' , 'papers' , '2' , own : true ) ;

        foreach ( [ 0 , 1 ] as $index )
        {
            $this->medias->records[ $index ][ MediaProp::TRASHED ] = '2027-01-02T10:00:00Z' ;
        }

        $this->assertSame( [ 2 => MediaOnRemove::PURGE ] , $this->releaser()->release( $this->attacher->detachResource( $this->visits , '12' ) ) ) ;
        $this->assertSame( '2027-01-02T10:00:00Z' , $this->record( '1' , MediaProp::TRASHED ) ) ;
        $this->assertNull( $this->record( '2' , Schema::_KEY ) ) ;
    }

    public function testNothingLeavesForAPropertyOrAMediaThatIsNotThere() :void
    {
        $link = static fn( string $property , string $to ) :object => (object) [ '_from' => 'events/12' , '_to' => $to , 'additionalType' => 'visits' , 'property' => $property , 'own' => true ] ;

        $this->assertSame( [] , $this->releaser()->release( [ $link( 'plans' , 'medias/1' ) , $link( 'photos' , 'medias/404' ) , $link( 'photos' , '' ) , (object) [ 'own' => true , '_to' => 'medias/1' ] ] ) ) ;
        $this->assertSame( [] , $this->releaser()->release( [] ) ) ;
        $this->assertCount( 0 , $this->logged ) ;
    }

    /**
     * A resource is removed whatever becomes of its media : what fails is told to the logger, the others go on.
     */
    public function testAMediaThatCannotLeaveIsToldAndTheOthersGoOn() :void
    {
        $medias = $this->createStubForIntersectionOfInterfaces( [ GetModel::class , UpdateModel::class ] ) ;

        $medias->method( 'get'    )->willReturnCallback( fn( array $init = [] ) :?object => $this->medias->get( $init ) ) ;
        $medias->method( 'update' )->willReturnCallback
        (
            fn( array $init = [] ) :mixed => ( $init[ Arango::VALUE ] ?? null ) === '1' ? throw new RuntimeException( 'The base is away.' ) : $this->medias->update( $init )
        ) ;

        $this->attacher->attach( $this->visits , '12' , 'photos' , '1' , own : true ) ;
        $this->attacher->attach( $this->visits , '12' , 'photos' , '2' , own : true ) ;

        $this->assertSame( [ 2 => MediaOnRemove::TRASH ] , $this->releaser( $medias )->release( $this->attacher->detachResource( $this->visits , '12' ) ) ) ;
        $this->assertCount( 1 , $this->logged ) ;
        $this->assertStringContainsString( 'The base is away.' , (string) $this->logged[ 0 ] ) ;
    }

    public function testWhatCannotBeReadKeepsEveryMediaAndIsTold() :void
    {
        $medias = $this->createStubForIntersectionOfInterfaces( [ GetModel::class , UpdateModel::class ] ) ;

        $medias->method( 'get' )->willThrowException( new RuntimeException( 'The base is away.' ) ) ;

        $this->attacher->attach( $this->visits , '12' , 'photos' , '1' , own : true ) ;

        $this->assertSame( 1 , $this->releaser( $medias )->forget( $this->visits , new Payload( 'delete' , (object) [ '_key' => '12' ] ) ) ) ;
        $this->assertNull( $this->record( '1' , MediaProp::TRASHED ) ) ;
        $this->assertCount( 1 , $this->logged ) ;
    }

    public function testSeveralResourcesDeletedAtOnceAndNone() :void
    {
        $this->attacher->attach( $this->visits , '12' , 'photos' , '1' , own : true ) ;
        $this->attacher->attach( $this->visits , '13' , 'photos' , '1' , own : true ) ;
        $this->attacher->attach( $this->visits , '14' , 'photos' , '2' , own : true ) ;

        $this->assertSame( 0 , $this->releaser()->forget( $this->visits , new Payload( 'delete' , null ) ) ) ;
        $this->assertCount( 3 , $this->links->edges ) ;
        $this->assertSame( 2 , $this->releaser()->forget( $this->visits , new Payload( 'delete' , [ (object) [ '_key' => '12' ] , (object) [ '_key' => 'a/b' ] , (object) [ '_key' => '13' ] ] ) ) ) ;
        $this->assertIsString( $this->record( '1' , MediaProp::TRASHED ) , 'both of its visits are gone' ) ;
        $this->assertNull( $this->record( '2' , MediaProp::TRASHED ) ) ;
        $this->assertCount( 1 , $this->logged , 'a key that cannot be read is told' ) ;
    }

    /**
     * Before the links are removed, they are still in the base : they keep no media by themselves.
     */
    public function testTheLinksAboutToGoAreNoUseOfTheirMedia() :void
    {
        $this->attacher->attach( $this->visits , '7' , 'photos' , '1' , own : true ) ;
        $this->attacher->attach( $this->visits , '7' , 'photos' , '2' , own : true ) ;
        $this->attacher->attach( $this->visits , '8' , 'icons'  , '2' ) ;

        $links = $this->attacher->links( $this->visits , '7' ) ;

        $this->assertSame( [ '1' ] , array_map( strval( ... ) , array_keys( $this->releaser()->releasable( $links ) ) ) , 'the visit 8 still uses the media 2' ) ;
    }

    public function testAMediaIsNotErasedWhenOnlyTheTrashIsAllowed() :void
    {
        $this->attacher->attach( $this->visits , '7' , 'papers' , '1' , own : true ) ;

        $links = $this->attacher->links( $this->visits , '7' ) ;

        $this->assertSame( [ 1 => MediaOnRemove::PURGE ] , $this->releaser()->releasable( $links ) ) ;
        $this->assertSame( [ 1 => MediaOnRemove::TRASH ] , $this->releaser()->releasable( $links , erase : false ) ) ;

        $this->attacher->discard( $links ) ;

        $this->assertSame( [ 1 => MediaOnRemove::TRASH ] , $this->releaser()->release( $links , erase : false ) ) ;
        $this->assertIsString( $this->record( '1' , MediaProp::TRASHED ) ) ;
    }
}
