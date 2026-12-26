<?php

namespace tests\oihana\api\medias ;

use InvalidArgumentException ;

use oihana\api\medias\enums\MediaConfig ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\MediaCatalogues ;
use oihana\api\medias\MediaTypes ;
use oihana\api\medias\Storages ;
use oihana\api\medias\embeds\MediaEmbeds ;
use oihana\api\medias\embeds\Vimeo ;
use oihana\api\medias\embeds\YouTube ;
use oihana\api\medias\enums\MediaCatalogueChange ;
use oihana\api\medias\enums\MediaCatalogueOrderRefusal ;
use oihana\api\medias\enums\MediaCatalogueRefusal ;
use oihana\api\medias\enums\MediaCopies ;
use oihana\api\medias\enums\MediaDuplicates ;
use oihana\api\medias\exceptions\MediaCatalogueOrderRefusedException ;
use oihana\api\medias\exceptions\MediaCatalogueRefusedException ;
use oihana\files\storage\DiskStorage ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use xyz\oihana\schema\medias\MediaCatalogue ;

use function oihana\files\deleteDirectory ;

/**
 * The catalogues as documents : made, changed by the command and by a route, archived, imported, exported, measured.
 */
#[CoversClass( MediaCatalogues::class )]
final class MediaCataloguesTest extends TestCase
{
    private string $directory ;

    private MediaPropertiesModel $model ;

    private MediaCatalogueRecordsModel $records ;

    protected function setUp() :void
    {
        $this->directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'oihana-media-catalogues-' . bin2hex( random_bytes( 4 ) ) ;

        mkdir( $this->directory , 0777 , true ) ;

        $this->model   = new MediaPropertiesModel( MediaCatalogue::class ) ;
        $this->records = new MediaCatalogueRecordsModel() ;
    }

    protected function tearDown() :void
    {
        deleteDirectory( $this->directory ) ;
    }

    /**
     * The catalogues, with the storages given — `disk` only by default —, the archived ones apart.
     *
     * @param list<string> $keys     The keys of the storages.
     * @param list<string> $archived The keys of the archived storages.
     */
    private function catalogues( array $keys = [ 'disk' ] , array $archived = [] ) :MediaCatalogues
    {
        $storages = [] ;

        foreach ( $keys as $key )
        {
            $storages[ $key ] = new DiskStorage( $this->directory ) ;
        }

        return new MediaCatalogues( $this->model , $this->records , new Storages( $storages , archived : $archived ) ) ;
    }

    /**
     * The fields of a catalogue of posters.
     *
     * @return array<string, mixed>
     */
    private static function posters( array $fields = [] ) :array
    {
        return [ MediaCatalogue::MIME_TYPES => [ 'image/*' ] , MediaCatalogue::MAX_BYTES => 1024 , MediaCatalogue::MAX_PIXELS => 1000000 , MediaCatalogue::SIZES => [ [ MediaConfig::NAME => 'thumb' , MediaConfig::WIDTH => 320 ] ] , ...$fields ] ;
    }

    public function testACatalogueIsMadeWholeWithItsDefaultsAndItsFlags() :void
    {
        $written = $this->catalogues()->create( 'posters' , self::posters() , 'u42' ) ;

        $this->assertNotNull( $written ) ;

        $document = $this->model->documents[ 'posters' ] ;

        $this->assertSame( 'posters'               , $document[ Schema::NAME ] ) ;
        $this->assertSame( 'u42'                   , $document[ Schema::AUTHOR ] ) ;
        $this->assertSame( MediaDuplicates::ALLOW  , $document[ MediaCatalogue::DUPLICATES ] ) ;
        $this->assertSame( MediaCopies::DEMAND     , $document[ MediaCatalogue::COPIES ] ) ;
        $this->assertSame( 30                      , $document[ MediaCatalogue::TRASH_DAYS ] ) ;
        $this->assertSame( 'thumb'                 , $document[ MediaCatalogue::SIZES ][ 0 ][ MediaConfig::NAME ] ) ;
        $this->assertNull( $document[ MediaCatalogue::STORAGE ] ) ;
        $this->assertNull( $document[ Schema::ALTERNATE_NAME ] ) ;
        $this->assertTrue( $document[ Schema::ACTIVE ] ) ;
        $this->assertFalse( $document[ MediaCatalogue::SYSTEM ] ) ;
        $this->assertFalse( $document[ MediaCatalogue::PROTECTED ] ) ;
    }

    public function testASizeIsWrittenAsATable() :void
    {
        $this->catalogues()->create( 'posters' , self::posters( [ MediaCatalogue::SIZES => [ [ 'name' => 'thumb' , 'width' => 160 ] ] ] ) ) ;

        $this->assertSame( [ [ 'name' => 'thumb' , 'width' => 160 , 'fit' => 'contain' ] ] , $this->model->documents[ 'posters' ][ MediaCatalogue::SIZES ] ) ;
    }

    public function testACatalogueIsNotMadeTwice() :void
    {
        $catalogues = $this->catalogues() ;

        $catalogues->create( 'posters' , self::posters() ) ;

        $this->assertNull( $catalogues->create( 'posters' , self::posters( [ MediaCatalogue::MAX_BYTES => 2048 ] ) ) ) ;
        $this->assertSame( 1024 , $this->model->documents[ 'posters' ][ MediaCatalogue::MAX_BYTES ] ) ;
    }

    /**
     * @return array<string, array{0: string, 1: array<string, mixed>, 2: list<string>}>
     */
    public static function refusedCreations() :array
    {
        return
        [
            'a dashed key'             => [ 'local-posters' , self::posters() , [ 'disk' ] ] ,
            'a rule it breaks'         => [ 'posters' , self::posters( [ MediaCatalogue::MAX_BYTES => 0 ] ) , [ 'disk' ] ] ,
            'a field it does not take' => [ 'posters' , self::posters( [ 'colour' => 'red' ] ) , [ 'disk' ] ] ,
            'a flag'                   => [ 'posters' , self::posters( [ MediaCatalogue::SYSTEM => true ] ) , [ 'disk' ] ] ,
            'an empty rule'            => [ 'posters' , self::posters( [ MediaCatalogue::DUPLICATES => null ] ) , [ 'disk' ] ] ,
            'an unknown storage'       => [ 'posters' , self::posters( [ MediaCatalogue::STORAGE => 'cloud' ] ) , [ 'disk' ] ] ,
            'no storage among two'     => [ 'posters' , self::posters() , [ 'disk' , 'archive' ] ] ,
            'no field'                 => [ 'posters' , [] , [ 'disk' ] ] ,
        ] ;
    }

    /**
     * @param array<string, mixed> $fields
     * @param list<string>         $storages
     */
    #[DataProvider( 'refusedCreations' )]
    public function testACatalogueThatCannotBeUsedIsNotMade( string $key , array $fields , array $storages ) :void
    {
        try
        {
            $this->catalogues( $storages )->create( $key , $fields ) ;
            $this->fail( 'The catalogue should be refused.' ) ;
        }
        catch ( InvalidArgumentException )
        {
            $this->assertSame( 0 , $this->model->writes ) ;
        }
    }

    public function testACatalogueCannotNameAnArchivedStorage() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;
        $this->expectExceptionMessage( 'archived' ) ;

        $this->catalogues( [ 'disk' , 'archive' ] , [ 'archive' ] )->create( 'posters' , self::posters( [ MediaCatalogue::STORAGE => 'archive' ] ) ) ;
    }

    public function testTheCommandChangesAFieldAndKeepsTheOthers() :void
    {
        $catalogues = $this->catalogues() ;

        $catalogues->create( 'posters' , self::posters( [ Schema::ALTERNATE_NAME => 'Posters' ] ) ) ;
        $catalogues->change( 'posters' , [ MediaCatalogue::MAX_BYTES => 2048 , Schema::ALTERNATE_NAME => null ] ) ;

        $document = $this->model->documents[ 'posters' ] ;

        $this->assertSame( 2048 , $document[ MediaCatalogue::MAX_BYTES ] ) ;
        $this->assertSame( [ 'image/*' ] , $document[ MediaCatalogue::MIME_TYPES ] ) ;
        $this->assertNull( $document[ Schema::ALTERNATE_NAME ] ) ;
        $this->assertNull( $catalogues->change( 'avatars' , [ MediaCatalogue::MAX_BYTES => 2048 ] ) ) ;
    }

    public function testTheCommandRefusesARuleTheCatalogueCannotKeep() :void
    {
        $catalogues = $this->catalogues() ;

        $catalogues->create( 'posters' , self::posters( [ MediaCatalogue::MAX_TOTAL_BYTES => 4096 ] ) ) ;

        $this->expectException( InvalidArgumentException::class ) ;

        $catalogues->change( 'posters' , [ MediaCatalogue::MAX_BYTES => 8192 ] ) ;
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function cataloguesWithoutSizes() :array
    {
        return
        [
            'images without sizes'            => [ [ MediaCatalogue::SIZES => [] ] ] ,
            'images and documents, no sizes'  => [ [ MediaCatalogue::SIZES => [] , MediaCatalogue::MIME_TYPES => [ 'application/pdf' , 'image/png' ] ] ] ,
            'images copied on upload, no size' => [ [ MediaCatalogue::SIZES => [] , MediaCatalogue::COPIES => MediaCopies::UPLOAD ] ] ,
        ] ;
    }

    /**
     * @param array<string, mixed> $fields
     */
    #[DataProvider( 'cataloguesWithoutSizes' )]
    public function testACatalogueOfImagesIsNotMadeWithoutTheSizesOfItsCopies( array $fields ) :void
    {
        try
        {
            $this->catalogues()->create( 'posters' , self::posters( $fields ) ) ;
            $this->fail( 'The catalogue should be refused.' ) ;
        }
        catch ( MediaCatalogueRefusedException $exception )
        {
            $this->assertSame( MediaCatalogueRefusal::SIZES , $exception->reason ) ;
            $this->assertSame( 'posters' , $exception->catalogue ) ;
            $this->assertStringContainsString( 'copies : none' , $exception->getMessage() ) ;
            $this->assertSame( [] , $this->model->documents ) ;
        }
    }

    public function testACatalogueOfImagesThatMakesNoCopyNeedsNoSize() :void
    {
        $catalogues = $this->catalogues() ;

        $catalogues->create( 'logos' , self::posters( [ MediaCatalogue::SIZES => [] , MediaCatalogue::COPIES => MediaCopies::NONE ] ) ) ;
        $catalogues->create( 'icons' , [ MediaCatalogue::MIME_TYPES => [ 'image/svg+xml' ] , MediaCatalogue::MAX_BYTES => 1024 ] ) ;

        $this->assertSame( MediaCopies::NONE , $this->model->documents[ 'logos' ][ MediaCatalogue::COPIES ] ) ;
        $this->assertSame( [] , $this->model->documents[ 'icons' ][ MediaCatalogue::SIZES ] , 'an SVG has no pixels to copy' ) ;
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function changesThatLeaveNoCopy() :array
    {
        return
        [
            'its sizes removed'      => [ [ MediaCatalogue::SIZES => [] ] ] ,
            'its copies made again'  => [ [ MediaCatalogue::COPIES => MediaCopies::DEMAND ] ] ,
            'an image type added'    => [ [ MediaCatalogue::MIME_TYPES => [ 'application/pdf' , 'image/png' ] ] ] ,
        ] ;
    }

    /**
     * @param array<string, mixed> $fields
     */
    #[DataProvider( 'changesThatLeaveNoCopy' )]
    public function testAChangeThatLeavesACatalogueOfImagesWithoutSizesIsRefused( array $fields ) :void
    {
        $catalogues = $this->catalogues() ;

        $catalogues->create( 'posters' , self::posters() ) ;
        $catalogues->create( 'logos'   , self::posters( [ MediaCatalogue::SIZES => [] , MediaCatalogue::COPIES => MediaCopies::NONE ] ) ) ;
        $catalogues->create( 'sheets'  , [ MediaCatalogue::MIME_TYPES => [ 'application/pdf' ] , MediaCatalogue::MAX_BYTES => 1024 , MediaCatalogue::MAX_PIXELS => 1000000 ] ) ;

        $key = match ( array_key_first( $fields ) )
        {
            MediaCatalogue::SIZES      => 'posters' ,
            MediaCatalogue::COPIES     => 'logos'   ,
            default                    => 'sheets'  ,
        } ;

        $writes = $this->model->writes ;

        foreach ( [ 'command' , 'route' ] as $way )
        {
            try
            {
                $way === 'command' ? $catalogues->change( $key , $fields ) : $catalogues->update( $key , $fields , rules : true ) ;
                $this->fail( sprintf( 'The change by the %s should be refused.' , $way ) ) ;
            }
            catch ( MediaCatalogueRefusedException $exception )
            {
                $this->assertSame( MediaCatalogueRefusal::SIZES , $exception->reason , $way ) ;
                $this->assertSame( $writes , $this->model->writes , $way ) ;
            }
        }
    }

    public function testACatalogueMadeWithoutSizesBeforeTheRuleKeepsItsOtherChanges() :void
    {
        $catalogues = $this->catalogues() ;

        $catalogues->create( 'posters' , self::posters( [ MediaCatalogue::SIZES => [] , MediaCatalogue::COPIES => MediaCopies::NONE ] ) ) ;

        $this->model->documents[ 'posters' ][ MediaCatalogue::COPIES ] = MediaCopies::DEMAND ;

        $catalogues->change( 'posters' , [ Schema::ALTERNATE_NAME => 'Posters' , MediaCatalogue::MAX_BYTES => 2048 ] ) ;
        $catalogues->update( 'posters' , [ MediaCatalogue::ORDER => 3 ] ) ;

        $this->assertSame( 'Posters' , $this->model->documents[ 'posters' ][ Schema::ALTERNATE_NAME ] ) ;
        $this->assertSame( 2048 , $this->model->documents[ 'posters' ][ MediaCatalogue::MAX_BYTES ] ) ;
        $this->assertSame( 3 , $this->model->documents[ 'posters' ][ MediaCatalogue::ORDER ] ) ;

        $catalogues->change( 'posters' , [ MediaCatalogue::SIZES => [ [ MediaConfig::NAME => 'thumb' , MediaConfig::WIDTH => 320 ] ] ] ) ;

        $this->assertSame( 'thumb' , $this->model->documents[ 'posters' ][ MediaCatalogue::SIZES ][ 0 ][ MediaConfig::NAME ] , 'its sizes put it right' ) ;
    }

    public function testAnImportRefusesACatalogueOfImagesWithoutSizes() :void
    {
        try
        {
            $this->catalogues()->import( [ [ Schema::_KEY => 'posters' , ...self::posters( [ MediaCatalogue::SIZES => [] ] ) ] ] , true ) ;
            $this->fail( 'The import should be refused.' ) ;
        }
        catch ( MediaCatalogueRefusedException $exception )
        {
            $this->assertSame( MediaCatalogueRefusal::SIZES , $exception->reason ) ;
            $this->assertSame( [] , $this->model->documents ) ;
        }
    }

    public function testARouteChangesTheDisplayOfAProtectedCatalogue() :void
    {
        $catalogues = $this->catalogues() ;

        $catalogues->create( 'posters' , self::posters() ) ;
        $catalogues->protect( 'posters' , true ) ;
        $catalogues->update( 'posters' , [ Schema::ALTERNATE_NAME => [ 'fr' => 'Affiches' , 'en' => 'Posters' ] , MediaCatalogue::ORDER => 3 , MediaCatalogue::COLOR => '#F59E0B' ] ) ;

        $this->assertSame( [ 'fr' => 'Affiches' , 'en' => 'Posters' ] , $this->model->documents[ 'posters' ][ Schema::ALTERNATE_NAME ] ) ;
        $this->assertSame( 3 , $this->model->documents[ 'posters' ][ MediaCatalogue::ORDER ] ) ;
        $this->assertSame( '#F59E0B' , $this->model->documents[ 'posters' ][ MediaCatalogue::COLOR ] ) ;
        $this->assertTrue( $this->model->documents[ 'posters' ][ MediaCatalogue::PROTECTED ] ) ;
    }

    /**
     * Returns the refusal of a writing of the catalogues for types of file, or fails.
     */
    private function typesRefusal( callable $write , string $reason = MediaCatalogueRefusal::MIME_TYPES ) :MediaCatalogueRefusedException
    {
        try
        {
            $write() ;
        }
        catch ( MediaCatalogueRefusedException $exception )
        {
            $this->assertSame( $reason , $exception->reason ) ;
            return $exception ;
        }

        $this->fail( 'the writing is refused' ) ;
    }

    public function testACatalogueNamesOnlyTheTypesTheMediaLibraryTakes() :void
    {
        $catalogues = $this->catalogues() ;

        $refusal = $this->typesRefusal( fn() => $catalogues->create( 'notes' , [ MediaCatalogue::MIME_TYPES => [ 'text/plain' , 'text/plian' , 'text/*' ] , MediaCatalogue::MAX_BYTES => 100 ] ) ) ;

        $this->assertSame( [ 'text/plian' , 'text/*' ] , $refusal->mimeTypes ) ;
        $this->assertStringContainsString( 'text/plian' , $refusal->getMessage() ) ;
        $this->assertNull( $catalogues->find( 'notes' ) , 'nothing is written' ) ;

        $catalogues->create( 'notes' , [ MediaCatalogue::MIME_TYPES => [ 'text/plain' ] , MediaCatalogue::MAX_BYTES => 100 ] ) ;

        $refusal = $this->typesRefusal( fn() => $catalogues->update( 'notes' , [ MediaCatalogue::MIME_TYPES => [ 'application/*' ] ] , rules : true ) ) ;

        $this->assertSame( [ 'application/*' ] , $refusal->mimeTypes ) ;
        $this->assertSame( [ 'application/x-php' ] , $this->typesRefusal( fn() => $catalogues->change( 'notes' , [ MediaCatalogue::MIME_TYPES => [ 'application/x-php' ] ] ) )->mimeTypes ) ;
        $this->assertSame( [ 'text/plain' ] , $this->model->documents[ 'notes' ][ MediaCatalogue::MIME_TYPES ] ) ;
    }

    public function testATypeTheInstanceDoesNotKeepIsRefused() :void
    {
        $catalogues = new MediaCatalogues
        (
            $this->model ,
            $this->records ,
            new Storages( [ 'disk' => new DiskStorage( $this->directory ) ] ) ,
            types : MediaTypes::fromConfig( [ MediaConfig::TYPES => [ 'image/*' , 'application/pdf' ] ] , [] )
        ) ;

        $this->assertSame( [ 'audio/mpeg' ] , $this->typesRefusal( fn() => $catalogues->create( 'sounds' , [ MediaCatalogue::MIME_TYPES => [ 'audio/mpeg' ] , MediaCatalogue::MAX_BYTES => 100 ] ) )->mimeTypes ) ;

        $catalogues->create( 'files' , [ MediaCatalogue::MIME_TYPES => [ 'application/pdf' ] , MediaCatalogue::MAX_BYTES => 100 ] ) ;

        $this->assertNotNull( $catalogues->find( 'files' ) ) ;
    }

    public function testOnlyTheTypesSentAreChecked() :void
    {
        $catalogues = $this->catalogues() ;

        $catalogues->create( 'notes' , [ MediaCatalogue::MIME_TYPES => [ 'text/plain' ] , MediaCatalogue::MAX_BYTES => 100 ] ) ;

        $this->model->documents[ 'notes' ][ MediaCatalogue::MIME_TYPES ] = [ 'text/plain' , 'text/x-old' ] ;

        $catalogues->update( 'notes' , [ Schema::NAME => 'Notes' ] ) ;

        $this->assertSame( 'Notes' , $this->model->documents[ 'notes' ][ Schema::NAME ] , 'a change that sends no type is not held to the list' ) ;
        $this->assertSame( [ 'text/plain' , 'text/x-old' ] , $this->model->documents[ 'notes' ][ MediaCatalogue::MIME_TYPES ] ) ;
    }

    public function testARouteErasesTheColorAndRefusesOneItCannotRead() :void
    {
        $catalogues = $this->catalogues() ;

        $catalogues->create( 'posters' , [ ...self::posters() , MediaCatalogue::COLOR => '#F59E0B' ] ) ;

        $this->assertSame( '#F59E0B' , $this->model->documents[ 'posters' ][ MediaCatalogue::COLOR ] ) ;

        try
        {
            $catalogues->update( 'posters' , [ MediaCatalogue::COLOR => 'orange' ] ) ;
            $this->fail( 'a color that is not #RRGGBB is refused' ) ;
        }
        catch ( InvalidArgumentException $exception )
        {
            $this->assertStringContainsString( '#RRGGBB' , $exception->getMessage() ) ;
        }

        $this->assertSame( '#F59E0B' , $this->model->documents[ 'posters' ][ MediaCatalogue::COLOR ] , 'nothing is written' ) ;

        $catalogues->update( 'posters' , [ MediaCatalogue::COLOR => null ] ) ;

        $this->assertNull( $this->model->documents[ 'posters' ][ MediaCatalogue::COLOR ] ?? null ) ;
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: bool, 2: bool, 3: bool, 4: string}>
     */
    public static function refusedUpdates() :array
    {
        return
        [
            'the rules without their right'   => [ [ MediaCatalogue::MAX_BYTES => 2048 ] , false , true  , false , MediaCatalogueRefusal::RULES     ] ,
            'the storage without its right'   => [ [ MediaCatalogue::STORAGE => 'disk' ] , true  , false , false , MediaCatalogueRefusal::STORAGE   ] ,
            'the rules of a protected one'    => [ [ MediaCatalogue::PUBLIC => true ]    , true  , true  , true  , MediaCatalogueRefusal::PROTECTED ] ,
            'the storage of a protected one'  => [ [ MediaCatalogue::STORAGE => 'disk' ] , true  , true  , true  , MediaCatalogueRefusal::PROTECTED ] ,
        ] ;
    }

    /**
     * @param array<string, mixed> $fields
     */
    #[DataProvider( 'refusedUpdates' )]
    public function testARouteChangesTheRulesAndTheStorageWithTheirRightOnly( array $fields , bool $rules , bool $storage , bool $protected , string $reason ) :void
    {
        $catalogues = $this->catalogues() ;

        $catalogues->create( 'posters' , self::posters() ) ;
        $catalogues->protect( 'posters' , $protected ) ;

        $writes = $this->model->writes ;

        try
        {
            $catalogues->update( 'posters' , $fields , $rules , $storage ) ;
            $this->fail( 'The change should be refused.' ) ;
        }
        catch ( MediaCatalogueRefusedException $exception )
        {
            $this->assertSame( $reason , $exception->reason ) ;
            $this->assertSame( 'posters' , $exception->catalogue ) ;
            $this->assertSame( $writes , $this->model->writes ) ;
        }
    }

    public function testARouteChangesTheRulesAndTheStorageWithTheirRight() :void
    {
        $catalogues = $this->catalogues() ;

        $catalogues->create( 'posters' , self::posters() ) ;
        $catalogues->update( 'posters' , [ MediaCatalogue::MAX_BYTES => 2048 , MediaCatalogue::STORAGE => 'disk' ] , rules : true , storage : true ) ;

        $this->assertSame( 2048   , $this->model->documents[ 'posters' ][ MediaCatalogue::MAX_BYTES ] ) ;
        $this->assertSame( 'disk' , $this->model->documents[ 'posters' ][ MediaCatalogue::STORAGE ] ) ;
    }

    public function testARouteNeverChangesAFlag() :void
    {
        $catalogues = $this->catalogues() ;

        $catalogues->create( 'posters' , self::posters() ) ;

        $this->expectException( InvalidArgumentException::class ) ;
        $this->expectExceptionMessage( Schema::ACTIVE ) ;

        $catalogues->update( 'posters' , [ Schema::ACTIVE => false ] , true , true ) ;
    }

    public function testASystemCatalogueIsNotArchived() :void
    {
        $catalogues = $this->catalogues() ;

        $catalogues->create( 'library' , self::posters() ) ;
        $catalogues->system( 'library' , true ) ;

        try
        {
            $catalogues->archive( 'library' ) ;
            $this->fail( 'The archive should be refused.' ) ;
        }
        catch ( MediaCatalogueRefusedException $exception )
        {
            $this->assertSame( MediaCatalogueRefusal::SYSTEM , $exception->reason ) ;
            $this->assertTrue( $this->model->documents[ 'library' ][ Schema::ACTIVE ] ) ;
        }
    }

    public function testACatalogueIsArchivedThenRestored() :void
    {
        $catalogues = $this->catalogues() ;

        $catalogues->create( 'posters' , self::posters() ) ;

        $catalogues->archive( 'posters' ) ;
        $this->assertFalse( $this->model->documents[ 'posters' ][ Schema::ACTIVE ] ) ;

        $catalogues->restore( 'posters' ) ;
        $this->assertTrue( $this->model->documents[ 'posters' ][ Schema::ACTIVE ] ) ;

        $this->assertNull( $catalogues->archive( 'avatars' ) ) ;
        $this->assertNull( $catalogues->restore( 'avatars' ) ) ;
        $this->assertNull( $catalogues->protect( 'avatars' , true ) ) ;
        $this->assertNull( $catalogues->system( 'avatars' , true ) ) ;
    }

    public function testANewCatalogueDoesNotTakeAReservedKey() :void
    {
        $catalogues = new MediaCatalogues( $this->model , $this->records , new Storages( [ 'disk' => new DiskStorage( $this->directory ) ] ) , reserved : [ 'shared' ] ) ;

        try
        {
            $catalogues->create( 'shared' , self::posters() ) ;
            $this->fail( 'A reserved key should be refused.' ) ;
        }
        catch ( MediaCatalogueRefusedException $exception )
        {
            $this->assertSame( MediaCatalogueRefusal::RESERVED , $exception->reason ) ;
            $this->assertSame( 'shared' , $exception->catalogue ) ;
            $this->assertSame( [] , $this->model->documents ) ;
        }

        $this->assertNotNull( $catalogues->create( 'posters' , self::posters() ) , 'another key is made' ) ;
    }

    public function testAnImportDoesNotMakeACatalogueOfAReservedKeyAndKeepsOneThatHasIt() :void
    {
        $documents = [ [ Schema::_KEY => 'posters' , ...self::posters() ] , [ Schema::_KEY => 'shared' , ...self::posters() ] ] ;
        $reserved  = new MediaCatalogues( $this->model , $this->records , new Storages( [ 'disk' => new DiskStorage( $this->directory ) ] ) , reserved : [ 'shared' ] ) ;

        try
        {
            $reserved->import( $documents , true ) ;
            $this->fail( 'A new catalogue of a reserved key should be refused.' ) ;
        }
        catch ( MediaCatalogueRefusedException $exception )
        {
            $this->assertSame( MediaCatalogueRefusal::RESERVED , $exception->reason ) ;
            $this->assertSame( [] , $this->model->documents , 'nothing is written' ) ;
        }

        $this->catalogues()->import( $documents , true ) ;

        $this->assertSame( [ 'posters' => MediaCatalogueChange::UNCHANGED , 'shared' => MediaCatalogueChange::UNCHANGED ] , $reserved->import( $documents , true ) , 'a catalogue made before the key was reserved is kept' ) ;
    }

    public function testAnImportTellsWhatChangesThenWrites() :void
    {
        $catalogues = $this->catalogues() ;

        $catalogues->create( 'posters' , self::posters() ) ;
        $catalogues->create( 'notes' , [ MediaCatalogue::MIME_TYPES => [ 'text/plain' ] , MediaCatalogue::MAX_BYTES => 100 ] ) ;

        $writes    = $this->model->writes ;
        $documents =
        [
            [ Schema::_KEY => 'posters' , ...self::posters() ] ,
            (object) [ Schema::_KEY => 'notes' , MediaCatalogue::MIME_TYPES => [ 'text/plain' ] , MediaCatalogue::MAX_BYTES => 200 ] ,
            [ Schema::_KEY => 'library' , ...self::posters() , Schema::ALTERNATE_NAME => [ 'fr' => 'Médiathèque' , 'en' => 'Media library' ] , MediaCatalogue::SYSTEM => true ] ,
        ] ;

        $expected = [ 'posters' => MediaCatalogueChange::UNCHANGED , 'notes' => MediaCatalogueChange::UPDATED , 'library' => MediaCatalogueChange::CREATED ] ;

        $this->assertSame( $expected , $catalogues->import( $documents ) ) ;
        $this->assertSame( $writes , $this->model->writes ) ;

        $this->assertSame( $expected , $catalogues->import( $documents , true ) ) ;
        $this->assertSame( 200 , $this->model->documents[ 'notes' ][ MediaCatalogue::MAX_BYTES ] ) ;
        $this->assertTrue( $this->model->documents[ 'library' ][ MediaCatalogue::SYSTEM ] ) ;

        $this->assertSame( MediaCatalogueChange::UNCHANGED , $catalogues->import( $documents , true )[ 'library' ] ) ;
    }

    public function testAnImportWritesNothingWhenOneCatalogueCannotBeRead() :void
    {
        $catalogues = $this->catalogues() ;

        try
        {
            $catalogues->import
            (
                [
                    [ Schema::_KEY => 'posters' , ...self::posters() ] ,
                    [ Schema::_KEY => 'notes' , MediaCatalogue::MIME_TYPES => [] , MediaCatalogue::MAX_BYTES => 100 ] ,
                ] ,
                true
            ) ;

            $this->fail( 'The import should be refused.' ) ;
        }
        catch ( InvalidArgumentException )
        {
            $this->assertSame( [] , $this->model->documents ) ;
        }
    }

    public function testAnImportRefusesACatalogueNamedTwice() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;
        $this->expectExceptionMessage( 'twice' ) ;

        $this->catalogues()->import( [ [ Schema::_KEY => 'posters' , ...self::posters() ] , [ Schema::_KEY => 'posters' , ...self::posters() ] ] ) ;
    }

    public function testTheExportGivesTheFieldsOfACatalogueByKey() :void
    {
        $catalogues = $this->catalogues() ;

        $catalogues->create( 'posters' , self::posters() , 'u42' ) ;
        $catalogues->create( 'notes' , [ MediaCatalogue::MIME_TYPES => [ 'text/plain' ] , MediaCatalogue::MAX_BYTES => 100 ] ) ;

        $all = $catalogues->all() ;

        $this->assertSame( [ 'notes' , 'posters' ] , array_column( $all , Schema::_KEY ) ) ;
        $this->assertArrayNotHasKey( Schema::AUTHOR , $all[ 1 ] ) ;
        $this->assertSame( [] , array_diff( array_keys( $all[ 1 ] ) , array_keys( $this->model->documents[ 'posters' ] ?? [] ) ) , 'nothing of its class' ) ;
        $this->assertSame( [ 'image/*' ] , $all[ 1 ][ MediaCatalogue::MIME_TYPES ] ) ;
    }

    public function testTheUsageCountsTheRecordsAndTheirBytesByCatalogue() :void
    {
        $this->records->counts     = [ 'posters' => 3 ] ;
        $this->records->trash      = [ 'posters' => 1 ] ;
        $this->records->bytes      = [ 'posters' => 4096 ] ;
        $this->records->trashBytes = [ 'posters' => 1024 ] ;

        $this->assertSame
        (
            [ 'posters' => [ MediaCatalogues::COUNT => 3 , MediaCatalogues::TRASH => 1 , MediaCatalogues::BYTES => 4096 , MediaCatalogues::TRASH_BYTES => 1024 ] ] ,
            $this->catalogues()->usage()
        ) ;
    }

    public function testTheUsageCountsOutOfTheTrashAndTheTrashApartInOneReading() :void
    {
        $this->catalogues()->usage() ;

        $this->assertSame
        (
            [
                MediaCatalogues::BYTES       => 'SUM(doc.contentSize)' ,
                MediaCatalogues::COUNT       => 'SUM(doc.trashed == null ? 1 : 0)' ,
                MediaCatalogues::TRASH       => 'SUM(doc.trashed != null ? 1 : 0)' ,
                MediaCatalogues::TRASH_BYTES => 'SUM(doc.trashed != null ? doc.contentSize : 0)' ,
            ] ,
            $this->records->aggregate
        ) ;
    }

    public function testCountsTheMediaEachCatalogueNoLongerTakesOutOfTheTrash() :void
    {
        $catalogues = $this->catalogues() ;

        $catalogues->create( 'posters' , self::posters() ) ;

        $this->records->formats =
        [
            [ 'posters' , 'image/webp' , false , 30 ] ,
            [ 'posters' , 'text/plain' , false , 2  ] ,
            [ 'posters' , 'video/mp4'  , false , 1  ] ,
            [ 'posters' , 'video/mp4'  , true  , 5  ] ,
        ] ;

        $this->assertSame( [ 'posters' => 3 ] , $catalogues->unadmitted( Catalogues::fromDocuments( $catalogues->all() ) ) ) ;
    }

    /**
     * Three catalogues ranked 1, 2, 3 — `photos`, `documents`, `logos` —, and `archives`, archived, ranked 4.
     */
    private function ranked() :MediaCatalogues
    {
        $catalogues = $this->catalogues() ;

        foreach ( [ 'photos' => 1 , 'documents' => 2 , 'logos' => 3 , 'archives' => 4 ] as $key => $order )
        {
            $catalogues->create( $key , self::posters( [ MediaCatalogue::ORDER => $order ] ) ) ;
        }

        $catalogues->archive( 'archives' ) ;

        return $catalogues ;
    }

    /**
     * @return array<string, mixed> The order of each catalogue, by key.
     */
    private function orders() :array
    {
        return array_map( static fn( array $document ) :mixed => $document[ MediaCatalogue::ORDER ] ?? null , $this->model->documents ) ;
    }

    /**
     * The base merges an object with the one that is there : a catalogue went on keeping the place of the photos after the rule
     * that kept it was taken out.
     */
    public function testWhatAnObjectNoLongerNamesIsGone() :void
    {
        $catalogues = $this->catalogues() ;

        $catalogues->create( 'posters' , self::posters( [ MediaCatalogue::PHOTO_DATA => [ 'author' => 'keep' , 'location' => 'keep' ] , Schema::ALTERNATE_NAME => [ 'fr' => 'Affiches' , 'en' => 'Posters' ] ] ) ) ;
        $catalogues->update( 'posters' , [ MediaCatalogue::PHOTO_DATA => [ 'author' => 'keep' ] ] , true ) ;

        $this->assertSame( [ 'author' => 'keep' ] , $this->model->documents[ 'posters' ][ MediaCatalogue::PHOTO_DATA ] ) ;
        $this->assertSame( [ 'fr' => 'Affiches' , 'en' => 'Posters' ] , $this->model->documents[ 'posters' ][ Schema::ALTERNATE_NAME ] , 'a field the body does not name stays' ) ;

        $catalogues->update( 'posters' , [ Schema::ALTERNATE_NAME => [ 'fr' => 'Les affiches' ] ] ) ;

        $this->assertSame( [ 'fr' => 'Les affiches' ] , $this->model->documents[ 'posters' ][ Schema::ALTERNATE_NAME ] ) ;
    }

    public function testTheActiveCataloguesAreOrderedInOneWriting() :void
    {
        $catalogues = $this->ranked() ;
        $writes     = $this->model->writes ;

        $written = $catalogues->order( [ 'logos' , 'photos' , 'documents' ] ) ;

        $this->assertCount( 3 , $written ) ;
        $this->assertSame( $writes + 1 , $this->model->writes ) ;
        $this->assertSame( [ 'photos' => 2 , 'documents' => 3 , 'logos' => 1 , 'archives' => 4 ] , $this->orders() ) ;
        $this->assertSame( [ 'logos' , 'photos' , 'documents' ] , array_map( static fn( $catalogue ) :string => $catalogue->key , Catalogues::fromDocuments( $catalogues->all() )->active() ) ) ;
    }

    /**
     * @return array<string, array{mixed, list<string>}>
     */
    public static function unreadableOrders() :array
    {
        return
        [
            'absent'      => [ null                                   , [] ] ,
            'not a list'  => [ [ 'a' => 'logos' ]                     , [] ] ,
            'empty'       => [ []                                     , [] ] ,
            'not a key'   => [ [ 'logos' , 7 , 'documents' ]          , [] ] ,
            'empty key'   => [ [ 'logos' , '' , 'documents' ]         , [] ] ,
            'sent twice'  => [ [ 'logos' , 'photos' , 'logos' , 'documents' ] , [ 'logos' ] ] ,
        ] ;
    }

    /**
     * @param list<string> $duplicates
     */
    #[DataProvider( 'unreadableOrders' )]
    public function testAnOrderThatCannotBeReadIsRefusedAndWritesNothing( mixed $keys , array $duplicates ) :void
    {
        $catalogues = $this->ranked() ;
        $before     = $this->orders() ;

        try
        {
            $catalogues->order( $keys ) ;
            $this->fail( 'The order must be refused.' ) ;
        }
        catch ( MediaCatalogueOrderRefusedException $exception )
        {
            $this->assertSame( MediaCatalogueOrderRefusal::INVALID , $exception->reason ) ;
            $this->assertSame( $duplicates , $exception->duplicates ) ;
        }

        $this->assertSame( $before , $this->orders() ) ;
    }

    /**
     * @return array<string, array{list<string>, array<string, list<string>>}>
     */
    public static function mismatchedOrders() :array
    {
        return
        [
            'unknown'  => [ [ 'logos' , 'photos' , 'documents' , 'videos' ]   , [ 'unknown'  => [ 'videos' ] ] ] ,
            'archived' => [ [ 'logos' , 'photos' , 'documents' , 'archives' ] , [ 'archived' => [ 'archives' ] ] ] ,
            'missing'  => [ [ 'logos' , 'photos' ]                            , [ 'missing'  => [ 'documents' ] ] ] ,
            'all'      => [ [ 'logos' , 'videos' , 'archives' ]               , [ 'unknown' => [ 'videos' ] , 'archived' => [ 'archives' ] , 'missing' => [ 'photos' , 'documents' ] ] ] ,
        ] ;
    }

    /**
     * @param list<string>                $keys
     * @param array<string, list<string>> $named
     */
    #[DataProvider( 'mismatchedOrders' )]
    public function testAnOrderThatIsNotExactlyTheActiveCataloguesIsRefusedAndWritesNothing( array $keys , array $named ) :void
    {
        $catalogues = $this->ranked() ;
        $before     = $this->orders() ;

        try
        {
            $catalogues->order( $keys ) ;
            $this->fail( 'The order must be refused.' ) ;
        }
        catch ( MediaCatalogueOrderRefusedException $exception )
        {
            $this->assertSame( MediaCatalogueOrderRefusal::CATALOGUES , $exception->reason ) ;
            $this->assertSame( $named , $exception->keys() ) ;
        }

        $this->assertSame( $before , $this->orders() ) ;
    }

    public function testARestoredCatalogueComesAfterTheActiveOnes() :void
    {
        $catalogues = $this->ranked() ;

        $catalogues->order( [ 'logos' , 'photos' , 'documents' ] ) ;
        $catalogues->archive( 'logos' ) ;
        $catalogues->restore( 'archives' ) ;

        $this->assertSame( 4 , $this->model->documents[ 'archives' ][ MediaCatalogue::ORDER ] ) ;

        $catalogues->restore( 'logos' ) ;

        $this->assertSame( 5 , $this->model->documents[ 'logos' ][ MediaCatalogue::ORDER ] , 'Its former rank, 1, is no longer its.' ) ;
        $this->assertTrue( $this->model->documents[ 'logos' ][ Schema::ACTIVE ] ) ;
    }

    public function testAnOpenCatalogueRestoredKeepsItsRank() :void
    {
        $catalogues = $this->ranked() ;

        $catalogues->restore( 'photos' ) ;

        $this->assertSame( 1 , $this->model->documents[ 'photos' ][ MediaCatalogue::ORDER ] ) ;
    }

    public function testACatalogueRestoredWhenNoActiveOneHasARankComesFirst() :void
    {
        $catalogues = $this->catalogues() ;

        $catalogues->create( 'posters' , self::posters() ) ;
        $catalogues->archive( 'posters' ) ;
        $catalogues->restore( 'posters' ) ;

        $this->assertSame( 1 , $this->model->documents[ 'posters' ][ MediaCatalogue::ORDER ] ) ;
    }

    public function testTheSecurityIsKeptApartFromTheRulesProtectedOrNot() :void
    {
        $catalogues = $this->catalogues() ;

        $catalogues->create( 'posters' , self::posters() ) ;
        $catalogues->protect( 'posters' , true ) ;

        $this->assertNotNull( $catalogues->secure( 'posters' , [ 'external' => [ 'link' ] ] ) ) ;
        $this->assertSame( [ 'external' => [ 'link' ] , 'maxExpires' => null , 'notifyManagers' => false , 'passwordRequired' => false , 'canDownload' => true , 'closedFolders' => true , 'deposit' => false ] , $this->model->documents[ 'posters' ][ 'security' ] ) ;

        $catalogues->secure( 'posters' , [ 'maxExpires' => 10 ] ) ;

        $this->assertSame( [ 'external' => [ 'link' ] , 'maxExpires' => 10 , 'notifyManagers' => false , 'passwordRequired' => false , 'canDownload' => true , 'closedFolders' => true , 'deposit' => false ] , $this->model->documents[ 'posters' ][ 'security' ] , 'a key not given is kept' ) ;

        $catalogues->protect( 'posters' , false ) ;
        $catalogues->update( 'posters' , [ MediaCatalogue::MAX_BYTES => 2048 ] , true ) ;

        $this->assertSame( [ 'external' => [ 'link' ] , 'maxExpires' => 10 , 'notifyManagers' => false , 'passwordRequired' => false , 'canDownload' => true , 'closedFolders' => true , 'deposit' => false ] , $this->model->documents[ 'posters' ][ 'security' ] , 'the rules change without it' ) ;

        $catalogues->secure( 'posters' , [ 'external' => [] , 'maxExpires' => null ] ) ;

        $this->assertNull( $this->model->documents[ 'posters' ][ 'security' ] , 'nothing to say, nothing kept' ) ;
        $this->assertNull( $catalogues->secure( 'missing' , [ 'external' => [] ] ) ) ;

        $this->expectException( InvalidArgumentException::class ) ;

        $catalogues->secure( 'posters' , [] ) ;
    }

    /**
     * 🔑 A catalogue written before `captures` reads as one that offers nothing : an import finds nothing to change.
     */
    public function testTheCapturesAreWrittenWithTheirDurationAndNothingWhenThereIsNone() :void
    {
        $catalogues = $this->catalogues() ;

        $catalogues->create( 'posters' , self::posters() ) ;

        $this->assertNull( $this->model->documents[ 'posters' ][ MediaCatalogue::CAPTURES ] , 'nothing to say, nothing kept' ) ;

        $exported = $catalogues->all() ;

        unset( $this->model->documents[ 'posters' ][ MediaCatalogue::CAPTURES ] ) ;

        $this->assertSame( [] , array_filter( $catalogues->import( $exported ) , static fn( string $change ) :bool => $change !== MediaCatalogueChange::UNCHANGED ) ) ;

        $catalogues->update( 'posters' , [ MediaCatalogue::CAPTURES => [ [ 'additionalType' => 'photo' ] , [ 'additionalType' => 'video' ] ] ] , true ) ;

        $kept = [ [ 'additionalType' => 'photo' ] , [ 'additionalType' => 'video' , 'maxDuration' => 60 ] ] ;

        $this->assertSame( $kept , $this->model->documents[ 'posters' ][ MediaCatalogue::CAPTURES ] ) ;

        $catalogues->update( 'posters' , [ MediaCatalogue::MIME_TYPES => [ 'image/png' ] ] , true ) ;

        $this->assertSame( $kept , $this->model->documents[ 'posters' ][ MediaCatalogue::CAPTURES ] , 'its types change without them' ) ;

        $catalogues->update( 'posters' , [ MediaCatalogue::CAPTURES => [] ] , true ) ;

        $this->assertNull( $this->model->documents[ 'posters' ][ MediaCatalogue::CAPTURES ] ) ;
    }

    /**
     * 🔑 A catalogue written before `embeds` reads as one that takes the media of no site.
     */
    public function testTheSitesAreARuleAndNothingIsKeptWhenThereIsNone() :void
    {
        $catalogues = $this->catalogues() ;

        $catalogues->create( 'posters' , self::posters() ) ;

        $this->assertNull( $this->model->documents[ 'posters' ][ MediaCatalogue::EMBEDS ] , 'nothing to say, nothing kept' ) ;

        $exported = $catalogues->all() ;

        unset( $this->model->documents[ 'posters' ][ MediaCatalogue::EMBEDS ] ) ;

        $this->assertSame( [ 'posters' => MediaCatalogueChange::UNCHANGED ] , $catalogues->import( $exported ) ) ;

        $catalogues->update( 'posters' , [ MediaCatalogue::EMBEDS => [ Vimeo::NAME , YouTube::NAME ] ] , rules : true ) ;

        $this->assertSame( [ Vimeo::NAME , YouTube::NAME ] , $this->model->documents[ 'posters' ][ MediaCatalogue::EMBEDS ] ) ;

        $exported = $catalogues->all() ;

        $catalogues->change( 'posters' , [ MediaCatalogue::EMBEDS => [] ] ) ;

        $this->assertNull( $this->model->documents[ 'posters' ][ MediaCatalogue::EMBEDS ] ) ;
        $this->assertSame( [ 'posters' => MediaCatalogueChange::UPDATED ] , $catalogues->import( $exported , apply : true ) ) ;
        $this->assertSame( [ Vimeo::NAME , YouTube::NAME ] , $this->model->documents[ 'posters' ][ MediaCatalogue::EMBEDS ] , 'carried from one instance to another' ) ;

        $refusal = $this->typesRefusal( fn() => $catalogues->update( 'posters' , [ MediaCatalogue::EMBEDS => [] ] ) , MediaCatalogueRefusal::RULES ) ;

        $this->assertSame( [] , $refusal->embeds , 'the right of the rules is asked' ) ;
    }

    public function testASiteTheInstanceDoesNotKeepIsRefusedOnlyWhenItIsSent() :void
    {
        $catalogues = new MediaCatalogues
        (
            $this->model ,
            $this->records ,
            new Storages( [ 'disk' => new DiskStorage( $this->directory ) ] ) ,
            embeds : new MediaEmbeds( [ YouTube::NAME ] )
        ) ;

        $sites = [ YouTube::NAME , Vimeo::NAME , 'elsewhere' ] ;

        $refusal = $this->typesRefusal( fn() => $catalogues->create( 'posters' , [ ...self::posters() , MediaCatalogue::EMBEDS => $sites ] ) , MediaCatalogueRefusal::EMBEDS ) ;

        $this->assertSame( [ Vimeo::NAME , 'elsewhere' ] , $refusal->embeds ) ;
        $this->assertSame( [] , $refusal->mimeTypes ) ;
        $this->assertNull( $catalogues->find( 'posters' ) , 'nothing is written' ) ;

        $catalogues->create( 'posters' , [ ...self::posters() , MediaCatalogue::EMBEDS => [ YouTube::NAME ] ] ) ;

        $this->typesRefusal( fn() => $catalogues->change( 'posters' , [ MediaCatalogue::EMBEDS => $sites ] ) , MediaCatalogueRefusal::EMBEDS ) ;
        $this->typesRefusal( fn() => $catalogues->update( 'posters' , [ MediaCatalogue::EMBEDS => $sites ] , rules : true ) , MediaCatalogueRefusal::EMBEDS ) ;
        $this->typesRefusal( fn() => $catalogues->import( [ [ Schema::_KEY => 'posters' , ...self::posters() , MediaCatalogue::EMBEDS => $sites ] ] ) , MediaCatalogueRefusal::EMBEDS ) ;

        $this->model->documents[ 'posters' ][ MediaCatalogue::EMBEDS ] = [ Vimeo::NAME ] ;

        $catalogues->update( 'posters' , [ Schema::NAME => 'Posters' ] ) ;

        $this->assertSame( [ Vimeo::NAME ] , $this->model->documents[ 'posters' ][ MediaCatalogue::EMBEDS ] , 'a change that sends no site is not held to the list' ) ;
    }
}
