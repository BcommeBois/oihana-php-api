<?php

namespace tests\oihana\api\medias\controllers ;

use ReflectionClass ;
use ReflectionMethod ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\controllers\MediaFoldersController ;
use oihana\api\medias\MediaDepositLimits ;
use oihana\api\medias\MediaDeposits ;
use oihana\api\medias\MediaFolders ;
use oihana\api\medias\MediaSecurity ;
use oihana\api\medias\MediaShareLinks ;
use oihana\api\medias\MediaShareLinkSigner ;
use oihana\api\medias\MediaShares ;
use oihana\api\medias\enums\MediaProp ;
use oihana\auth\CapabilityEnforcerInterface ;
use oihana\arango\enums\Arango ;
use oihana\auth\enums\CapabilityAction ;
use oihana\enums\http\RequestAttribute ;
use oihana\files\storage\DiskStorage ;
use oihana\models\interfaces\DocumentsModel ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Psr\Http\Message\ResponseInterface as Response ;

use Slim\Psr7\Factory\ServerRequestFactory ;
use Slim\Psr7\Response as SlimResponse ;

use tests\oihana\api\medias\MediaDepositsModel ;
use tests\oihana\api\medias\MediaFoldersModel ;
use tests\oihana\api\medias\MediaShareEndsModel ;
use tests\oihana\api\medias\MediaShareLinksModel ;
use tests\oihana\api\medias\MediaSharesModel ;
use tests\oihana\api\medias\MediaRecordsModel ;
use tests\oihana\api\medias\RoomStorage ;
use tests\oihana\api\medias\controllers\traits\MediaAccountsStubTrait ;
use tests\oihana\api\medias\controllers\traits\MediaRefusalAssertionTrait ;

use xyz\oihana\schema\medias\MediaFolder ;

/**
 * Tests of {@see MediaFoldersController} : make a folder, change it, move it, remove it — under the rights of its
 * catalogue.
 *
 * The tree of the test : in `posters`, « Decks » (100) holds « Pine » (101), which holds « Old » (102) ; « Fences »
 * (103) lies at the root. In `invoices`, « Paid » (104).
 *
 * @package tests\oihana\api\medias\controllers
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaFoldersController::class )]
final class MediaFoldersControllerTest extends TestCase
{
    use MediaAccountsStubTrait ,
        MediaRefusalAssertionTrait ;

    /**
     * The capabilities of a manager of the posters.
     */
    private const array MANAGER = [ 'catalogue.posters' , 'manage.posters' ] ;

    private MediaFoldersModel $folders ;

    private MediaRecordsModel $records ;

    private MediaDepositsModel $waiting ;

    protected function setUp() :void
    {
        $this->folders = new MediaFoldersModel() ;
        $this->records = new MediaRecordsModel() ;

        $decks = $this->folders->add( 'Decks' , 'posters' ) ;
        $pine  = $this->folders->add( 'Pine'  , 'posters' , $decks ) ;

        $this->folders->add( 'Old'    , 'posters'  , $pine ) ;
        $this->folders->add( 'Fences' , 'posters'  ) ;
        $this->folders->add( 'Paid'   , 'invoices' ) ;
    }

    /**
     * Asks a method of the controller, and returns its response.
     *
     * @param list<string>              $granted The capabilities of the caller.
     * @param array<string, mixed>|null $body    The body of the request.
     */
    private function ask( string $method , array $granted , ?array $body = null , ?string $key = null , bool $m2m = false ) :Response
    {
        $request = new ServerRequestFactory()->createServerRequest( 'POST' , '/medias/folders' )->withAttribute( RequestAttribute::USER_ID , 'u42' ) ;

        if ( $body !== null )
        {
            $request = $request->withParsedBody( $body ) ;
        }

        $args     = $key === null ? [] : [ 'id' => $key ] ;
        $response = $this->controller( $granted , $m2m )->{ $method }( $request , new SlimResponse() , $args ) ;

        $this->assertInstanceOf( Response::class , $response ) ;

        return $response ;
    }

    /**
     * Builds the controller, granting the given capabilities on `/medias` to the user `u42`.
     *
     * @param list<string> $granted
     */
    private function controller( array $granted , bool $m2m = false ) :MediaFoldersController
    {
        $reflection = new ReflectionClass( MediaFoldersController::class ) ;
        $controller = $reflection->newInstanceWithoutConstructor() ;

        $enforcer = $this->createStub( CapabilityEnforcerInterface::class ) ;

        $enforcer->method( 'has' )->willReturnCallback
        (
            fn( string $userId , string $object , string $capability , string $prefix = CapabilityAction::PARAM ) :bool =>
                $userId === 'u42' && $object === '/medias' && $prefix === CapabilityAction::PARAM && in_array( $capability , $granted , true )
        ) ;

        $catalogues = new Catalogues
        ([
            new Catalogue( 'posters'  , 'Posters'  , [ 'image/*' ]         , 1048576 , maxPixels : 1000000 ) ,
            new Catalogue( 'invoices' , 'Invoices' , [ 'application/pdf' ] , 1048576 ) ,
        ]) ;

        $reflection->getProperty( 'baseUrl'            )->setValue( $controller , 'https://api.example.org' ) ;
        $reflection->getProperty( 'capabilityEnforcer' )->setValue( $controller , $enforcer ) ;
        $reflection->getProperty( 'capabilityObject'   )->setValue( $controller , '/medias' ) ;
        $reflection->getProperty( 'catalogues'         )->setValue( $controller , $catalogues ) ;
        $reflection->getProperty( 'folders'            )->setValue( $controller , new MediaFolders( $this->folders , $this->records ) ) ;
        $reflection->getProperty( 'model'              )->setValue( $controller , $this->model() ) ;

        return $this->withAccounts( $controller , $m2m ) ;
    }

    /**
     * Returns the folder of a key.
     *
     * @return array<string, mixed>|null
     */
    private function folder( string $key ) :?array
    {
        return array_find( $this->folders->folders , fn( array $folder ) :bool => $folder[ Schema::_KEY ] === $key ) ;
    }

    /**
     * The model of the controller, over the folders in memory.
     */
    private function model() :DocumentsModel
    {
        $model = $this->createStub( DocumentsModel::class ) ;

        $model->method( 'delete' )->willReturnCallback( fn( array $init = [] ) :mixed => $this->folders->delete( $init ) ) ;
        $model->method( 'get'    )->willReturnCallback( fn( array $init = [] ) :mixed => $this->folders->get( $init ) ) ;
        $model->method( 'insert' )->willReturnCallback( fn( array $init = [] ) :mixed => $this->folders->insert( $init ) ) ;
        $model->method( 'update' )->willReturnCallback( fn( array $init = [] ) :mixed => $this->folders->update( $init ) ) ;

        return $model ;
    }

    public function testAManagerMakesAFolder() :void
    {
        $response = $this->ask( 'post' , self::MANAGER , [ 'name' => ' Larch ' , 'catalogue' => 'posters' , 'isPartOf' => '100' , 'description' => '' ] ) ;
        $folder   = $this->folder( '105' ) ;

        $this->assertSame( 201 , $response->getStatusCode() ) ;
        $this->assertIsArray( $folder ) ;
        $this->assertSame( 'Larch'   , $folder[ Schema::NAME       ] ) ;
        $this->assertSame( '100'     , $folder[ Schema::IS_PART_OF ] ) ;
        $this->assertSame( [ '100' ] , $folder[ MediaProp::ANCESTORS ] , 'its path' ) ;
        $this->assertSame( self::USER , $folder[ Schema::AUTHOR     ] , 'the user, by its key' ) ;
        $this->assertNull( $folder[ MediaProp::SERVICE ] , 'a person made it' ) ;
        $this->assertNull( $folder[ Schema::DESCRIPTION ] ) ;
    }

    public function testAFolderMadeByAServiceHasNoAuthor() :void
    {
        $response = $this->ask( 'post' , self::MANAGER , [ 'name' => 'Larch' , 'catalogue' => 'posters' ] , m2m : true ) ;
        $folder   = $this->folder( '105' ) ;

        $this->assertSame( 201 , $response->getStatusCode() ) ;
        $this->assertIsArray( $folder ) ;
        $this->assertNull( $folder[ Schema::AUTHOR ] , 'a service is not a person' ) ;
        $this->assertSame( self::SERVICE , $folder[ MediaProp::SERVICE ] ) ;
    }

    public function testAFolderMadeWithoutAParentLiesAtTheRoot() :void
    {
        $this->assertSame( 201 , $this->ask( 'post' , self::MANAGER , [ 'name' => 'Larch' , 'catalogue' => 'posters' ] )->getStatusCode() ) ;
        $this->assertNull( $this->folder( '105' )[ Schema::IS_PART_OF ] ?? null ) ;
        $this->assertSame( [] , $this->folder( '105' )[ MediaProp::ANCESTORS ] ?? null , 'the root' ) ;
    }

    public function testAFolderMadeDeepKeepsItsWholePath() :void
    {
        $this->assertSame( 201 , $this->ask( 'post' , self::MANAGER , [ 'name' => 'Larch' , 'catalogue' => 'posters' , 'isPartOf' => '102' ] )->getStatusCode() ) ;
        $this->assertSame( [ '100' , '101' , '102' ] , $this->folder( '105' )[ MediaProp::ANCESTORS ] ?? null ) ;
    }

    public function testMakingAFolderAsksToManageItsCatalogue() :void
    {
        $this->assertRefused( 403 , 'place' , $this->ask( 'post' , [ 'catalogue.posters' ] , [ 'name' => 'Larch' , 'catalogue' => 'posters'  ] ) ) ;
        $this->assertRefused( 403 , 'place' , $this->ask( 'post' , self::MANAGER          , [ 'name' => 'Larch' , 'catalogue' => 'invoices' ] ) ) ;
        $this->assertRefused( 403 , 'place' , $this->ask( 'post' , [ 'manage.unknown' ]   , [ 'name' => 'Larch' , 'catalogue' => 'unknown'  ] ) ) ;
    }

    public function testABodyThatCannotBeReadIsRefused() :void
    {
        $this->assertSame( 422 , $this->ask( 'post' , self::MANAGER , [ 'catalogue' => 'posters' ] )->getStatusCode() , 'no name' ) ;
        $this->assertSame( 422 , $this->ask( 'post' , self::MANAGER , [ 'name' => '  ' , 'catalogue' => 'posters' ] )->getStatusCode() , 'an empty name' ) ;
        $this->assertSame( 422 , $this->ask( 'post' , self::MANAGER , [ 'name' => 'Larch' ] )->getStatusCode() , 'no catalogue' ) ;
        $this->assertSame( 422 , $this->ask( 'post' , self::MANAGER , [ 'name' => 'Larch' , 'catalogue' => 'posters' , 'author' => 'u7' ] )->getStatusCode() , 'a property it does not take' ) ;
        $this->assertSame( 422 , $this->ask( 'post' , self::MANAGER , [ 'name' => [ 'Larch' ] , 'catalogue' => 'posters' ] )->getStatusCode() , 'not a text' ) ;
        $this->assertSame( 422 , $this->ask( 'post' , self::MANAGER , [] )->getStatusCode() , 'nothing' ) ;
    }

    public function testTheParentIsAFolderOfTheSameCatalogue() :void
    {
        $this->assertRefused( 422 , 'foreignFolder' , $this->ask( 'post' , self::MANAGER , [ 'name' => 'Larch' , 'catalogue' => 'posters' , 'isPartOf' => '104' ] ) ) ;
        $this->assertRefused( 422 , 'foreignFolder' , $this->ask( 'post' , self::MANAGER , [ 'name' => 'Larch' , 'catalogue' => 'posters' , 'isPartOf' => '999' ] ) ) ;
    }

    public function testTwoBrothersNeverShareAName() :void
    {
        $this->assertRefused( 409 , 'nameTaken' , $this->ask( 'post' , self::MANAGER , [ 'name' => ' PINE' , 'catalogue' => 'posters' , 'isPartOf' => '100' ] ) ) ;
        $this->assertSame( 201 , $this->ask( 'post' , self::MANAGER , [ 'name' => 'Pine'  , 'catalogue' => 'posters' ] )->getStatusCode() , 'at the root, the name is free' ) ;
    }

    public function testAManagerRenamesAFolder() :void
    {
        $this->assertSame( 200 , $this->ask( 'patch' , self::MANAGER , [ 'name' => 'Pine wood' , 'description' => 'Boards' ] , '101' )->getStatusCode() ) ;
        $this->assertSame( 'Pine wood' , $this->folder( '101' )[ Schema::NAME        ] ?? null ) ;
        $this->assertSame( 'Boards'    , $this->folder( '101' )[ Schema::DESCRIPTION ] ?? null ) ;
        $this->assertSame( 200 , $this->ask( 'patch' , self::MANAGER , [ 'name' => 'PINE WOOD' ] , '101' )->getStatusCode() , 'its own name is not a brother' ) ;
    }

    public function testAFolderHasAColor() :void
    {
        $color = fn( string $key ) :mixed => $this->folder( $key )[ MediaProp::COLOR ] ?? null ;

        $made = $this->ask( 'post' , self::MANAGER , [ 'name' => 'Larch' , 'catalogue' => 'posters' , 'color' => ' #1565C0 ' ] ) ;

        $this->assertSame( 201 , $made->getStatusCode() ) ;
        $this->assertSame( '#1565C0' , $color( '105' ) ) ;

        $this->assertSame( 200 , $this->ask( 'patch' , self::MANAGER , [ 'color' => '#9e9e9e' ] , '101' )->getStatusCode() , 'the color alone' ) ;
        $this->assertSame( '#9e9e9e' , $color( '101' ) ) ;
        $this->assertSame( 'Pine' , $this->folder( '101' )[ Schema::NAME ] ?? null ) ;

        $this->assertSame( 200 , $this->ask( 'patch' , self::MANAGER , [ 'name' => 'Pine wood' ] , '101' )->getStatusCode() ) ;
        $this->assertSame( '#9e9e9e' , $color( '101' ) , 'a color not named stays' ) ;

        $this->assertSame( 200 , $this->ask( 'patch' , self::MANAGER , [ 'color' => null ] , '101' )->getStatusCode() ) ;
        $this->assertArrayHasKey( MediaProp::COLOR , (array) $this->folder( '101' ) , 'null is written' ) ;
        $this->assertNull( $color( '101' ) ) ;
    }

    public function testAColorIsWrittenInHexadecimal() :void
    {
        foreach ( [ 'blue' , '1565C0' , '#FFF' , '#1565C0FF' , '#1565CG' , 42 , true , [ '#1565C0' ] ] as $color )
        {
            $label = json_encode( $color , JSON_THROW_ON_ERROR ) ;

            $this->assertSame( 422 , $this->ask( 'patch' , self::MANAGER , [ 'name' => 'Larch' , 'color' => $color ] , '101' )->getStatusCode() , $label ) ;
            $this->assertSame( 422 , $this->ask( 'post' , self::MANAGER , [ 'name' => 'Larch' , 'catalogue' => 'posters' , 'color' => $color ] )->getStatusCode() , $label ) ;
        }

        $this->assertSame( 'Pine' , $this->folder( '101' )[ Schema::NAME ] ?? null , 'nothing is written' ) ;
        $this->assertNull( $this->folder( '105' ) ) ;
    }

    public function testTheColorAsksForTheRightToChangeTheFolder() :void
    {
        $this->assertSame( 403 , $this->ask( 'patch' , [ 'catalogue.posters' ] , [ 'color' => '#1565C0' ] , '103' )->getStatusCode() ) ;

        $this->assertSame( 403 , $this->shared( [ 'role' => 'contribute' ] , 'patch' , '102' , [ 'color' => '#1565C0' ] )->getStatusCode() , 'a folder of another' ) ;
        $this->assertSame( 200 , $this->shared( [ 'role' => 'manage'     ] , 'patch' , '101' , [ 'color' => '#1565C0' ] )->getStatusCode() , 'the folder shared itself' ) ;
    }

    public function testARenamingNeverTakesTheNameOfABrother() :void
    {
        $this->assertRefused( 409 , 'nameTaken' , $this->ask( 'patch' , self::MANAGER , [ 'name' => 'decks' ] , '103' ) ) ;
        $this->assertSame( 'Fences' , $this->folder( '103' )[ Schema::NAME ] ?? null ) ;
    }

    public function testAMoveNeverBringsAFolderBesideABrotherOfTheSameName() :void
    {
        $this->folders->add( 'Old' , 'posters' ) ;

        $this->assertSame( 409 , $this->ask( 'patch' , self::MANAGER , [ 'isPartOf' => null ] , '102' )->getStatusCode() ) ;
        $this->assertSame( '101' , $this->folder( '102' )[ Schema::IS_PART_OF ] ?? null ) ;
    }

    public function testAFolderMovesUnderAnotherOfItsCatalogue() :void
    {
        $this->assertSame( 200 , $this->ask( 'patch' , self::MANAGER , [ 'isPartOf' => '103' ] , '102' )->getStatusCode() ) ;
        $this->assertSame( '103' , $this->folder( '102' )[ Schema::IS_PART_OF ] ?? null ) ;

        $this->assertSame( 200 , $this->ask( 'patch' , self::MANAGER , [ 'isPartOf' => null ] , '102' )->getStatusCode() ) ;
        $this->assertNull( $this->folder( '102' )[ Schema::IS_PART_OF ] ?? null ) ;
    }

    public function testAFolderMovedCarriesThePathOfWhatItHolds() :void
    {
        $this->records->records[] = [ Schema::_KEY => '1' , Schema::IS_PART_OF => '102' , MediaProp::ANCESTORS => [ '100' , '101' , '102' ] ] ;

        $this->assertSame( 200 , $this->ask( 'patch' , self::MANAGER , [ 'isPartOf' => '103' ] , '101' )->getStatusCode() ) ;

        $this->assertSame( [ '103' ]               , $this->folder( '101' )[ MediaProp::ANCESTORS ] ?? null , 'the folder' ) ;
        $this->assertSame( [ '103' , '101' ]       , $this->folder( '102' )[ MediaProp::ANCESTORS ] ?? null , 'its folder' ) ;
        $this->assertSame( [ '103' , '101' , '102' ] , $this->records->records[ 0 ][ MediaProp::ANCESTORS ] , 'its media, at any depth' ) ;
    }

    public function testARenamingTouchesNoPath() :void
    {
        $this->records->records[] = [ Schema::_KEY => '1' , Schema::IS_PART_OF => '102' , MediaProp::ANCESTORS => [ '100' , '101' , '102' ] ] ;

        $this->assertSame( 200 , $this->ask( 'patch' , self::MANAGER , [ 'name' => 'Pine wood' ] , '101' )->getStatusCode() ) ;
        $this->assertSame( 200 , $this->ask( 'patch' , self::MANAGER , [ 'isPartOf' => '100' ] , '101' )->getStatusCode() , 'the same parent' ) ;

        $this->assertSame( [] , $this->records->manies , 'nothing carried' ) ;
        $this->assertSame( [ '100' ] , $this->folder( '101' )[ MediaProp::ANCESTORS ] ?? null ) ;
    }

    public function testAFolderNeverGoesUnderItselfOrOneOfItsDescendants() :void
    {
        $this->assertSame( 422 , $this->ask( 'patch' , self::MANAGER , [ 'isPartOf' => '100' ] , '100' )->getStatusCode() ) ;
        $this->assertSame( 422 , $this->ask( 'patch' , self::MANAGER , [ 'isPartOf' => '102' ] , '100' )->getStatusCode() ) ;
        $this->assertNull( $this->folder( '100' )[ Schema::IS_PART_OF ] ?? null ) ;
    }

    public function testAFolderNeverChangesItsCatalogue() :void
    {
        $this->assertSame( 422 , $this->ask( 'patch' , self::MANAGER , [ 'catalogue' => 'invoices' ] , '103' )->getStatusCode() ) ;
        $this->assertRefused( 422 , 'foreignFolder' , $this->ask( 'patch' , self::MANAGER , [ 'isPartOf'  => '104'      ] , '103' ) , 'a parent of another catalogue' ) ;
    }

    public function testChangingAFolderAsksToManageItsCatalogue() :void
    {
        $this->assertSame( 403 , $this->ask( 'patch'  , [ 'catalogue.posters' ] , [ 'name' => 'Larch' ] , '103' )->getStatusCode() ) ;
        $this->assertSame( 404 , $this->ask( 'patch'  , self::MANAGER          , [ 'name' => 'Larch' ] , '104' )->getStatusCode() , 'a catalogue not read' ) ;
        $this->assertSame( 404 , $this->ask( 'patch'  , self::MANAGER          , [ 'name' => 'Larch' ] , '999' )->getStatusCode() ) ;
        $this->assertSame( 403 , $this->ask( 'delete' , [ 'catalogue.posters' ] , null                , '103' )->getStatusCode() ) ;
    }

    public function testAnEmptyFolderIsRemoved() :void
    {
        $this->assertSame( 204 , $this->ask( 'delete' , self::MANAGER , null , '102' )->getStatusCode() ) ;
        $this->assertNull( $this->folder( '102' ) ) ;
    }

    public function testAFolderThatHoldsAFolderStays() :void
    {
        $this->assertRefused( 409 , 'notEmpty' , $this->ask( 'delete' , self::MANAGER , null , '101' ) ) ;
        $this->assertIsArray( $this->folder( '101' ) ) ;
    }

    public function testAFolderThatHoldsAMediaStaysButAMediaOfTheTrashDoesNotHoldIt() :void
    {
        $this->records->records[] = [ Schema::_KEY => '1' , Schema::IS_PART_OF => '103' ] ;

        $this->assertSame( 409 , $this->ask( 'delete' , self::MANAGER , null , '103' )->getStatusCode() ) ;

        $this->records->records[ 0 ][ 'trashed' ] = '2027-01-12T09:30:00.000Z' ;

        $this->assertSame( 204 , $this->ask( 'delete' , self::MANAGER , null , '103' )->getStatusCode() ) ;
    }

    // ------------------------------------------------------------------ the shares

    /**
     * The controller of a caller who reads `invoices` only, and receives the folder 20 of `posters`.
     */
    private function sharing() :MediaFoldersController
    {
        $edges = new MediaSharesModel() ;

        $edges->edges[ '9001' ] = [ Schema::_KEY => '9001' , Schema::_FROM => 'medias_folders/20' , Schema::_TO => 'users/' . self::USER , 'role' => 'view' , 'catalogue' => 'posters' ] ;

        $shares = new MediaShares
        (
            $edges ,
            [
                'folder' => new MediaShareEndsModel( [ '20' => [ 'name' => 'Dupont' , 'catalogue' => 'posters' ] ] ) ,
                'media'  => new MediaShareEndsModel() ,
                'user'   => new MediaShareEndsModel( [ self::USER => [ 'givenName' => 'Lea' , 'familyName' => 'Dubois' , 'status' => 'active' ] ] ) ,
                'role'   => new MediaShareEndsModel() ,
            ] ,
            [ 'folder' => 'medias_folders' , 'media' => 'medias' , 'user' => 'users' , 'role' => 'roles' ] ,
            new MediaShareEndsModel() ,
            static fn() :string => gmdate( 'Y-m-d\TH:i:s.000\Z' )
        ) ;

        $controller = $this->controller( [ 'catalogue.invoices' , 'upload.invoices' ] ) ;

        new ReflectionClass( MediaFoldersController::class )->getProperty( 'readShares' )->setValue( $controller , $shares ) ;

        return $controller ;
    }

    public function testAFolderSharedIsReadWithAllItHolds() :void
    {
        $init    = [] ;
        $request = new ServerRequestFactory()->createServerRequest( 'GET' , '/medias/folders' )->withAttribute( RequestAttribute::USER_ID , 'u42' ) ;

        new ReflectionClass( MediaFoldersController::class )->getMethod( 'beforeModelCall' )->invokeArgs( $this->sharing() , [ $request , &$init ] ) ;

        $this->assertSame
        (
            '((doc.closedIn == null && (doc.catalogue IN @mediaFoldersCatalogues || doc._key IN @mediaFoldersCataloguesFolders || @mediaFoldersCataloguesFolder0 IN doc.ancestors[*])) || doc.closedIn IN @mediaFoldersCataloguesClosed)' ,
            $init[ Arango::CONDITIONS ][ 0 ] ,
            'no branch of the accounts : a folder has no owner'
        ) ;

        $this->assertSame( [ 'mediaFoldersCatalogues' => [ 'invoices' ] , 'mediaFoldersCataloguesFolders' => [ '20' ] , 'mediaFoldersCataloguesFolder0' => '20' , 'mediaFoldersCataloguesClosed' => [ '20' ] ] , $init[ Arango::BINDS ] ) ;
    }

    public function testAFolderReadThroughAShareHasItsPathCutAndSaysWhatTheCallerMayDo() :void
    {
        $init    = [] ;
        $request = new ServerRequestFactory()->createServerRequest( 'GET' , '/medias/folders' )->withAttribute( RequestAttribute::USER_ID , 'u42' ) ;
        $shared  = (object) [ Schema::_KEY => '20' , MediaProp::CATALOGUE => 'posters'  , MediaProp::ANCESTORS => [ '10' ] ] ;
        $below   = (object) [ Schema::_KEY => '30' , MediaProp::CATALOGUE => 'posters'  , MediaProp::ANCESTORS => [ '10' , '20' ] ] ;
        $own     = (object) [ Schema::_KEY => '40' , MediaProp::CATALOGUE => 'invoices' , MediaProp::ANCESTORS => [] ] ;
        $result  = [ $shared , $below , $own ] ;

        new ReflectionClass( MediaFoldersController::class )->getMethod( 'afterModelCall' )->invokeArgs( $this->sharing() , [ $request , &$init , &$result ] ) ;

        $this->assertSame( [] , $shared->ancestors , 'the folder shared starts the path' ) ;
        $this->assertTrue( $shared->ancestorsTruncated ) ;
        $this->assertSame( [ '20' ] , $below->ancestors ) ;
        $this->assertObjectNotHasProperty( 'ancestorsTruncated' , $own ) ;

        $this->assertSame( [ 'upload' => false , 'create' => false , 'createClosed' => false , 'update' => false , 'delete' => false , 'deposits' => false , 'events' => false , 'share' => false , 'shareCode' => false , 'shareDeposit' => false , 'shareLink' => false , 'close' => false ] , $shared->can ) ;
        $this->assertSame( [ 'upload' => true  , 'create' => false , 'createClosed' => false , 'update' => false , 'delete' => false , 'deposits' => false , 'events' => false , 'share' => false , 'shareCode' => false , 'shareDeposit' => false , 'shareLink' => false , 'close' => false ] , $own->can ) ;
    }

    // ------------------------------------------------------------------ the writing through a share

    /**
     * Asks a method of the controller for a caller without any capability, who receives the folder « Pine » (101), and
     * returns its response. « Old » (102), which it holds, has no author.
     *
     * @param array<string, mixed>      $share The rights of the share.
     * @param array<string, mixed>|null $body
     */
    private function shared( array $share , string $method , ?string $key = null , ?array $body = null ) :Response
    {
        $edges = new MediaSharesModel() ;

        $edges->edges[ '9001' ] = [ Schema::_KEY => '9001' , Schema::_FROM => 'medias_folders/101' , Schema::_TO => 'users/' . self::USER , 'catalogue' => 'posters' , ...$share ] ;

        $shares = new MediaShares
        (
            $edges ,
            [ 'folder' => new MediaShareEndsModel() , 'media' => new MediaShareEndsModel() , 'user' => new MediaShareEndsModel( [ self::USER => [ 'status' => 'active' ] ] ) , 'role' => new MediaShareEndsModel() ] ,
            [ 'folder' => 'medias_folders' , 'media' => 'medias' , 'user' => 'users' , 'role' => 'roles' ] ,
            new MediaShareEndsModel()
        ) ;

        $controller = $this->controller( [] ) ;

        new ReflectionClass( MediaFoldersController::class )->getProperty( 'readShares' )->setValue( $controller , $shares ) ;

        $request  = new ServerRequestFactory()->createServerRequest( 'POST' , '/medias/folders' )->withAttribute( RequestAttribute::USER_ID , 'u42' )->withParsedBody( $body ) ;
        $response = $controller->{ $method }( $request , new SlimResponse() , $key === null ? [] : [ 'id' => $key ] ) ;

        $this->assertInstanceOf( Response::class , $response ) ;

        return $response ;
    }

    public function testAFolderIsMadeInAFolderSharedToContribute() :void
    {
        $make = fn( string $role , ?string $parent , string $catalogue = 'posters' ) :Response => $this->shared( [ 'role' => $role ] , 'post' , null , [ 'name' => 'New' , 'catalogue' => $catalogue , 'isPartOf' => $parent ] ) ;

        $this->assertSame( 403 , $make( 'view'       , '101' )->getStatusCode() ) ;
        $this->assertSame( 403 , $make( 'manage'     , null  )->getStatusCode() , 'the root' ) ;
        $this->assertSame( 404 , $make( 'manage'     , '100' )->getStatusCode() , 'above the share' ) ;
        $this->assertSame( 404 , $make( 'manage'     , '999' )->getStatusCode() , 'no such folder' ) ;
        $this->assertSame( 422 , $make( 'manage'     , '101' , 'invoices' )->getStatusCode() , 'another catalogue' ) ;
        $this->assertSame( 403 , $make( 'manage'     , '101' , 'unknown'  )->getStatusCode() ) ;

        $response = $make( 'contribute' , '101' ) ;
        $folder   = json_decode( (string) $response->getBody() , true )[ 'result' ] ?? null ;

        $this->assertSame( 201 , $response->getStatusCode() ) ;
        $this->assertIsArray( $folder ) ;
        $this->assertSame( self::USER , $folder[ 'author' ] ?? null ) ;
        $this->assertSame( [ '101' ]  , $folder[ 'ancestors' ] ?? null , 'the folder above the share is not told' ) ;
        $this->assertSame( [ 'upload' => true , 'create' => true , 'createClosed' => false , 'update' => true , 'delete' => true , 'deposits' => false , 'events' => false , 'share' => false , 'shareCode' => false , 'shareDeposit' => false , 'shareLink' => false , 'close' => false ] , $folder[ 'can' ] ?? null ) ;
    }

    public function testTheFolderSharedItselfIsRenamedNeverMovedNorRemoved() :void
    {
        $manage = [ 'role' => 'manage' ] ;

        $this->assertSame( 200 , $this->shared( $manage , 'patch'  , '101' , [ 'name' => 'Pines' , 'isPartOf' => '100' ] )->getStatusCode() , 'the parent it already has' ) ;
        $this->assertSame( 403 , $this->shared( $manage , 'patch'  , '101' , [ 'isPartOf' => null ] )->getStatusCode() ) ;

        $this->assertSame( 204 , $this->shared( $manage , 'delete' , '102' )->getStatusCode() , 'what it holds, yes' ) ;
        $this->assertSame( 403 , $this->shared( $manage , 'delete' , '101' )->getStatusCode() , 'empty, yet shared' ) ;
    }

    public function testAContributorChangesTheFoldersHeMadeOnly() :void
    {
        $contribute = [ 'role' => 'contribute' ] ;

        $this->assertSame( 403 , $this->shared( $contribute , 'patch'  , '102' , [ 'name' => 'Older' ] )->getStatusCode() ) ;
        $this->assertSame( 403 , $this->shared( $contribute , 'delete' , '102' )->getStatusCode() ) ;
        $this->assertSame( 200 , $this->shared( [ ...$contribute , 'allFiles' => true ] , 'patch' , '102' , [ 'name' => 'Older' ] )->getStatusCode() ) ;

        $this->folders->update( [ Arango::VALUE => '102' , Arango::DOC => [ Schema::AUTHOR => self::USER ] ] ) ;

        $this->assertSame( 200 , $this->shared( $contribute , 'patch'  , '102' , [ 'name' => 'Oldest' ] )->getStatusCode() ) ;
        $this->assertSame( 204 , $this->shared( $contribute , 'delete' , '102' )->getStatusCode() ) ;
    }

    public function testAFolderMovesInsideTheShareOnly() :void
    {
        $manage = [ 'role' => 'manage' ] ;
        $new    = $this->folders->add( 'New' , 'posters' , '101' ) ;

        $this->assertSame( 200 , $this->shared( $manage , 'patch' , '102' , [ 'isPartOf' => $new ] )->getStatusCode() ) ;
        $this->assertSame( [ '100' , '101' , $new ] , $this->folder( '102' )[ MediaProp::ANCESTORS ] ?? null ) ;
        $this->assertRefused( 403 , 'place' , $this->shared( $manage , 'patch' , '102' , [ 'isPartOf' => null  ] ) , 'the root' ) ;
        $this->assertSame( 404 , $this->shared( $manage , 'patch' , '102' , [ 'isPartOf' => '103' ] )->getStatusCode() , 'a folder he does not read' ) ;
        $this->assertRefused( 422 , 'foreignFolder' , $this->shared( $manage , 'patch' , $new  , [ 'isPartOf' => '102' ] ) , 'never under what it holds' ) ;
    }

    public function testAFolderIsSharedByALinkByWhoSharesItWhenItsCatalogueLetsIt() :void
    {
        $catalogues = new Catalogues
        ([
            new Catalogue( 'posters'  , 'Posters'  , [ 'image/*' ]         , 1048576 , maxPixels : 1000000 , security : new MediaSecurity( [ 'link' ] ) ) ,
            new Catalogue( 'flyers'   , 'Flyers'   , [ 'image/*' ]         , 1048576 , maxPixels : 1000000 , security : new MediaSecurity( [ 'code' ] ) ) ,
            new Catalogue( 'invoices' , 'Invoices' , [ 'application/pdf' ] , 1048576 ) ,
        ]) ;

        $can = function( array $folder , array $granted , bool $m2m = false , string $right = 'shareLink' ) use ( $catalogues ) :bool
        {
            $reflection = new ReflectionClass( MediaFoldersController::class ) ;
            $controller = $this->controller( $granted , $m2m ) ;
            $request    = new ServerRequestFactory()->createServerRequest( 'GET' , '/medias/folders' )->withAttribute( RequestAttribute::USER_ID , 'u42' ) ;
            $init       = [] ;
            $result     = (object) $folder ;

            $reflection->getProperty( 'catalogues' )->setValue( $controller , $catalogues ) ;
            $reflection->getMethod( 'afterModelCall' )->invokeArgs( $controller , [ $request , &$init , &$result ] ) ;

            return ( (array) ( $result->can ?? [] ) )[ $right ] ?? false ;
        } ;

        $poster  = [ '_key' => '100' , 'catalogue' => 'posters'  ] ;
        $invoice = [ '_key' => '101' , 'catalogue' => 'invoices' ] ;

        $flyers  = [ '_key' => '102' , 'catalogue' => 'flyers' ] ;
        $manager = [ 'catalogue.flyers' , 'manage.flyers' ] ;

        $this->assertTrue ( $can( $poster , self::MANAGER ) ) ;
        $this->assertFalse( $can( $poster , self::MANAGER , right : 'shareCode' ) , 'the catalogue lets no personal link' ) ;
        $this->assertTrue ( $can( $flyers , $manager , right : 'shareCode' ) ) ;
        $this->assertFalse( $can( $flyers , $manager ) , 'personal links only' ) ;
        $this->assertFalse( $can( $poster , [ 'catalogue.posters' ] ) , 'a reader' ) ;
        $this->assertFalse( $can( $poster , self::MANAGER , true ) , 'a service' ) ;
        $this->assertFalse( $can( [ ...$poster , 'closedIn' => '100' ] , self::MANAGER ) , 'a closed folder' ) ;
        $this->assertFalse( $can( [ ...$flyers , 'closedIn' => '102' ] , $manager , right : 'shareCode' ) , 'he does not manage the closed folder' ) ;
        $this->assertFalse( $can( $invoice , self::MANAGER ) , 'a catalogue that lets nothing out' ) ;
    }

    public function testAFolderTakesFilesByALinkFromWhoSharesItAndSendsIntoIt() :void
    {
        /** @param list<string> $granted */
        $can = function( array $granted , ?MediaDepositLimits $limits , bool $deposit = true , bool $active = true , bool $m2m = false , ?string $closedIn = null , string $right = 'shareDeposit' ) :bool
        {
            $catalogues = new Catalogues( [ new Catalogue( 'posters' , 'Posters' , [ 'image/*' ] , 1048576 , maxPixels : 1000000 , active : $active , security : new MediaSecurity( deposit : $deposit ) ) ] ) ;

            $reflection = new ReflectionClass( MediaFoldersController::class ) ;
            $controller = $this->controller( $granted , $m2m ) ;
            $request    = new ServerRequestFactory()->createServerRequest( 'GET' , '/medias/folders' )->withAttribute( RequestAttribute::USER_ID , 'u42' ) ;
            $init       = [] ;
            $result     = (object) [ '_key' => '100' , 'catalogue' => 'posters' , 'closedIn' => $closedIn ] ;
            $ends       = new MediaShareEndsModel() ;
            $shares     = new MediaShares( new MediaSharesModel() , [ 'folder' => $ends , 'media' => $ends , 'user' => $ends , 'role' => $ends ] , [ 'folder' => 'medias_folders' , 'media' => 'medias' , 'user' => 'users' , 'role' => 'roles' ] , $ends ) ;

            $reflection->getProperty( 'catalogues' )->setValue( $controller , $catalogues ) ;
            $reflection->getProperty( 'links'      )->setValue( $controller , new MediaShareLinks( new MediaShareLinksModel() , $shares , $catalogues , new MediaShareLinkSigner( 'a-secret-of-the-tests' , 'https://app.example.org/l/{token}' ) , deposits : $limits ) ) ;
            $reflection->getMethod( 'afterModelCall' )->invokeArgs( $controller , [ $request , &$init , &$result ] ) ;

            return ( ( (array) ( $result->can ?? [] ) )[ $right ] ?? null ) === true ;
        } ;

        $limits = new MediaDepositLimits() ;
        $sender = [ 'catalogue.posters' , 'manage.posters' , 'upload.posters' ] ;

        $this->assertTrue ( $can( $sender , $limits ) ) ;
        $this->assertFalse( $can( [ 'catalogue.posters' , 'manage.posters' ] , $limits ) , 'he shares it and sends nothing into it' ) ;
        $this->assertFalse( $can( [ 'catalogue.posters' , 'upload.posters' ] , $limits ) , 'he sends into it and does not share it' ) ;
        $this->assertFalse( $can( $sender , null ) , 'nothing examines the files' ) ;
        $this->assertFalse( $can( $sender , $limits , deposit : false ) , 'the catalogue takes no file by a link' ) ;
        $this->assertFalse( $can( $sender , $limits , active : false ) , 'an archived catalogue' ) ;
        $this->assertFalse( $can( $sender , $limits , m2m : true ) , 'a service' ) ;
        $this->assertFalse( $can( $sender , $limits , closedIn : '100' ) , 'a closed folder he does not manage' ) ;

        $this->assertTrue ( $can( [ 'catalogue.posters' , 'manage.posters' ] , $limits , deposit : false , right : 'deposits' ) , 'what came stays read by who manages the folder' ) ;
        $this->assertFalse( $can( [ 'catalogue.posters' , 'upload.posters' ] , $limits , right : 'deposits' ) , 'who sends into it does not read them' ) ;
        $this->assertFalse( $can( $sender , null , right : 'deposits' ) , 'the library takes no file by a link' ) ;
        $this->assertFalse( $can( $sender , $limits , closedIn : '100' , right : 'deposits' ) ) ;
    }

    /**
     * The controller of a library that takes files by share links, in `posters` : one waits and one is held for « Decks »
     * (100), beside one refused ; one waits for « Pine » (101), and one for « Paid » (104).
     *
     * @param list<string> $granted
     */
    private function receiving( array $granted , bool $room = true , ?MediaDepositLimits $limits = new MediaDepositLimits() ) :MediaFoldersController
    {
        $catalogues = new Catalogues
        ([
            new Catalogue( 'posters'  , 'Posters'  , [ 'image/*' ]         , 1048576 , maxPixels : 1000000 , security : new MediaSecurity( deposit : true ) ) ,
            new Catalogue( 'invoices' , 'Invoices' , [ 'application/pdf' ] , 1048576 ) ,
        ]) ;

        $controller = $this->controller( $granted ) ;
        $reflection = new ReflectionClass( MediaFoldersController::class ) ;
        $ends       = new MediaShareEndsModel() ;
        $shares     = new MediaShares( new MediaSharesModel() , [ 'folder' => $ends , 'media' => $ends , 'user' => $ends , 'role' => $ends ] , [ 'folder' => 'medias_folders' , 'media' => 'medias' , 'user' => 'users' , 'role' => 'roles' ] , $ends ) ;
        $links      = new MediaShareLinks( new MediaShareLinksModel() , $shares , $catalogues , new MediaShareLinkSigner( 'a-secret-of-the-tests' , 'https://app.example.org/l/{token}' ) , deposits : $limits ) ;

        $this->waiting = new MediaDepositsModel() ;

        foreach ( [ [ '100' , 'pending' ] , [ '100' , 'held' ] , [ '100' , 'refused' ] , [ '101' , 'pending' ] , [ '104' , 'held' ] ] as $i => [ $folder , $status ] )
        {
            $this->waiting->deposits[ 'd' . $i ] = [ '_key' => 'd' . $i , 'isPartOf' => $folder , 'status' => $status ] ;
        }

        $reflection->getProperty( 'catalogues' )->setValue( $controller , $catalogues ) ;
        $reflection->getProperty( 'links'      )->setValue( $controller , $links ) ;
        $reflection->getProperty( 'deposits'   )->setValue( $controller , $room ? new MediaDeposits( $this->waiting , new RoomStorage( new DiskStorage( sys_get_temp_dir() ) , 1 ) , $links , $catalogues ) : null ) ;

        return $controller ;
    }

    /**
     * What a reading tells of the files that wait for each folder, by key ; `none` when it tells nothing.
     *
     * @return array<array-key, mixed>
     */
    private function pending( MediaFoldersController $controller , mixed $result ) :array
    {
        $request = new ServerRequestFactory()->createServerRequest( 'GET' , '/medias/folders' )->withAttribute( RequestAttribute::USER_ID , 'u42' ) ;
        $init    = [] ;

        new ReflectionMethod( MediaFoldersController::class , 'afterModelCall' )->invokeArgs( $controller , [ $request , &$init , &$result ] ) ;

        $told = [] ;

        foreach ( is_array( $result ) ? $result : [ $result ] as $folder )
        {
            $folder = (array) $folder ;

            $told[ is_string( $folder[ '_key' ] ?? null ) ? $folder[ '_key' ] : '' ] = array_key_exists( 'pendingDeposits' , $folder ) ? $folder[ 'pendingDeposits' ] : 'none' ;
        }

        return $told ;
    }

    public function testWhoManagesAFolderIsToldHowManyFilesWaitForIt() :void
    {
        $folder = static fn( string $key , string $catalogue = 'posters' , ?string $closedIn = null ) :MediaFolder => new MediaFolder( [ '_key' => $key , 'catalogue' => $catalogue , 'closedIn' => $closedIn ] ) ;

        $controller = $this->receiving( self::MANAGER ) ;

        $this->assertSame( [ 100 => 2 ] , $this->pending( $controller , $folder( '100' ) ) , 'the one refused, and what waits for the folder it holds, are not counted' ) ;

        $this->waiting->lists = [] ;

        $page = [ $folder( '100' ) , $folder( '101' ) , $folder( '103' ) , $folder( '104' , 'invoices' ) , $folder( '105' , closedIn : '105' ) ] ;

        $this->assertSame( [ 100 => 2 , 101 => 1 , 103 => 0 , 104 => 'none' , 105 => 'none' ] , $this->pending( $controller , $page ) , 'neither the catalogue nor the closed folder he does not manage' ) ;
        $this->assertCount( 1 , $this->waiting->lists , 'one reading for the page' ) ;
        $this->assertSame( [ [ '100' , '101' , '103' ] ] , array_column( array_column( $this->waiting->lists , Arango::BINDS ) , MediaDeposits::BIND_FOLDERS ) , 'and for his folders only' ) ;
    }

    public function testNobodyElseIsToldWhatWaits() :void
    {
        $folder = static fn() :MediaFolder => new MediaFolder( [ '_key' => '100' , 'catalogue' => 'posters' ] ) ;

        $this->assertSame( [ 100 => 'none' ] , $this->pending( $this->receiving( [ 'catalogue.posters' , 'upload.posters' ] ) , $folder() ) , 'who sends into it does not read them' ) ;
        $this->assertSame( [] , $this->waiting->lists , 'the base is not asked' ) ;
        $this->assertSame( [ 100 => 'none' ] , $this->pending( $this->receiving( self::MANAGER , limits : null ) , $folder() ) , 'the library takes no file by a link' ) ;
        $this->assertSame( [ 100 => 'none' ] , $this->pending( $this->receiving( self::MANAGER , room : false ) , $folder() ) , 'no waiting room is given' ) ;
        $this->assertSame( [] , $this->pending( $this->receiving( self::MANAGER ) , [] ) , 'an empty page' ) ;
    }

    public function testAFolderMadeOrChangedTellsWhatWaitsForIt() :void
    {
        $request = new ServerRequestFactory()->createServerRequest( 'POST' , '/medias/folders' )->withAttribute( RequestAttribute::USER_ID , 'u42' ) ;
        $told    = function( mixed $response , int $status ) :mixed
        {
            $this->assertInstanceOf( Response::class , $response ) ;
            $this->assertSame( $status , $response->getStatusCode() ) ;

            $body = json_decode( (string) $response->getBody() , true ) ;

            return is_array( $body ) && is_array( $body[ 'result' ] ?? null ) ? ( $body[ 'result' ][ 'pendingDeposits' ] ?? null ) : null ;
        } ;

        $this->assertSame( 0 , $told( $this->receiving( self::MANAGER )->post( $request->withParsedBody( [ 'name' => 'Cedar' , 'catalogue' => 'posters' ] ) , new SlimResponse() ) , 201 ) ) ;
        $this->assertSame( 2 , $told( $this->receiving( self::MANAGER )->patch( $request->withParsedBody( [ 'name' => 'Terraces' ] ) , new SlimResponse() , [ 'id' => '100' ] ) , 200 ) ) ;
    }

    /**
     * In a closed folder nothing is published : a share is enough there.
     */
    public function testAFolderWhoseFilesArePublishedAtOnceAsksForTheRightToPublishToo() :void
    {
        $catalogues = new Catalogues( [ new Catalogue( 'posters' , 'Posters' , [ 'image/*' ] , 1048576 , public : true , maxPixels : 1000000 , autoPublish : true ) ] ) ;

        $upload = function( array $granted ) use ( $catalogues ) :mixed
        {
            $controller = $this->controller( $granted ) ;
            $reflection = new ReflectionClass( MediaFoldersController::class ) ;

            $reflection->getProperty( 'catalogues' )->setValue( $controller , $catalogues ) ;

            $init    = [] ;
            $request = new ServerRequestFactory()->createServerRequest( 'GET' , '/medias/folders' )->withAttribute( RequestAttribute::USER_ID , 'u42' ) ;
            $result  = [ (object) [ Schema::_KEY => '20' , MediaProp::CATALOGUE => 'posters' , MediaProp::ANCESTORS => [] ] ] ;

            $reflection->getMethod( 'afterModelCall' )->invokeArgs( $controller , [ $request , &$init , &$result ] ) ;

            return $result[ 0 ]->can[ 'upload' ] ?? null ;
        } ;

        $this->assertFalse( $upload( [ 'catalogue.posters' , 'upload.posters' ] ) ) ;
        $this->assertTrue ( $upload( [ 'catalogue.posters' , 'upload.posters' , 'publish.posters' ] ) ) ;
        $this->assertFalse( $upload( [ 'catalogue.posters' , 'publish.posters' ] ) , 'publishing is not sending' ) ;
    }
}
