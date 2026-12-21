<?php

namespace tests\oihana\api\medias ;

use oihana\api\medias\Catalogues ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\MediaClosedFolders ;
use oihana\api\medias\MediaDoctor ;
use oihana\api\medias\MediaFolders ;
use oihana\api\medias\MediaShares ;
use oihana\api\medias\Storages ;
use oihana\arango\enums\Arango ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

/**
 * Tests of {@see MediaClosedFolders} : who is in charge of a closed folder, and the alert when nobody is. Its list and its
 * emptying are tested with the controller.
 *
 * The closed folder « Contracts » (100). The user Paul (4711) is active, Zoe (4713) is disabled.
 *
 * @package tests\oihana\api\medias
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaClosedFolders::class )]
#[CoversClass( MediaDoctor::class )]
#[CoversClass( MediaShares::class )]
final class MediaClosedFoldersTest extends TestCase
{
    private MediaSharesModel $edges ;

    private MediaFoldersModel $folders ;

    protected function setUp() :void
    {
        $this->folders = new MediaFoldersModel() ;
        $this->edges   = new MediaSharesModel() ;

        $key = $this->folders->add( 'Contracts' , 'posters' ) ;

        $this->folders->update( [ 'value' => $key , 'doc' => [ MediaProp::CLOSED => true , MediaProp::CLOSED_IN => $key ] ] ) ;
    }

    private function closed() :MediaClosedFolders
    {
        $shares = new MediaShares
        (
            $this->edges ,
            [
                'folder' => $this->folders ,
                'media'  => new MediaShareEndsModel() ,
                'user'   => new MediaShareEndsModel( [ '4711' => [ 'givenName' => 'Paul' , 'status' => 'active' ] , '4713' => [ 'givenName' => 'Zoe' , 'status' => 'disabled' ] ] ) ,
                'role'   => new MediaShareEndsModel( [ 'sellers' => [ 'name' => 'Sellers' ] ] ) ,
            ] ,
            [ 'folder' => 'medias_folders' , 'media' => 'medias' , 'user' => 'users' , 'role' => 'roles' ] ,
            new MediaShareEndsModel() ,
            static fn() :string => '2027-01-12T08:00:00.000Z'
        ) ;

        return new MediaClosedFolders( new MediaFolders( $this->folders , new MediaRecordsModel() ) , $shares , new Catalogues( [] ) ) ;
    }

    /**
     * Gives a share of the folder.
     */
    private function give( string $to , string $role , ?string $expires = null ) :void
    {
        $this->edges->insert( [ Arango::DOC => [ Schema::_FROM => 'medias_folders/100' , Schema::_TO => $to , 'role' => $role , 'expires' => $expires ] ] ) ;
    }

    /**
     * @return array<string, array{string, string, ?string, int}>
     */
    public static function shares() :array
    {
        return
        [
            'an active user who manages'   => [ 'users/4711'    , 'manage' , null                       , 1 ] ,
            'until later'                  => [ 'users/4711'    , 'manage' , '2027-02-01T00:00:00.000Z' , 1 ] ,
            'ended'                        => [ 'users/4711'    , 'manage' , '2027-01-01T00:00:00.000Z' , 0 ] ,
            'a user who only changes it'   => [ 'users/4711'    , 'contribute' , null                       , 0 ] ,
            'a disabled user'              => [ 'users/4713'    , 'manage' , null                       , 0 ] ,
            'a user who is gone'           => [ 'users/9999'    , 'manage' , null                       , 0 ] ,
            'a role'                       => [ 'roles/sellers' , 'manage' , null                       , 0 ] ,
        ] ;
    }

    #[DataProvider( 'shares' )]
    public function testWhoIsInChargeOfAClosedFolder( string $to , string $role , ?string $expires , int $managers ) :void
    {
        $this->give( $to , $role , $expires ) ;

        $closed = $this->closed() ;

        $this->assertCount( $managers , $closed->managersOf( '100' ) ) ;
        $this->assertSame( $managers , $closed->find( '100' )->managers ?? null ) ;
        $this->assertCount( 1 - $managers , $closed->orphans() ) ;
    }

    public function testNoClosedFolderAsksNothingMore() :void
    {
        $this->folders->folders = [] ;

        $this->assertSame( [] , $this->closed()->all() ) ;
        $this->assertNull( $this->closed()->find( '100' ) ) ;
    }

    public function testAClosedFolderNobodyManagesIsAnAlert() :void
    {
        $doctor    = new MediaDoctor( new Catalogues( [] ) , new Storages( [] ) , new MediaDoctorModel() , closed : $this->closed() ) ;
        $diagnosis = $doctor->diagnose() ;

        $this->assertSame( [ '100' ] , array_column( $diagnosis->unmanaged ?? [] , Schema::_KEY ) ) ;
        $this->assertSame( [ '1 closed folder(s) nobody manages any longer : name someone.' ] , $doctor->alerts( $diagnosis ) ) ;

        $this->give( 'users/4711' , 'manage' ) ;

        $this->assertSame( [] , $doctor->alerts( $doctor->diagnose() ) ) ;
        $this->assertNull( new MediaDoctor( new Catalogues( [] ) , new Storages( [] ) , new MediaDoctorModel() )->diagnose()->unmanaged , 'without them, not looked for' ) ;
    }
}
