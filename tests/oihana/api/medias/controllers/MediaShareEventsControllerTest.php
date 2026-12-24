<?php

namespace tests\oihana\api\medias\controllers ;

use InvalidArgumentException ;
use ReflectionClass ;

use oihana\api\medias\controllers\MediaShareEventsController ;
use oihana\api\medias\MediaShareEvents ;
use oihana\api\medias\MediaShareRights ;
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
use tests\oihana\api\medias\MediaShareEventsModel ;
use tests\oihana\api\medias\MediaShareLinksFixtureTrait ;

/**
 * The journal of the shares, read by link and by folder.
 *
 * The caller is Lea ({@see self::USER}) ; {@see MediaShareLinksFixtureTrait} says what there is. Lea made the link
 * `9001` to « Decks », Paul the link `9002` to the same folder ; the journal of a share reads what Paul
 * ({@see self::OTHER_USER}) opened through it.
 *
 * @package tests\oihana\api\medias\controllers
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaShareEventsController::class )]
final class MediaShareEventsControllerTest extends TestCase
{
    use MediaAccountsStubTrait ,
        MediaShareLinksFixtureTrait ;

    /**
     * The capabilities of an administrator of the closed folders.
     */
    private const array ADMIN = [ 'closed.admin' , 'catalogue.posters' , 'manage.posters' ] ;

    /**
     * The capabilities of a manager of the posters.
     */
    private const array MANAGER = [ 'catalogue.posters' , 'manage.posters' ] ;

    /**
     * The capabilities of a reader of the posters.
     */
    private const array READER = [ 'catalogue.posters' ] ;

    private MediaShareEvents $events ;

    private MediaShareEventsModel $journal ;

    private int $clock = 1_799_740_800 ; // 2027-01-12T08:00:00Z

    protected function setUp() :void
    {
        $this->openLinks() ;

        $this->journal = new MediaShareEventsModel() ;
        $this->events  = new MediaShareEvents( $this->journal , clock : fn() :int => $this->clock ) ;

        $decks = $this->shares->object( 'folder' , '200' ) ;
        $deck  = $this->shares->object( 'media' , '100042' ) ;
        $mine  = $this->link( fields : [ 'name' => 'Notary' ] ) ;
        $other = $this->link( author : self::OTHER_USER ) ;

        $this->events->write( 'linkOpened' , $mine , $decks , ip : '203.0.113.7' ) ;

        $this->clock += 60 ;
        $this->events->write( 'fileDownloaded' , $mine , $decks , $deck , '203.0.113.7' , [ 'bytes' => 482113 ] ) ;

        $this->clock += 60 ;
        $this->events->write( 'passwordRefused' , $other , $decks , ip : '198.51.100.4' ) ;
    }

    /**
     * Asks a method of the controller, and returns its status and its body.
     *
     * @param list<string>          $granted The capabilities of the caller.
     * @param array<string, string> $query   The query.
     *
     * @return array{0: int, 1: array<mixed>}
     */
    private function ask( string $method , array $granted , string $key , array $query = [] ) :array
    {
        $request  = new ServerRequestFactory()->createServerRequest( 'GET' , '/medias/x/events' )->withAttribute( RequestAttribute::USER_ID , 'u42' )->withQueryParams( $query ) ;
        $response = $this->controller( $granted )->{ $method }( $request , new SlimResponse() , [ 'id' => $key ] ) ;

        $this->assertInstanceOf( Response::class , $response ) ;

        $json = json_decode( (string) $response->getBody() , true ) ;

        return [ $response->getStatusCode() , is_array( $json ) ? $json : [] ] ;
    }

    /**
     * Sets the closed folder some folders lie in.
     *
     * @param list<string> $folders  The keys of the folders.
     * @param string|null  $closedIn The key of the closed folder ; null for none.
     */
    private function closedIn( array $folders , ?string $closedIn ) :void
    {
        $model = $this->ends[ 'folder' ] ;

        foreach ( $folders as $key )
        {
            $model->documents[ $key ] = [ ...$model->documents[ $key ] ?? [] , 'closedIn' => $closedIn ] ;
        }
    }

    /**
     * Writes the files Paul and Lea open in « Decks », and one Paul opens in « Fairs ».
     */
    private function reads() :void
    {
        $deck  = $this->shares->object( 'media' , '100042' ) ?? (object) [] ;
        $fairs = (object) [ '_key' => '100050' , 'catalogue' => 'flyers' , 'ancestors' => [ '202' ] ] ;

        $this->clock += 60 ;
        $this->events->writeOf( 'fileRead' , self::OTHER_USER , $deck , '192.0.2.8' , [ 'bytes' => 482113 ] ) ;

        $this->clock += 60 ;
        $this->events->writeOf( 'linkSigned' , self::USER , $deck , '192.0.2.9' ) ;

        $this->clock += 60 ;
        $this->events->writeOf( 'fileRead' , self::OTHER_USER , $fairs , '192.0.2.8' ) ;
    }

    /**
     * Shares a folder or a media, and returns the key of the share.
     */
    private function share( string $object , string $recipient , string $role = 'view' , string $author = self::USER ) :string
    {
        $key = 'share-' . count( $this->edges->edges ) ;

        $this->edges->edges[ $key ] = [ '_key' => $key , '_from' => $object , '_to' => $recipient , 'role' => $role , 'author' => $author , 'catalogue' => 'posters' ] ;

        return $key ;
    }

    /**
     * @param list<string> $granted
     */
    private function controller( array $granted ) :object
    {
        $reflection = new ReflectionClass( MediaShareEventsController::class ) ;
        $controller = $reflection->newInstanceWithoutConstructor() ;

        $enforcer = $this->createStub( CapabilityEnforcerInterface::class ) ;

        $enforcer->method( 'has' )->willReturnCallback
        (
            fn( string $userId , string $object , string $capability , string $prefix = CapabilityAction::PARAM ) :bool =>
                $userId === 'u42' && $object === '/medias' && $prefix === CapabilityAction::PARAM && in_array( $capability , $granted , true )
        ) ;

        $reflection->getProperty( 'capabilityEnforcer' )->setValue( $controller , $enforcer ) ;
        $reflection->getProperty( 'capabilityObject'   )->setValue( $controller , '/medias' ) ;
        $reflection->getProperty( 'catalogues'         )->setValue( $controller , $this->catalogues ) ;
        $reflection->getProperty( 'events'             )->setValue( $controller , $this->events ) ;
        $reflection->getProperty( 'links'              )->setValue( $controller , $this->links ) ;
        $reflection->getProperty( 'readShares'         )->setValue( $controller , $this->shares ) ;
        $reflection->getProperty( 'shares'             )->setValue( $controller , $this->shares ) ;

        return $this->withAccounts( $controller ) ;
    }

    /**
     * The first line served.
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

    /**
     * The kinds of the lines of the journal of « Decks », read by a manager.
     *
     * @param array<string, string> $query
     *
     * @return list<mixed>
     */
    private function kindsOf( array $query ) :array
    {
        return self::kinds( $this->ask( 'folder' , self::MANAGER , '200' , $query )[ 1 ] ) ;
    }

    /**
     * The kinds of the lines served.
     *
     * @param array<mixed> $json
     *
     * @return list<mixed>
     */
    private static function kinds( array $json ) :array
    {
        return array_column( (array) ( $json[ 'result' ] ?? [] ) , 'additionalType' ) ;
    }

    public function testTheControllerNeedsItsServices() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        new MediaShareEventsController( ControllerContainer::create() , [ MediaShareEventsController::CATALOGUES => $this->catalogues , MediaShareEventsController::LINKS => $this->links , MediaShareEventsController::SHARES => $this->shares ] ) ;
    }

    public function testTheAuthorReadsTheJournalOfHisLinkWithoutTheAddresses() :void
    {
        [ $status , $json ] = $this->ask( 'link' , self::READER , '9001' ) ;

        $this->assertSame( [ 200 , [ 'fileDownloaded' , 'linkOpened' ] , 2 ] , [ $status , self::kinds( $json ) , $json[ 'total' ] ?? null ] ) ;
        $this->assertSame
        (
            [
                '_key'           => '7301' ,
                'additionalType' => 'fileDownloaded' ,
                'time'           => '2027-01-12T08:01:00Z' ,
                'user'           => null ,
                'link'           => [ '_key' => '9001'   , 'name' => 'Notary'   ] ,
                'folder'         => [ '_key' => '200'    , 'name' => 'Decks'    ] ,
                'media'          => [ '_key' => '100042' , 'name' => 'deck.jpg' ] ,
                'bytes'          => 482113 ,
            ] ,
            self::first( $json )
        ) ;
    }

    public function testAFileRefusedIsToldWithItsReason() :void
    {
        $link  = $this->links->get( '9001' ) ?? (object) [] ;
        $decks = $this->shares->object( 'folder' , '200' ) ?? (object) [] ;

        $this->clock += 60 ;
        $this->events->write( 'depositRefused' , $link , $decks , fields : [ 'deposit' => 'abc' , 'reason' => 'infected' ] ) ;

        $line = self::first( $this->ask( 'link' , self::READER , '9001' )[ 1 ] ) ;

        $this->assertSame( [ 'depositRefused' , 'abc' , 'infected' ] , [ $line[ 'additionalType' ] ?? null , $line[ 'deposit' ] ?? null , $line[ 'reason' ] ?? null ] ) ;
    }

    public function testTheLinkOfAnotherIsReadByWhoManagesTheCatalogueWithTheAddresses() :void
    {
        $this->assertSame( 403 , $this->ask( 'link' , self::READER , '9002' )[ 0 ] , 'he reads the folder' ) ;
        $this->assertSame( 404 , $this->ask( 'link' , [] , '9002' )[ 0 ] , 'he does not' ) ;
        $this->assertSame( 404 , $this->ask( 'link' , self::MANAGER , '9999' )[ 0 ] ) ;

        [ $status , $json ] = $this->ask( 'link' , self::MANAGER , '9002' ) ;

        $this->assertSame( [ 200 , [ 'passwordRefused' ] , '198.51.100.4' ] , [ $status , self::kinds( $json ) , self::first( $json )[ 'ip' ] ?? null ] ) ;
    }

    public function testTheJournalOfAFolderIsReadByWhoManagesItAndTheAddressesByWhoManagesTheCatalogue() :void
    {
        $this->assertSame( 403 , $this->ask( 'folder' , self::READER , '200' )[ 0 ] , 'a reader' ) ;

        [ $status , $json ] = $this->ask( 'folder' , self::MANAGER , '200' ) ;

        $this->assertSame( [ 200 , [ 'passwordRefused' , 'fileDownloaded' , 'linkOpened' ] ] , [ $status , self::kinds( $json ) ] ) ;
        $this->assertSame( [ '198.51.100.4' , '203.0.113.7' , '203.0.113.7' ] , array_column( (array) $json[ 'result' ] , 'ip' ) ) ;

        $this->enter( self::USER , folder : '200' ) ;

        [ $status , $json ] = $this->ask( 'folder' , self::READER , '200' ) ;

        $this->assertSame( [ 200 , 3 ] , [ $status , $json[ 'total' ] ?? null ] , 'a share that manages it' ) ;
        $this->assertSame( [] , array_column( (array) $json[ 'result' ] , 'ip' ) , 'without the addresses' ) ;
    }

    public function testTheFiltersAndThePagesOfTheJournal() :void
    {

        $this->assertSame( [ 'passwordRefused' , 'linkOpened' ] , $this->kindsOf( [ 'additionalType' => 'linkOpened, passwordRefused' ] ) ) ;
        $this->assertSame( [ 'passwordRefused' , 'fileDownloaded' ] , $this->kindsOf( [ 'since' => '2027-01-12T08:01:00Z' ] ) ) ;
        $this->assertSame( [ 'linkOpened' ] , $this->kindsOf( [ 'since' => '2027-01-12' , 'until' => '2027-01-12T09:01:00+01:00' ] ) , 'a date, and a moment with its offset' ) ;
        $this->assertSame( [] , $this->kindsOf( [ 'until' => '2027-01-12' ] ) ) ;

        [ , $page ] = $this->ask( 'folder' , self::MANAGER , '200' , [ 'limit' => '1' , 'offset' => '1' ] ) ;

        $this->assertSame( [ [ 'fileDownloaded' ] , 1 , 1 , 1 , 3 ] , [ self::kinds( $page ) , $page[ 'count' ] ?? null , $page[ 'limit' ] ?? null , $page[ 'offset' ] ?? null , $page[ 'total' ] ?? null ] ) ;
        $this->assertSame( 200 , $this->ask( 'folder' , self::MANAGER , '200' , [ 'limit' => '5000' ] )[ 1 ][ 'limit' ] ?? null , 'no more than a page' ) ;

        foreach ( [ 'additionalType' => 'linkOpened,songPlayed' , 'since' => 'yesterday-ish' , 'until' => '2027-13-45' ] as $filter => $value )
        {
            [ $status , $json ] = $this->ask( 'folder' , self::MANAGER , '200' , [ $filter => $value ] ) ;

            $this->assertSame( [ 422 , $filter ] , [ $status , $json[ 'reason' ] ?? null ] ) ;
        }
    }

    public function testWhoAdministersTheClosedFoldersReadsTheirJournalWithoutTheNamesOfTheFiles() :void
    {
        $this->enter( self::OTHER_USER ) ;

        $prices = $this->shares->object( 'folder' , '220' ) ;
        $link   = $this->linkToPrices( self::OTHER_USER ) ;
        $media  = (object) [ '_key' => '100042' , 'catalogue' => 'posters' , 'ancestors' => [ '200' , '220' ] ] ;

        $this->events->write( 'fileDownloaded' , $link , $prices , $media , '192.0.2.1' ) ;

        $this->assertSame( 404 , $this->ask( 'folder' , self::MANAGER , '220' )[ 0 ] , 'who manages the catalogue does not read a closed folder' ) ;

        [ $status , $json ] = $this->ask( 'folder' , self::ADMIN , '220' ) ;
        $line               = self::first( $json ) ;

        $this->assertSame( [ 200 , [ '_key' => '100042' ] , [ '_key' => '220' , 'name' => 'Prices' ] , false ] , [ $status , $line[ 'media' ] ?? null , $line[ 'folder' ] ?? null , array_key_exists( 'ip' , $line ) ] ) ;
        $this->assertSame( 200 , $this->ask( 'link' , self::ADMIN , '9003' )[ 0 ] ) ;
        $this->assertSame( 404 , $this->ask( 'folder' , self::ADMIN , '221' )[ 0 ] , 'never what the folder holds' ) ;
    }

    public function testWhoAdministersTheClosedFoldersReadsTheNamesOfTheFolderAndOfItsOwnLinksOnly() :void
    {
        $this->enter( self::OTHER_USER ) ;

        $this->closedIn( [ '220' , '221' ] , null ) ;

        $beforeClosed = MediaShareRights::keyOf( $this->link( 'folder' , '221' , [ 'name' => 'Sawmill' ] , self::OTHER_USER ) ) ;

        $this->closedIn( [ '220' , '221' ] , '220' ) ;

        $onPrices = $this->link( 'folder' , '220' , [ 'email' => 'jane.doe@example.org' , 'name' => 'Notary' ] , self::OTHER_USER ) ;
        $prices   = $this->shares->object( 'folder' , '220' ) ;
        $oaks     = $this->shares->object( 'folder' , '221' ) ;
        $media    = (object) [ '_key' => '100042' , 'catalogue' => 'posters' , 'ancestors' => [ '200' , '220' , '221' ] ] ;

        $this->clock += 60 ;
        $this->events->write( 'fileDownloaded' , $this->links->get( $beforeClosed ) ?? (object) [] , $oaks , $media , '192.0.2.1' ) ;

        $this->clock += 60 ;
        $this->events->write( 'fileDownloaded' , $onPrices , $prices , $media , '192.0.2.1' ) ;

        $this->clock += 60 ;
        $this->events->write( 'linkOpened' , $onPrices , $prices , ip : '192.0.2.1' ) ;

        $notary = MediaShareRights::keyOf( $onPrices ) ;
        $result = $this->ask( 'folder' , self::ADMIN , '220' )[ 1 ][ 'result' ] ?? [] ;
        $named  = [] ;

        foreach ( is_array( $result ) ? $result : [] as $line )
        {
            $named[] = is_array( $line ) ? [ $line[ 'link' ] ?? null , $line[ 'folder' ] ?? null ] : null ;
        }

        $this->assertSame
        (
            [
                [ [ '_key' => $notary , 'name' => 'Notary' ] , [ '_key' => '220' , 'name' => 'Prices' ] ] ,
                [ [ '_key' => $notary , 'name' => 'Notary' ] , [ '_key' => '221' ] ] ,
                [ [ '_key' => $beforeClosed ]                , [ '_key' => '221' ] ] ,
            ] ,
            $named ,
            'the closed folder and its own links keep their names ; a folder it holds, and a link made on it before, their key alone'
        ) ;
    }

    public function testTheJournalOfAFolderNamesWhoReadAFileButNeverTheCaller() :void
    {
        $this->reads() ;

        [ $status , $json ] = $this->ask( 'folder' , self::MANAGER , '200' ) ;
        $line               = self::first( $json ) ;

        $this->assertSame( [ 200 , [ 'fileRead' , 'passwordRefused' , 'fileDownloaded' , 'linkOpened' ] ] , [ $status , self::kinds( $json ) ] , 'not the signed link Lea asked' ) ;
        $this->assertSame
        (
            [
                '_key'           => '7303' ,
                'additionalType' => 'fileRead' ,
                'time'           => '2027-01-12T08:03:00Z' ,
                'user'           => [ '_key' => self::OTHER_USER , 'givenName' => 'Paul' , 'familyName' => 'Martin' ] ,
                'link'           => null ,
                'folder'         => [ '_key' => '200'    , 'name' => 'Decks'    ] ,
                'media'          => [ '_key' => '100042' , 'name' => 'deck.jpg' ] ,
                'bytes'          => 482113 ,
                'ip'             => '192.0.2.8' ,
            ] ,
            $line
        ) ;
    }

    public function testTheJournalOfAShareIsWhatItsRecipientReadUnderIt() :void
    {
        $this->reads() ;

        $toPaul = $this->share( 'medias_folders/200' , 'users/' . self::OTHER_USER ) ;

        [ $status , $json ] = $this->ask( 'share' , self::READER , $toPaul ) ;

        $this->assertSame( [ 200 , [ 'fileRead' ] , 1 ] , [ $status , self::kinds( $json ) , $json[ 'total' ] ?? null ] , 'its author, without the file of « Fairs »' ) ;
        $this->assertFalse( array_key_exists( 'ip' , self::first( $json ) ) , 'its author reads no address' ) ;
        $this->assertSame( '192.0.2.8' , self::first( $this->ask( 'share' , self::MANAGER , $toPaul )[ 1 ] )[ 'ip' ] ?? null , 'who manages the catalogue does' ) ;

        $byPaul = $this->share( 'medias_folders/200' , 'users/' . self::OTHER_USER , author : self::OTHER_USER ) ;

        $this->assertSame( 403 , $this->ask( 'share' , self::READER , $byPaul )[ 0 ] , 'who reads the folder, and did not make the share' ) ;
        $this->assertSame( 404 , $this->ask( 'share' , [] , $byPaul )[ 0 ] , 'who does not read it' ) ;
        $this->assertSame( 404 , $this->ask( 'share' , self::MANAGER , 'share-99' )[ 0 ] ) ;
    }

    public function testTheRecipientOfAShareAndAShareToARoleHaveNoJournal() :void
    {
        $toLea = $this->share( 'medias_folders/200' , 'users/' . self::USER , author : self::OTHER_USER ) ;

        $this->assertSame( 403 , $this->ask( 'share' , self::MANAGER , $toLea )[ 0 ] , 'Lea never reads what she read herself' ) ;

        [ $status , $json ] = $this->ask( 'share' , self::MANAGER , $this->share( 'medias_folders/200' , 'roles/editors' ) ) ;

        $this->assertSame( [ 422 , 'role' ] , [ $status , $json[ 'reason' ] ?? null ] ) ;
    }
}
