<?php

namespace tests\oihana\api\controllers\help ;

use DI\Container ;

use InvalidArgumentException ;

use oihana\api\audience\AudienceRegister ;
use oihana\api\controllers\help\HelpController ;
use oihana\api\controllers\help\HelpGuidesController ;
use oihana\api\controllers\help\HelpMediasController ;
use oihana\api\help\HelpInput ;
use oihana\api\help\HelpReader ;
use oihana\api\help\HelpRegister ;
use oihana\api\help\HelpSearch ;
use oihana\arango\models\Documents ;
use oihana\auth\CapabilityEnforcerInterface ;
use oihana\auth\enums\Capability ;
use oihana\auth\enums\CapabilityMode ;
use oihana\auth\PermissionSubjectResolverInterface ;
use oihana\controllers\enums\ControllerParam ;
use oihana\medias\MediaCopier ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;

use Psr\Http\Message\ResponseInterface as Response ;

use stdClass ;

use tests\oihana\api\controllers\ControllerContainer ;
use tests\oihana\api\help\HelpMediasTestCase ;
use tests\oihana\api\help\HelpModel ;
use tests\oihana\api\help\HelpSearchTest ;
use tests\oihana\api\medias\MediaCopiesModel ;

use xyz\oihana\schema\enumerations\HelpGuideStatus ;

/**
 * A guide that is for some readers only, through every route that reads it.
 *
 * It is for the role 7 and for Lea. Nadia has the role 7, Omar and Paul the role 8, and Paul is a seller ; `service` is no account.
 * Marie writes the guides and chooses their readers, Luc writes them only ; neither is one of the readers.
 *
 * @package tests\oihana\api\controllers\help
 * @author  Marc Alcaraz
 */
#[CoversClass( HelpController::class )]
#[CoversClass( HelpGuidesController::class )]
#[CoversClass( HelpMediasController::class )]
#[CoversClass( HelpReader::class )]
final class HelpAudienceTest extends HelpMediasTestCase
{
    /**
     * The accounts and their roles.
     */
    private const array ACCOUNTS = [ 'lea' => [] , 'luc' => [] , 'marie' => [] , 'nadia' => [ '7' ] , 'omar' => [ '8' ] , 'paul' => [ '8' ] ] ;

    /**
     * The types of the persons the accounts are linked to.
     */
    private const array PERSONS = [ 'nadia' => 'Seller' , 'paul' => 'Seller' ] ;

    protected function setUp() :void
    {
        parent::setUp() ;

        $roles = new HelpModel( [ '7' => [ '_key' => '7' ] , '8' => [ '_key' => '8' ] ] ) ;
        $users = new HelpModel( array_map( static fn( string $key ) :array => [ '_key' => $key ] , array_combine( array_keys( self::ACCOUNTS ) , array_keys( self::ACCOUNTS ) ) ) ) ;

        $this->online   = new HelpModel() ;
        $this->profiles = new HelpModel( [ '4' => [ '_key' => '4' , 'role' => '8' , 'expectedType' => 'Seller' ] ] ) ;
        $this->register = new HelpRegister
        (
            $this->guides ,
            $this->revisions ,
            new HelpModel( [ 'selling' => [ '_key' => 'selling' ] ] ) ,
            [ 'fr' , 'en' ] ,
            medias   : $this->medias ,
            audience : new AudienceRegister( $this->guides , $roles , $users , profiles : $this->profiles )
        ) ;
        $this->reader = new HelpReader
        (
            $this->guides ,
            $this->revisions ,
            'users.model' ,
            'fr' ,
            $this->medias ,
            new HelpSearch( HelpSearchTest::ANALYZERS , 'parts' ) ,
            $this->online ,
            audience : true ,
            profiles : true
        ) ;

        $this->register->create( self::GUIDE , [ 'about' => 'selling' , ...self::says( '1' ) ] , 'marie' ) ;
        $this->publish() ;

        $this->guides->rows[ 'open' ] = [ '_key' => 'open' , 'name' => 'open' , 'about' => 'selling' , 'status' => HelpGuideStatus::PUBLISHED , 'position' => 9 , 'text' => [ 'fr' => 'Pour tous' ] ] ;

        $this->assertSame( 200 , $this->choose( 'marie' , [ '7' ] , [ 'lea' ] )->getStatusCode() ) ;
        $this->online->rows = $this->guides->rows ;
    }

    /**
     * The guides the readers search, in memory.
     */
    private HelpModel $online ;

    /**
     * The profiles of accounts, in memory : the profile 4 is the one of a seller who has the role 8.
     */
    private HelpModel $profiles ;

    /**
     * @return array<string, array{ 0 : string , 1 : bool }>
     */
    public static function readers() :array
    {
        return
        [
            'somebody who has the role' => [ 'nadia'   , true  ] ,
            'somebody who is chosen'    => [ 'lea'     , true  ] ,
            'somebody else'             => [ 'paul'    , false ] ,
            'a service'                 => [ 'service' , false ] ,
            'who writes, as a reader'   => [ 'marie'   , false ] ,
        ] ;
    }

    // =========================================================================
    // Reading
    // =========================================================================

    #[DataProvider( 'readers' )]
    public function testAGuideDoesNotExistForWhoItIsNotFor( string $who , bool $reads ) :void
    {
        $names = $reads ? [ self::GUIDE , 'open' ] : [ 'open' ] ;
        $list  = self::json( $this->guides( 'list' , $who ) ) ;

        $this->assertSame( [ $names , count( $names ) ] , [ array_column( $list[ 'result' ] , 'name' ) , $list[ 'total' ] ] ) ;
        $this->assertSame( $reads ? 200 : 404 , $this->guides( 'get' , $who , [ 'id' => self::GUIDE ] )->getStatusCode() ) ;
        $this->assertSame( 200 , $this->guides( 'get' , $who , [ 'id' => 'open' ] )->getStatusCode() ) ;
        $this->assertArrayNotHasKey( 'restricted' , $list[ 'result' ][ 0 ] ) ;
        $this->assertArrayNotHasKey( 'roles'      , $list[ 'result' ][ 0 ] ) ;
        $this->assertArrayNotHasKey( 'users'      , $list[ 'result' ][ 0 ] ) ;
    }

    #[DataProvider( 'readers' )]
    public function testASearchDoesNotTellIt( string $who , bool $reads ) :void
    {
        $this->online->found = [ self::GUIDE ] ;

        $found = self::json( $this->guides( 'list' , $who , query : [ 'search' => 'panier' , 'facetCounts' => 'about' ] ) ) ;

        $this->assertSame( $reads ? 1 : 0 , $found[ 'total' ] ) ;
        $this->assertSame( $reads , isset( $found[ 'result' ][ 0 ][ 'match' ] ) ) ;
        $this->assertStringContainsString( 'doc.restricted' , implode( $this->online->asked[ 'conditions' ] ) ) ; // of the facets

        // Neither among the closest ones.
        $this->online->found   = [] ;
        $this->online->closest = [ 1 => [ self::GUIDE ] ] ;

        $offered = self::json( $this->guides( 'list' , $who , query : [ 'search' => 'panier imprimante' ] ) ) ;

        $this->assertSame( [ $reads ? 1 : 0 , $reads ] , [ $offered[ 'total' ] , $offered[ 'closest' ] ?? false ] ) ;
    }

    /**
     * The address of an image tells nothing of who asks : whoever writes is shown it, as in the preview of a draft.
     */
    #[DataProvider( 'readers' )]
    public function testItsImagesFollowIt( string $who , bool $reads ) :void
    {
        $image = $this->call( HelpMediasController::class , 'get' , $who , [ 'id' => self::GUIDE , 'media' => '1' ] ) ;

        $this->assertSame( $reads || $who === 'marie' ? 200 : 404 , $image->getStatusCode() ) ;
    }

    public function testASearchThatAGuideOfOthersAnswersIsNotWithoutAnswer() :void
    {
        $this->online->found = [ self::GUIDE ] ;

        $this->assertSame( [] , $this->reader->unanswered( 'panier' ) ) ;

        $this->online->found = [] ;

        $this->assertSame( [ 'panier' ] , $this->reader->unanswered( 'panier' ) ) ;
    }

    public function testAGuideWithoutItsLastReaderStaysClosed() :void
    {
        $this->choose( 'marie' , [] , [ 'lea' ] ) ;

        $this->register->audience?->forget( 'lea' ) ;

        foreach( [ ...array_keys( self::ACCOUNTS ) , 'service' ] as $who )
        {
            $this->assertSame( 404 , $this->guides( 'get' , $who , [ 'id' => self::GUIDE ] )->getStatusCode() , $who ) ;
        }

        $managed = self::json( $this->guides( 'get' , 'marie' , [ 'id' => self::GUIDE ] , query : [ 'manage' => 'true' ] ) )[ 'result' ] ;

        $this->assertSame( [ true , [] , [] ] , self::toldOf( $managed ) ) ;
    }

    // =========================================================================
    // For a profile
    // =========================================================================

    /**
     * 🔑 Omar has the role of the profile and is linked to nobody, Nadia is a seller and has another role : neither is of the profile.
     */
    public function testAGuideForAProfileIsReadByWhoHasItsRoleAndIsLinkedToItsPerson() :void
    {
        $this->assertSame( 200 , $this->choose( 'marie' , [] , [] , [ '4' ] )->getStatusCode() ) ;

        $this->online->rows  = $this->guides->rows ;
        $this->online->found = [ self::GUIDE ] ;

        foreach( [ ...array_keys( self::ACCOUNTS ) , 'service' ] as $who )
        {
            $reads = $who === 'paul' ;

            $this->assertSame( $reads ? 200 : 404 , $this->guides( 'get' , $who , [ 'id' => self::GUIDE ] )->getStatusCode() , $who ) ;
            $this->assertSame( $reads ? 1 : 0 , self::json( $this->guides( 'list' , $who , query : [ 'search' => 'panier' ] ) )[ 'total' ] , $who ) ;
        }

        $this->assertArrayNotHasKey( 'profiles' , self::json( $this->guides( 'get' , 'paul' , [ 'id' => self::GUIDE ] ) )[ 'result' ] ) ;
    }

    public function testAGuideMayBeForAProfileARoleAndAPersonAtOnce() :void
    {
        $this->choose( 'marie' , [ '7' ] , [ 'lea' ] , [ '4' ] ) ;

        $reads = array_filter( array_keys( self::ACCOUNTS ) , fn( string $who ) :bool => $this->guides( 'get' , $who , [ 'id' => self::GUIDE ] )->getStatusCode() === 200 ) ;

        $this->assertSame( [ 'lea' , 'nadia' , 'paul' ] , array_values( $reads ) ) ;

        $managed = self::json( $this->guides( 'get' , 'luc' , [ 'id' => self::GUIDE ] , query : [ 'manage' => 'true' ] ) )[ 'result' ] ;

        $this->assertSame( [ '4' ] , array_column( $managed[ 'profiles' ] , '_key' ) ) ;
        $this->assertSame( [ true , [ '7' ] , [ 'lea' ] ] , self::toldOf( $managed ) ) ;
        $this->assertSame( [] , self::json( $this->guides( 'get' , 'luc' , [ 'id' => 'open' ] , query : [ 'manage' => 'true' ] ) )[ 'result' ][ 'profiles' ] ) ;
    }

    /**
     * 🔑 The guide stays closed once its profile is removed, or no longer asks the same person.
     */
    public function testAProfileThatChangesOrGoesOpensNothing() :void
    {
        $this->choose( 'marie' , [] , [] , [ '4' ] ) ;

        $this->profiles->rows[ '4' ][ 'expectedType' ] = 'Buyer' ;
        $this->assertSame( 404 , $this->guides( 'get' , 'paul' , [ 'id' => self::GUIDE ] )->getStatusCode() ) ;

        $this->profiles->rows = [] ;

        foreach( [ ...array_keys( self::ACCOUNTS ) , 'service' ] as $who )
        {
            $this->assertSame( 404 , $this->guides( 'get' , $who , [ 'id' => self::GUIDE ] )->getStatusCode() , $who ) ;
        }

        $this->assertTrue( $this->guides->rows[ self::GUIDE ][ 'restricted' ] ) ;
    }

    public function testAnApplicationThatDoesNotKnowTheProfilesNeverForgetsThem() :void
    {
        $this->assertSame( 200 , $this->choose( 'marie' , [ '8' ] , [] )->getStatusCode() ) ; // the guide has no profile yet
        $this->choose( 'marie' , [] , [] , [ '4' ] ) ;

        $before  = $this->guides->rows ;
        $refused = $this->choose( 'marie' , [] , [] ) ;

        $this->assertSame( [ 422 , [ 'profiles' ] ] , [ $refused->getStatusCode() , array_keys( self::json( $refused )[ 'errors' ] ) ] ) ;
        $this->assertSame( $before , $this->guides->rows ) ;

        $this->assertSame( 403 , $this->choose( 'luc' , [] , [] , [] )->getStatusCode() ) ;
        $this->assertSame( 403 , $this->guides( 'patch' , 'luc' , [ 'id' => self::GUIDE ] , [ 'profiles' => [] ] )->getStatusCode() ) ;
        $this->assertSame( 422 , $this->choose( 'marie' , [] , [] , [ '999' ] )->getStatusCode() ) ;
        $this->assertSame( $before , $this->guides->rows ) ;

        $this->assertSame( 200 , $this->choose( 'marie' , [] , [] , [] )->getStatusCode() ) ;
        $this->assertSame( 200 , $this->guides( 'get' , 'service' , [ 'id' => self::GUIDE ] )->getStatusCode() ) ;
    }

    public function testTheProfilesAreAModel() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        new HelpGuidesController( $this->container() , [ ...$this->options() , HelpController::PROFILES_MODEL => new stdClass() ] ) ;
    }

    // =========================================================================
    // Choosing the readers
    // =========================================================================

    public function testWhoWritesIsToldTheReaders() :void
    {
        $guides = array_column( self::json( $this->guides( 'list' , 'luc' , query : [ 'manage' => 'true' ] ) )[ 'result' ] , null , 'name' ) ;

        $this->assertSame( [ true  , [ '7' ] , [ 'lea' ] ] , self::toldOf( $guides[ self::GUIDE ] ) ) ;
        $this->assertSame( [ false , []      , []        ] , self::toldOf( $guides[ 'open'      ] ) ) ;

        $one = self::json( $this->guides( 'get' , 'luc' , [ 'id' => self::GUIDE ] , query : [ 'manage' => 'true' , 'lang' => 'en' ] ) )[ 'result' ] ;

        $this->assertSame( 'Name 7' , $one[ 'roles' ][ 0 ][ 'alternateName' ] ) ;
    }

    public function testChoosingTheReadersNeedsItsPermission() :void
    {
        $before = $this->guides->rows ;

        $this->assertSame( 403 , $this->choose( 'luc' , [ '7' ] , [ 'lea' ] )->getStatusCode() ) ; // even the same ones
        $this->assertSame( 403 , $this->guides( 'patch' , 'luc' , [ 'id' => self::GUIDE ] , [ 'users' => null ] )->getStatusCode() ) ;
        $this->assertSame( 403 , $this->guides( 'post' , 'luc' , body : [ 'name' => 'new' , 'about' => 'selling' , 'roles' => [] , 'users' => [] ] )->getStatusCode() ) ;
        $this->assertSame( $before , $this->guides->rows ) ;

        $this->assertSame( 200 , $this->guides( 'patch' , 'luc' , [ 'id' => self::GUIDE ] , [ 'color' => '#22C55E' ] )->getStatusCode() ) ;
        $this->assertTrue( $this->guides->rows[ self::GUIDE ][ 'restricted' ] ) ;
    }

    public function testAReaderThatIsUnknownIsToldByField() :void
    {
        $refused = $this->choose( 'marie' , [ '999' ] , [ 'lea' ] ) ;

        $this->assertSame( [ 422 , [ 'roles' ] ] , [ $refused->getStatusCode() , array_keys( self::json( $refused )[ 'errors' ] ) ] ) ;
    }

    public function testAGuideIsCreatedForItsReadersThenOpened() :void
    {
        $created = $this->guides( 'post' , 'marie' , body : [ 'name' => 'new' , 'about' => 'selling' , 'roles' => [ '8' ] , 'users' => [] , ...self::says() ] ) ;

        $this->assertSame( [ 201 , [ true , [ '8' ] , [] ] ] , [ $created->getStatusCode() , self::toldOf( self::json( $created )[ 'result' ] ) ] ) ;
        $this->assertSame( 200 , $this->choose( 'marie' , [] , [] )->getStatusCode() ) ;
        $this->assertSame( 200 , $this->guides( 'get' , 'service' , [ 'id' => self::GUIDE ] )->getStatusCode() ) ;
    }

    /**
     * An application that has not given the register of the readers yet works as before.
     */
    public function testWithoutTheRegisterOfTheReadersTheyAreUnknownFields() :void
    {
        $this->register = new HelpRegister( $this->guides , $this->revisions , new HelpModel( [ 'selling' => [ '_key' => 'selling' ] ] ) , [ 'fr' , 'en' ] ) ;
        $this->reader   = new HelpReader( $this->guides , $this->revisions , 'users.model' , 'fr' ) ;

        $this->assertSame( 422 , $this->choose( 'marie' , [] , [] )->getStatusCode() ) ;

        $managed = self::json( $this->guides( 'get' , 'marie' , [ 'id' => 'open' ] , query : [ 'manage' => 'true' ] ) )[ 'result' ] ;

        $this->assertArrayNotHasKey( 'restricted' , $managed ) ;
        $this->assertArrayNotHasKey( 'roles'      , $managed ) ;
        $this->assertArrayNotHasKey( 'profiles'   , $managed ) ;
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    /**
     * Calls a route of a controller of the guides.
     *
     * @param class-string<HelpController> $class
     * @param array<string, string>        $args
     * @param array<string, mixed>|null    $body
     * @param array<string, string>        $query
     */
    private function call( string $class , string $method , string $who , array $args = [] , ?array $body = null , array $query = [] ) :Response
    {
        $request = $this->request( 'GET' , 'https://api.example.org/help' , $who )->withQueryParams( $query )->withParsedBody( $body ) ;

        return new $class( $this->container() , $this->options() )->{ $method }( $request , $this->response() , $args ) ;
    }

    /**
     * Chooses the readers of the guide.
     *
     * @param list<string>      $roles
     * @param list<string>      $users
     * @param list<string>|null $profiles `null` to say nothing of them.
     */
    private function choose( string $who , array $roles , array $users , ?array $profiles = null ) :Response
    {
        $body = [ 'roles' => $roles , 'users' => $users , ...( $profiles === null ? [] : [ 'profiles' => $profiles ] ) ] ;

        return $this->guides( 'patch' , $who , [ 'id' => self::GUIDE ] , $body ) ;
    }

    /**
     * Returns a container in which Marie and Luc write the guides, and Marie alone chooses their readers.
     */
    private function container() :Container
    {
        $enforcer = $this->createStub( CapabilityEnforcerInterface::class ) ;
        $resolver = $this->createStub( PermissionSubjectResolverInterface::class ) ;

        $enforcer->method( 'enforceObjectAction' )->willReturnCallback( static fn( string $who ) :bool => in_array( $who , [ 'luc' , 'marie' ] , true ) ) ;
        $enforcer->method( 'check' )->willReturnCallback( static fn( string ...$asked ) :bool => $asked === [ 'marie' , '/help' , 'audience.update' , CapabilityMode::REQUIRE , 'FIELDS' ] ) ;
        $resolver->method( 'resolve' )->willReturn( [ 'object' => '/help/:id/draft' , 'action' => 'GET' ] ) ;

        return ControllerContainer::create( [ CapabilityEnforcerInterface::class => $enforcer , PermissionSubjectResolverInterface::class => $resolver ] ) ;
    }

    /**
     * Calls a route of the guides.
     *
     * @param array<string, string>     $args
     * @param array<string, mixed>|null $body
     * @param array<string, string>     $query
     */
    private function guides( string $method , string $who , array $args = [] , ?array $body = null , array $query = [] ) :Response
    {
        return $this->call( HelpGuidesController::class , $method , $who , $args , $body , $query ) ;
    }

    /**
     * Returns the options of the controllers.
     *
     * @return array<string, mixed>
     */
    private function options() :array
    {
        $users = static::getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'get' ])->getStub() ;

        $users->method( 'get' )->willReturnCallback( static function( array $init ) :?object
        {
            $roles = self::ACCOUNTS[ $init[ 'value' ] ] ?? null ;
            $type  = self::PERSONS[ $init[ 'value' ] ] ?? null ;

            return $roles === null ? null : (object)
            [
                '_key'       => $init[ 'value' ] ,
                'identities' => $type === null ? [] : [ (object) [ 'subject' => (object) [ 'additionalType' => $type ] ] ] ,
                'roles'      => array_map( static fn( string $key ) :object => (object) [ '_key' => $key ] , $roles ) ,
            ] ;
        }) ;

        return
        [
            ControllerParam::CAPABILITIES  =>
            [
                Capability::OBJECT => '/help' ,
                Capability::FIELDS => [ Capability::VALUES => [ 'help:audience.update' => HelpRegister::AUDIENCE_FIELDS ] ] ,
            ] ,
            HelpController::INPUT          => new HelpInput( [ 'fr' , 'en' ] , medias : true ) ,
            HelpController::LANGUAGES      => [ 'fr' , 'en' ] ,
            HelpController::PERMISSION     => 'help.draft:get' ,
            HelpController::PROFILES_MODEL => $this->profiles ,
            HelpController::READER         => $this->reader ,
            HelpController::REGISTER       => $this->register ,
            HelpController::USERS_MODEL    => $users ,
            HelpMediasController::COPIER   => new MediaCopier( $this->catalogues , $this->storages , new MediaCopiesModel() , temporary : $this->work ) ,
            HelpMediasController::STORAGES => $this->storages ,
        ] ;
    }

    /**
     * Returns what a guide tells of its readers.
     *
     * @param array<string, mixed> $guide
     *
     * @return array{bool, list<string>, list<string>}
     */
    private static function toldOf( array $guide ) :array
    {
        return [ $guide[ 'restricted' ] , array_column( $guide[ 'roles' ] , '_key' ) , array_column( $guide[ 'users' ] , '_key' ) ] ;
    }
}
