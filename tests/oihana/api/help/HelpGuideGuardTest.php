<?php

namespace tests\oihana\api\help ;

use oihana\api\help\HelpGuideGuard ;
use oihana\auth\CapabilityEnforcerInterface ;
use oihana\auth\PermissionSubjectResolverInterface ;
use oihana\enums\http\RequestAttribute ;
use oihana\medias\MediaResource ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Psr\Http\Message\ServerRequestInterface as Request ;

use Slim\Psr7\Factory\ServerRequestFactory ;

use xyz\oihana\schema\enumerations\HelpGuideStatus ;

/**
 * Which guides the media library may name, and to whom. Marie writes the guides, Paul reads them.
 *
 * @package tests\oihana\api\help
 * @author  Marc Alcaraz
 */
#[CoversClass( HelpGuideGuard::class )]
final class HelpGuideGuardTest extends TestCase
{
    /**
     * The guides asked, `gone` among them.
     */
    private const array GUIDES = [ 'online' , 'new' , 'offline' , 'gone' ] ;

    public function testAReaderKnowsTheGuidesThatAreOnlineOnly() :void
    {
        $this->assertSame( [ 'new' , 'offline' , 'gone' ] , $this->hidden( self::request( 'paul' ) ) ) ;
        $this->assertSame( [ 'new' , 'offline' , 'gone' ] , $this->hidden( self::request( null ) ) ) ;
        $this->assertSame( [ 'new' , 'offline' , 'gone' ] , $this->hidden( null ) ) ;
        $this->assertSame( [] , $this->hidden( self::request( 'paul' ) , [ 'online' ] ) ) ;
        $this->assertSame( [] , $this->hidden( self::request( 'paul' ) , [] ) ) ;
    }

    public function testAGuideForSomeReadersIsNotNamed() :void
    {
        $this->assertSame( [ 'closed' , 'admins' ] , $this->hidden( self::request( 'paul' ) , [ 'online' , 'closed' , 'admins' ] ) ) ;
        $this->assertSame( [] , $this->hidden( self::request( 'marie' ) , [ 'online' , 'closed' , 'admins' ] ) ) ;
    }

    public function testWhoWritesKnowsThemAll() :void
    {
        $this->assertSame( [] , $this->hidden( self::request( 'marie' ) ) ) ;
    }

    public function testNobodyWritesWhenNothingTellsIt() :void
    {
        $this->assertSame( [ 'new' , 'offline' , 'gone' ] , $this->hidden( self::request( 'marie' ) , told : false ) ) ;
    }

    /**
     * Asks the guard.
     *
     * @param list<string> $ids
     *
     * @return list<string>
     */
    private function hidden( ?Request $request , array $ids = self::GUIDES , bool $told = true ) :array
    {
        $enforcer = $this->createStub( CapabilityEnforcerInterface::class ) ;
        $resolver = $this->createStub( PermissionSubjectResolverInterface::class ) ;

        $enforcer->method( 'enforceObjectAction' )->willReturnCallback( static fn( string $who , string $object , string $action ) :bool => [ $who , $object , $action ] === [ 'marie' , '/help/:id/draft' , 'GET' ] ) ;
        $resolver->method( 'resolve' )->willReturn( [ 'object' => '/help/:id/draft' , 'action' => 'GET' ] ) ;

        $guides = new HelpModel
        ([
            'admins'  => [ '_key' => 'admins'  , 'status' => HelpGuideStatus::PUBLISHED , 'roles' => [ '7' ] , 'users' => [] , 'restricted' => true ] ,
            'closed'  => [ '_key' => 'closed'  , 'status' => HelpGuideStatus::PUBLISHED , 'roles' => []      , 'users' => [] , 'restricted' => true ] ,
            'new'     => [ '_key' => 'new'     , 'status' => HelpGuideStatus::DRAFT       ] ,
            'offline' => [ '_key' => 'offline' , 'status' => HelpGuideStatus::UNPUBLISHED ] ,
            'online'  => [ '_key' => 'online'  , 'status' => HelpGuideStatus::PUBLISHED   ] ,
            'other'   => [ '_key' => 'other'   , 'status' => HelpGuideStatus::PUBLISHED   ] ,
        ]) ;

        $guard = new HelpGuideGuard( $guides , 'help.draft:get' , $told ? $enforcer : null , $told ? $resolver : null ) ;

        return $guard->hidden( $request , new MediaResource( 'help_guides' , 'help_guides' , 'models:help' , '/help' ) , $ids ) ;
    }

    /**
     * Returns a request of somebody, or of nobody.
     */
    private static function request( ?string $who ) :Request
    {
        $request = new ServerRequestFactory()->createServerRequest( 'GET' , 'https://api.example.org/medias/1' ) ;

        return $who === null ? $request : $request->withAttribute( RequestAttribute::USER_ID , $who ) ;
    }
}
