<?php

namespace tests\oihana\api\commands\auth ;

use oihana\api\commands\auth\AuthInvitationsResyncCommand;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use ReflectionClass;
use ReflectionException;
use ReflectionMethod;

use stdClass;

/**
 * Tests for {@see AuthInvitationsResyncCommand}, focused on the two
 * pure helpers that drive the resync decision :
 *  - `indexLatestInvitations()` keeps only the most recent row per user
 *  - `bucketUsers()` routes each user into synced / unchanged / skipped
 *
 * These are exercised in isolation via reflection so the tests do not
 * have to spin up the Kernel / DI container, while still locking down
 * the command's actual behaviour. The command's I/O surface (dry-run
 * vs --force, console output formatting) is left to manual smoke-tests
 * since the underlying logic is fully covered here.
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
    public function testBucketUsersTargetsNoneWhenUserHasNoInvitation() :void
    {
        $command = $this->commandWithoutKernel() ;

        // No invitation exists for u-42, so target = 'none'.
        // current = 'pending' → diff detected.
        $users        = [ $this->user( 'u-42' , 'pending' ) ] ;
        $latestByUser = [] ;

        [ $buckets , $total ] = $this->bucket( $command , $users , $latestByUser ) ;

        $this->assertSame( 1 , $total ) ;
        $this->assertCount( 1 , $buckets[ 'synced' ] ) ;
        $this->assertSame( 'none' , $buckets[ 'synced' ][ 0 ][ 'target' ] ) ;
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
            $this->user( 'u-4' , 'pending'   )  , // synced  : pending → none (no invitation)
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
}
