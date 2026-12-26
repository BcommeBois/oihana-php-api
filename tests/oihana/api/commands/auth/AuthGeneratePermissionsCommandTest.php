<?php

namespace tests\oihana\api\commands\auth ;

use oihana\api\commands\auth\AuthGeneratePermissionsCommand ;
use oihana\api\commands\auth\traits\AuthSeedTrait ;
use oihana\auth\enums\PermissionEffect ;
use oihana\commands\enums\ExitCode ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\CoversTrait ;
use PHPUnit\Framework\TestCase ;

use Slim\App ;

use Symfony\Component\Console\Tester\CommandTester ;

use tests\oihana\api\controllers\ControllerContainer ;

use xyz\oihana\schema\constants\Oihana ;

/**
 * Tests that `auth:generate:permissions` writes the path a request has, and never guards twice the same route.
 */
#[CoversClass( AuthGeneratePermissionsCommand::class )]
#[CoversTrait( AuthSeedTrait::class )]
final class AuthGeneratePermissionsCommandTest extends TestCase
{
    private AuthSeedStore $store ;

    protected function setUp() :void
    {
        $this->store = new AuthSeedStore() ;

        $this->store->documents =
        [
            'apis'        => [ 'a1' => [ Schema::_KEY => 'a1' , Schema::IDENTIFIER => 'my-api' ] ] ,
            'permissions' => [] ,
            'roles'       => [ 'r1' => [ Schema::_KEY => 'r1' , Schema::NAME => 'superadmin' ] ] ,
        ] ;
    }

    // =========================================================================
    // The path
    // =========================================================================

    public function testAnOptionalSegmentLeavesNoBracket() :void
    {
        $display = $this->launch([ [ 'DELETE' , '/articles[/{id:[0-9]+}]' ] ])->getDisplay() ;

        $this->assertStringContainsString( 'subject = "articles:delete"' , $display ) ;
        $this->assertStringContainsString( 'object  = "/articles/:id"' , $display ) ;
        $this->assertStringContainsString( 'fr = "Supprimer articles"' , $display ) ;
        $this->assertStringNotContainsString( '[/' , $display ) ;
        $this->assertStringNotContainsString( 'articles[' , $display ) ;
    }

    public function testThePathThatIsNotGeneratedIsReported() :void
    {
        $display = $this->launch([ [ 'DELETE' , '/articles[/{id:[0-9]+}]' ] ])->getDisplay() ;

        $this->assertStringContainsString( 'DELETE /articles is not generated : articles:delete already names /articles/:id' , $display ) ;
        $this->assertSame( 1 , substr_count( $display , '[[permissions]]' ) ) ;
    }

    public function testBothPathsOfAnOptionalReadingHaveTheirPermission() :void
    {
        $display = $this->launch([ [ 'GET' , '/articles[/{id:[0-9]+}]' ] ])->getDisplay() ;

        $this->assertStringContainsString( 'subject = "articles:list"' , $display ) ;
        $this->assertStringContainsString( 'subject = "articles:get"' , $display ) ;
    }

    public function testAPlaceholderWithoutConstraintOrWithAQuantifierIsAnArgument() :void
    {
        $display = $this->launch([ [ 'GET' , '/articles/{slug}' ] , [ 'GET' , '/years/{year:[0-9]{4}}/articles' ] ])->getDisplay() ;

        $this->assertStringContainsString( 'object  = "/articles/:slug"' , $display ) ;
        $this->assertStringContainsString( 'object  = "/years/:year/articles"' , $display ) ;
    }

    public function testAnOptionalCountHasNoPermission() :void
    {
        $display = $this->launch([ [ 'GET' , '/articles[/count]' ] ])->getDisplay() ;

        $this->assertStringContainsString( 'subject = "articles:list"' , $display ) ;
        $this->assertStringNotContainsString( '/count' , $display ) ;
    }

    /**
     * A reading open to everyone needs no permission ; the change of the same address needs one.
     */
    public function testAnOpenReadingHasNoPermissionAndItsChangeHasOne() :void
    {
        $display = $this->launch( [ [ 'GET' , '/settings/interface' ] , [ 'PATCH' , '/settings/interface' ] , [ 'GET' , '/login' ] ] , passthrough : [ '/login' , 'GET /settings/interface' ] )->getDisplay() ;

        $this->assertSame( 1 , substr_count( $display , '[[permissions]]' ) ) ;
        $this->assertStringContainsString( 'action  = "PATCH"' , $display ) ;
    }

    // =========================================================================
    // The text
    // =========================================================================

    public function testACreationIsWrittenWithItsAccent() :void
    {
        $this->assertStringContainsString( 'fr = "Créer articles"' , $this->launch([ [ 'POST' , '/articles' ] ])->getDisplay() ) ;
    }

    // =========================================================================
    // --assign
    // =========================================================================

    public function testANewRouteGivesAPermissionToTheRole() :void
    {
        $tester = $this->launch( [ [ 'POST' , '/articles' ] ] , 'superadmin' ) ;

        $this->assertSame( ExitCode::SUCCESS , $tester->getStatusCode() ) ;
        $this->assertCount( 1 , $this->store->documents[ 'permissions' ] ) ;
        $this->assertSame( [ 'r1 → permissions1' ] , $this->store->edges[ 'role_has_permissions' ] ) ;
        $this->assertStringNotContainsString( 'descriptions updated' , $tester->getDisplay() ) ;
    }

    public function testARouteGuardedUnderAnotherSubjectGetsNoSecondPermission() :void
    {
        $this->store->documents[ 'permissions' ] = [ 'p1' => $this->permission( 'p1' , 'system:info' , '/info' , 'GET' ) ] ;

        $tester = $this->launch( [ [ 'GET' , '/info' ] ] , 'superadmin' ) ;

        $this->assertSame( [ 'p1' ] , array_keys( $this->store->documents[ 'permissions' ] ) ) ;
        $this->assertSame( [ 'r1 → p1' ] , $this->store->edges[ 'role_has_permissions' ] ) ;
        $this->assertStringContainsString( '1 route(s) already guarded under another subject' , $tester->getDisplay() ) ;
    }

    public function testADenialIsNeverGivenInPlaceOfARight() :void
    {
        $this->store->documents[ 'permissions' ] =
        [
            'p1' => [ ...$this->permission( 'p1' , 'info:denied' , '/info' , 'GET' ) , Oihana::EFFECT => PermissionEffect::DENY ] ,
        ] ;

        $this->launch( [ [ 'GET' , '/info' ] ] , 'superadmin' ) ;

        $this->assertSame( [ 'r1 → permissions2' ] , $this->store->edges[ 'role_has_permissions' ] ) ;
        $this->assertSame( 'info:list' , $this->store->documents[ 'permissions' ][ 'permissions2' ][ Oihana::SUBJECT ] ) ;
    }

    public function testAGeneratedTextNeverReplacesTheTextOfAPermission() :void
    {
        $this->store->documents[ 'permissions' ] = [ 'p1' => $this->permission( 'p1' , 'articles:create' , '/articles' , 'POST' ) ] ;

        $this->launch( [ [ 'POST' , '/articles' ] ] , 'superadmin' ) ;

        $this->assertSame( [] , $this->store->updated ) ;
        $this->assertSame( 'Écrit à la main' , $this->store->documents[ 'permissions' ][ 'p1' ][ Oihana::DESCRIPTION ][ 'fr' ] ) ;
    }

    // =========================================================================
    // Private
    // =========================================================================

    /**
     * Runs the command on an application that has the given routes.
     *
     * @param list<array{0: string, 1: string}> $routes The routes : their method, their pattern.
     * @param string|null                       $assign The roles that receive the permissions.
     * @param list<string>                      $passthrough The prefixes of the routes read without a token.
     */
    private function launch( array $routes , ?string $assign = null , array $passthrough = [] ) :CommandTester
    {
        $container = ControllerContainer::create() ;

        foreach( $routes as [ $method , $pattern ] )
        {
            $container->get( App::class )->map( [ $method ] , $pattern , fn() => null ) ;
        }

        $tester = new CommandTester
        (
            new AuthGeneratePermissionsCommand
            (
                'command:auth:generate:permissions' ,
                $container ,
                [
                    AuthGeneratePermissionsCommand::API_HAS_PERMISSIONS  => $this->store->edges( 'api_has_permissions' ) ,
                    AuthGeneratePermissionsCommand::API_IDENTIFIER       => 'my-api' ,
                    AuthGeneratePermissionsCommand::APIS_MODEL           => $this->store->documents( 'apis' ) ,
                    AuthGeneratePermissionsCommand::PASSTHROUGH_PREFIXES => $passthrough ,
                    AuthGeneratePermissionsCommand::PERMISSIONS_MODEL    => $this->store->documents( 'permissions' ) ,
                    AuthGeneratePermissionsCommand::ROLE_HAS_PERMISSIONS => $this->store->edges( 'role_has_permissions' ) ,
                    AuthGeneratePermissionsCommand::ROLES_MODEL          => $this->store->documents( 'roles' ) ,
                ]
            )
        ) ;

        $tester->execute( $assign === null ? [] : [ '--assign' => $assign ] ) ;

        return $tester ;
    }

    /**
     * A permission of the base, whose text was written by hand.
     *
     * @return array<string, mixed>
     */
    private function permission( string $key , string $subject , string $object , string $action ) :array
    {
        return
        [
            Schema::_KEY        => $key ,
            Oihana::SUBJECT     => $subject ,
            Oihana::OBJECT      => $object ,
            Oihana::ACTION      => $action ,
            Oihana::EFFECT      => PermissionEffect::ALLOW ,
            Oihana::DESCRIPTION => [ 'fr' => 'Écrit à la main' , 'en' => 'Written by hand' ] ,
        ] ;
    }
}
