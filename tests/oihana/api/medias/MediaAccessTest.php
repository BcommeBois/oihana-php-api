<?php

namespace tests\oihana\api\medias ;

use oihana\api\medias\MediaAccess ;
use oihana\api\medias\MediaShareGrant ;
use oihana\api\medias\MediaShareRights ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

/**
 * Tests of {@see MediaAccess} : the table of what each source opens, line by line.
 *
 * The fixture : the path `Clients` (10) › `Dupont` (20) › `Photos` (30) ; `Dupont` is shared with the caller, 73005.
 *
 * @package tests\oihana\api\medias
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaAccess::class )]
final class MediaAccessTest extends TestCase
{
    private const string ME = '73005' ;

    private const string OTHER = '73006' ;

    /**
     * The sources of a media, and what each opens : updates, leaves, purges, transfers, credits, ceiling.
     *
     * @return array<string, array{0: list<MediaShareGrant>, 1: array<string, mixed>, 2: bool, 3: bool, 4: bool, 5: bool, 6: bool, 7: string|null}>
     */
    public static function media() :array
    {
        $his = [ 'owner' => self::OTHER , 'author' => self::OTHER ] ;

        return
        [
            'nothing'                       => [ []                                                      , $his                                   , false , false , false , false , false , null ] ,
            'view'                          => [ [ new MediaShareGrant( 'view' ) ]                       , $his                                   , false , false , false , false , false , null ] ,
            'contribute, of another'        => [ [ new MediaShareGrant( 'contribute' ) ]                 , $his                                   , false , false , false , false , false , null ] ,
            'contribute, his own'           => [ [ new MediaShareGrant( 'contribute' ) ]                 , [ 'owner' => self::ME ]                , true  , true  , true  , false , true  , 'view' ] ,
            'contribute, all files'         => [ [ new MediaShareGrant( 'contribute' , true ) ]          , $his                                   , true  , true  , false , false , false , null ] ,
            'contribute, shares in turn'    => [ [ new MediaShareGrant( 'contribute' , false , true ) ]  , $his                                   , false , false , false , false , false , 'contribute' ] ,
            'manage'                        => [ [ new MediaShareGrant( 'manage' ) ]                     , $his                                   , true  , true  , true  , true  , true  , 'manage' ] ,
            'the strongest of two'          => [ [ new MediaShareGrant( 'manage' ) , new MediaShareGrant( 'view' ) ] , $his                       , true  , true  , true  , true  , true  , 'manage' ] ,
            'the owner, no share'           => [ []                                                      , [ 'owner' => self::ME ]                , true  , true  , true  , false , true  , 'view' ] ,
            'the author, no share'          => [ []                                                      , [ 'owner' => self::OTHER , 'author' => self::ME ]          , true , false , false , false , false , null ] ,
            'a contributor, no share'       => [ []                                                      , [ 'owner' => self::OTHER , 'contributor' => [ self::ME ] ] , true , false , false , false , false , null ] ,
        ] ;
    }

    /**
     * @param list<MediaShareGrant> $grants
     * @param array<string, mixed>  $accounts
     */
    #[DataProvider( 'media' )]
    public function testWhatEachSourceOpensOnAMedia( array $grants , array $accounts , bool $updates , bool $leaves , bool $purges , bool $transfers , bool $credits , ?string $ceiling ) :void
    {
        $access = MediaAccess::of( 'media' , (object) [ '_key' => '1' , 'ancestors' => [ '10' , '20' , '30' ] , ...$accounts ] , false , self::ME , new MediaShareRights( $grants === [] ? [] : [ '20' => $grants ] ) ) ;

        $this->assertSame( $updates   , $access->updates()   , 'updates'   ) ;
        $this->assertSame( $leaves    , $access->leaves()    , 'leaves'    ) ;
        $this->assertSame( $purges    , $access->purges()    , 'purges'    ) ;
        $this->assertSame( $transfers , $access->transfers() , 'transfers' ) ;
        $this->assertSame( $credits   , $access->credits()   , 'credits'   ) ;
        $this->assertSame( $ceiling   , $access->ceiling()   , 'ceiling'   ) ;
        $this->assertFalse( $access->receives() , 'nothing is sent into a media' ) ;
    }

    /**
     * The sources of a folder, and what each opens : receives, updates, leaves, ceiling — on the folder shared itself
     * then on a folder below.
     *
     * @return array<string, array{0: MediaShareGrant, 1: string, 2: string, 3: bool, 4: bool, 5: bool, 6: string|null}>
     */
    public static function folders() :array
    {
        $view       = new MediaShareGrant( 'view' ) ;
        $contribute = new MediaShareGrant( 'contribute' ) ;
        $all        = new MediaShareGrant( 'contribute' , allFiles : true ) ;
        $manage     = new MediaShareGrant( 'manage' ) ;

        return
        [
            'view'                              => [ $view       , '30' , self::ME    , false , false , false , null     ] ,
            'contribute, below, his own'        => [ $contribute , '30' , self::ME    , true  , true  , true  , null     ] ,
            'contribute, below, of another'     => [ $contribute , '30' , self::OTHER , true  , false , false , null     ] ,
            'contribute, all files, below'      => [ $all        , '30' , self::OTHER , true  , true  , true  , null     ] ,
            'contribute, all files, the shared' => [ $all        , '20' , self::OTHER , true  , true  , false , null     ] ,
            'manage, below'                     => [ $manage     , '30' , self::OTHER , true  , true  , true  , 'manage' ] ,
            'manage, the shared'                => [ $manage     , '20' , self::OTHER , true  , true  , false , 'manage' ] ,
            'manage, above the shared'          => [ $manage     , '10' , self::ME    , false , false , false , null     ] ,
        ] ;
    }

    #[DataProvider( 'folders' )]
    public function testWhatAShareOpensOnAFolder( MediaShareGrant $grant , string $key , string $author , bool $receives , bool $updates , bool $leaves , ?string $ceiling ) :void
    {
        $path   = [ '10' => [] , '20' => [ '10' ] , '30' => [ '10' , '20' ] ][ $key ] ;
        $access = MediaAccess::of( 'folder' , (object) [ '_key' => $key , 'ancestors' => $path , 'author' => $author ] , false , self::ME , new MediaShareRights( [ '20' => [ $grant ] ] ) ) ;

        $this->assertSame( $receives , $access->receives() , 'receives' ) ;
        $this->assertSame( $updates  , $access->updates()  , 'updates'  ) ;
        $this->assertSame( $leaves   , $access->leaves()   , 'leaves'   ) ;
        $this->assertSame( $ceiling  , $access->ceiling()  , 'ceiling'  ) ;
    }

    public function testTheCapabilityOfTheCatalogueOpensEverything() :void
    {
        foreach ( [ 'media' , 'folder' ] as $type )
        {
            $access = MediaAccess::of( $type , (object) [ '_key' => '1' ] , true ) ;

            $this->assertTrue( $access->updates() && $access->leaves() && $access->purges() && $access->transfers() && $access->credits() ) ;
            $this->assertSame( 'manage' , $access->ceiling() ) ;
            $this->assertSame( [] , $access->offers() , 'nothing bounds it' ) ;
        }
    }

    public function testAServiceHasNoAccountNorShare() :void
    {
        $access = MediaAccess::of( 'media' , (object) [ '_key' => '1' , 'owner' => null ] , false , null , new MediaShareRights( media : [ '1' => [ new MediaShareGrant( 'manage' ) ] ] ) ) ;

        $this->assertFalse( $access->updates() || $access->leaves() || $access->reads() ) ;
        $this->assertNull( $access->ceiling() ) ;
    }

    public function testTheOwnerOffersToSeeWithoutAnEndAndAShareWhatItGives() :void
    {
        $manage = new MediaShareGrant( 'manage' , expires : '2027-03-31T23:59:59Z' ) ;
        $access = MediaAccess::of( 'media' , (object) [ '_key' => '1' , 'owner' => (object) [ '_key' => self::ME ] ] , false , self::ME , new MediaShareRights( media : [ '1' => [ $manage ] ] ) ) ;

        $this->assertEquals( [ $manage , new MediaShareGrant( 'view' ) ] , $access->offers() ) ;
        $this->assertTrue( $access->possesses() ) ;
        $this->assertTrue( $access->reads() ) ;
    }

    // ------------------------------------------------------------------ in a closed folder

    /**
     * What the caller holds : the closed folder 20, shared with him by the grant given, and all the folders by a role.
     */
    private static function entered( ?MediaShareGrant $grant ) :MediaShareRights
    {
        $role = new MediaShareGrant( 'manage' , true , true ) ;

        return new MediaShareRights
        (
            [ '10' => [ $role ] , '20' => $grant === null ? [ $role ] : [ $role , $grant ] ] ,
            [ '1'  => [ $role ] ] ,
            $grant === null ? [] : [ '20' => [ $grant ] ]
        ) ;
    }

    public function testInAClosedFolderNothingOpensButAShareMadeOnItToTheCaller() :void
    {
        $media = (object) [ '_key' => '1' , 'owner' => self::ME , 'author' => self::ME , 'ancestors' => [ '10' , '20' ] , 'closedIn' => '20' ] ;

        $out = MediaAccess::of( 'media' , $media , true , self::ME , self::entered( null ) ) ;

        $this->assertFalse( $out->reads() , 'neither the capability, nor a role, nor its owner' ) ;
        $this->assertFalse( $out->updates() ) ;
        $this->assertFalse( $out->leaves() ) ;
        $this->assertFalse( $out->purges() ) ;
        $this->assertFalse( $out->transfers() ) ;
        $this->assertNull( $out->ceiling() ) ;

        $view = MediaAccess::of( 'media' , $media , true , self::ME , self::entered( new MediaShareGrant( 'view' ) ) ) ;

        $this->assertTrue( $view->reads() ) ;
        $this->assertFalse( $view->updates() , 'its owner, who only sees the folder now' ) ;

        $contribute = MediaAccess::of( 'media' , $media , false , self::ME , self::entered( new MediaShareGrant( 'contribute' , false , true ) ) ) ;

        $this->assertTrue( $contribute->updates() , 'his own' ) ;
        $this->assertTrue( $contribute->leaves() ) ;
        $this->assertNull( $contribute->ceiling() , 'what a closed folder holds is not shared apart' ) ;

        $manage = new MediaShareGrant( 'manage' ) ;

        $this->assertTrue(  MediaAccess::of( 'media' , $media , true  , self::ME , self::entered( $manage ) )->manages , 'the capability and the share' ) ;
        $this->assertFalse( MediaAccess::of( 'media' , $media , false , self::ME , self::entered( $manage ) )->manages , 'the share alone' ) ;
        $this->assertFalse( MediaAccess::of( 'media' , $media , true  , null     , null )->reads() , 'a service' ) ;
    }

    public function testAClosedFolderIsSharedByWhoManagesItOnly() :void
    {
        $folder = (object) [ '_key' => '20' , 'ancestors' => [ '10' ] , 'closed' => true , 'closedIn' => '20' ] ;

        $this->assertNull( MediaAccess::of( 'folder' , $folder , true , self::ME , self::entered( new MediaShareGrant( 'contribute' , true , true ) ) )->ceiling() , 'canShare does not count' ) ;
        $this->assertSame( 'manage' , MediaAccess::of( 'folder' , $folder , false , self::ME , self::entered( new MediaShareGrant( 'manage' ) ) )->ceiling() ) ;

        $below = (object) [ '_key' => '30' , 'ancestors' => [ '10' , '20' ] , 'closedIn' => '20' ] ;

        $this->assertNull( MediaAccess::of( 'folder' , $below , true , self::ME , self::entered( new MediaShareGrant( 'manage' ) ) )->ceiling() , 'a folder it holds' ) ;
    }

    public function testAClosedFolderLeavesItsPlaceWithBothRights() :void
    {
        $manage = new MediaShareGrant( 'manage' ) ;
        $path   = static fn( bool $closed ) :array => [ (object) [ '_key' => '10' , 'closed' => $closed ] ] ;
        $folder = static fn( bool $under = false ) :object => (object) [ '_key' => '20' , 'ancestors' => $path( $under ) , 'closedIn' => '20' ] ;
        $alone  = new MediaShareRights( [ '20' => [ $manage ] ] , [] , [ '20' => [ $manage ] ] ) ;

        $this->assertTrue(  MediaAccess::of( 'folder' , $folder() , true  , self::ME , $alone )->leaves() , 'the capability, and the share' ) ;
        $this->assertFalse( MediaAccess::of( 'folder' , $folder() , false , self::ME , $alone )->leaves() , 'nothing on the folder it leaves' ) ;
        $this->assertTrue(  MediaAccess::of( 'folder' , $folder() , false , self::ME , self::entered( $manage ) )->leaves() , 'a share above it' ) ;
        $this->assertFalse( MediaAccess::of( 'folder' , $folder() , true  , self::ME , self::entered( null ) )->leaves() , 'he does not enter it' ) ;
        $this->assertFalse( MediaAccess::of( 'folder' , $folder( true ) , true , self::ME , self::entered( $manage ) )->leaves() , 'out of a closed folder he does not enter' ) ;

        $both = new MediaShareRights( [] , [] , [ '10' => [ $manage ] , '20' => [ $manage ] ] ) ;

        $this->assertTrue( MediaAccess::of( 'folder' , $folder( true ) , true , self::ME , $both )->leaves() ) ;
    }
}
