<?php

namespace tests\oihana\api\medias ;

use InvalidArgumentException ;

use oihana\api\enums\RoleName ;
use oihana\api\medias\Catalogue ;
use oihana\api\medias\MediaCatalogueRights ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\models\Edges ;
use oihana\auth\enums\PermissionEffect ;
use oihana\exceptions\http\Error409 ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\MockObject\Stub ;
use PHPUnit\Framework\TestCase ;

use xyz\oihana\schema\constants\Oihana ;

/**
 * The rights a catalogue is born with : its four capabilities, written as permissions, given to the superadmin and to
 * the policies named.
 */
#[CoversClass( MediaCatalogueRights::class )]
final class MediaCatalogueRightsTest extends TestCase
{
    private MediaRightsModel $permissions ;

    private MediaRightsModel $policies ;

    /**
     * The edges written from a policy : `from → to`.
     *
     * @var list<string>
     */
    private array $policyEdges = [] ;

    private MediaRightsModel $roles ;

    /**
     * The edges written from a role : `from → to`.
     *
     * @var list<string>
     */
    private array $roleEdges = [] ;

    protected function setUp() :void
    {
        $this->permissions = new MediaRightsModel() ;
        $this->roles       = new MediaRightsModel( [ [ Schema::_KEY => 'r1' , Schema::NAME => RoleName::SUPERADMIN ] , [ Schema::_KEY => 'r2' , Schema::NAME => 'admin' ] ] ) ;
        $this->policies    = new MediaRightsModel( [ [ Schema::_KEY => 'library_readers' , Schema::NAME => 'Library readers' ] ] ) ;
    }

    /**
     * Edges that keep what they write, and refuse an edge already written.
     *
     * @param list<string> $written
     */
    private function edges( array &$written ) :Edges&Stub
    {
        $edges = $this->getStubBuilder( Edges::class )->disableOriginalConstructor()->onlyMethods( [ 'insertEdge' ] )->getStub() ;

        $edges->method( 'insertEdge' )->willReturnCallback( function( string $from , string $to ) use ( &$written ) :?object
        {
            $edge = $from . ' → ' . $to ;

            if ( in_array( $edge , $written , true ) )
            {
                throw new Error409( 'An edge already exists.' ) ;
            }

            $written[] = $edge ;

            return (object) [] ;
        }) ;

        return $edges ;
    }

    /**
     * Edges that lead to a vertex from the vertices given for it.
     *
     * @param array<string, list<object>> $vertices The vertices, by the key they lead to.
     * @param list<array<mixed>>|null      $asked    Set to the options of each reading.
     */
    private function inbound( array $vertices , ?array &$asked = null ) :Edges&Stub
    {
        $edges = $this->getStubBuilder( Edges::class )->disableOriginalConstructor()->onlyMethods( [ 'getInboundVertices' ] )->getStub() ;

        $edges->method( 'getInboundVertices' )->willReturnCallback( function( string $to , array $init = [] ) use ( $vertices , &$asked ) :array
        {
            $asked[] = $init ;

            return $vertices[ $to ] ?? [] ;
        }) ;

        return $edges ;
    }

    /**
     * Edges that keep what they write, refuse an edge already written, and lead back to the vertices they were written
     * from.
     *
     * @param list<string> $written
     */
    private function linked( array &$written ) :Edges&Stub
    {
        $edges = $this->getStubBuilder( Edges::class )->disableOriginalConstructor()->onlyMethods( [ 'insertEdge' , 'getInboundVertices' ] )->getStub() ;

        $edges->method( 'insertEdge' )->willReturnCallback( function( string $from , string $to ) use ( &$written ) :?object
        {
            $edge = $from . ' → ' . $to ;

            if ( in_array( $edge , $written , true ) )
            {
                throw new Error409( 'An edge already exists.' ) ;
            }

            $written[] = $edge ;

            return (object) [] ;
        }) ;

        $edges->method( 'getInboundVertices' )->willReturnCallback( function( string $to ) use ( &$written ) :array
        {
            $vertices = [] ;

            foreach ( $written as $edge )
            {
                [ $from , $vertex ] = explode( ' → ' , $edge ) ;

                if ( $vertex === $to )
                {
                    $vertices[] = (object) [ Schema::_KEY => $from ] ;
                }
            }

            return $vertices ;
        }) ;

        return $edges ;
    }

    /**
     * Rights whose role edges are read back, given to the superadmin and the admin.
     *
     * @param array<string, list<string>> $byCatalogue The roles of the catalogues that have their own.
     */
    private function readRights( array $byCatalogue = [] ) :MediaCatalogueRights
    {
        return new MediaCatalogueRights
        (
            $this->permissions ,
            $this->roles ,
            $this->policies ,
            $this->linked( $this->roleEdges ) ,
            $this->edges( $this->policyEdges ) ,
            '/medias' ,
            'medias' ,
            [ RoleName::SUPERADMIN , 'admin' ] ,
            givenToByCatalogue : $byCatalogue
        ) ;
    }

    private function rights() :MediaCatalogueRights
    {
        return new MediaCatalogueRights
        (
            $this->permissions ,
            $this->roles ,
            $this->policies ,
            $this->edges( $this->roleEdges ) ,
            $this->edges( $this->policyEdges ) ,
            '/medias' ,
            'medias'
        ) ;
    }

    private static function posters() :Catalogue
    {
        return new Catalogue( 'posters' , 'posters' , [ 'image/webp' ] , 1024 , public : true , maxPixels : 1000000 , alternateName : [ 'fr' => 'Affiches' , 'en' => 'Posters' ] ) ;
    }

    public function testTheSubjectsACatalogueIsGivenLeaveOutPublishingWhenItIsNotPublic() :void
    {
        $rights = $this->rights() ;

        $this->assertSame( $rights->subjects( 'posters' ) , $rights->given( self::posters() ) ) ;
        $this->assertSame
        (
            [ 'catalogue' => 'medias:catalogue.notes' , 'upload' => 'medias:upload.notes' , 'manage' => 'medias:manage.notes' ] ,
            $rights->given( new Catalogue( 'notes' , 'notes' , [ 'text/plain' ] , 100 ) )
        ) ;
    }

    public function testACatalogueThatIsNotPublicGetsNoCapabilityToPublishUntilItIs() :void
    {
        $rights = $this->rights() ;
        $notes  = new Catalogue( 'notes' , 'notes' , [ 'text/plain' ] , 100 ) ;

        $this->assertSame( [ 'medias:catalogue.notes' , 'medias:upload.notes' , 'medias:manage.notes' ] , $rights->grant( $notes ) ) ;

        $notes = new Catalogue( 'notes' , 'notes' , [ 'text/plain' ] , 100 , public : true ) ;

        $this->assertSame( [ 'medias:publish.notes' ] , $rights->grant( $notes ) , 'granted again once public : the one missing' ) ;
    }

    public function testTheFourCapabilitiesAreWrittenAsTheSeedWritesThem() :void
    {
        $written = $this->rights()->grant( self::posters() ) ;

        $this->assertSame( [ 'medias:catalogue.posters' , 'medias:upload.posters' , 'medias:manage.posters' , 'medias:publish.posters' ] , $written ) ;

        $permission = $this->permissions->documents[ 0 ] ;

        $this->assertSame( 'medias:catalogue.posters'  , $permission[ Oihana::SUBJECT ] ) ;
        $this->assertSame( '/medias'                   , $permission[ Oihana::OBJECT ] ) ;
        $this->assertSame( 'PARAM:catalogue.posters'   , $permission[ Oihana::ACTION ] ) ;
        $this->assertSame( PermissionEffect::ALLOW     , $permission[ Oihana::EFFECT ] ) ;
        $this->assertSame( 'Lire les médias du catalogue « Affiches »' , $permission[ Oihana::DESCRIPTION ][ 'fr' ] ) ;
        $this->assertSame( 'Read the media of the catalogue "Posters"' , $permission[ Oihana::DESCRIPTION ][ 'en' ] ) ;
        $this->assertSame( 'PARAM:publish.posters'     , $this->permissions->documents[ 3 ][ Oihana::ACTION ] ) ;
    }

    public function testANewCatalogueGoesToEveryRoleNamed() :void
    {
        $rights = new MediaCatalogueRights
        (
            $this->permissions ,
            $this->roles ,
            $this->policies ,
            $this->edges( $this->roleEdges ) ,
            $this->edges( $this->policyEdges ) ,
            '/medias' ,
            'medias' ,
            [ RoleName::SUPERADMIN , RoleName::ADMIN ]
        ) ;

        $this->assertSame( [ 'r1' , 'r2' ] , $rights->check( 'posters' ) ) ;

        $rights->grant( self::posters() ) ;

        $this->assertSame( [ 'r1 → p1' , 'r2 → p1' , 'r1 → p2' , 'r2 → p2' , 'r1 → p3' , 'r2 → p3' , 'r1 → p4' , 'r2 → p4' ] , $this->roleEdges ) ;
    }

    /**
     * The logos change the whole application : they are of the superadmin alone, though the other catalogues go to the admin too.
     */
    public function testACatalogueMayBeGivenToRolesOfItsOwn() :void
    {
        $rights = new MediaCatalogueRights
        (
            $this->permissions ,
            $this->roles ,
            $this->policies ,
            $this->edges( $this->roleEdges ) ,
            $this->edges( $this->policyEdges ) ,
            '/medias' ,
            'medias' ,
            [ RoleName::SUPERADMIN , RoleName::ADMIN ] ,
            givenToByCatalogue : [ 'logos' => [ RoleName::SUPERADMIN ] ]
        ) ;

        $this->assertSame( [ 'r1' ]        , $rights->check( 'logos'   ) ) ;
        $this->assertSame( [ 'r1' , 'r2' ] , $rights->check( 'posters' ) , 'the others keep the roles of every catalogue' ) ;

        $rights->grant( new Catalogue( 'logos' , 'Logos' , [ 'image/webp' ] , 1024 , maxPixels : 1000000 ) ) ;

        $this->assertSame( [ 'r1 → p1' , 'r1 → p2' , 'r1 → p3' ] , $this->roleEdges ) ;
    }

    public function testNothingIsWrittenWhenARoleNamedIsMissing() :void
    {
        $rights = new MediaCatalogueRights( $this->permissions , $this->roles , $this->policies , $this->edges( $this->roleEdges ) , $this->edges( $this->policyEdges ) , '/medias' , 'medias' , [ RoleName::SUPERADMIN , 'editor' ] ) ;

        try
        {
            $rights->grant( self::posters() ) ;
            $this->fail( 'The grant should be refused.' ) ;
        }
        catch ( InvalidArgumentException $exception )
        {
            $this->assertStringContainsString( '"editor"' , $exception->getMessage() ) ;
            $this->assertSame( [] , $this->permissions->documents ) ;
            $this->assertSame( [] , $this->roleEdges ) ;
        }
    }

    public function testHoldersReadsWhoHoldsTheCapabilitiesOfACatalogue() :void
    {
        $this->permissions = new MediaRightsModel
        ([
            [ Schema::_KEY => 'p1' , Oihana::SUBJECT => 'medias:catalogue.posters' ] ,
            [ Schema::_KEY => 'p2' , Oihana::SUBJECT => 'medias:upload.posters'    ] ,
            [ Schema::_KEY => 'p3' , Oihana::SUBJECT => 'medias:manage.posters'    ] ,
        ]) ;

        $superadmin = (object) [ Schema::_KEY => 'r1' , Schema::NAME => 'superadmin' , Schema::IDENTIFIER => 'role_r1' ] ;
        $seller     = (object) [ Schema::_KEY => 'r7' , Schema::NAME => 'seller' , Schema::ALTERNATE_NAME => [ 'fr' => 'Vendeur' , 'en' => 'Seller' ] , Schema::COLOR => '#F97316' ] ;
        $readers    = (object) [ Schema::_KEY => 'library_readers' , Schema::NAME => 'Library readers' , Schema::COLOR => '#0EA5E9' ] ;
        $alice      = (object) [ Schema::_KEY => 'u9' , Oihana::GIVEN_NAME => 'Alice' , Oihana::FAMILY_NAME => 'Martin' , Oihana::EMAIL => 'alice@example.org' , 'password' => 'never read' ] ;
        $kiosk      = (object) [ Schema::_KEY => 's3' , Schema::NAME => 'Kiosk' ] ;
        $scanner    = (object) [ Schema::_KEY => 's4' , Schema::NAME => 'Scanner' ] ;

        $rights = new MediaCatalogueRights
        (
            $this->permissions ,
            $this->roles ,
            $this->policies ,
            $this->inbound( [ 'p1' => [ $superadmin , $seller ] , 'p2' => [ $superadmin , $seller ] , 'p3' => [ $superadmin ] ] ) ,
            $this->inbound( [ 'p1' => [ $readers ] ] ) ,
            '/medias' ,
            'medias' ,
            userHasPermissions    : $this->inbound( [ 'p3' => [ $alice ] ] ) ,
            serviceHasPermissions : $this->inbound( [ 'p2' => [ $scanner ] ] ) ,
            serviceHasPolicies    : $this->inbound( [ 'library_readers' => [ $kiosk ] ] ) ,
        ) ;

        $holders = $rights->holders( self::posters() , fn( object $role ) :bool => ( $role->{ Schema::IDENTIFIER } ?? null ) === 'role_r1' ) ;

        $this->assertSame
        (
            [
                'catalogue'   => 'posters' ,
                'permissions' => [ 'catalogue' => 'p1' , 'upload' => 'p2' , 'manage' => 'p3' , 'publish' => null ] ,
                'roles'       =>
                [
                    [ '_key' => 'r7' , 'name' => 'seller'     , 'alternateName' => [ 'fr' => 'Vendeur' , 'en' => 'Seller' ] , 'color' => '#F97316' , 'rights' => [ 'catalogue' , 'upload' ]           , 'blocked' => true  ] ,
                    [ '_key' => 'r1' , 'name' => 'superadmin' , 'alternateName' => null                                       , 'color' => null      , 'rights' => [ 'catalogue' , 'upload' , 'manage' ] , 'blocked' => false ] ,
                ] ,
                'policies'    =>
                [
                    [ '_key' => 'library_readers' , 'name' => 'Library readers' , 'color' => '#0EA5E9' , 'rights' => [ 'catalogue' ] , 'services' => [ [ '_key' => 's3' , 'name' => 'Kiosk' ] ] ] ,
                ] ,
                'users'       => [ [ '_key' => 'u9' , 'givenName' => 'Alice' , 'familyName' => 'Martin' , 'email' => 'alice@example.org' , 'rights' => [ 'manage' ] ] ] ,
                'services'    => [ [ '_key' => 's4' , 'name' => 'Scanner' , 'rights' => [ 'upload' ] ] ] ,
            ] ,
            $holders
        ) ;
    }

    public function testTheHoldersAreReadOutsideOfTheirModelWithWhatIsShownOnly() :void
    {
        $this->permissions = new MediaRightsModel( [ [ Schema::_KEY => 'p1' , Oihana::SUBJECT => 'medias:catalogue.posters' ] ] ) ;

        $rights = new MediaCatalogueRights
        (
            $this->permissions ,
            $this->roles ,
            $this->policies ,
            $this->inbound( [] ) ,
            $this->inbound( [] ) ,
            '/medias' ,
            'medias' ,
            userHasPermissions : $this->inbound( [] , $asked ) ,
        ) ;

        $rights->holders( self::posters() ) ;

        $this->assertSame( [ [ AQL::RAW => true , AQL::RETURN => 'KEEP(vertex,"_key","identifier","givenName","familyName","email")' ] ] , $asked ) ;
    }

    public function testHoldersWithoutTheEdgesOfUsersAndServicesNorTheQuestionOfTheLibrary() :void
    {
        $this->permissions = new MediaRightsModel( [ [ Schema::_KEY => 'p1' , Oihana::SUBJECT => 'medias:catalogue.posters' ] ] ) ;

        $seller = (object) [ Schema::_KEY => 'r7' , Schema::NAME => 'seller' ] ;
        $rights = new MediaCatalogueRights( $this->permissions , $this->roles , $this->policies , $this->inbound( [ 'p1' => [ $seller ] ] ) , $this->inbound( [] ) , '/medias' , 'medias' ) ;

        $holders = $rights->holders( self::posters() ) ;

        $this->assertSame( [ [ '_key' => 'r7' , 'name' => 'seller' , 'alternateName' => null , 'color' => null , 'rights' => [ 'catalogue' ] , 'blocked' => false ] ] , $holders[ 'roles' ] , 'never blocked when nobody asks' ) ;
        $this->assertSame( [] , $holders[ 'policies' ] ) ;
        $this->assertSame( [] , $holders[ 'users' ] ) ;
        $this->assertSame( [] , $holders[ 'services' ] ) ;
        $this->assertSame( [ 'catalogue' => null , 'upload' => null , 'manage' => null , 'publish' => null ] , $rights->holders( new Catalogue( 'videos' , 'videos' , [ 'video/mp4' ] , 100 , public : true ) )[ 'permissions' ] , 'a catalogue without rights' ) ;
    }

    public function testTheCapabilityThatPublishesOfACatalogueNotPublicIsNeitherReadNorHeld() :void
    {
        $this->permissions = new MediaRightsModel
        ([
            [ Schema::_KEY => 'p1' , Oihana::SUBJECT => 'medias:catalogue.posters' ] ,
            [ Schema::_KEY => 'p4' , Oihana::SUBJECT => 'medias:publish.posters'   ] ,
        ]) ;

        $seller = (object) [ Schema::_KEY => 'r7' , Schema::NAME => 'seller' ] ;
        $agency = (object) [ Schema::_KEY => 'agency' , Schema::NAME => 'Agency' ] ;

        $rights = new MediaCatalogueRights
        (
            $this->permissions ,
            $this->roles ,
            $this->policies ,
            $this->inbound( [ 'p1' => [ $seller ] , 'p4' => [ $seller ] ] ) ,
            $this->inbound( [ 'p4' => [ $agency ] ] ) ,
            '/medias' ,
            'medias'
        ) ;

        $closed = $rights->holders( new Catalogue( 'posters' , 'posters' , [ 'image/webp' ] , 1024 , maxPixels : 1000000 ) ) ;

        $this->assertSame( [ 'catalogue' => 'p1' , 'upload' => null , 'manage' => null , 'publish' => null ] , $closed[ 'permissions' ] , 'the permission left is not served' ) ;
        $this->assertSame( [ [ '_key' => 'r7' , 'name' => 'seller' , 'alternateName' => null , 'color' => null , 'rights' => [ 'catalogue' ] , 'blocked' => false ] ] , $closed[ 'roles' ] ) ;
        $this->assertSame( [] , $closed[ 'policies' ] , 'a policy that held only the capability that publishes is gone' ) ;

        $open = $rights->holders( self::posters() ) ;

        $this->assertSame( [ 'catalogue' => 'p1' , 'upload' => null , 'manage' => null , 'publish' => 'p4' ] , $open[ 'permissions' ] , 'public : read as before' ) ;
        $this->assertSame( [ [ '_key' => 'r7' , 'name' => 'seller' , 'alternateName' => null , 'color' => null , 'rights' => [ 'catalogue' , 'publish' ] , 'blocked' => false ] ] , $open[ 'roles' ] ) ;
        $this->assertSame( [ [ '_key' => 'agency' , 'name' => 'Agency' , 'color' => null , 'rights' => [ 'publish' ] , 'services' => [] ] ] , $open[ 'policies' ] ) ;
    }

    public function testTheyAreGivenToTheSuperadminAndToThePoliciesNamed() :void
    {
        $this->rights()->grant( self::posters() , [ 'library_readers' ] ) ;

        $this->assertSame( [ 'r1 → p1' , 'r1 → p2' , 'r1 → p3' , 'r1 → p4' ] , $this->roleEdges ) ;
        $this->assertSame( [ 'library_readers → p1' , 'library_readers → p2' , 'library_readers → p3' , 'library_readers → p4' ] , $this->policyEdges ) ;
    }

    public function testGrantingTwiceChangesNothing() :void
    {
        $rights = $this->rights() ;

        $rights->grant( self::posters() ) ;

        $this->assertSame( [] , $rights->grant( self::posters() ) ) ;
        $this->assertCount( 4 , $this->permissions->documents ) ;
        $this->assertCount( 4 , $this->roleEdges ) ;
    }

    public function testAPermissionAlreadyThereIsKeptAndGiven() :void
    {
        $this->permissions->documents[] = [ Schema::_KEY => 'seeded' , Oihana::SUBJECT => 'medias:upload.posters' , Oihana::DESCRIPTION => 'Sent by hand' ] ;

        $written = $this->rights()->grant( self::posters() ) ;

        $this->assertNotContains( 'medias:upload.posters' , $written ) ;
        $this->assertSame( 'Sent by hand' , $this->permissions->documents[ 0 ][ Oihana::DESCRIPTION ] ) ;
        $this->assertContains( 'r1 → seeded' , $this->roleEdges ) ;
    }

    public function testNothingIsWrittenWithoutTheRole() :void
    {
        $this->roles = new MediaRightsModel() ;

        try
        {
            $this->rights()->grant( self::posters() ) ;
            $this->fail( 'The grant should be refused.' ) ;
        }
        catch ( InvalidArgumentException $exception )
        {
            $this->assertStringContainsString( RoleName::SUPERADMIN , $exception->getMessage() ) ;
            $this->assertSame( [] , $this->permissions->documents ) ;
        }
    }

    public function testNothingIsWrittenForAPolicyThatIsNotThere() :void
    {
        try
        {
            $this->rights()->grant( self::posters() , [ 'library_readers' , 'everyone' ] ) ;
            $this->fail( 'The grant should be refused.' ) ;
        }
        catch ( InvalidArgumentException $exception )
        {
            $this->assertStringContainsString( '"everyone"' , $exception->getMessage() ) ;
            $this->assertSame( [] , $this->permissions->documents ) ;
        }
    }

    public function testACatalogueWithoutLabelIsDescribedByItsName() :void
    {
        $this->rights()->grant( new Catalogue( 'notes' , 'notes' , [ 'text/plain' ] , 100 ) ) ;

        $this->assertSame( 'Envoyer des fichiers dans le catalogue « notes »' , $this->permissions->documents[ 1 ][ Oihana::DESCRIPTION ][ 'fr' ] ) ;
    }

    public function testTheSubjectsOfACatalogue() :void
    {
        $this->assertSame
        (
            [ 'catalogue' => 'medias:catalogue.posters' , 'upload' => 'medias:upload.posters' , 'manage' => 'medias:manage.posters' , 'publish' => 'medias:publish.posters' ] ,
            $this->rights()->subjects( 'posters' )
        ) ;
    }

    public function testRevokeRemovesTheCapabilitiesAndTheirEdges() :void
    {
        $removed = [] ;

        $edges = $this->getStubBuilder( Edges::class )->disableOriginalConstructor()->onlyMethods( [ 'insertEdge' , 'deleteEdgeTo' ] )->getStub() ;

        $edges->method( 'insertEdge' )->willReturn( (object) [] ) ;
        $edges->method( 'deleteEdgeTo' )->willReturnCallback( function( string $to ) use ( &$removed ) :?object
        {
            $removed[] = $to ;
            return null ;
        }) ;

        $rights = new MediaCatalogueRights( $this->permissions , $this->roles , $this->policies , $edges , $edges , '/medias' , 'medias' , userHasPermissions : $edges , serviceHasPermissions : $edges ) ;

        $rights->grant( self::posters() ) ;
        $this->permissions->insert( [ 'doc' => [ Oihana::SUBJECT => 'medias:catalogue.notes' ] ] ) ;

        $this->assertSame( [ 'medias:catalogue.posters' , 'medias:upload.posters' , 'medias:manage.posters' , 'medias:publish.posters' ] , $rights->revoke( 'posters' ) ) ;
        $this->assertSame( [ 'medias:catalogue.notes' ] , array_column( $this->permissions->documents , Oihana::SUBJECT ) , 'the other catalogues keep theirs' ) ;
        $this->assertSame( [ 'p1' , 'p1' , 'p1' , 'p1' , 'p2' , 'p2' , 'p2' , 'p2' , 'p3' , 'p3' , 'p3' , 'p3' , 'p4' , 'p4' , 'p4' , 'p4' ] , $removed , 'the edges of the role, the policies, the users and the services' ) ;
        $this->assertSame( [] , $rights->revoke( 'posters' ) , 'twice : nothing left' ) ;
    }

    public function testWithdrawRemovesTheCapabilitiesACatalogueNoLongerReceives() :void
    {
        $removed = [] ;

        $edges = $this->getStubBuilder( Edges::class )->disableOriginalConstructor()->onlyMethods( [ 'insertEdge' , 'deleteEdgeTo' ] )->getStub() ;

        $edges->method( 'insertEdge' )->willReturn( (object) [] ) ;
        $edges->method( 'deleteEdgeTo' )->willReturnCallback( function( string $to ) use ( &$removed ) :?object
        {
            $removed[] = $to ;
            return null ;
        }) ;

        $rights = new MediaCatalogueRights( $this->permissions , $this->roles , $this->policies , $edges , $edges , '/medias' , 'medias' , userHasPermissions : $edges , serviceHasPermissions : $edges ) ;
        $closed = new Catalogue( 'posters' , 'posters' , [ 'image/webp' ] , 1024 , maxPixels : 1000000 ) ;

        $rights->grant( self::posters() ) ;

        $this->assertSame( [] , $rights->withdraw( self::posters() ) , 'public : nothing to take away' ) ;
        $this->assertSame( [] , $removed ) ;

        $this->assertSame( [ 'medias:publish.posters' ] , $rights->withdraw( $closed ) ) ;
        $this->assertSame( [ 'medias:catalogue.posters' , 'medias:upload.posters' , 'medias:manage.posters' ] , array_column( $this->permissions->documents , Oihana::SUBJECT ) , 'the other capabilities stay' ) ;
        $this->assertSame( [ 'p4' , 'p4' , 'p4' , 'p4' ] , $removed , 'the edges of the role, the policies, the users and the services' ) ;
        $this->assertSame( [] , $rights->withdraw( $closed ) , 'twice : nothing left' ) ;
    }

    public function testPublishGivesOnlyTheCapabilityThatPublishesToTheRolesThatReadTheCatalogue() :void
    {
        $rights = $this->readRights() ;
        $closed = new Catalogue( 'posters' , 'posters' , [ 'image/webp' ] , 1024 , maxPixels : 1000000 ) ;

        $rights->grant( $closed , [ 'library_readers' ] ) ;

        $this->roleEdges = array_values( array_filter( $this->roleEdges , fn( string $edge ) :bool => !str_starts_with( $edge , 'r2 → ' ) ) ) ;
        $before          = $this->roleEdges ;
        $policies        = $this->policyEdges ;

        $this->assertSame( [ RoleName::SUPERADMIN ] , $rights->publish( self::posters() ) , 'the admin no longer reads it' ) ;
        $this->assertSame( [ ...$before , 'r1 → p4' ] , $this->roleEdges , 'the capability that publishes, and nothing else' ) ;
        $this->assertSame( $policies , $this->policyEdges , 'no policy is given it' ) ;
        $this->assertSame( 'medias:publish.posters' , $this->permissions->documents[ 3 ][ Oihana::SUBJECT ] ) ;
        $this->assertSame( 'Publier les médias du catalogue « Affiches » : lus sans jeton' , $this->permissions->documents[ 3 ][ Oihana::DESCRIPTION ][ 'fr' ] ) ;
    }

    public function testPublishGivesItToEveryRoleOfTheRightsThatReadsTheCatalogue() :void
    {
        $rights = $this->readRights() ;

        $rights->grant( new Catalogue( 'posters' , 'posters' , [ 'image/webp' ] , 1024 , maxPixels : 1000000 ) ) ;

        $this->assertSame( [ RoleName::SUPERADMIN , 'admin' ] , $rights->publish( self::posters() ) ) ;
        $this->assertContains( 'r2 → p4' , $this->roleEdges ) ;
    }

    /**
     * A catalogue with roles of its own, made public, is published by them alone — even when another role reads it.
     */
    public function testPublishGivesItToTheRolesOfTheCatalogueAlone() :void
    {
        $this->readRights()->grant( new Catalogue( 'posters' , 'posters' , [ 'image/webp' ] , 1024 , maxPixels : 1000000 ) ) ;

        $this->assertContains( 'r2 → p1' , $this->roleEdges , 'the admin reads it' ) ;
        $this->assertSame( [ RoleName::SUPERADMIN ] , $this->readRights( [ 'posters' => [ RoleName::SUPERADMIN ] ] )->publish( self::posters() ) ) ;
        $this->assertNotContains( 'r2 → p4' , $this->roleEdges ) ;
    }

    public function testPublishWritesNothingForACatalogueThatIsNotPublic() :void
    {
        $rights = $this->readRights() ;
        $closed = new Catalogue( 'posters' , 'posters' , [ 'image/webp' ] , 1024 , maxPixels : 1000000 ) ;

        $rights->grant( $closed ) ;

        $this->assertSame( [] , $rights->publish( $closed ) ) ;
        $this->assertCount( 3 , $this->permissions->documents ) ;
        $this->assertCount( 6 , $this->roleEdges ) ;
    }

    public function testPublishTwiceChangesNothing() :void
    {
        $rights = $this->readRights() ;

        $rights->grant( new Catalogue( 'posters' , 'posters' , [ 'image/webp' ] , 1024 , maxPixels : 1000000 ) ) ;
        $rights->publish( self::posters() ) ;

        $edges = $this->roleEdges ;

        $this->assertSame( [ RoleName::SUPERADMIN , 'admin' ] , $rights->publish( self::posters() ) ) ;
        $this->assertSame( $edges , $this->roleEdges ) ;
        $this->assertCount( 4 , $this->permissions->documents ) ;
    }

    public function testPublishKeepsAPermissionAlreadyThereAndGivesItToNoRoleThatReadsNothing() :void
    {
        $this->permissions->documents[] = [ Schema::_KEY => 'seeded' , Oihana::SUBJECT => 'medias:publish.posters' , Oihana::DESCRIPTION => 'Sent by hand' ] ;

        $this->assertSame( [] , $this->readRights()->publish( self::posters() ) , 'no role reads the catalogue' ) ;
        $this->assertSame( 'Sent by hand' , $this->permissions->documents[ 0 ][ Oihana::DESCRIPTION ] ) ;
        $this->assertCount( 1 , $this->permissions->documents ) ;
        $this->assertSame( [] , $this->roleEdges ) ;
    }

    public function testPublishIsRefusedWithoutARoleOfTheRights() :void
    {
        $this->roles = new MediaRightsModel( [ [ Schema::_KEY => 'r1' , Schema::NAME => RoleName::SUPERADMIN ] ] ) ;

        $this->expectException( InvalidArgumentException::class ) ;

        $this->readRights()->publish( self::posters() ) ;
    }
}
