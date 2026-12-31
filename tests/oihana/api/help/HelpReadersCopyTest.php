<?php

namespace tests\oihana\api\help ;

use oihana\api\audience\AudienceRegister ;
use oihana\api\commands\help\HelpExportCommand ;
use oihana\api\commands\help\HelpImportCommand ;
use oihana\api\help\HelpExporter ;
use oihana\api\help\HelpFolder ;
use oihana\api\help\HelpFolderGuide ;
use oihana\api\help\HelpImport ;
use oihana\api\help\HelpImporter ;
use oihana\api\help\HelpImportGuide ;
use oihana\api\help\HelpImportOutcome ;
use oihana\api\help\HelpInput ;
use oihana\api\help\HelpRegister ;
use oihana\arango\models\Documents ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use Symfony\Component\Console\Tester\CommandTester ;

use tests\oihana\api\controllers\ControllerContainer ;

use function oihana\files\deleteDirectory ;

/**
 * The readers of a guide, carried from an installation to another : its roles go by their names, its people stay behind, and it never
 * opens by itself.
 *
 * Here, the roles 7 and 8 are `admin` and `seller` ; there, 107 is `admin` and nothing is `seller`.
 *
 * @package tests\oihana\api\help
 * @author  Marc Alcaraz
 */
#[CoversClass( HelpExportCommand::class )]
#[CoversClass( HelpExporter::class )]
#[CoversClass( HelpFolder::class )]
#[CoversClass( HelpImportCommand::class )]
#[CoversClass( HelpImporter::class )]
#[CoversClass( HelpImportGuide::class )]
final class HelpReadersCopyTest extends TestCase
{
    private const array ADMIN  = [ '_key' => '7' , 'name' => 'admin'  ] ;
    private const array SELLER = [ '_key' => '8' , 'name' => 'seller' ] ;
    private const array THERE  = [ '107' => [ '_key' => '107' , 'name' => 'admin' ] ] ;

    private string $directory ;

    private HelpFolder $folder ;

    /**
     * The guides of the installation they leave.
     */
    private HelpModel $guides ;

    /**
     * The guides of the installation they enter.
     */
    private HelpModel $entered ;

    protected function setUp() :void
    {
        $this->directory = sys_get_temp_dir() . '/help-readers-copy-' . bin2hex( random_bytes( 6 ) ) ;
        $this->entered   = new HelpModel() ;
        $this->folder    = new HelpFolder( $this->directory . '/help' ) ;
        $this->guides    = new HelpModel
        ([
            'both'   => self::guide( 'both'   , [ 'roles' => [ '8' , '7' ] , 'users' => [ '42' , '43' ] , 'restricted' => true  ] ) ,
            'gone'   => self::guide( 'gone'   , [ 'roles' => [ '999' ]     , 'users' => []              , 'restricted' => true  ] ) ,
            'older'  => self::guide( 'older'  , [] ) ,
            'open'   => self::guide( 'open'   , [ 'roles' => []            , 'users' => []              , 'restricted' => false ] ) ,
            'people' => self::guide( 'people' , [ 'roles' => []            , 'users' => [ '42' ]        , 'restricted' => true  ] ) ,
            'role'   => self::guide( 'role'   , [ 'roles' => [ '7' ]       , 'users' => []              , 'restricted' => true  ] ) ,
        ]) ;

        mkdir( $this->directory , 0700 ) ;
    }

    protected function tearDown() :void
    {
        deleteDirectory( $this->directory ) ;
    }

    /**
     * Returns the exporter of the installation the guides leave.
     */
    private function exporter() :HelpExporter
    {
        $audience = new AudienceRegister( $this->guides , new HelpModel( [ '7' => self::ADMIN , '8' => self::SELLER ] ) , new HelpModel() ) ;

        return new HelpExporter( $this->guides , self::subjects() , audience : $audience ) ;
    }

    /**
     * Returns a guide online.
     *
     * @param array<string, mixed> $readers
     *
     * @return array<string, mixed>
     */
    private static function guide( string $name , array $readers ) :array
    {
        return [ '_key' => $name , 'name' => $name , 'about' => 'selling' , 'status' => 'published' , 'position' => 1 , 'text' => [ 'fr' => 'Ouvrez' ] , ...$readers ] ;
    }

    /**
     * Imports the folder.
     */
    private function import( bool $apply = true , bool $replace = false , bool $readers = true ) :HelpImport
    {
        return $this->importer( $readers )->import( $this->folder->directory , $apply , $replace ) ;
    }

    /**
     * Returns the importer of the installation the guides enter.
     *
     * @param bool $readers Whether its guides may have readers.
     */
    private function importer( bool $readers = true ) :HelpImporter
    {
        $audience = $readers ? new AudienceRegister( $this->entered , new HelpModel( self::THERE ) , new HelpModel() ) : null ;
        $register = new HelpRegister( $this->entered , new HelpModel() , self::subjects() , [ 'fr' , 'en' ] , audience : $audience ) ;

        return new HelpImporter( $this->entered , self::subjects() , $register , new HelpInput( [ 'fr' , 'en' ] ) ) ;
    }

    /**
     * Returns who reads a guide that entered.
     *
     * @return array<int, mixed> Its roles, its people, and whether it is restricted.
     */
    private function readers( string $name ) :array
    {
        $guide = $this->entered->rows[ $name ] ;

        return [ $guide[ 'roles' ] ?? null , $guide[ 'users' ] ?? null , $guide[ 'restricted' ] ?? null ] ;
    }

    /**
     * Returns the subjects, the same here and there.
     */
    private static function subjects() :HelpModel
    {
        return new HelpModel( [ 'selling' => [ '_key' => 'selling' , 'name' => 'sales' ] ] ) ;
    }

    public function testTheRolesGoByTheirNamesAndThePeopleStayBehind() :void
    {
        $export = $this->exporter()->export( $this->folder->directory ) ;
        $told   = [] ;

        foreach( $this->folder->names() as $name )
        {
            $told[ $name ] = array_intersect_key( $this->folder->read( $name )->fields , [ 'restricted' => 0 , 'roles' => 0 , 'users' => 0 ] ) ;
        }

        $this->assertSame( [] , $export->refused ) ;
        $this->assertSame( [ 'both' => 2 , 'people' => 1 ] , $export->people ) ;
        $this->assertSame
        (
            [
                'both'   => [ 'restricted' => true , 'roles' => [ 'admin' , 'seller' ] ] ,
                'gone'   => [ 'restricted' => true ] ,
                'older'  => [] ,
                'open'   => [] ,
                'people' => [ 'restricted' => true ] ,
                'role'   => [ 'restricted' => true , 'roles' => [ 'admin' ] ] ,
            ] ,
            $told
        ) ;
    }

    public function testAGuideThatIsNotForEverybodyStaysWhenItsReadersCannotBeTold() :void
    {
        $export = new HelpExporter( $this->guides , self::subjects() )->export( $this->folder->directory ) ;

        $this->assertSame( [ 'older' , 'open' ] , array_keys( $export->guides ) ) ;
        $this->assertSame( [ 'both' , 'gone' , 'people' , 'role' ] , array_keys( $export->refused ) ) ;
        $this->assertStringContainsString( 'kept for some readers' , $export->refused[ 'role' ] ) ;
    }

    public function testAGuideEntersWithTheKeysOfItsRolesOrWithoutAReaderAndNeverOpens() :void
    {
        $this->exporter()->export( $this->folder->directory ) ;

        foreach( [ false , true ] as $apply )
        {
            $import = $this->import( $apply ) ;

            $this->assertSame( [ 'gone' , 'older' , 'open' , 'people' , 'role' ] , $import->named( HelpImportOutcome::CREATED ) ) ;
            $this->assertSame( 'It is kept for roles that are not here : "seller".' , $import->guides[ 'both' ]->reason ) ;
            $this->assertSame( [ 'gone' , 'people' ] , array_keys( array_filter( $import->guides , static fn( HelpImportGuide $guide ) :bool => $guide->closed ) ) ) ;
        }

        $this->assertSame( [ [ '107' ] , [] , true ] , $this->readers( 'role' ) ) ;
        $this->assertSame( [ [] , [] , true ] , $this->readers( 'gone' ) ) ;
        $this->assertSame( [ [] , [] , true ] , $this->readers( 'people' ) ) ;
        $this->assertSame( [ null , null , null ] , $this->readers( 'older' ) ) ;
        $this->assertSame( [ null , null , null ] , $this->readers( 'open' ) ) ;
    }

    public function testNoGuideOpensWhereEveryGuideIsForEverybody() :void
    {
        $this->exporter()->export( $this->folder->directory ) ;

        foreach( [ false , true ] as $apply )
        {
            $import = $this->import( $apply , readers : false ) ;

            $this->assertSame( [ 'older' , 'open' ] , $import->named( HelpImportOutcome::CREATED ) ) ;
            $this->assertSame( 'It is kept for some readers, and every guide is for everybody here.' , $import->guides[ 'people' ]->reason ) ;
        }

        $this->assertSame( [ 'older' , 'open' ] , array_keys( $this->entered->rows ) ) ;
    }

    public function testTheReadersOfAGuideAlreadyHereStayAndTheDifferenceIsTold() :void
    {
        $this->entered->rows =
        [
            'older'  => self::guide( 'older'  , [ 'roles' => [ '107' ] , 'users' => []       , 'restricted' => true  ] ) ,
            'open'   => self::guide( 'open'   , [ 'roles' => []        , 'users' => []       , 'restricted' => false ] ) ,
            'people' => self::guide( 'people' , [ 'roles' => []        , 'users' => [ '66' ] , 'restricted' => true  ] ) ,
            'role'   => self::guide( 'role'   , [] ) ,
        ] ;

        $before = array_map( fn( string $name ) :array => $this->readers( $name ) , array_combine( array_keys( $this->entered->rows ) , array_keys( $this->entered->rows ) ) ) ;

        $this->exporter()->export( $this->folder->directory , [ 'older' , 'open' , 'people' , 'role' ] ) ;

        $import = $this->import( replace : true ) ;
        $told   = array_map( static fn( HelpImportGuide $guide ) :array => $guide->different , $import->guides ) ;

        $this->assertSame( [ 'older' => [ 'restricted' , 'roles' ] , 'open' => [] , 'people' => [] , 'role' => [ 'restricted' , 'roles' ] ] , $told ) ;

        foreach( $before as $name => $readers )
        {
            $this->assertSame( $readers , $this->readers( $name ) , $name ) ;
        }
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function mistakes() :iterable
    {
        yield 'roles that would open'     => [ [ 'restricted' => false , 'roles' => [ 'admin' ] ] , 'restricted = true' ] ;
        yield 'a word instead of a yes'   => [ [ 'restricted' => 'yes' ]                          , 'restricted = true' ] ;
        yield 'a role that is not a list' => [ [ 'roles' => 'admin' ]                             , 'roles' ] ;
        yield 'a role that is not a name' => [ [ 'roles' => [ 7 ] ]                               , 'roles' ] ;
    }

    /**
     * @param array<string, mixed> $fields
     */
    #[DataProvider( 'mistakes' )]
    public function testAMistakeNeverOpensAGuide( array $fields , string $reason ) :void
    {
        $this->folder->write( new HelpFolderGuide( 'hand' , [ 'about' => 'sales' , ...$fields ] ) ) ;

        $this->assertStringContainsString( $reason , (string) $this->import()->guides[ 'hand' ]->reason ) ;
        $this->assertSame( [] , $this->entered->rows ) ;
    }

    public function testRolesAreEnoughToKeepAGuideWrittenByHand() :void
    {
        $this->folder->write( new HelpFolderGuide( 'hand' , [ 'about' => 'sales' , 'roles' => [ 'admin' , 'admin' ] ] ) ) ;

        $this->assertFalse( $this->import()->guides[ 'hand' ]->closed ) ;
        $this->assertSame( [ [ '107' ] , [] , true ] , $this->readers( 'hand' ) ) ;
    }

    public function testTheCommandsTellWhoStaysBehindAndWhatNobodyReads() :void
    {
        $export = new CommandTester( new HelpExportCommand( 'command:help:export' , ControllerContainer::create() , [ HelpExportCommand::EXPORTER => $this->exporter() ] ) ) ;

        $this->assertSame( 0 , $export->execute( [ 'folder' => $this->folder->directory ] ) ) ;
        $this->assertMatchesRegularExpression( '/stay behind :[\s!]+both : 2[\s!]+people : 1\s/' , $export->getDisplay() ) ;

        $import = new CommandTester( new HelpImportCommand( 'command:help:import' , ControllerContainer::create() ,
        [
            HelpImportCommand::AUDIT_LOGS_MODEL => $this->createStub( Documents::class ) ,
            HelpImportCommand::IMPORTER         => $this->importer() ,
            HelpImportCommand::PURGE_AFTER      => 10 ,
        ])) ;

        $this->assertSame( 1 , $import->execute( [ 'folder' => $this->folder->directory ] ) ) ; // a role is missing
        $this->assertStringContainsString( ' people : would enter as a draft (fr, 0 image(s)) — nobody reads it : choose its readers' , $import->getDisplay() ) ;
        $this->assertSame( 2 , substr_count( $import->getDisplay() , 'nobody reads it' ) ) ;
    }
}
