<?php

namespace tests\oihana\api\medias\controllers ;

use InvalidArgumentException ;
use ReflectionProperty ;
use RuntimeException ;

use oihana\api\auth\PermissionHolders ;
use oihana\api\controllers\auth\PermissionsController ;
use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\MediaCatalogueRights ;
use oihana\api\medias\MediaCatalogues ;
use oihana\api\medias\MediaPortraitFallback ;
use oihana\api\medias\MediaPortraits ;
use oihana\api\medias\MediaShares ;
use oihana\api\medias\controllers\MediaCataloguesController ;
use oihana\api\medias\controllers\MediaShareRecipientsController ;
use oihana\api\medias\controllers\MediaSharesController ;
use oihana\api\medias\controllers\traits\MediaPortraitTrait ;
use oihana\api\medias\controllers\traits\MediaRecipientTrait ;
use oihana\api\medias\enums\MediaRelation ;
use oihana\api\medias\enums\MediaShareField ;
use oihana\arango\enums\Arango ;
use oihana\arango\models\Documents ;
use oihana\arango\models\Edges ;
use oihana\auth\CapabilityEnforcerInterface ;
use oihana\auth\PermissionSubjectResolverInterface ;
use oihana\models\interfaces\DocumentsModel ;
use oihana\models\interfaces\ListModel ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\CoversTrait ;
use PHPUnit\Framework\Attributes\DataProvider ;

use Psr\Http\Message\ResponseInterface as Response ;

use tests\oihana\api\auth\HoldersFixtureTrait ;
use tests\oihana\api\controllers\ControllerContainer ;
use tests\oihana\api\medias\MediaCatalogueRecordsModel ;
use tests\oihana\api\medias\MediaHeldFixtureTrait ;
use tests\oihana\api\medias\MediaHeldModel ;
use tests\oihana\api\medias\MediaPropertiesModel ;
use tests\oihana\api\medias\MediaRightsModel ;
use tests\oihana\api\medias\MediaShareEndsModel ;
use tests\oihana\api\medias\MediaSharesModel ;
use tests\oihana\api\medias\PortraitTestCase ;

use xyz\oihana\schema\medias\MediaCatalogue ;

/**
 * The photo of the persons a controller names beside something else : who a folder is shared with, who it may be shared with,
 * who has access to a catalogue, who holds a permission.
 *
 * The roles a folder is shared with, or may be, have their icon.
 *
 * Paul Martin (`12`) and Léa Martin (`73005`) have a photo ; Paula Roux (`13`) has none. The role `sales` has the key of Paul.
 *
 * @package tests\oihana\api\medias\controllers
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaCataloguesController::class )]
#[CoversClass( MediaShareRecipientsController::class )]
#[CoversClass( MediaSharesController::class )]
#[CoversClass( PermissionsController::class )]
#[CoversTrait( MediaPortraitTrait::class )]
#[CoversTrait( MediaRecipientTrait::class )]
final class PersonsPortraitsTest extends PortraitTestCase implements MediaPortraitFallback
{
    use HoldersFixtureTrait   ,
        MediaHeldFixtureTrait ;

    /**
     * The persons without a photo in the media library, one list for each reading.
     *
     * @var list<list<string>>
     */
    private array $asked = [] ;

    /**
     * The model of the roles : `sales` has an icon.
     */
    private MediaHeldModel $roles ;

    private MediaShares $shares ;

    protected function setUp() :void
    {
        parent::setUp() ;

        $this->shares = new MediaShares
        (
            new MediaSharesModel() ,
            [
                'folder' => new MediaShareEndsModel( [ '200' => [ 'name' => 'Decks' , 'catalogue' => 'avatars' ] ] ) ,
                'media'  => new MediaShareEndsModel() ,
                'user'   => new MediaShareEndsModel
                ([
                    '12' => [ 'givenName' => 'Paul'  , 'familyName' => 'Martin' , 'status' => 'active' ] ,
                    '13' => [ 'givenName' => 'Paula' , 'familyName' => 'Roux'   , 'status' => 'active' ] ,
                ]) ,
                'role'   => new MediaShareEndsModel( [ '12' => [ 'name' => 'sales' ] ] ) ,
            ] ,
            [ 'folder' => 'medias_folders' , 'media' => 'medias' , 'user' => 'users' , 'role' => 'roles' ] ,
            new MediaShareEndsModel() ,
            static fn() :string => '2027-01-12T08:00:00.000Z'
        ) ;

        $this->roles = new MediaHeldModel( [ '12' => self::heldIcon( '42' ) ] ) ;

        $this->portraits->replace( '12'    , $this->photo() ) ;
        $this->portraits->replace( '73005' , $this->photo( 'black' ) ) ;
    }

    /**
     * Nobody has a photo elsewhere : what was asked is kept.
     *
     * @param list<string> $persons
     *
     * @return array<array-key, string>
     */
    public function addresses( array $persons ) :array
    {
        $this->asked[] = $persons ;

        return [] ;
    }

    public function testAShareGivesThePhotoOfItsUserNeverToARole() :void
    {
        $this->share() ;

        [ $status , $shares ] = $this->answer( $this->sharesController() , 'list' , '200' ) ;

        $this->assertSame( 200 , $status ) ;

        $recipients = array_column( $shares , 'recipient' ) ;

        $this->assertSame( [ [ 'user' , '12' ] , [ 'user' , '13' ] , [ 'role' , '12' ] ] , array_map( null , array_column( $recipients , 'additionalType' ) , array_column( $recipients , '_key' ) ) ) ;
        $this->assertSame( [ self::USERS . '/12/image' , null ] , self::photosOf( $recipients ) , 'the role has the key of a user, not the photo' ) ;
        $this->assertSame( [ [ '13' ] ] , $this->asked , 'one reading for the whole list' ) ;
    }

    public function testAShareMadeOrChangedGivesThePhotoToo() :void
    {
        [ $status , $made ] = $this->answer( $this->sharesController() , 'post' , '200' , [ 'recipientType' => 'user' , 'recipient' => '12' , 'role' => 'view' ] ) ;

        $this->assertSame( 201 , $status ) ;
        $this->assertSame( [ self::USERS . '/12/image' ] , self::photosOf( [ $made[ 'recipient' ] ?? null ] ) ) ;
        $this->assertIsString( $made[ '_key' ] ?? null ) ;

        [ $status , $changed ] = $this->answer( $this->sharesController() , 'patch' , $made[ '_key' ] , [ 'role' => 'contribute' ] ) ;

        $this->assertSame( 200 , $status ) ;
        $this->assertSame( [ self::USERS . '/12/image' ] , self::photosOf( [ $changed[ 'recipient' ] ?? null ] ) ) ;
    }

    public function testTheDirectoryGivesThePhotoOfTheUsersItServesOnly() :void
    {
        $found = $this->answer( $this->recipientsController() , 'list' , query : [ 'search' => 'pau' ] )[ 1 ] ;

        $this->assertSame( [ '12' , '13' , '12' ]       , array_column( $found , '_key' ) ) ;
        $this->assertSame( [ 'user' , 'user' , 'role' ] , array_column( $found , 'additionalType' ) ) ;
        $this->assertSame( [ self::USERS . '/12/image' , null ] , self::photosOf( $found ) , 'not the role' ) ;
        $this->assertSame( [ [ '13' ] ] , $this->asked ) ;

        $this->answer( $this->recipientsController() , 'list' , query : [ 'search' => 'pau' , 'limit' => '1' ] ) ;

        $this->assertSame( [ [ '13' ] ] , $this->asked , 'the second user is not served : nothing is read for her' ) ;
    }

    /**
     * @return array<string, array{ string , string , array<string, string> }>
     */
    public static function recipients() :array
    {
        return
        [
            'the shares of a folder' => [ 'sharesController'     , '200' , []                    ] ,
            'the directory'          => [ 'recipientsController' , ''    , [ 'search' => 'pau' ] ] ,
        ] ;
    }

    /**
     * The role and Paul have the same key : each is given what is his.
     *
     * @param array<string, string> $query
     */
    #[DataProvider( 'recipients' )]
    public function testARoleHasItsIconAndAUserHasNone( string $controller , string $key , array $query ) :void
    {
        $this->share() ;

        $before = $this->recipientsOf( $controller , [] , $key , $query ) ;
        $after  = $this->recipientsOf( $controller , $this->icons() , $key , $query ) ;
        $role   = array_search( 'role' , array_column( $after , 'additionalType' ) , true ) ;

        $this->assertCount( 3 , $after ) ;
        $this->assertSame( 2 , $role , 'after the users' ) ;
        $this->assertSame( [ ...$before[ 2 ] , 'icon' => self::heldShown( '42' ) ] , $after[ 2 ] ) ;
        $this->assertArrayNotHasKey( 'image' , $after[ 2 ] ) ;
        $this->assertSame( array_slice( $before , 0 , 2 ) , array_slice( $after , 0 , 2 ) , 'nothing else changes' ) ;
        $this->assertCount( 1 , $this->roles->calls , 'one reading for the whole list' ) ;
    }

    /**
     * @param array<string, string> $query
     */
    #[DataProvider( 'recipients' )]
    public function testARoleWhoseIconCannotBeReadIsStillShown( string $controller , string $key , array $query ) :void
    {
        $this->share() ;

        $this->roles->down = true ;

        $role = $this->recipientsOf( $controller , $this->icons() , $key , $query )[ 2 ] ?? [] ;

        $this->assertSame( '12' , $role[ '_key' ] ?? null ) ;
        $this->assertArrayHasKey( 'icon' , $role ) ;
        $this->assertNull( $role[ 'icon' ] ) ;
    }

    /**
     * The icon of a role out of the limit is not read.
     */
    public function testTheIconOfARoleThatIsNotServedIsNotRead() :void
    {
        $this->answer( $this->recipientsController( $this->icons() ) , 'list' , query : [ 'search' => 'pau' , 'limit' => '2' ] ) ;

        $this->assertSame( [] , $this->roles->calls ) ;
    }

    public function testTheUsersWithAccessToACatalogueHaveTheirPhoto() :void
    {
        $users = $this->answer( $this->cataloguesController() , 'access' , 'avatars' )[ 1 ][ 'users' ] ?? null ;

        $this->assertIsArray( $users ) ;
        $this->assertSame( [ '12' , '13' ] , array_column( $users , '_key' ) ) ;
        $this->assertSame( [ self::USERS . '/12/image' , null ] , self::photosOf( $users ) ) ;
        $this->assertSame( [ [ '13' ] ] , $this->asked ) ;
    }

    public function testTheUsersWhoHoldAPermissionHaveTheirPhoto() :void
    {
        $access = $this->answer( $this->permissionsController() , 'access' , 'quotes' )[ 1 ] ;
        $users  = $access[ 'users' ] ?? null ;

        $this->assertIsArray( $users ) ;
        $this->assertSame( 4 , $users[ 'total' ] ?? null ) ;
        $this->assertIsArray( $users[ 'items' ] ?? null ) ;
        $this->assertSame( array_search( '73005' , array_column( $users[ 'items' ] , '_key' ) , true ) , array_search( self::USERS . '/73005/image' , self::photosOf( $users[ 'items' ] ) , true ) , 'the photo of Léa is on her line' ) ;
        $this->assertCount( 4 , self::photosOf( $users[ 'items' ] ) ) ;
        $this->assertCount( 1 , array_filter( self::photosOf( $users[ 'items' ] ) ) ) ;
        $this->assertCount( 1 , $this->asked ) ;
        $this->assertStringNotContainsString( '"image"' , (string) json_encode( $access[ 'roles' ] ?? null ) ) ;
    }

    /**
     * Whoever may not read the users is given no list of them, and no photo is read.
     */
    public function testAListOfUsersTheCallerCannotReadIsNotMade() :void
    {
        $access = $this->answer( $this->permissionsController( [ PermissionsController::REQUIRES => [ 'users' => 'refused' ] ] ) , 'access' , 'quotes' )[ 1 ] ;

        $this->assertArrayHasKey( 'roles' , $access ) ;
        $this->assertArrayNotHasKey( 'users' , $access ) ;
        $this->assertSame( [] , $this->asked ) ;
    }

    /**
     * @return array<string, array{ string , string , string , array<string, string> }>
     */
    public static function answers() :array
    {
        return
        [
            'the shares of a folder'     => [ 'sharesController'      , 'list'   , '200'     , []                    ] ,
            'the directory'              => [ 'recipientsController'  , 'list'   , ''        , [ 'search' => 'pau' ] ] ,
            'the access of a catalogue'  => [ 'cataloguesController'  , 'access' , 'avatars' , []                    ] ,
            'the access of a permission' => [ 'permissionsController' , 'access' , 'quotes'  , []                    ] ,
        ] ;
    }

    /**
     * Without the option, an answer is what it was ; and with it, the photo is all it gains.
     *
     * @param array<string, string> $query
     */
    #[DataProvider( 'answers' )]
    public function testThePhotoIsAllAnAnswerGains( string $controller , string $method , string $key , array $query ) :void
    {
        $this->share() ;

        $without = $this->answer( $this->build( $controller ,  [ MediaRelation::PORTRAITS => null ] ) , $method , $key , query : $query ) ;

        $this->assertStringNotContainsString( '"image"' , (string) json_encode( $without ) ) ;
        $this->assertSame( [] , $this->asked ) ;

        $with = $this->answer( $this->build( $controller ) , $method , $key , query : $query ) ;

        $this->assertStringContainsString( '"image"' , (string) json_encode( $with ) ) ;
        $this->assertSame( $without , self::withoutImages( $with ) ) ;
    }

    /**
     * @param array<string, string> $query
     */
    #[DataProvider( 'answers' )]
    public function testAReadingThatFailsKeepsNothingFromBeingShown( string $controller , string $method , string $key , array $query ) :void
    {
        $this->share() ;

        $medias = $this->createStub( ListModel::class ) ;

        $medias->method( 'list' )->willThrowException( new RuntimeException( 'The database is down.' ) ) ;

        $broken  = new MediaPortraits( $this->attacher , $this->recorder() , $this->releaser() , $this->purger() , $medias , $this->catalogues , $this->users , self::USERS ) ;
        $without = $this->answer( $this->build( $controller ,  [ MediaRelation::PORTRAITS => null ] ) , $method , $key , query : $query ) ;

        $this->assertSame( $without , $this->answer( $this->build( $controller ,  [ MediaRelation::PORTRAITS => $broken ] ) , $method , $key , query : $query ) ) ;
    }

    /**
     * @param array<string, string> $query
     */
    #[DataProvider( 'answers' )]
    public function testAnOptionThatReadsNoPhotoIsRefused( string $controller , string $method , string $key , array $query ) :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        $this->answer( $this->build( $controller ,  [ MediaRelation::PORTRAITS => $this ] ) , $method , $key , query : $query ) ;
    }

    /**
     * A recipient that is no more, a record without one and a value that is no recipient are left as they are.
     */
    public function testWhatIsNoUserIsLeftAsItIs() :void
    {
        $controller = new class()
        {
            use MediaRecipientTrait ;

            /**
             * @param array<mixed> $result
             *
             * @return array<mixed>
             */
            public function shown( MediaPortraits $portraits , array $result , ?string $property = null ) :array
            {
                $this->mediaPortraits = $portraits ;

                $this->showMediaRecipients( null , $result , $property ) ;

                return $result ;
            }

            public function warning( string $message ) :void
            {
                throw new RuntimeException( $message ) ;
            }
        } ;

        $odd = [ [ 'recipient' => null ] , [ 'role' => 'view' ] , 'text' , [ 'recipient' => [ '_key' => '12' ] ] ] ;

        $this->assertSame( $odd , $controller->shown( $this->portraits , $odd , 'recipient' ) ) ;
        $this->assertSame( $odd , $controller->shown( $this->portraits , $odd ) ) ;

        $shown = $controller->shown( $this->portraits , [ 'a' => [ 'additionalType' => 'user' , '_key' => '12' ] ] ) ;

        $this->assertIsArray( $shown[ 'a' ] ?? null , 'the names of the list are kept' ) ;
        $this->assertArrayHasKey( 'image' , $shown[ 'a' ] ) ;
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    /**
     * Asks a controller, and gives the status with the result.
     *
     * @param array<string, mixed>|null $body
     * @param array<string, string>     $query
     *
     * @return array{ int , array<mixed> }
     */
    private function answer( object $controller , string $method , string $key = '' , ?array $body = null , array $query = [] ) :array
    {
        $request  = $this->request( 'GET' , '/' )->withQueryParams( $query )->withParsedBody( $body ) ;
        $response = $controller->{ $method }( $request , $this->response() , [ Arango::ID => $key ] ) ;

        $this->assertInstanceOf( Response::class , $response ) ;

        $result = self::json( $response )[ 'result' ] ?? null ;

        $this->assertIsArray( $result , (string) $response->getBody() ) ;

        return [ $response->getStatusCode() , $result ] ;
    }

    /**
     * Builds one of the four controllers, by the name of what makes it.
     *
     * @param array<string, mixed> $options
     */
    private function build( string $controller , array $options = [] ) :object
    {
        return match ( $controller )
        {
            'cataloguesController'  => $this->cataloguesController( $options ) ,
            'permissionsController' => $this->permissionsController( $options ) ,
            'recipientsController'  => $this->recipientsController( $options ) ,
            default                 => $this->sharesController( $options ) ,
        } ;
    }

    /**
     * Gives the caller every capability — but what is named `refused`.
     *
     * @template T of object
     *
     * @param T $controller
     *
     * @return T
     */
    private function allowed( object $controller ) :object
    {
        $enforcer = $this->createStub( CapabilityEnforcerInterface::class ) ;

        $enforcer->method( 'has' )->willReturn( true ) ;
        $enforcer->method( 'enforceObjectAction' )->willReturnCallback( static fn( string $user , string $object ) :bool => $object !== 'refused' ) ;

        new ReflectionProperty( $controller , 'capabilityEnforcer' )->setValue( $controller , $enforcer ) ;

        return $controller ;
    }

    /**
     * @param array<string, mixed> $options
     */
    private function cataloguesController( array $options = [] ) :MediaCataloguesController
    {
        $users = static::getStubBuilder( Edges::class )->disableOriginalConstructor()->onlyMethods( [ 'getInboundVertices' ] )->getStub() ;
        $none  = static::getStubBuilder( Edges::class )->disableOriginalConstructor()->onlyMethods( [ 'getInboundVertices' ] )->getStub() ;

        $none->method( 'getInboundVertices' )->willReturn( [] ) ;
        $users->method( 'getInboundVertices' )->willReturnCallback( static fn() :array =>
        [
            (object) [ '_key' => '12' , 'givenName' => 'Paul'  , 'familyName' => 'Martin' ] ,
            (object) [ '_key' => '13' , 'givenName' => 'Paula' , 'familyName' => 'Roux'   ] ,
        ]) ;

        $catalogues = new MediaCatalogues( new MediaPropertiesModel( MediaCatalogue::class ) , new MediaCatalogueRecordsModel() , $this->storages ) ;
        $rights     = new MediaCatalogueRights
        (
            new MediaRightsModel( [ [ '_key' => 'p1' , 'subject' => 'medias:catalogue.avatars' ] ] ) ,
            new MediaRightsModel() ,
            new MediaRightsModel() ,
            $none ,
            $none ,
            '/medias' ,
            'medias' ,
            userHasPermissions : $users
        ) ;

        $catalogues->create( 'avatars' , [ MediaCatalogue::MIME_TYPES => [ 'text/plain' ] , MediaCatalogue::MAX_BYTES => 100 ] ) ;

        return $this->allowed( new MediaCataloguesController( ControllerContainer::create() ,
        [
            Arango::MODEL                          => $this->createStub( DocumentsModel::class ) ,
            MediaCataloguesController::CATALOGUES  => $catalogues ,
            MediaCataloguesController::MEDIAS      => '/medias' ,
            MediaCataloguesController::RIGHTS      => $rights ,
            MediaCataloguesController::USERS_MODEL => $this->accounts() ,
            MediaRelation::PORTRAITS               => $this->photos() ,
            ...$options ,
        ])) ;
    }

    /**
     * @param array<string, mixed> $options
     */
    private function permissionsController( array $options = [] ) :PermissionsController
    {
        $model = static::getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods( [ 'get' ] )->getStub() ;

        $model->method( 'get' )->willReturn( (object) [ '_key' => 'quotes' , 'subject' => 'quotes:list' ] ) ;

        $controller = $this->allowed( new PermissionsController( ControllerContainer::create() ,
        [
            Arango::MODEL                  => $model ,
            PermissionsController::HOLDERS => $this->holders() ,
            MediaRelation::PORTRAITS       => $this->photos() ,
            ...$options ,
        ])) ;

        $resolver = $this->createStub( PermissionSubjectResolverInterface::class ) ;

        $resolver->method( 'resolve' )->willReturnCallback( static fn( string $subject ) :array => [ 'object' => $subject , 'action' => 'GET' ] ) ;

        new ReflectionProperty( $controller , 'permissionSubjectResolver' )->setValue( $controller , $resolver ) ;

        return $controller ;
    }

    /**
     * @param array<string, mixed> $options
     */
    private function recipientsController( array $options = [] ) :MediaShareRecipientsController
    {
        $users = $this->createStub( DocumentsModel::class ) ;
        $roles = $this->createStub( ListModel::class ) ;

        $roles->method( 'list' )->willReturn( [ (object) [ '_key' => '12' , 'name' => 'pau-sales' ] ] ) ;
        $users->method( 'list' )->willReturn
        ([
            (object) [ '_key' => '12' , 'givenName' => 'Paul'  , 'familyName' => 'Martin' , 'status' => 'active' ] ,
            (object) [ '_key' => '13' , 'givenName' => 'Paula' , 'familyName' => 'Roux'   , 'status' => 'active' ] ,
        ]) ;

        return $this->allowed( new MediaShareRecipientsController( ControllerContainer::create() ,
        [
            Arango::MODEL                               => $users ,
            MediaShareRecipientsController::CATALOGUES  => $this->catalogues ,
            MediaShareRecipientsController::ROLES       => $roles ,
            MediaShareRecipientsController::USERS_MODEL => $this->accounts() ,
            MediaRelation::PORTRAITS                    => $this->photos() ,
            ...$options ,
        ])) ;
    }

    /**
     * @param array<string, mixed> $options
     */
    private function sharesController( array $options = [] ) :MediaSharesController
    {
        return $this->allowed( new MediaSharesController( ControllerContainer::create() ,
        [
            Arango::MODEL                      => $this->createStub( DocumentsModel::class ) ,
            MediaSharesController::CATALOGUES  => $this->catalogues ,
            MediaSharesController::SHARES      => $this->shares ,
            MediaSharesController::TYPE        => 'folder' ,
            MediaSharesController::USERS_MODEL => $this->accounts() ,
            MediaRelation::PORTRAITS           => $this->photos() ,
            ...$options ,
        ])) ;
    }

    /**
     * The accounts : the caller is Léa.
     */
    private function accounts() :Documents
    {
        $users = $this->createStub( Documents::class ) ;

        $users->method( 'get' )->willReturn( (object) [ '_key' => '73005' ] ) ;

        return $users ;
    }

    /**
     * The options that show the icon of the roles.
     *
     * @return array<string, mixed>
     */
    private function icons() :array
    {
        return
        [
            MediaRelation::HELD        => [ 'icon' => [ MediaShareField::RECIPIENT => $this->roles ] ] ,
            MediaRelation::HELD_READER => $this->heldReader() ,
        ] ;
    }

    /**
     * The recipients a list gives.
     *
     * @param array<string, mixed>  $options
     * @param array<string, string> $query
     *
     * @return list<array<mixed>>
     */
    private function recipientsOf( string $controller , array $options , string $key , array $query ) :array
    {
        $result     = $this->answer( $this->build( $controller , $options ) , 'list' , $key , query : $query )[ 1 ] ;
        $recipients = $controller === 'sharesController' ? array_column( $result , 'recipient' ) : $result ;

        return array_values( array_filter( $recipients , is_array( ... ) ) ) ;
    }

    /**
     * The photos, with this test for the persons who have none.
     */
    private function photos() :MediaPortraits
    {
        return new MediaPortraits
        (
            $this->attacher ,
            $this->recorder() ,
            $this->releaser() ,
            $this->purger() ,
            $this->records ,
            $this->catalogues ,
            $this->users ,
            self::USERS ,
            fallback : $this
        ) ;
    }

    /**
     * The address of the photo of each record that has an `image`, null when it is empty.
     *
     * @param array<mixed> $records
     *
     * @return list<mixed>
     */
    private static function photosOf( array $records ) :array
    {
        $photos = [] ;

        foreach ( $records as $record )
        {
            if ( is_array( $record ) && array_key_exists( 'image' , $record ) )
            {
                $photos[] = is_array( $record[ 'image' ] ) ? ( $record[ 'image' ][ 'contentUrl' ] ?? null ) : $record[ 'image' ] ;
            }
        }

        return $photos ;
    }

    /**
     * Shares the folder « Decks » with Paul, Paula and the role `sales`.
     */
    private function share() :void
    {
        $folder = (object) [ '_key' => '200' , 'name' => 'Decks' , 'catalogue' => 'avatars' ] ;

        $this->shares->create( 'folder' , $folder , 'user' , '12' , [ 'role' => 'view' ] , '73005' ) ;
        $this->shares->create( 'folder' , $folder , 'user' , '13' , [ 'role' => 'view' ] , '73005' ) ;
        $this->shares->create( 'folder' , $folder , 'role' , '12' , [ 'role' => 'view' ] , '73005' ) ;
    }

    /**
     * Takes every `image` out of an answer.
     *
     * @param array<mixed> $answer
     *
     * @return array<mixed>
     */
    private static function withoutImages( array $answer ) :array
    {
        unset( $answer[ 'image' ] ) ;

        return array_map( static fn( mixed $value ) :mixed => is_array( $value ) ? self::withoutImages( $value ) : $value , $answer ) ;
    }
}
