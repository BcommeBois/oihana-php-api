<?php

namespace tests\oihana\api\medias\controllers ;

use InvalidArgumentException ;
use ReflectionClass ;

use oihana\api\medias\controllers\MediaDepositsController ;
use oihana\api\medias\enums\MediaDepositCan ;
use oihana\api\medias\MediaScan ;
use oihana\auth\CapabilityEnforcerInterface ;
use oihana\auth\enums\CapabilityAction ;
use oihana\enums\http\RequestAttribute ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Psr\Http\Message\ResponseInterface as Response ;

use Slim\Psr7\Factory\ServerRequestFactory ;
use Slim\Psr7\Response as SlimResponse ;

use tests\oihana\api\controllers\ControllerContainer ;
use tests\oihana\api\medias\controllers\traits\MediaAccountsStubTrait ;
use tests\oihana\api\medias\MediaDepositsFixtureTrait ;

use function oihana\files\deleteDirectory ;

/**
 * The files sent for a folder by the share links, read and decided by who manages it.
 *
 * The caller is Lea ({@see self::USER}), who made the link `9001` to « Decks » (200) ; « Prices » (220) is a closed folder.
 *
 * @package tests\oihana\api\medias\controllers
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaDepositsController::class )]
#[CoversClass( MediaDepositCan::class )]
final class MediaDepositsControllerTest extends TestCase
{
    use MediaAccountsStubTrait ,
        MediaDepositsFixtureTrait ;

    /**
     * The capabilities of a manager of the posters.
     */
    private const array MANAGER = [ 'catalogue.posters' , 'manage.posters' ] ;

    /**
     * The capabilities of a reader of the posters.
     */
    private const array READER = [ 'catalogue.posters' , 'upload.posters' ] ;

    /**
     * Whether the library takes files by a link.
     */
    private bool $open = true ;

    protected function setUp() :void
    {
        $this->openRoom() ;
    }

    protected function tearDown() :void
    {
        deleteDirectory( $this->files ) ;
    }

    /**
     * Asks a method of the controller, and returns its status and its body.
     *
     * @param list<string> $granted The capabilities of the caller.
     *
     * @return array{int, array<mixed>}
     */
    private function ask( string $method , array $granted = self::MANAGER , string $folder = '200' , ?string $deposit = null , bool $m2m = false ) :array
    {
        $request  = new ServerRequestFactory()->createServerRequest( 'GET' , '/medias/folders/x/deposits' )->withAttribute( RequestAttribute::USER_ID , 'u42' ) ;
        $response = $this->controller( $granted , $m2m )->{ $method }( $request , new SlimResponse() , [ 'id' => $folder , 'deposit' => $deposit ?? (string) array_key_first( $this->waiting->deposits ) ] ) ;

        $this->assertInstanceOf( Response::class , $response ) ;

        $json = json_decode( (string) $response->getBody() , true ) ;

        return [ $response->getStatusCode() , is_array( $json ) ? $json : [] ] ;
    }

    /**
     * What the caller may do of the first deposit of « Decks ».
     */
    private function can() :mixed
    {
        return self::first( $this->ask( 'list' )[ 1 ] )[ 'can' ] ?? null ;
    }

    /**
     * @param list<string> $granted
     */
    private function controller( array $granted , bool $m2m = false ) :MediaDepositsController
    {
        $reflection = new ReflectionClass( MediaDepositsController::class ) ;
        $controller = $reflection->newInstanceWithoutConstructor() ;
        $enforcer   = $this->createStub( CapabilityEnforcerInterface::class ) ;

        $enforcer->method( 'has' )->willReturnCallback
        (
            static fn( string $userId , string $object , string $capability , string $prefix = CapabilityAction::PARAM ) :bool =>
                $userId === 'u42' && $object === '/medias' && $prefix === CapabilityAction::PARAM && in_array( $capability , $granted , true )
        ) ;

        $reflection->getProperty( 'capabilityEnforcer' )->setValue( $controller , $enforcer ) ;
        $reflection->getProperty( 'capabilityObject'   )->setValue( $controller , '/medias' ) ;
        $reflection->getProperty( 'catalogues'         )->setValue( $controller , $this->catalogues ) ;
        $reflection->getProperty( 'deposits'           )->setValue( $controller , $this->open ? $this->room() : null ) ;
        $reflection->getProperty( 'examiner'           )->setValue( $controller , $this->open ? $this->examiner() : null ) ;
        $reflection->getProperty( 'readShares'         )->setValue( $controller , $this->shares ) ;
        $reflection->getProperty( 'shares'             )->setValue( $controller , $this->shares ) ;

        return $this->withAccounts( $controller , $m2m ) ;
    }

    /**
     * Sends a file the examiner could not look into.
     */
    private function hold() :string
    {
        $this->scanner->says = new MediaScan( 'unexamined' , 'Heuristics.Encrypted.Zip' ) ;

        $deposit = $this->send() ;

        $this->examiner()->examine( $deposit ) ;

        return (string) $deposit->_key ;
    }

    /**
     * The first deposit served.
     *
     * @param array<mixed> $json
     *
     * @return array<mixed>
     */
    private static function first( array $json ) :array
    {
        $result = $json[ 'result' ] ?? [] ;
        $line   = is_array( $result ) ? ( $result[ 0 ] ?? [] ) : [] ;

        return is_array( $line ) ? $line : [] ;
    }

    public function testTheControllerNeedsTheShares() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;
        $this->expectExceptionMessage( 'needs the shares' ) ;

        new MediaDepositsController( ControllerContainer::create() , [ MediaDepositsController::CATALOGUES => $this->catalogues ] ) ;
    }

    public function testWhoManagesTheFolderReadsWhatIsNotInIt() :void
    {
        $key = $this->hold() ;

        [ $status , $json ] = $this->ask( 'list' ) ;

        $this->assertSame( 200 , $status ) ;
        $this->assertSame
        (
            [
                '_key'           => $key ,
                'name'           => 'plan.png' ,
                'encodingFormat' => 'image/png' ,
                'contentSize'    => filesize( $this->picture() ) ,
                'created'        => '2027-01-12T08:00:00.000Z' ,
                'depositedBy'    => 'jane.doe@example.org' ,
                'link'           => '9001' ,
                'status'         => 'held' ,
                'reason'         => 'unexamined' ,
                'threat'         => 'Heuristics.Encrypted.Zip' ,
                'examined'       => '2027-01-12T08:00:00Z' ,
                'purgeDate'      => '2027-02-11T08:00:00Z' ,
                'can'            => [ 'admit' => true , 'delete' => true ] ,
            ] ,
            self::first( $json )
        ) ;
    }

    public function testWhatMayBeDoneFollowsTheState() :void
    {
        $sent = $this->send() ;

        $this->assertSame( [ 'admit' => false , 'delete' => true ] , $this->can() , 'it waits' ) ;

        $this->room()->claim( $sent ) ;

        $this->assertSame( [ 'admit' => false , 'delete' => false ] , $this->can() , 'it is examined' ) ;
    }

    public function testOnlyWhoManagesTheFolderIsAnswered() :void
    {
        $key = $this->hold() ;

        foreach ( [ 'list' , 'admit' , 'delete' ] as $method )
        {
            $this->assertSame( 403 , $this->ask( $method , self::READER )[ 0 ] , $method . ' : reads it' ) ;
            $this->assertSame( 404 , $this->ask( $method , [] )[ 0 ] , $method . ' : does not read it' ) ;
            $this->assertSame( 404 , $this->ask( $method , self::MANAGER , '999' , $key )[ 0 ] , $method . ' : there is no such folder' ) ;
            $this->assertSame( 404 , $this->ask( $method , self::MANAGER , '220' , $key )[ 0 ] , $method . ' : a closed folder, whatever the capabilities' ) ;
        }

        $this->assertSame( [ 'held' ] , $this->told( 'status' ) ) ;
    }

    public function testNothingIsDoneWithoutAResponseEither() :void
    {
        $key        = $this->hold() ;
        $request    = new ServerRequestFactory()->createServerRequest( 'DELETE' , '/medias/folders/200/deposits/x' )->withAttribute( RequestAttribute::USER_ID , 'u42' ) ;
        $controller = $this->controller( self::READER ) ;

        $controller->delete( $request , null , [ 'id' => '200' , 'deposit' => $key ] ) ;
        $controller->admit( $request , null , [ 'id' => '200' , 'deposit' => $key ] ) ;

        $this->assertSame( [ 'held' ] , $this->told( 'status' ) ) ;
    }

    public function testAClosedFolderAnswersWhoManagesIt() :void
    {
        $this->enter( self::USER ) ;

        $this->door = $this->depositLink( key : '220' ) ;

        $this->hold() ;

        $this->assertCount( 1 , (array) ( $this->ask( 'list' , [] , '220' )[ 1 ][ 'result' ] ?? [] ) ) ;

        $this->edges->edges = [] ;
        $this->enter( self::USER , 'contribute' ) ;

        $this->assertSame( 403 , $this->ask( 'list' , self::MANAGER , '220' )[ 0 ] ) ;
    }

    public function testAFileHeldIsLetIn() :void
    {
        $key = $this->hold() ;

        [ $status , $json ] = $this->ask( 'admit' ) ;

        $result = (array) ( $json[ 'result' ] ?? [] ) ;

        $this->assertSame( [ 200 , 'admitted' , '1' , [ 'admit' => false , 'delete' => false ] ] , [ $status , $result[ 'status' ] ?? null , $result[ 'media' ] ?? null , $result[ 'can' ] ?? null ] ) ;
        $this->assertSame( self::USER , array_values( $this->lines->lines )[ 0 ][ 'user' ] ?? null , 'the journal names who' ) ;

        [ $status , $json ] = $this->ask( 'admit' , deposit : $key ) ;

        $this->assertSame( [ 409 , 'admitted' ] , [ $status , $json[ 'reason' ] ?? null ] ) ;
        $this->assertSame( 409 , $this->ask( 'delete' , deposit : $key )[ 0 ] , 'it is a media now' ) ;
        $this->assertCount( 1 , $this->library->records ) ;
        $this->assertSame( [] , (array) ( $this->ask( 'list' )[ 1 ][ 'result' ] ?? null ) ) ;
    }

    public function testAFileWithAVirusIsNeverLetIn() :void
    {
        $this->scanner->says = new MediaScan( 'infected' , 'Eicar-Test-Signature' ) ;

        $this->examiner()->examine( $this->send() ) ;

        [ $status , $json ] = $this->ask( 'admit' ) ;

        $this->assertSame( [ 409 , 'infected' , [] ] , [ $status , $json[ 'reason' ] ?? null , $this->library->records ] ) ;
        $this->assertSame( 204 , $this->ask( 'delete' )[ 0 ] ) ;
        $this->assertSame( [] , $this->waiting->deposits ) ;
    }

    public function testAFileThatCannotEnterSaysWhy() :void
    {
        $this->hold() ;

        $this->tree->folders = [] ;

        [ $status , $json ] = $this->ask( 'admit' ) ;

        $this->assertSame( [ 409 , 'folderGone' , [ 'held' ] ] , [ $status , $json[ 'reason' ] ?? null , $this->told( 'status' ) ] ) ;
    }

    public function testAFileIsRemoved() :void
    {
        $this->hold() ;

        $this->assertSame( 404 , $this->ask( 'delete' , folder : '210' )[ 0 ] , 'the file of another folder' ) ;
        $this->assertSame( 404 , $this->ask( 'delete' , deposit : 'unknown' )[ 0 ] ) ;
        $this->assertSame( 204 , $this->ask( 'delete' )[ 0 ] ) ;
        $this->assertSame( [ [] , [] ] , [ $this->waiting->deposits , [ ...$this->yard->keys() ] ] ) ;
    }

    public function testAFileUnderExaminationIsNotRemoved() :void
    {
        $this->room()->claim( $this->send() ) ;

        [ $status , $json ] = $this->ask( 'delete' ) ;

        $this->assertSame( [ 409 , 'examining' ] , [ $status , $json[ 'reason' ] ?? null ] ) ;
        $this->assertCount( 1 , $this->waiting->deposits ) ;
    }

    public function testAServiceReadsAndDecidesOfNothing() :void
    {
        $this->hold() ;

        [ $status , $json ] = $this->ask( 'list' , m2m : true ) ;

        $this->assertSame( [ 200 , [ 'admit' => false , 'delete' => false ] ] , [ $status , self::first( $json )[ 'can' ] ?? null ] ) ;
        $this->assertSame( [ 403 , 403 ] , [ $this->ask( 'admit' , m2m : true )[ 0 ] , $this->ask( 'delete' , m2m : true )[ 0 ] ] ) ;
        $this->assertSame( [ 'held' ] , $this->told( 'status' ) ) ;
    }

    public function testALibraryThatTakesNoFileSaysSo() :void
    {
        $this->open = false ;

        [ $status , $json ] = $this->ask( 'list' ) ;

        $this->assertSame( [ 503 , 'unavailable' ] , [ $status , $json[ 'reason' ] ?? null ] ) ;
        $this->assertSame( 503 , $this->ask( 'delete' )[ 0 ] ) ;
    }
}
