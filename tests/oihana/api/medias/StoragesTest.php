<?php

namespace tests\oihana\api\medias ;

use InvalidArgumentException ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\Storages ;
use oihana\api\medias\enums\MediaConfig ;
use oihana\api\medias\enums\MediaStorageDriver ;
use oihana\files\storage\DiskStorage ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use xyz\oihana\schema\medias\MediaStorage ;

use function oihana\files\deleteDirectory ;

/**
 * The register of the storages : read from the documents of the base or from the configuration, the room of each one,
 * and the storage of each catalogue.
 */
#[CoversClass( Storages::class )]
final class StoragesTest extends TestCase
{
    private static string $root ;

    public static function setUpBeforeClass() :void
    {
        self::$root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'oihana-medias-storages-' . bin2hex( random_bytes( 4 ) ) ;
        mkdir( self::$root ) ;
    }

    public static function tearDownAfterClass() :void
    {
        deleteDirectory( self::$root ) ;
    }

    /**
     * A block of the configuration.
     *
     * @return array<string, mixed>
     */
    private static function disk( string $key = 'disk' ) :array
    {
        return [ MediaConfig::KEY => $key , MediaConfig::DRIVER => MediaStorageDriver::DISK , MediaConfig::ROOT => self::$root ] ;
    }

    /**
     * A catalogue of documents, which names a storage or not.
     */
    private static function catalogue( ?string $storage = null ) :Catalogue
    {
        return new Catalogue( 'datasheets' , 'Datasheets' , [ 'application/pdf' ] , 1024 , storage : $storage ) ;
    }

    public function testNoSectionIsAnEmptyRegister() :void
    {
        $this->assertSame( [] , Storages::fromConfig( null )->keys() ) ;
        $this->assertSame( [] , Storages::fromConfig( [] )->keys() ) ;
    }

    public function testReadsTheStoragesInTheOrderOfTheConfiguration() :void
    {
        $storages = Storages::fromConfig( [ MediaConfig::STORAGES => [ self::disk( 'disk' ) , self::disk( 'archive' ) ] ] ) ;

        $this->assertSame( [ 'disk' , 'archive' ] , $storages->keys() ) ;
        $disk = $storages->get( 'disk' ) ;
        $this->assertInstanceOf( DiskStorage::class , $disk ) ;
        $this->assertSame( self::$root , $disk->root ) ;
        $this->assertTrue( $storages->has( 'archive' ) ) ;
        $this->assertFalse( $storages->has( 'cloud' ) ) ;
        $this->assertNull( $storages->get( 'cloud' ) ) ;
    }

    public function testAStorageKeepsItsCopiesApart() :void
    {
        $copies = self::$root . '/copies' ;

        if ( !is_dir( $copies ) )
        {
            mkdir( $copies ) ;
        }

        $storages = Storages::fromConfig( [ MediaConfig::STORAGES => [ [ ...self::disk( 'disk' ) , MediaConfig::CACHE => $copies ] , self::disk( 'archive' ) ] ] ) ;

        $cache = $storages->cache( 'disk' ) ;

        $this->assertInstanceOf( DiskStorage::class , $cache ) ;
        $this->assertSame( $copies , $cache->root ) ;
        $this->assertNotSame( $storages->get( 'disk' ) , $cache ) ;
        $this->assertNull( $storages->cache( 'archive' ) , 'no cache, no copies' ) ;
        $this->assertSame( [ 'disk' ] , $storages->cacheKeys() ) ;
        $this->assertSame( [ 'disk' , 'archive' ] , $storages->keys() , 'the copies are no storage of their own' ) ;
    }

    public function testCopiesWithoutTheirStorageAreRefused() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        new Storages( [ 'disk' => new DiskStorage( self::$root ) ] , [ 'archive' => new DiskStorage( self::$root ) ] ) ;
    }

    public function testACatalogueThatNamesNoStorageUsesTheOnlyOne() :void
    {
        $storages = Storages::fromConfig( [ MediaConfig::STORAGES => [ self::disk() ] ] ) ;

        $this->assertSame( 'disk' , $storages->keyOf( self::catalogue() ) ) ;
        $this->assertSame( $storages->get( 'disk' ) , $storages->forCatalogue( self::catalogue() ) ) ;
    }

    public function testACatalogueUsesTheStorageItNames() :void
    {
        $storages = Storages::fromConfig( [ MediaConfig::STORAGES => [ self::disk( 'disk' ) , self::disk( 'archive' ) ] ] ) ;

        $this->assertSame( 'archive' , $storages->keyOf( self::catalogue( 'archive' ) ) ) ;
        $this->assertSame( $storages->get( 'archive' ) , $storages->forCatalogue( self::catalogue( 'archive' ) ) ) ;
    }

    /**
     * @return array<string, array{0: list<list<string>>, 1: string|null, 2: string}>
     */
    public static function unresolvedStorages() :array
    {
        return
        [
            'none declared'             => [ []                                                  , null      , 'none is declared' ] ,
            'several, none named'       => [ [ [ 'disk' ] , [ 'archive' ] ]                      , null      , 'must name one'    ] ,
            'a storage not declared'    => [ [ [ 'disk' ] ]                                      , 'archive' , 'not declared'     ] ,
        ] ;
    }

    /**
     * @param list<list<string>> $keys
     */
    #[DataProvider( 'unresolvedStorages' )]
    public function testACatalogueWithoutAStorageIsRefused( array $keys , ?string $named , string $message ) :void
    {
        $storages = Storages::fromConfig( [ MediaConfig::STORAGES => array_map( fn( array $key ) => self::disk( $key[ 0 ] ) , $keys ) ] ) ;

        $this->expectException( InvalidArgumentException::class ) ;
        $this->expectExceptionMessage( $message ) ;

        $storages->forCatalogue( self::catalogue( $named ) ) ;
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function unreadableSections() :array
    {
        $root = sys_get_temp_dir() ;
        $disk = [ MediaConfig::KEY => 'disk' , MediaConfig::DRIVER => MediaStorageDriver::DISK , MediaConfig::ROOT => $root ] ;

        return
        [
            'a section not a table'  => [ 'disk' ] ,
            'storages not a list'    => [ [ MediaConfig::STORAGES => [ 'disk' => $disk ] ] ] ,
            'a storage not a table'  => [ [ MediaConfig::STORAGES => [ 'disk' ] ] ] ,
            'no key'                 => [ [ MediaConfig::STORAGES => [ [ MediaConfig::DRIVER => MediaStorageDriver::DISK , MediaConfig::ROOT => $root ] ] ] ] ,
            'a dashed key'           => [ [ MediaConfig::STORAGES => [ [ ...$disk , MediaConfig::KEY => 'local-disk' ] ] ] ] ,
            'a key declared twice'   => [ [ MediaConfig::STORAGES => [ $disk , $disk ] ] ] ,
            'an unknown key'         => [ [ MediaConfig::STORAGES => [ [ ...$disk , 'bucket' => 'x' ] ] ] ] ,
            'no driver'              => [ [ MediaConfig::STORAGES => [ [ MediaConfig::KEY => 'disk' , MediaConfig::ROOT => $root ] ] ] ] ,
            'an unknown driver'      => [ [ MediaConfig::STORAGES => [ [ ...$disk , MediaConfig::DRIVER => 'cloud' ] ] ] ] ,
            'no root'                => [ [ MediaConfig::STORAGES => [ [ MediaConfig::KEY => 'disk' , MediaConfig::DRIVER => MediaStorageDriver::DISK ] ] ] ] ,
            'an empty root'          => [ [ MediaConfig::STORAGES => [ [ ...$disk , MediaConfig::ROOT => ' ' ] ] ] ] ,
            'a root that is missing' => [ [ MediaConfig::STORAGES => [ [ ...$disk , MediaConfig::ROOT => $root . '/oihana-missing-' . bin2hex( random_bytes( 4 ) ) ] ] ] ] ,
            'an empty cache'         => [ [ MediaConfig::STORAGES => [ [ ...$disk , MediaConfig::CACHE => '' ] ] ] ] ,
            'a cache not a string'   => [ [ MediaConfig::STORAGES => [ [ ...$disk , MediaConfig::CACHE => 42 ] ] ] ] ,
            'a cache that is missing'=> [ [ MediaConfig::STORAGES => [ [ ...$disk , MediaConfig::CACHE => $root . '/oihana-missing-' . bin2hex( random_bytes( 4 ) ) ] ] ] ] ,
        ] ;
    }

    #[DataProvider( 'unreadableSections' )]
    public function testAnUnreadableSectionIsRefused( mixed $section ) :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        Storages::fromConfig( $section ) ;
    }

    public function testTheRoomOfTheSectionIsTheRoomOfAStorageThatGivesNone() :void
    {
        $storages = Storages::fromConfig
        ([
            MediaConfig::MIN_FREE_BYTES   => 1000 ,
            MediaConfig::ALERT_FREE_BYTES => 2000 ,
            MediaConfig::STORAGES         => [ self::disk( 'disk' ) , [ ...self::disk( 'archive' ) , MediaConfig::MIN_FREE_BYTES => 10 ] ] ,
        ]) ;

        $this->assertSame( 1000 , $storages->minFreeBytes( 'disk' ) ) ;
        $this->assertSame( 2000 , $storages->alertFreeBytes( 'disk' ) ) ;
        $this->assertSame( 10   , $storages->minFreeBytes( 'archive' ) , 'its own room first' ) ;
        $this->assertSame( 2000 , $storages->alertFreeBytes( 'archive' ) ) ;
        $this->assertNull( $storages->minFreeBytes( 'cloud' ) ) ;
    }

    public function testAStorageWithoutRoomHasNoGuard() :void
    {
        $storages = Storages::fromConfig( [ MediaConfig::STORAGES => [ self::disk() ] ] ) ;

        $this->assertNull( $storages->minFreeBytes( 'disk' ) ) ;
        $this->assertNull( $storages->alertFreeBytes( 'disk' ) ) ;
    }

    public function testReadsTheDocumentsOfTheBase() :void
    {
        $copies = self::$root . '/copies' ;

        if ( !is_dir( $copies ) )
        {
            mkdir( $copies ) ;
        }

        $storages = Storages::fromDocuments
        ([
            (object) [ Schema::_KEY => 'disk' , MediaStorage::DRIVER => MediaStorageDriver::DISK , MediaStorage::ROOT => self::$root , MediaStorage::CACHE => $copies , MediaStorage::MIN_FREE_BYTES => 1000 , MediaStorage::ALERT_FREE_BYTES => 2000 , Schema::NAME => 'Disk' , Schema::ACTIVE => true ] ,
            [ Schema::_KEY => 'archive' , MediaStorage::DRIVER => MediaStorageDriver::DISK , MediaStorage::ROOT => self::$root , Schema::ACTIVE => false ] ,
        ]) ;

        $this->assertSame( [ 'disk' , 'archive' ] , $storages->keys() ) ;
        $cache = $storages->cache( 'disk' ) ;

        $this->assertInstanceOf( DiskStorage::class , $cache ) ;
        $this->assertSame( $copies , $cache->root ) ;
        $this->assertSame( 1000 , $storages->minFreeBytes( 'disk' ) ) ;
        $this->assertSame( 2000 , $storages->alertFreeBytes( 'disk' ) ) ;
        $this->assertTrue( $storages->isActive( 'disk' ) ) ;
        $this->assertFalse( $storages->isActive( 'archive' ) , 'archived' ) ;
        $this->assertTrue( $storages->has( 'archive' ) , 'an archived storage is still read' ) ;
        $this->assertFalse( $storages->isActive( 'cloud' ) ) ;
        $this->assertSame( [] , $storages->unreadable() ) ;
    }

    public function testADocumentThatCannotBeReadIsSetApart() :void
    {
        $storages = Storages::fromDocuments
        ([
            [ Schema::_KEY => 'disk'    , MediaStorage::DRIVER => MediaStorageDriver::DISK , MediaStorage::ROOT => self::$root ] ,
            [ Schema::_KEY => 'gone'    , MediaStorage::DRIVER => MediaStorageDriver::DISK , MediaStorage::ROOT => self::$root . '/oihana-missing-' . bin2hex( random_bytes( 4 ) ) ] ,
            [ Schema::_KEY => 'cloud'   , MediaStorage::DRIVER => 'cloud' , MediaStorage::ROOT => self::$root ] ,
            [ Schema::_KEY => 'room'    , MediaStorage::DRIVER => MediaStorageDriver::DISK , MediaStorage::ROOT => self::$root , MediaStorage::MIN_FREE_BYTES => -1 ] ,
            [ MediaStorage::DRIVER => MediaStorageDriver::DISK , MediaStorage::ROOT => self::$root ] ,
            'not a document' ,
        ]) ;

        $this->assertSame( [ 'disk' ] , $storages->keys() , 'the other storages stay usable' ) ;
        $this->assertSame( [ 'gone' , 'cloud' , 'room' , '#5' , '#6' ] , array_keys( $storages->unreadable() ) ) ;
        $this->assertTrue( $storages->isUnreadable( 'gone' ) ) ;
        $this->assertFalse( $storages->isUnreadable( 'disk' ) ) ;
        $this->assertNull( $storages->get( 'gone' ) ) ;

        $this->expectException( InvalidArgumentException::class ) ;
        $this->expectExceptionMessage( 'cannot be read' ) ;

        $storages->forCatalogue( self::catalogue( 'gone' ) ) ;
    }

    public function testADocumentDeclaredTwiceIsSetApart() :void
    {
        $storages = Storages::fromDocuments
        ([
            [ Schema::_KEY => 'disk' , MediaStorage::DRIVER => MediaStorageDriver::DISK , MediaStorage::ROOT => self::$root , MediaStorage::MIN_FREE_BYTES => 10 , Schema::ACTIVE => false ] ,
            [ Schema::_KEY => 'disk' , MediaStorage::DRIVER => MediaStorageDriver::DISK , MediaStorage::ROOT => self::$root ] ,
        ]) ;

        $this->assertSame( [] , $storages->keys() ) ;
        $this->assertNull( $storages->minFreeBytes( 'disk' ) ) ;
        $this->assertTrue( $storages->isUnreadable( 'disk' ) ) ;
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function unreadableRegisters() :array
    {
        return
        [
            'a room without its storage'    => [ [ 'minFreeBytes'   => [ 'disk' => 10 ] ] ] ,
            'an alert without its storage'  => [ [ 'alertFreeBytes' => [ 'disk' => 10 ] ] ] ,
            'a negative room'               => [ [ 'storages' => true , 'minFreeBytes' => [ 'disk' => -1 ] ] ] ,
            'an archived storage not given' => [ [ 'archived' => [ 'disk' ] ] ] ,
        ] ;
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[DataProvider( 'unreadableRegisters' )]
    public function testARegisterThatCannotBeReadIsRefused( array $arguments ) :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        $storages = isset( $arguments[ 'storages' ] ) ? [ 'disk' => new DiskStorage( self::$root ) ] : [] ;

        unset( $arguments[ 'storages' ] ) ;

        new Storages( $storages , ...$arguments ) ;
    }

    public function testTheRoomOfTheSectionMustBeBytes() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;
        $this->expectExceptionMessage( 'of the media library' ) ;

        Storages::fromConfig( [ MediaConfig::MIN_FREE_BYTES => '10 GiB' , MediaConfig::STORAGES => [ self::disk() ] ] ) ;
    }
}
