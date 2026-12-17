<?php

namespace tests\oihana\api\commands\auth ;

use DI\Container;

use oihana\api\commands\auth\AuthZitadelCleanupOrphanRolesCommand;
use oihana\arango\models\Documents;
use oihana\commands\enums\ExitCode;
use oihana\enums\http\HttpMethod;
use oihana\zitadel\enums\ZitadelError;
use oihana\zitadel\enums\ZitadelOutput;
use oihana\zitadel\ZitadelClient;

use org\schema\constants\Schema;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use RuntimeException;

use Symfony\Component\Console\Tester\CommandTester;

/**
 * Tests of `auth:zitadel:cleanup:orphan:roles`, driven end to end through `execute()`.
 *
 * The Zitadel client is a real one whose transport (`requestRaw()`) answers from the test : the
 * listing and the deletions go through the library's own `listRoles()` and `deleteRole()`, so a
 * refusal of Zitadel reaches the command the way it does in production.
 */
#[CoversClass( AuthZitadelCleanupOrphanRolesCommand::class )]
final class AuthZitadelCleanupOrphanRolesCommandTest extends TestCase
{
    /**
     * The keys of the roles the command asked Zitadel to delete, in order.
     *
     * @var array<int, string>
     */
    private array $deletedKeys = [] ;

    public function testWithoutZitadelClientTheCommandFails() :void
    {
        [ $status , $output ] = $this->cleanup( [ AuthZitadelCleanupOrphanRolesCommand::ROLES_MODEL => $this->roles( [] ) ] ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertStringContainsString( 'ZitadelClient is not configured — aborting.' , $output ) ;
    }

    public function testWithoutRolesModelTheCommandFails() :void
    {
        [ $status , $output ] = $this->cleanup( [ AuthZitadelCleanupOrphanRolesCommand::ZITADEL_CLIENT => $this->zitadel( [] ) ] ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertStringContainsString( 'Roles model is not configured — aborting.' , $output ) ;
    }

    /**
     * A Zitadel role is claimed by the `identifier` of an Arango role, or by its `name` when the role
     * predates the identifier : neither is an orphan, even under `--force`.
     */
    public function testRolesKnownByArangoAreNeverOrphans() :void
    {
        $arango =
        [
            (object) [ Schema::IDENTIFIER => 'role_100001' , Schema::NAME => 'Editor' ] ,
            (object) [ Schema::NAME => 'guest' ] ,
            (object) [ Schema::_KEY => '100003' ] ,
        ] ;

        $zitadel =
        [
            (object) [ 'key' => 'role_100001' , 'displayName' => 'Editor' ] ,
            (object) [ 'key' => 'guest'       , 'displayName' => 'Guest'  ] ,
            (object) [ 'displayName' => 'A role without key' ] ,
        ] ;

        [ $status , $output ] = $this->cleanup( $this->init( $arango , $zitadel ) , [ '--' . AuthZitadelCleanupOrphanRolesCommand::OPTION_FORCE => true ] ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertStringContainsString( 'Zitadel roles found: 3' , $output ) ;
        $this->assertStringContainsString( 'Arango roles found: 3' , $output ) ;
        $this->assertStringContainsString( 'No orphan roles found in Zitadel — nothing to clean up.' , $output ) ;
        $this->assertSame( [] , $this->deletedKeys ) ;
    }

    /**
     * Without `--force` the orphans are listed and nothing is deleted.
     */
    public function testTheDryRunListsTheOrphansAndDeletesNothing() :void
    {
        [ $status , $output ] = $this->cleanup( $this->init( $this->arangoRoles() , $this->zitadelRoles() ) ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertStringContainsString( '2 orphan role(s) detected' , $output ) ;
        $this->assertStringContainsString( '• key=role_100009 displayName=Former role' , $output ) ;
        $this->assertStringContainsString( '• key=fictional-legacy displayName=?' , $output ) ;
        $this->assertStringNotContainsString( 'key=role_100001' , $output ) ;
        $this->assertStringContainsString( 'Dry-run. Re-run with --force to delete these roles from Zitadel.' , $output ) ;
        $this->assertSame( [] , $this->deletedKeys ) ;
    }

    /**
     * `--force` deletes the orphans, and only them.
     */
    public function testForceDeletesTheOrphansOnly() :void
    {
        [ $status , $output ] = $this->cleanup
        (
            $this->init( $this->arangoRoles() , $this->zitadelRoles() ) ,
            [ '--' . AuthZitadelCleanupOrphanRolesCommand::OPTION_FORCE => true ]
        ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertSame( [ 'role_100009' , 'fictional-legacy' ] , $this->deletedKeys ) ;
        $this->assertStringContainsString( '✓ deleted role_100009' , $output ) ;
        $this->assertStringContainsString( '✓ deleted fictional-legacy' , $output ) ;
        $this->assertStringContainsString( 'Deleted 2 orphan role(s).' , $output ) ;
    }

    /**
     * A deletion that throws is reported and counted, the other orphans are still deleted, and the
     * command fails.
     */
    public function testADeletionThatThrowsIsCountedAsFailed() :void
    {
        [ $status , $output ] = $this->cleanup
        (
            $this->init( $this->arangoRoles() , $this->zitadelRoles() , throwingOn : 'role_100009' ) ,
            [ '--' . AuthZitadelCleanupOrphanRolesCommand::OPTION_FORCE => true ]
        ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertSame( [ 'fictional-legacy' ] , $this->deletedKeys ) ;
        $this->assertStringContainsString( '✗ role_100009 — fictional transport failure' , $output ) ;
        $this->assertStringContainsString( 'Deleted 1, failed 1.' , $output ) ;
    }

    /**
     * A deletion Zitadel refuses is not announced as done : it is counted as failed, and the command
     * fails.
     */
    public function testADeletionRefusedByZitadelIsCountedAsFailed() :void
    {
        [ $status , $output ] = $this->cleanup
        (
            $this->init( $this->arangoRoles() , $this->zitadelRoles() , refusingOn : 'role_100009' ) ,
            [ '--' . AuthZitadelCleanupOrphanRolesCommand::OPTION_FORCE => true ]
        ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertSame( [ 'fictional-legacy' ] , $this->deletedKeys ) ;
        $this->assertStringContainsString( '✗ role_100009 — refused by Zitadel (see the log)' , $output ) ;
        $this->assertStringNotContainsString( '✓ deleted role_100009' , $output ) ;
        $this->assertStringContainsString( 'Deleted 1, failed 1.' , $output ) ;
    }

    /**
     * A role whose `identifier` is empty is still claimed by its `name` : `--force` never deletes it.
     */
    public function testARoleWithAnEmptyIdentifierIsClaimedByItsName() :void
    {
        $arango  = [ (object) [ Schema::_KEY => '100004' , Schema::IDENTIFIER => '' , Schema::NAME => 'fictional-legacy' ] ] ;
        $zitadel = [ (object) [ 'key' => 'fictional-legacy' , 'displayName' => 'Legacy' ] ] ;

        [ $status , $output ] = $this->cleanup( $this->init( $arango , $zitadel ) , [ '--' . AuthZitadelCleanupOrphanRolesCommand::OPTION_FORCE => true ] ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertStringContainsString( 'No orphan roles found in Zitadel — nothing to clean up.' , $output ) ;
        $this->assertSame( [] , $this->deletedKeys ) ;
    }

    /**
     * A role claims its `identifier` and its `name` both : a Zitadel role keyed on either is kept.
     */
    public function testARoleClaimsItsIdentifierAndItsName() :void
    {
        $arango  = [ (object) [ Schema::_KEY => '100005' , Schema::IDENTIFIER => 'role_100005' , Schema::NAME => 'fictional-renamed' ] ] ;
        $zitadel =
        [
            (object) [ 'key' => 'role_100005'       , 'displayName' => 'Renamed' ] ,
            (object) [ 'key' => 'fictional-renamed' , 'displayName' => 'Renamed' ] ,
        ] ;

        [ $status ] = $this->cleanup( $this->init( $arango , $zitadel ) , [ '--' . AuthZitadelCleanupOrphanRolesCommand::OPTION_FORCE => true ] ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertSame( [] , $this->deletedKeys ) ;
    }

    /**
     * A listing Zitadel refuses is never read as an empty one : nothing is deleted even under
     * `--force`, and the command fails.
     */
    public function testAListingRefusedByZitadelFailsAndDeletesNothing() :void
    {
        [ $status , $output ] = $this->cleanup
        (
            $this->init( $this->arangoRoles() , null ) ,
            [ '--' . AuthZitadelCleanupOrphanRolesCommand::OPTION_FORCE => true ]
        ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertSame( [] , $this->deletedKeys ) ;
        $this->assertStringContainsString( 'Zitadel refused POST' , $output ) ;
        $this->assertStringNotContainsString( 'deleted' , $output ) ;
    }

    public function testAnArangoFailureFailsTheCommand() :void
    {
        $roles = $this->getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods( [ 'list' ] )->getStub() ;
        $roles->method( 'list' )->willThrowException( new RuntimeException( 'fictional database failure' ) ) ;

        [ $status , $output ] = $this->cleanup
        (
            [ AuthZitadelCleanupOrphanRolesCommand::ROLES_MODEL => $roles , AuthZitadelCleanupOrphanRolesCommand::ZITADEL_CLIENT => $this->zitadel( $this->zitadelRoles() ) ] ,
            [ '--' . AuthZitadelCleanupOrphanRolesCommand::OPTION_FORCE => true ]
        ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertStringContainsString( 'Unexpected error: fictional database failure' , $output ) ;
        $this->assertSame( [] , $this->deletedKeys ) ;
    }

    // ------------------------------------------------------------------ helpers

    /**
     * The Arango roles of the orphan scenarios : one pinned on its identifier, one legacy role.
     *
     * @return array<int, object>
     */
    private function arangoRoles() :array
    {
        return
        [
            (object) [ Schema::_KEY => '100001' , Schema::IDENTIFIER => 'role_100001' , Schema::NAME => 'Editor' ] ,
            (object) [ Schema::_KEY => '100002' , Schema::NAME => 'guest' ] ,
        ] ;
    }

    /**
     * Builds the dependencies of the command.
     *
     * @param array<int, object>      $arango     The roles the Arango model lists.
     * @param array<int, object>|null $zitadel    The roles Zitadel lists, null when it refuses the listing.
     * @param string|null             $throwingOn The key whose deletion throws.
     * @param string|null             $refusingOn The key whose deletion Zitadel refuses.
     *
     * @return array<string, mixed>
     */
    private function init( array $arango , ?array $zitadel , ?string $throwingOn = null , ?string $refusingOn = null ) :array
    {
        return
        [
            AuthZitadelCleanupOrphanRolesCommand::ROLES_MODEL    => $this->roles( $arango ) ,
            AuthZitadelCleanupOrphanRolesCommand::ZITADEL_CLIENT => $this->zitadel( $zitadel , $throwingOn , $refusingOn ) ,
        ] ;
    }

    /**
     * A roles model whose `list()` answers the given rows.
     *
     * @param array<int, object> $rows
     */
    private function roles( array $rows ) :Documents
    {
        $roles = $this->getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods( [ 'list' ] )->getStub() ;
        $roles->method( 'list' )->willReturn( $rows ) ;
        return $roles ;
    }

    /**
     * Runs the command, and returns its exit status with its output, the whitespace collapsed so a
     * line the console wrapped still reads as one.
     *
     * @param array<string, mixed> $init
     * @param array<string, mixed> $input
     *
     * @return array{ 0: int, 1: string }
     */
    private function cleanup( array $init , array $input = [] ) :array
    {
        $tester = new CommandTester( new AuthZitadelCleanupOrphanRolesCommand( 'auth:zitadel:cleanup:roles' , new Container() , $init ) ) ;
        $status = $tester->execute( $input , [ 'interactive' => false ] ) ;

        return [ $status , (string) preg_replace( '/\s+/' , ' ' , $tester->getDisplay() ) ] ;
    }

    /**
     * A real Zitadel client whose transport answers from the test.
     *
     * @param array<int, object>|null $roles      The roles of the listing, null when Zitadel refuses it.
     * @param string|null             $throwingOn The key whose deletion throws.
     * @param string|null             $refusingOn The key whose deletion Zitadel refuses.
     */
    private function zitadel( ?array $roles , ?string $throwingOn = null , ?string $refusingOn = null ) :ZitadelClient
    {
        $client = $this->getStubBuilder( ZitadelClient::class )
                       ->setConstructorArgs( [ 'https://auth.example.com' , '300000000000000001' , [] ] )
                       ->onlyMethods( [ 'requestRaw' ] )
                       ->getStub() ;

        $client->method( 'requestRaw' )->willReturnCallback( function( string $method , string $path ) use ( $roles , $throwingOn , $refusingOn ) :array
        {
            if( $method !== HttpMethod::DELETE )
            {
                return $roles === null
                     ? ZitadelOutput::failure( ZitadelError::HTTP_ERROR , 503 )
                     : ZitadelOutput::success( 200 , (object) [ 'result' => $roles ] ) ;
            }

            $key = basename( $path ) ;

            if( $key === $throwingOn )
            {
                throw new RuntimeException( 'fictional transport failure' ) ;
            }

            if( $key === $refusingOn )
            {
                return ZitadelOutput::failure( ZitadelError::HTTP_ERROR , 403 ) ;
            }

            $this->deletedKeys[] = $key ;

            return ZitadelOutput::success( 200 , (object) [] ) ;
        }) ;

        return $client ;
    }

    /**
     * The Zitadel roles of the orphan scenarios : one claimed by identifier, one by name, two orphans.
     *
     * @return array<int, object>
     */
    private function zitadelRoles() :array
    {
        return
        [
            (object) [ 'key' => 'role_100001'      , 'displayName' => 'Editor'      ] ,
            (object) [ 'key' => 'guest'            , 'displayName' => 'Guest'       ] ,
            (object) [ 'key' => 'role_100009'      , 'displayName' => 'Former role' ] ,
            (object) [ 'key' => 'fictional-legacy' ] ,
        ] ;
    }
}
