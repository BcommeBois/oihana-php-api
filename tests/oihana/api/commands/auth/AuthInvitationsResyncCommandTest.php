<?php

namespace tests\oihana\api\commands\auth ;

use RuntimeException;

use DI\Container;

use oihana\api\commands\auth\AuthInvitationsResyncCommand;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\commands\enums\ExitCode;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

use ReflectionClass;
use ReflectionException;
use ReflectionMethod;

use stdClass;

use Symfony\Component\Console\Tester\CommandTester;

use xyz\oihana\schema\auth\User;

/**
 * Tests for {@see AuthInvitationsResyncCommand}, focused on the two
 * pure helpers that drive the resync decision :
 *  - `indexLatestInvitations()` keeps only the most recent row per user
 *  - `bucketUsers()` routes each user into synced / unchanged / skipped
 *
 * These are exercised in isolation via reflection so the tests do not
 * have to spin up the Kernel / DI container, while still locking down
 * the command's actual behaviour. `execute()` itself — dry-run vs
 * --force, the writes, the failures — runs through a console tester over
 * `Documents` doubles.
 */
#[CoversClass( AuthInvitationsResyncCommand::class )]
#[AllowMockObjectsWithoutExpectations]
class AuthInvitationsResyncCommandTest extends TestCase
{
    /**
     * @throws ReflectionException
     */
    private function commandWithoutKernel() :AuthInvitationsResyncCommand
    {
        // Bypass the Kernel constructor (which requires a real DI Container)
        // — we only exercise the two protected helpers here.
        return new ReflectionClass( AuthInvitationsResyncCommand::class )
            ->newInstanceWithoutConstructor() ;
    }

    private function user( string $key , ?string $invitationStatus , int $loginsCount = 0 ) :stdClass
    {
        $u                   = new stdClass() ;
        $u->_key             = $key ;
        $u->invitationStatus = $invitationStatus ;
        $u->loginsCount      = $loginsCount ;

        return $u ;
    }

    private function invitation( string $key , string $object , string $actionStatus , string $created ) :stdClass
    {
        $i               = new stdClass() ;
        $i->_key         = $key ;
        $i->object       = $object ;
        $i->actionStatus = $actionStatus ;
        $i->created      = $created ;

        return $i ;
    }

    /**
     * @throws ReflectionException
     */
    private function indexLatest( AuthInvitationsResyncCommand $command , array $invitations ) :array
    {
        $method = new ReflectionMethod( $command , 'indexLatestInvitations' ) ;
        return $method->invoke( $command , $invitations ) ;
    }

    /**
     * @param AuthInvitationsResyncCommand $command
     * @param array $users
     * @param array $latestByUser
     * @return array{0: array{synced: list<array<string,string>>, unchanged: int, skipped: int, errors: list<array{userKey:string,message:string}>}, 1: int}
     * @throws ReflectionException
     */
    private function bucket( AuthInvitationsResyncCommand $command , array $users , array $latestByUser ) :array
    {
        $method = new ReflectionMethod( $command , 'bucketUsers' ) ;
        return $method->invoke( $command , $users , $latestByUser ) ;
    }

    // =========================================================================
    // indexLatestInvitations
    // =========================================================================

    /**
     * @return void
     * @throws ReflectionException
     */
    public function testIndexLatestInvitationsKeepsTheMostRecentRowPerUser() :void
    {
        $command = $this->commandWithoutKernel() ;

        $invitations =
        [
            $this->invitation( 'inv-1' , 'u-42' , 'expired'   , '2026-04-01T00:00:00Z' ) ,
            $this->invitation( 'inv-3' , 'u-42' , 'cancelled' , '2026-04-30T00:00:00Z' ) , // newest for u-42
            $this->invitation( 'inv-2' , 'u-42' , 'pending'   , '2026-04-15T00:00:00Z' ) ,
            $this->invitation( 'inv-4' , 'u-99' , 'accepted'  , '2026-04-20T00:00:00Z' ) ,
        ] ;

        $latest = $this->indexLatest( $command , $invitations ) ;

        $this->assertCount( 2 , $latest ) ;
        $this->assertSame( 'inv-3'    , $latest[ 'u-42' ]->_key         ) ;
        $this->assertSame( 'cancelled', $latest[ 'u-42' ]->actionStatus ) ;
        $this->assertSame( 'inv-4'    , $latest[ 'u-99' ]->_key         ) ;
    }

    /**
     * @return void
     * @throws ReflectionException
     */
    public function testIndexLatestInvitationsSkipsRowsWithMissingObject() :void
    {
        $command = $this->commandWithoutKernel() ;

        $orphan         = new stdClass() ;
        $orphan->_key   = 'inv-orphan' ;
        $orphan->object = '' ;

        $invitations =
        [
            $orphan ,
            $this->invitation( 'inv-1' , 'u-42' , 'pending' , '2026-04-01T00:00:00Z' ) ,
        ] ;

        $latest = $this->indexLatest( $command , $invitations ) ;

        $this->assertSame( [ 'u-42' ] , array_keys( $latest ) ) ;
    }

    /**
     * @return void
     * @throws ReflectionException
     */
    public function testIndexLatestInvitationsBreaksTimestampTiesByKey() :void
    {
        $command = $this->commandWithoutKernel() ;

        // Two rows on the same user with identical `created` — the
        // tie-breaker is `_key` lexicographic order so the result
        // stays deterministic even when timestamps collide.
        $invitations =
        [
            $this->invitation( 'inv-a' , 'u-1' , 'pending'   , '2026-04-01T00:00:00Z' ) ,
            $this->invitation( 'inv-z' , 'u-1' , 'cancelled' , '2026-04-01T00:00:00Z' ) ,
        ] ;

        $latest = $this->indexLatest( $command , $invitations ) ;

        $this->assertSame( 'inv-z'    , $latest[ 'u-1' ]->_key         ) ;
        $this->assertSame( 'cancelled', $latest[ 'u-1' ]->actionStatus ) ;
    }

    // =========================================================================
    // bucketUsers
    // =========================================================================

    /**
     * @return void
     * @throws ReflectionException
     */
    public function testBucketUsersDetectsDriftWhenCurrentDiffersFromTarget() :void
    {
        $command = $this->commandWithoutKernel() ;

        $users        = [ $this->user( 'u-42' , 'pending' ) ] ;
        $latestByUser =
        [
            'u-42' => $this->invitation( 'inv-1' , 'u-42' , 'cancelled' , '2026-04-30T00:00:00Z' ) ,
        ] ;

        [ $buckets , $total ] = $this->bucket( $command , $users , $latestByUser ) ;

        $this->assertSame( 1 , $total ) ;
        $this->assertCount( 1 , $buckets[ 'synced' ] ) ;
        $this->assertSame
        (
            [ 'userKey' => 'u-42' , 'current' => 'pending' , 'target' => 'cancelled' ] ,
            $buckets[ 'synced' ][ 0 ]
        ) ;
        $this->assertSame( 0 , $buckets[ 'unchanged' ] ) ;
        $this->assertSame( 0 , $buckets[ 'skipped'   ] ) ;
    }

    /**
     * @return void
     * @throws ReflectionException
     */
    public function testBucketUsersCountsUnchangedWhenCurrentEqualsTarget() :void
    {
        $command = $this->commandWithoutKernel() ;

        $users        = [ $this->user( 'u-42' , 'cancelled' ) ] ;
        $latestByUser =
        [
            'u-42' => $this->invitation( 'inv-1' , 'u-42' , 'cancelled' , '2026-04-30T00:00:00Z' ) ,
        ] ;

        [ $buckets , $total ] = $this->bucket( $command , $users , $latestByUser ) ;

        $this->assertSame( 1 , $total ) ;
        $this->assertCount( 0 , $buckets[ 'synced' ] ) ;
        $this->assertSame( 1 , $buckets[ 'unchanged' ] ) ;
    }

    /**
     * @return void
     * @throws ReflectionException
     */
    public function testBucketUsersSkipsActivatedUsersEvenWhenDesynced() :void
    {
        $command = $this->commandWithoutKernel() ;

        // user has a stale 'pending' but loginsCount > 0 ⇒ mirror irrelevant.
        $users        = [ $this->user( 'u-42' , 'pending' , loginsCount: 3 ) ] ;
        $latestByUser =
        [
            'u-42' => $this->invitation( 'inv-1' , 'u-42' , 'cancelled' , '2026-04-30T00:00:00Z' ) ,
        ] ;

        [ $buckets , $total ] = $this->bucket( $command , $users , $latestByUser ) ;

        $this->assertSame( 1 , $total ) ;
        $this->assertCount( 0 , $buckets[ 'synced' ] ) ;
        $this->assertSame( 0 , $buckets[ 'unchanged' ] ) ;
        $this->assertSame( 1 , $buckets[ 'skipped'   ] ) ;
    }

    /**
     * @return void
     * @throws ReflectionException
     */
    public function testBucketUsersTargetsExpiredWhenTheAwaitedInvitationIsGone() :void
    {
        $command = $this->commandWithoutKernel() ;

        // The invitation of u-42 was removed long after its end : it cannot be
        // waited for any more, target = 'expired'. Those of u-43 and u-44 too,
        // and what the users say is the only trace left : nothing to write.
        $users =
        [
            $this->user( 'u-42' , 'pending'   ) ,
            $this->user( 'u-43' , 'cancelled' ) ,
            $this->user( 'u-44' , 'expired'   ) ,
        ] ;
        $latestByUser = [] ;

        [ $buckets , $total ] = $this->bucket( $command , $users , $latestByUser ) ;

        $this->assertSame( 3 , $total ) ;
        $this->assertCount( 1 , $buckets[ 'synced' ] ) ;
        $this->assertSame( 'u-42'    , $buckets[ 'synced' ][ 0 ][ 'userKey' ] ) ;
        $this->assertSame( 'expired' , $buckets[ 'synced' ][ 0 ][ 'target'  ] ) ;
        $this->assertSame( 2 , $buckets[ 'unchanged' ] ) ;
    }

    /**
     * @return void
     * @throws ReflectionException
     */
    public function testBucketUsersRendersNullCurrentAsPlaceholder() :void
    {
        $command = $this->commandWithoutKernel() ;

        // Brand-new user document with no invitationStatus field at all
        // (legacy data). The diff row must still be emitted, with a
        // visible placeholder in the `current` column.
        $users        = [ $this->user( 'u-42' , null ) ] ;
        $latestByUser = [] ;

        [ $buckets , $total ] = $this->bucket( $command , $users , $latestByUser ) ;

        $this->assertSame( 1 , $total ) ;
        $this->assertSame( '∅'    , $buckets[ 'synced' ][ 0 ][ 'current' ] ) ;
        $this->assertSame( 'none' , $buckets[ 'synced' ][ 0 ][ 'target'  ] ) ;
    }

    /**
     * @return void
     * @throws ReflectionException
     */
    public function testBucketUsersHandlesAMixOfStatesInASinglePass() :void
    {
        $command = $this->commandWithoutKernel() ;

        $users =
        [
            $this->user( 'u-1' , 'pending'   ) , // synced  : pending → cancelled
            $this->user( 'u-2' , 'cancelled' ) , // unchanged
            $this->user( 'u-3' , 'pending'   , loginsCount: 5 ) , // skipped (activated)
            $this->user( 'u-4' , 'pending'   )  , // synced  : pending → expired (no invitation)
        ] ;

        $latestByUser =
        [
            'u-1' => $this->invitation( 'inv-1' , 'u-1' , 'cancelled' , '2026-04-30T00:00:00Z' ) ,
            'u-2' => $this->invitation( 'inv-2' , 'u-2' , 'cancelled' , '2026-04-30T00:00:00Z' ) ,
            'u-3' => $this->invitation( 'inv-3' , 'u-3' , 'cancelled' , '2026-04-30T00:00:00Z' ) ,
        ] ;

        [ $buckets , $total ] = $this->bucket( $command , $users , $latestByUser ) ;

        $this->assertSame( 4 , $total ) ;
        $this->assertCount( 2 , $buckets[ 'synced' ] ) ;
        $this->assertSame( 1 , $buckets[ 'unchanged' ] ) ;
        $this->assertSame( 1 , $buckets[ 'skipped'   ] ) ;

        $syncedKeys = array_column( $buckets[ 'synced' ] , 'userKey' ) ;
        sort( $syncedKeys ) ;
        $this->assertSame( [ 'u-1' , 'u-4' ] , $syncedKeys ) ;
    }

    /**
     * A user document without a key is counted as inspected, but lands in no bucket.
     *
     * @throws ReflectionException
     */
    public function testBucketUsersPassesOverAUserWithoutKey() :void
    {
        $command = $this->commandWithoutKernel() ;

        [ $buckets , $total ] = $this->bucket( $command , [ new stdClass() , $this->user( '100001' , 'pending' ) ] , [] ) ;

        $this->assertSame( 2 , $total ) ;
        $this->assertSame( [ '100001' ] , array_column( $buckets[ 'synced' ] , 'userKey' ) ) ;
        $this->assertSame( 0 , $buckets[ 'unchanged' ] ) ;
        $this->assertSame( 0 , $buckets[ 'skipped'   ] ) ;
    }

    // =========================================================================
    // execute
    // =========================================================================

    /**
     * Without its two models, the command fails before reading anything.
     */
    public function testExecuteFailsWithoutItsModels() :void
    {
        [ $status , $output ] = $this->resync( new AuthInvitationsResyncCommand( 'auth:invitations:resync' , new Container() ) ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertStringContainsString( 'Required models are not configured — aborting.' , $output ) ;
    }

    /**
     * Without the force option, the diffs are listed and nothing is written.
     */
    public function testExecuteWithoutForceWritesNothing() :void
    {
        $users = $this->usersModel( $this->users() ) ;
        $users->expects( $this->never() )->method( 'update' ) ;

        [ $status , $output ] = $this->resync( $this->resyncCommand( $users ) ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertStringContainsString( 'Indexed latest invitation for 3 user(s).' , $output ) ;
        $this->assertStringContainsString( 'Inspected 4 user(s).' , $output ) ;
        $this->assertStringContainsString( 'Diffs — 2 user(s) need a write' , $output ) ;
        $this->assertStringContainsString( 'users/100001 invitationStatus: pending → cancelled' , $output ) ;
        $this->assertStringContainsString( 'users/100004 invitationStatus: ∅ → none' , $output ) ;
        $this->assertStringContainsString( 'Unchanged : 1' , $output ) ;
        $this->assertStringContainsString( 'Skipped : 1' , $output ) ;
        $this->assertStringContainsString( 'Dry-run. Re-run with --force to apply the 2 diff(s).' , $output ) ;
    }

    /**
     * With the force option, only the users out of sync are written, each with its target status.
     */
    public function testExecuteWithForceWritesTheDiffsOnly() :void
    {
        $updates = [] ;

        $users = $this->usersModel( $this->users() ) ;
        $users->expects( $this->exactly( 2 ) )->method( 'update' )->willReturnCallback( function( array $init ) use ( &$updates ) :?object
        {
            $updates[] = $init ;
            return null ;
        }) ;

        [ $status , $output ] = $this->resync( $this->resyncCommand( $users ) , force : true ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertSame( [ '100001' , '100004' ] , array_column( $updates , Arango::VALUE ) ) ;
        $this->assertSame( [ 'cancelled' , 'none' ] , array_column( array_column( $updates , Arango::DOC ) , User::INVITATION_STATUS ) ) ;
        $this->assertStringContainsString( 'Applied 2 diff(s).' , $output ) ;
    }

    /**
     * Users already in sync end in success without any write, with or without the force option.
     */
    public function testExecuteWithEveryUserInSyncWritesNothing() :void
    {
        $users = $this->usersModel( [ $this->user( '100002' , 'cancelled' ) ] ) ;
        $users->expects( $this->never() )->method( 'update' ) ;

        [ $status , $output ] = $this->resync( $this->resyncCommand( $users ) , force : true ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertStringContainsString( 'All users are in sync — nothing to do.' , $output ) ;
    }

    /**
     * A listing that throws fails the command with its message.
     */
    public function testExecuteFailsWhenAListingThrows() :void
    {
        $users = $this->getMockBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods( [ 'list' , 'update' ] )->getMock() ;
        $users->method( 'list' )->willThrowException( new RuntimeException( 'connection refused' ) ) ;
        $users->expects( $this->never() )->method( 'update' ) ;

        [ $status , $output ] = $this->resync( $this->resyncCommand( $users ) , force : true ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertStringContainsString( 'Unexpected error: connection refused' , $output ) ;
    }

    /**
     * A write the users model refuses is named with its message and fails the command, while the other
     * users are still written.
     */
    public function testExecuteReportsTheWritesThatThrow() :void
    {
        $written = [] ;

        $users = $this->usersModel( $this->users() ) ;
        $users->expects( $this->exactly( 2 ) )->method( 'update' )->willReturnCallback( function( array $init ) use ( &$written ) :?object
        {
            if( $init[ Arango::VALUE ] === '100001' )
            {
                throw new RuntimeException( 'write refused for 100001' ) ;
            }

            $written[] = $init[ Arango::VALUE ] ;
            return null ;
        }) ;

        [ $status , $output ] = $this->resync( $this->resyncCommand( $users ) , force : true ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertSame( [ '100004' ] , $written ) ;
        $this->assertStringContainsString( 'Errors — 1' , $output ) ;
        $this->assertStringContainsString( 'users/100001 write refused for 100001' , $output ) ;
        $this->assertStringContainsString( 'Applied 1 diff(s), failed 1.' , $output ) ;
        $this->assertStringNotContainsString( '[OK]' , $output ) ;
    }

    /**
     * The invitations of the users of {@see users()}.
     */
    private function invitationsModel() :Documents
    {
        $invitations = $this->getMockBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods( [ 'list' ] )->getMock() ;

        $invitations->method( 'list' )->willReturn
        ([
            $this->invitation( '200001' , '100001' , 'pending'   , '2026-04-01T00:00:00Z' ) ,
            $this->invitation( '200002' , '100001' , 'cancelled' , '2026-04-30T00:00:00Z' ) ,
            $this->invitation( '200003' , '100002' , 'cancelled' , '2026-04-30T00:00:00Z' ) ,
            $this->invitation( '200004' , '100003' , 'pending'   , '2026-04-30T00:00:00Z' ) ,
        ]) ;

        return $invitations ;
    }

    /**
     * Runs the command, and returns the exit status with the output, its whitespace collapsed so a
     * wrapped line still reads as one.
     *
     * @return array{ 0: int, 1: string }
     */
    private function resync( AuthInvitationsResyncCommand $command , bool $force = false ) :array
    {
        $tester = new CommandTester( $command ) ;
        $status = $tester->execute( $force ? [ '--' . AuthInvitationsResyncCommand::OPTION_FORCE => true ] : [] , [ 'interactive' => false ] ) ;

        return [ $status , (string) preg_replace( '/\s+/' , ' ' , $tester->getDisplay() ) ] ;
    }

    /**
     * The command over the given users model and the invitations of {@see invitationsModel()}.
     */
    private function resyncCommand( Documents $users ) :AuthInvitationsResyncCommand
    {
        return new AuthInvitationsResyncCommand
        (
            'auth:invitations:resync' ,
            new Container() ,
            [
                AuthInvitationsResyncCommand::INVITATIONS_MODEL => $this->invitationsModel() ,
                AuthInvitationsResyncCommand::USERS_MODEL       => $users ,
            ]
        ) ;
    }

    /**
     * Four users : one out of sync with its latest invitation, one in sync, one activated, and one
     * without invitation nor status.
     *
     * @return array<int, stdClass>
     */
    private function users() :array
    {
        return
        [
            $this->user( '100001' , 'pending'   ) ,
            $this->user( '100002' , 'cancelled' ) ,
            $this->user( '100003' , 'pending'   , loginsCount : 2 ) ,
            $this->user( '100004' , null        ) ,
        ] ;
    }

    /**
     * A users model listing the given users.
     *
     * @param array<int, stdClass> $users
     *
     * @return Documents&MockObject
     */
    private function usersModel( array $users ) :Documents&MockObject
    {
        $model = $this->getMockBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods( [ 'list' , 'update' ] )->getMock() ;
        $model->method( 'list' )->willReturn( $users ) ;

        return $model ;
    }
}
