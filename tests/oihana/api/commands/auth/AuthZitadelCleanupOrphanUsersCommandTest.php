<?php

namespace tests\oihana\api\commands\auth ;

use DI\Container;

use oihana\api\commands\auth\AuthZitadelCleanupOrphanUsersCommand;
use oihana\arango\models\Documents;
use oihana\commands\enums\ExitCode;
use oihana\enums\http\HttpMethod;
use oihana\zitadel\enums\ZitadelEndpoint;
use oihana\zitadel\enums\ZitadelError;
use oihana\zitadel\enums\ZitadelOutput;
use oihana\zitadel\schema\constants\Zitadel;
use oihana\zitadel\ZitadelClient;

use org\schema\constants\Schema;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use RuntimeException;

use Symfony\Component\Console\Tester\CommandTester;

/**
 * Tests of `auth:zitadel:cleanup:orphan:users`, driven end to end through `execute()`.
 *
 * The Zitadel client is a real one whose transport (`requestRaw()`) answers from the test : the
 * pages, the count of the administrator roles and the deletions go through the library's own
 * `listUsers()`, `countAdministratorRoles()` and `deleteUser()`, in the v1 shape of the
 * `users/_search` endpoint (`id`, `userName`, `human.profile.firstName`…).
 */
#[CoversClass( AuthZitadelCleanupOrphanUsersCommand::class )]
final class AuthZitadelCleanupOrphanUsersCommandTest extends TestCase
{
    /**
     * The page that makes the transport of Zitadel throw.
     */
    private const string THROWS = 'throws' ;

    /**
     * The ids of the users whose administrator roles the command asked Zitadel to count, in order.
     *
     * @var array<int, string>
     */
    private array $counted = [] ;

    /**
     * The ids of the users the command asked Zitadel to delete, in order.
     *
     * @var array<int, string>
     */
    private array $deletedIds = [] ;

    /**
     * The `[ limit , offset ]` of every page the command asked Zitadel for, in order.
     *
     * @var array<int, array{ 0: int, 1: int }>
     */
    private array $pages = [] ;

    public function testWithoutZitadelClientTheCommandFails() :void
    {
        [ $status , $output ] = $this->cleanup( [ AuthZitadelCleanupOrphanUsersCommand::USERS_MODEL => $this->users( [] ) ] ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertStringContainsString( 'ZitadelClient is not configured — aborting.' , $output ) ;
    }

    public function testWithoutUsersModelTheCommandFails() :void
    {
        [ $status , $output ] = $this->cleanup( [ AuthZitadelCleanupOrphanUsersCommand::ZITADEL_CLIENT => $this->zitadel( [ [] ] ) ] ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertStringContainsString( 'Users model is not configured — aborting.' , $output ) ;
    }

    /**
     * Without `--force` every bucket is reported and nothing is deleted.
     */
    public function testTheDryRunReportsEveryBucketAndDeletesNothing() :void
    {
        [ $status , $output ] = $this->cleanup( $this->init( $this->arangoUsers() , [ $this->zitadelUsers() ] ) ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertStringContainsString( 'DRY RUN — no Zitadel user will be deleted.' , $output ) ;
        $this->assertStringContainsString( 'Arango users scanned: 3 (2 carry an identifier)' , $output ) ;
        $this->assertStringContainsString( 'Zitadel users scanned: 7' , $output ) ;
        $this->assertStringContainsString( 'Machine accounts skipped: 1' , $output ) ;
        $this->assertStringContainsString( 'Orphans (API-provisioned): 1' , $output ) ;
        $this->assertStringContainsString( 'Orphans (external — kept): 2' , $output ) ;
        $this->assertStringContainsString( 'Profile drifts (kept): 0' , $output ) ;
        $this->assertStringContainsString( '2 external orphan(s) — NOT created by our API, kept' , $output ) ;
        $this->assertStringContainsString( '· userId=310000000000000004 username=carol email=carol@example.com name=Carol Example' , $output ) ;
        $this->assertStringContainsString( '· userId=310000000000000005 username=? email=? name=?' , $output ) ;
        $this->assertStringContainsString( '1 API-provisioned orphan(s) (eligible for deletion)' , $output ) ;
        $this->assertStringContainsString( '• userId=310000000000000003 username=bob@example.com email=bob@example.com name=Bob Example' , $output ) ;
        $this->assertStringContainsString( 'Dry-run. Re-run with --force to delete these API-provisioned orphans' , $output ) ;
        $this->assertSame( [] , $this->deletedIds ) ;
    }

    /**
     * `--force --yes` deletes the API-provisioned orphans only : never a user bound to an Arango row
     * by its `identifier`, an external orphan or a machine account.
     */
    public function testForceDeletesTheApiProvisionedOrphansOnly() :void
    {
        [ $status , $output ] = $this->cleanup( $this->init( $this->arangoUsers() , [ $this->zitadelUsers() ] ) , $this->forceYes() ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertStringNotContainsString( 'DRY RUN' , $output ) ;
        $this->assertSame( [ '310000000000000003' ] , $this->counted , 'only the API-provisioned candidates are counted' ) ;
        $this->assertSame( [ '310000000000000003' ] , $this->deletedIds ) ;
        $this->assertStringContainsString( '✓ deleted userId=310000000000000003 (bob@example.com)' , $output ) ;
        $this->assertStringNotContainsString( 'Administrators kept' , $output ) ;
        $this->assertStringContainsString( 'Deleted 1 orphan user(s) from Zitadel.' , $output ) ;
    }

    /**
     * `--force` asks for a confirmation, and deletes once it is given.
     */
    public function testForceDeletesOnceConfirmed() :void
    {
        [ $status , $output ] = $this->cleanup
        (
            $this->init( $this->arangoUsers() , [ $this->zitadelUsers() ] ) ,
            [ '--' . AuthZitadelCleanupOrphanUsersCommand::OPTION_FORCE => true ] ,
            [ 'yes' ]
        ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertStringContainsString( 'Delete 1 API-provisioned orphan user(s) from Zitadel? This is irreversible.' , $output ) ;
        $this->assertSame( [ '310000000000000003' ] , $this->deletedIds ) ;
    }

    /**
     * A refused confirmation deletes nothing.
     */
    public function testARefusedConfirmationDeletesNothing() :void
    {
        [ $status , $output ] = $this->cleanup
        (
            $this->init( $this->arangoUsers() , [ $this->zitadelUsers() ] ) ,
            [ '--' . AuthZitadelCleanupOrphanUsersCommand::OPTION_FORCE => true ] ,
            [ 'no' ]
        ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertStringContainsString( 'Aborted.' , $output ) ;
        $this->assertSame( [] , $this->deletedIds ) ;
    }

    /**
     * Without a terminal to answer, the confirmation takes its default — no — and nothing is deleted.
     */
    public function testForceWithoutAnswerDeletesNothing() :void
    {
        [ $status , $output ] = $this->cleanup
        (
            $this->init( $this->arangoUsers() , [ $this->zitadelUsers() ] ) ,
            [ '--' . AuthZitadelCleanupOrphanUsersCommand::OPTION_FORCE => true ]
        ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertStringContainsString( 'Aborted.' , $output ) ;
        $this->assertSame( [] , $this->deletedIds ) ;
    }

    /**
     * A deletion that throws is reported and counted, the other orphans are still deleted, and the
     * command fails.
     */
    public function testADeletionThatThrowsIsCountedAsFailed() :void
    {
        $zitadel = [ $this->human( '310000000000000003' , 'bob@example.com' , 'bob@example.com' ) , $this->human( '310000000000000006' , 'dan@example.com' , 'dan@example.com' ) ] ;

        [ $status , $output ] = $this->cleanup( $this->init( [] , [ $zitadel ] , throwingOn : '310000000000000003' ) , $this->forceYes() ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertSame( [ '310000000000000006' ] , $this->deletedIds ) ;
        $this->assertStringContainsString( '✗ userId=310000000000000003 — fictional transport failure' , $output ) ;
        $this->assertStringContainsString( 'Deleted 1, failed 1.' , $output ) ;
    }

    /**
     * A deletion Zitadel refuses is not announced as done : it is counted as failed, and the command
     * fails.
     */
    public function testADeletionRefusedByZitadelIsCountedAsFailed() :void
    {
        $zitadel = [ $this->human( '310000000000000003' , 'bob@example.com' , 'bob@example.com' ) , $this->human( '310000000000000006' , 'dan@example.com' , 'dan@example.com' ) ] ;

        [ $status , $output ] = $this->cleanup( $this->init( [] , [ $zitadel ] , refusingOn : '310000000000000003' ) , $this->forceYes() ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertSame( [ '310000000000000006' ] , $this->deletedIds ) ;
        $this->assertStringContainsString( '✗ userId=310000000000000003 — refused by Zitadel (see the log)' , $output ) ;
        $this->assertStringNotContainsString( '✓ deleted userId=310000000000000003' , $output ) ;
        $this->assertStringContainsString( 'Deleted 1, failed 1.' , $output ) ;
    }

    /**
     * Every user of Zitadel bound to an Arango row ends the run without deletion.
     */
    public function testNoApiProvisionedOrphanEndsInSuccess() :void
    {
        $zitadel = [ $this->human( '310000000000000001' , 'alice@example.com' , 'alice@example.com' , 'Alice' , 'Example' ) ] ;

        [ $status , $output ] = $this->cleanup( $this->init( $this->arangoUsers() , [ $zitadel ] ) , $this->forceYes() ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertStringNotContainsString( 'Machine accounts skipped' , $output ) ;
        $this->assertStringContainsString( 'No API-provisioned orphan — Zitadel is in sync with Arango on every user our API created.' , $output ) ;
        $this->assertSame( [] , $this->deletedIds ) ;
    }

    /**
     * A bound user whose names or email diverge is reported as a drift — the email compared without
     * case — and never deleted.
     */
    public function testAProfileDriftIsReportedAndKept() :void
    {
        $arango =
        [
            (object) [ Schema::_KEY => '100001' , Schema::IDENTIFIER => '310000000000000001' , Schema::GIVEN_NAME => 'Alice' , Schema::FAMILY_NAME => 'Example' , Schema::EMAIL => 'alice@example.com' ] ,
            (object) [ Schema::_KEY => '100002' , Schema::IDENTIFIER => '310000000000000002' , Schema::GIVEN_NAME => 'Bob'   , Schema::FAMILY_NAME => 'Example' , Schema::EMAIL => 'Bob@Example.com'   ] ,
        ] ;

        $zitadel =
        [
            $this->human( '310000000000000001' , 'alice@example.com' , 'alice.new@example.com' , 'Alicia' , '' ) ,
            $this->human( '310000000000000002' , 'bob@example.com'   , 'bob@example.com'       , 'Bob'    , 'Example' ) ,
        ] ;

        [ $status , $output ] = $this->cleanup( $this->init( $arango , [ $zitadel ] ) , $this->forceYes() ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertStringContainsString( 'Profile drifts (kept): 1' , $output ) ;
        $this->assertStringContainsString( '1 profile drift(s) (binding intact, fields diverge)' , $output ) ;
        $this->assertStringContainsString( '· userId=310000000000000001 arango _key=100001' , $output ) ;
        $this->assertStringContainsString( 'givenName : arango=Alice zitadel=Alicia' , $output ) ;
        $this->assertStringContainsString( 'familyName : arango=Example zitadel=(empty)' , $output ) ;
        $this->assertStringContainsString( 'email : arango=alice@example.com zitadel=alice.new@example.com' , $output ) ;
        $this->assertStringNotContainsString( 'userId=310000000000000002 arango' , $output ) ;
        $this->assertStringContainsString( 'Drifts are NEVER deleted.' , $output ) ;
        $this->assertSame( [] , $this->deletedIds ) ;
    }

    /**
     * The drift and external reports stop at `REPORT_PREVIEW_CAP` rows and say how many are left.
     */
    public function testTheReportsAreCappedByDefault() :void
    {
        [ $arango , $zitadel ] = $this->crowd( AuthZitadelCleanupOrphanUsersCommand::REPORT_PREVIEW_CAP + 1 ) ;

        [ , $output ] = $this->cleanup( $this->init( $arango , [ $zitadel ] ) ) ;

        $this->assertSame( 2 , substr_count( $output , '… and 1 more row(s) — re-run with --full to see them all.' ) ) ;
        $this->assertStringContainsString( 'arango _key=100020' , $output ) ;
        $this->assertStringNotContainsString( 'arango _key=100021' , $output ) ;
        $this->assertStringContainsString( 'userId=320000000000000020' , $output ) ;
        $this->assertStringNotContainsString( 'userId=320000000000000021' , $output ) ;
    }

    /**
     * `--full` prints every row of the drift and external reports.
     */
    public function testFullPrintsEveryRow() :void
    {
        [ $arango , $zitadel ] = $this->crowd( AuthZitadelCleanupOrphanUsersCommand::REPORT_PREVIEW_CAP + 1 ) ;

        [ , $output ] = $this->cleanup( $this->init( $arango , [ $zitadel ] ) , [ '--' . AuthZitadelCleanupOrphanUsersCommand::OPTION_FULL => true ] ) ;

        $this->assertStringNotContainsString( 'more row(s)' , $output ) ;
        $this->assertStringContainsString( 'arango _key=100021' , $output ) ;
        $this->assertStringContainsString( 'userId=320000000000000021' , $output ) ;
    }

    /**
     * The pages are read one after the other until a short page.
     */
    public function testThePagesAreReadUntilAShortPage() :void
    {
        $pages =
        [
            [ $this->human( '310000000000000011' , 'eve@example.com'   , 'eve@example.com'   ) , $this->human( '310000000000000012' , 'frank@example.com' , 'frank@example.com' ) ] ,
            [ $this->human( '310000000000000013' , 'grace@example.com' , 'grace@example.com' ) ] ,
        ] ;

        [ $status , $output ] = $this->cleanup( $this->init( [] , $pages ) , [ '--' . AuthZitadelCleanupOrphanUsersCommand::OPTION_PAGE_SIZE => '2' ] ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertSame( [ [ 2 , 0 ] , [ 2 , 2 ] ] , $this->pages ) ;
        $this->assertStringContainsString( 'Zitadel users scanned: 3' , $output ) ;
        $this->assertStringContainsString( 'Orphans (API-provisioned): 3' , $output ) ;
    }

    /**
     * A full last page is followed by an empty one, which ends the reading.
     */
    public function testAnEmptyPageEndsTheReading() :void
    {
        $pages =
        [
            [ $this->human( '310000000000000011' , 'eve@example.com' , 'eve@example.com' ) ] ,
            [] ,
        ] ;

        [ $status , $output ] = $this->cleanup( $this->init( [] , $pages ) , [ '--' . AuthZitadelCleanupOrphanUsersCommand::OPTION_PAGE_SIZE => '1' ] ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertSame( [ [ 1 , 0 ] , [ 1 , 1 ] ] , $this->pages ) ;
        $this->assertStringContainsString( 'Zitadel users scanned: 1' , $output ) ;
    }

    /**
     * A first page Zitadel refuses is never read as an empty one : nothing is deleted even under
     * `--force --yes`, and the command fails.
     */
    public function testAPageRefusedByZitadelFailsAndDeletesNothing() :void
    {
        [ $status , $output ] = $this->cleanup( $this->init( $this->arangoUsers() , [ null ] ) , $this->forceYes() ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertSame( [] , $this->deletedIds ) ;
        $this->assertStringContainsString( 'Zitadel listUsers failed at offset 0 : Zitadel refused POST' , $output ) ;
        $this->assertStringNotContainsString( 'deleted userId' , $output ) ;
    }

    /**
     * A listing that throws stops the command in failure before any deletion.
     */
    public function testAListingThatThrowsFailsTheCommand() :void
    {
        $pages = [ [ $this->human( '310000000000000011' , 'eve@example.com' , 'eve@example.com' ) ] , self::THROWS ] ;

        [ $status , $output ] = $this->cleanup
        (
            $this->init( [] , $pages ) ,
            [ ...$this->forceYes() , '--' . AuthZitadelCleanupOrphanUsersCommand::OPTION_PAGE_SIZE => '1' ]
        ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertStringContainsString( 'Zitadel listUsers failed at offset 1 : fictional transport failure' , $output ) ;
        $this->assertSame( [] , $this->deletedIds ) ;
    }

    public function testAnArangoFailureFailsTheCommand() :void
    {
        $users = $this->getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods( [ 'list' ] )->getStub() ;
        $users->method( 'list' )->willThrowException( new RuntimeException( 'fictional database failure' ) ) ;

        [ $status , $output ] = $this->cleanup
        (
            [ AuthZitadelCleanupOrphanUsersCommand::USERS_MODEL => $users , AuthZitadelCleanupOrphanUsersCommand::ZITADEL_CLIENT => $this->zitadel( [ $this->zitadelUsers() ] ) ] ,
            $this->forceYes()
        ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertStringContainsString( 'Unexpected error: fictional database failure' , $output ) ;
        $this->assertSame( [] , $this->deletedIds ) ;
    }

    /**
     * A candidate with the username = email signature who holds an administrator role — such as the
     * first administrator of a Zitadel instance — is listed apart from the dry-run on, and kept. The
     * role here is one the service account cannot see : Zitadel counts it without listing it.
     */
    public function testAnAdministratorWithTheApiSignatureIsListedAndKept() :void
    {
        [ $status , $output ] = $this->cleanup( $this->init( $this->arangoUsers() , [ $this->zitadelUsers() ] , administrators : [ '310000000000000003' => 1 ] ) ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertStringContainsString( 'Administrators kept: 1' , $output ) ;
        $this->assertStringContainsString( 'Orphans (API-provisioned): 0' , $output ) ;
        $this->assertStringContainsString( '1 administrator(s) without an Arango row — kept' , $output ) ;
        $this->assertStringContainsString( '· userId=310000000000000003 username=bob@example.com email=bob@example.com name=Bob Example administrator roles=1' , $output ) ;
        $this->assertStringContainsString( 'Administrators are never deleted, even when their username is their' , $output ) ;
        $this->assertStringContainsString( 'No API-provisioned orphan' , $output ) ;
        $this->assertSame( [] , $this->deletedIds ) ;
    }

    /**
     * Under `--force --yes` the administrator stays, and the other API-provisioned orphans go.
     */
    public function testForceKeepsTheAdministratorsAndDeletesTheOthers() :void
    {
        $zitadel =
        [
            $this->human( '310000000000000003' , 'bob@example.com'   , 'bob@example.com'   , 'Bob' , 'Example' ) ,
            $this->human( '310000000000000006' , 'admin@example.com' , 'admin@example.com' , 'Erin' , 'Example' ) ,
        ] ;

        [ $status , $output ] = $this->cleanup( $this->init( [] , [ $zitadel ] , administrators : [ '310000000000000006' => 2 ] ) , $this->forceYes() ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertSame( [ '310000000000000003' , '310000000000000006' ] , $this->counted ) ;
        $this->assertSame( [ '310000000000000003' ] , $this->deletedIds ) ;
        $this->assertStringContainsString( 'Administrators kept: 1' , $output ) ;
        $this->assertStringContainsString( 'administrator roles=2' , $output ) ;
        $this->assertStringContainsString( 'Deleted 1 orphan user(s) from Zitadel.' , $output ) ;
    }

    /**
     * A candidate whose administrator roles Zitadel refuses to count is never taken for a
     * non-administrator : the command fails before any deletion, even under `--force --yes`.
     */
    public function testACandidateWhoseRolesCannotBeCountedFailsAndDeletesNothing() :void
    {
        [ $status , $output ] = $this->cleanup( $this->init( $this->arangoUsers() , [ $this->zitadelUsers() ] , administrators : [ '310000000000000003' => null ] ) , $this->forceYes() ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertSame( [] , $this->deletedIds ) ;
        $this->assertStringContainsString( 'Zitadel could not tell whether userId=310000000000000003 administers something — nothing deleted : Zitadel refused POST /zitadel.internal_permission.v2' , $output ) ;
        $this->assertStringContainsString( 'http_error (403)' , $output ) ;
        $this->assertStringNotContainsString( 'deleted userId' , $output ) ;
    }

    // ------------------------------------------------------------------ helpers

    /**
     * The Arango users of the bucket scenarios : Alice and Bob bound by their identifier, one row
     * without identifier.
     *
     * @return array<int, object>
     */
    private function arangoUsers() :array
    {
        return
        [
            (object) [ Schema::_KEY => '100001' , Schema::IDENTIFIER => '310000000000000001' , Schema::GIVEN_NAME => 'Alice' , Schema::FAMILY_NAME => 'Example' , Schema::EMAIL => 'alice@example.com' ] ,
            (object) [ Schema::_KEY => '100002' , Schema::IDENTIFIER => '310000000000000002' , Schema::GIVEN_NAME => 'Bob'   , Schema::FAMILY_NAME => 'Example' , Schema::EMAIL => 'bob.old@example.com' ] ,
            (object) [ Schema::_KEY => '100003' , Schema::IDENTIFIER => '' , Schema::EMAIL => 'nobody@example.com' ] ,
        ] ;
    }

    /**
     * Runs the command, and returns its exit status with its output, the whitespace collapsed so a
     * line the console wrapped still reads as one.
     *
     * @param array<string, mixed> $init
     * @param array<string, mixed> $input
     * @param array<int, string>   $answers The answers typed at the prompts, none to run without a terminal.
     *
     * @return array{ 0: int, 1: string }
     */
    private function cleanup( array $init , array $input = [] , array $answers = [] ) :array
    {
        $tester = new CommandTester( new AuthZitadelCleanupOrphanUsersCommand( 'auth:zitadel:cleanup:users' , new Container() , $init ) ) ;
        $tester->setInputs( $answers ) ;

        $status = $tester->execute( $input , [ 'interactive' => $answers !== [] ] ) ;

        return [ $status , (string) preg_replace( '/\s+/' , ' ' , $tester->getDisplay() ) ] ;
    }

    /**
     * As many drifts as external orphans : each Arango row's given name diverges from its Zitadel
     * user, and each external orphan has a user name that is not its email.
     *
     * @return array{ 0: array<int, object>, 1: array<int, object> }
     */
    private function crowd( int $count ) :array
    {
        $arango  = [] ;
        $zitadel = [] ;

        for( $i = 1 ; $i <= $count ; $i++ )
        {
            $id = sprintf( '3100000000000000%02d' , $i ) ;

            $arango[]  = (object) [ Schema::_KEY => sprintf( '1000%02d' , $i ) , Schema::IDENTIFIER => $id , Schema::GIVEN_NAME => 'Alice' , Schema::FAMILY_NAME => 'Example' , Schema::EMAIL => "alice$i@example.com" ] ;
            $zitadel[] = $this->human( $id , "alice$i@example.com" , "alice$i@example.com" , 'Alicia' , 'Example' ) ;
            $zitadel[] = $this->human( sprintf( '3200000000000000%02d' , $i ) , "carol$i" , "carol$i@example.com" ) ;
        }

        return [ $arango , $zitadel ] ;
    }

    /**
     * The options of a deletion that skips the confirmation.
     *
     * @return array<string, bool>
     */
    private function forceYes() :array
    {
        return
        [
            '--' . AuthZitadelCleanupOrphanUsersCommand::OPTION_FORCE => true ,
            '--' . AuthZitadelCleanupOrphanUsersCommand::OPTION_YES   => true ,
        ] ;
    }

    /**
     * A human user of Zitadel, in the v1 shape of `users/_search`.
     */
    private function human( string $id , string $userName , string $email , string $firstName = '' , string $lastName = '' ) :object
    {
        return (object)
        [
            'id'       => $id ,
            'userName' => $userName ,
            'human'    => (object)
            [
                'profile' => (object) [ 'firstName' => $firstName , 'lastName' => $lastName , 'displayName' => trim( "$firstName $lastName" ) ] ,
                'email'   => (object) [ 'email' => $email ] ,
            ] ,
        ] ;
    }

    /**
     * Builds the dependencies of the command.
     *
     * @param array<int, object>                         $arango     The users the Arango model lists.
     * @param array<int, array<int, object>|string|null> $pages      The pages Zitadel answers in order : a list of users,
     *                                                               null when Zitadel refuses the page, `self::THROWS` when the
     *                                                               transport throws.
     * @param string|null                                $throwingOn The id whose deletion throws.
     * @param string|null                                $refusingOn The id whose deletion Zitadel refuses.
     * @param array<string, int|null>                    $administrators The administrator roles Zitadel counts per id — none when
     *                                                               the id is absent, a refusal when null.
     *
     * @return array<string, mixed>
     */
    private function init( array $arango , array $pages , ?string $throwingOn = null , ?string $refusingOn = null , array $administrators = [] ) :array
    {
        return
        [
            AuthZitadelCleanupOrphanUsersCommand::USERS_MODEL    => $this->users( $arango ) ,
            AuthZitadelCleanupOrphanUsersCommand::ZITADEL_CLIENT => $this->zitadel( $pages , $throwingOn , $refusingOn , $administrators ) ,
        ] ;
    }

    /**
     * A users model whose `list()` answers the given rows.
     *
     * @param array<int, object> $rows
     */
    private function users( array $rows ) :Documents
    {
        $users = $this->getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods( [ 'list' ] )->getStub() ;
        $users->method( 'list' )->willReturn( $rows ) ;
        return $users ;
    }

    /**
     * A real Zitadel client whose transport answers from the test.
     *
     * @param array<int, array<int, object>|string|null> $pages      The pages answered in order ; an empty page past the last one.
     * @param string|null                                $throwingOn The id whose deletion throws.
     * @param string|null                                $refusingOn The id whose deletion Zitadel refuses.
     * @param array<string, int|null>                    $administrators The administrator roles Zitadel counts per id — none when
     *                                                               the id is absent, a refusal when null.
     */
    private function zitadel( array $pages , ?string $throwingOn = null , ?string $refusingOn = null , array $administrators = [] ) :ZitadelClient
    {
        $client = $this->getStubBuilder( ZitadelClient::class )
                       ->setConstructorArgs( [ 'https://auth.example.com' , '300000000000000001' , [] ] )
                       ->onlyMethods( [ 'requestRaw' ] )
                       ->getStub() ;

        $client->method( 'requestRaw' )->willReturnCallback( function( string $method , string $path , array|object|null $body = null ) use ( $pages , $throwingOn , $refusingOn , $administrators ) :array
        {
            if( $path === ZitadelEndpoint::ADMINISTRATORS )
            {
                $id              = ( (array) $body )[ Zitadel::FILTERS ][ 0 ][ Zitadel::IN_USER_IDS_FILTER ][ Zitadel::IDS ][ 0 ] ;
                $this->counted[] = $id ;

                if( !array_key_exists( $id , $administrators ) )
                {
                    return ZitadelOutput::success( 200 , (object) [] ) ;
                }

                return $administrators[ $id ] === null
                     ? ZitadelOutput::failure( ZitadelError::HTTP_ERROR , 403 )
                     : ZitadelOutput::success( 200 , (object) [ Zitadel::PAGINATION => (object) [ Zitadel::TOTAL_RESULT => (string) $administrators[ $id ] ] ] ) ;
            }

            if( $method === HttpMethod::DELETE )
            {
                $id = basename( $path ) ;

                if( $id === $throwingOn )
                {
                    throw new RuntimeException( 'fictional transport failure' ) ;
                }

                if( $id === $refusingOn )
                {
                    return ZitadelOutput::failure( ZitadelError::HTTP_ERROR , 403 ) ;
                }

                $this->deletedIds[] = $id ;

                return ZitadelOutput::success( 200 , (object) [] ) ;
            }

            $query         = (array) ( (array) $body )[ Zitadel::QUERY ] ;
            $this->pages[] = [ $query[ Zitadel::LIMIT ] , (int) $query[ Zitadel::OFFSET ] ] ;
            $index         = count( $this->pages ) - 1 ;
            $page          = array_key_exists( $index , $pages ) ? $pages[ $index ] : [] ;

            if( $page === self::THROWS )
            {
                throw new RuntimeException( 'fictional transport failure' ) ;
            }

            return $page === null
                 ? ZitadelOutput::failure( ZitadelError::HTTP_ERROR , 503 )
                 : ZitadelOutput::success( 200 , (object) [ 'result' => $page ] ) ;
        }) ;

        return $client ;
    }

    /**
     * The Zitadel users of the bucket scenarios.
     *
     * - Alice : bound to her Arango row by its identifier, same profile ;
     * - Bob : bound to his Arango row, same profile ;
     * - 310000000000000003 : no Arango row, user name equal to the email — API-provisioned orphan ;
     * - 310000000000000004 : no Arango row, user name not the email — external orphan ;
     * - 310000000000000005 : no Arango row, no user name nor email — external orphan ;
     * - a machine account, and a user without id.
     *
     * @return array<int, object>
     */
    private function zitadelUsers() :array
    {
        return
        [
            $this->human( '310000000000000001' , 'alice@example.com' , 'alice@example.com' , 'Alice' , 'Example' ) ,
            $this->human( '310000000000000002' , 'bob.old@example.com' , 'bob.old@example.com' , 'Bob' , 'Example' ) ,
            $this->human( '310000000000000003' , 'bob@example.com'   , 'bob@example.com'   , 'Bob'   , 'Example' ) ,
            $this->human( '310000000000000004' , 'carol'             , 'carol@example.com' , 'Carol' , 'Example' ) ,
            (object) [ 'id' => '310000000000000005' ] ,
            (object) [ 'id' => '310000000000000009' , 'userName' => 'fictional-robot' , 'machine' => (object) [ 'name' => 'fictional-robot' ] ] ,
            (object) [ 'userName' => 'nameless@example.com' ] ,
        ] ;
    }
}
