<?php

namespace tests\oihana\api\medias ;

use InvalidArgumentException ;

use oihana\api\enums\RoleName ;
use oihana\api\medias\Catalogue ;
use oihana\api\medias\MediaCatalogueRights ;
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

        $rights = new MediaCatalogueRights( $this->permissions , $this->roles , $this->policies , $edges , $edges , '/medias' , 'medias' ) ;

        $rights->grant( self::posters() ) ;
        $this->permissions->insert( [ 'doc' => [ Oihana::SUBJECT => 'medias:catalogue.notes' ] ] ) ;

        $this->assertSame( [ 'medias:catalogue.posters' , 'medias:upload.posters' , 'medias:manage.posters' , 'medias:publish.posters' ] , $rights->revoke( 'posters' ) ) ;
        $this->assertSame( [ 'medias:catalogue.notes' ] , array_column( $this->permissions->documents , Oihana::SUBJECT ) , 'the other catalogues keep theirs' ) ;
        $this->assertSame( [ 'p1' , 'p1' , 'p2' , 'p2' , 'p3' , 'p3' , 'p4' , 'p4' ] , $removed , 'the edges of the role and of the policies' ) ;
        $this->assertSame( [] , $rights->revoke( 'posters' ) , 'twice : nothing left' ) ;
    }
}
