<?php

namespace tests\oihana\api\commands\auth ;

use Closure;
use RuntimeException;
use Throwable;

use DI\Container;

use oihana\api\commands\auth\AuthDropApplicationsCommand;
use oihana\commands\enums\ExitCode;

use org\schema\constants\Schema;
use org\schema\helpers\SchemaResolver;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use stdClass;

use Symfony\Component\Console\Tester\CommandTester;

/**
 * An `auth:drop:applications` over an ArangoDB double : it holds the collections it is given, answers
 * the rbac scans in their order, and records the rows it is asked to remove and the collections it is
 * asked to drop.
 */
final class AuthDropApplicationsDoubleCommand extends AuthDropApplicationsCommand
{
    /**
     * Creates the command over its database double.
     *
     * @param array<int, string>                      $held        The collections the database holds.
     * @param array<int, array<int, mixed>|Throwable> $scanAnswers The answers of the rbac scans, in their order.
     * @param array<int, string>                      $refusedKeys The rbac keys whose removal throws.
     * @param array<string, bool|Throwable>           $dropAnswers The answer of the drop of a collection ; true when absent.
     */
    public function __construct
    (
        private readonly array $held        = [] ,
        private array          $scanAnswers = [] ,
        private readonly array $refusedKeys = [] ,
        private readonly array $dropAnswers = [] ,
    )
    {
        parent::__construct( 'auth:drop:applications' , new Container() ) ;
    }

    /**
     * The collections dropped, in their order.
     *
     * @var array<int, string>
     */
    public array $dropped = [] ;

    /**
     * The binds of every removal that went through, in their order.
     *
     * @var array<int, array<mixed>>
     */
    public array $removals = [] ;

    public function collectionDrop( string $name ) :bool
    {
        $answer = $this->dropAnswers[ $name ] ?? true ;

        if( $answer instanceof Throwable )
        {
            throw $answer ;
        }

        if( $answer )
        {
            $this->dropped[] = $name ;
        }

        return $answer ;
    }

    public function collectionExists( string $name ) :bool
    {
        return in_array( $name , $this->held , true ) ;
    }

    /**
     * Answers the next rbac scan.
     *
     * @return array<int, mixed>
     */
    public function getDocuments
    (
        string                             $query    ,
        array                              $bindVars = [] ,
        array                              $options  = [] ,
        bool                               $raw      = false ,
        null|SchemaResolver|Closure|string $schema   = null ,
        array                              $context  = [] ,
    )
    :array
    {
        $answer = array_shift( $this->scanAnswers ) ?? [] ;

        if( $answer instanceof Throwable )
        {
            throw $answer ;
        }

        return $answer ;
    }

    /**
     * Records the removal of an rbac row, or refuses it.
     */
    public function prepareAndExecute( string $query , array $bindVars = [] , array $options = [] , ?array $optionalBinds = null ) :static
    {
        if( in_array( $bindVars[ 'key' ] ?? null , $this->refusedKeys , true ) )
        {
            throw new RuntimeException( 'write refused' ) ;
        }

        $this->removals[] = $bindVars ;

        return $this ;
    }
}

/**
 * Tests that `auth:drop:applications` only reports without its force option, removes exactly the rbac rows
 * its scans target, drops the edge collections before the document one, and fails on any step it could
 * not complete.
 */
#[CoversClass( AuthDropApplicationsCommand::class )]
final class AuthDropApplicationsCommandTest extends TestCase
{
    /**
     * The four legacy collections, in the order the command drops them.
     */
    private const array LEGACY =
    [
        'application_has_permissions' ,
        'application_has_policies'    ,
        'api_has_applications'        ,
        'applications'                ,
    ] ;

    /**
     * Without the force option, every row and collection is listed, nothing is removed nor dropped.
     */
    public function testWithoutForceOnlyReports() :void
    {
        $command = new AuthDropApplicationsDoubleCommand
        (
            held        : [ 'rbac' , ...self::LEGACY ] ,
            scanAnswers : [ $this->objectRows() , $this->subjectRows() ] ,
        ) ;

        [ $status , $output ] = $this->drop( $command ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertSame( [] , $command->removals ) ;
        $this->assertSame( [] , $command->dropped ) ;
        $this->assertStringContainsString( 'Dry-run mode' , $output ) ;
        $this->assertStringContainsString( 'Would purge fictional-role on /applications (_key=100001, object-match)' , $output ) ;
        $this->assertStringContainsString( 'Would purge fictional-role on /me/applications (_key=100002, object-match)' , $output ) ;
        $this->assertStringContainsString( 'Would purge service-100009 on /users (_key=100003, subject-match)' , $output ) ;
        $this->assertStringContainsString( '2 rbac row(s) would be purged.' , $output ) ;
        $this->assertStringContainsString( 'Would drop application_has_permissions (edge)' , $output ) ;
        $this->assertStringContainsString( 'Would drop applications ' , $output ) ;
        $this->assertStringContainsString( 'Re-run with --force to actually perform the cleanup.' , $output ) ;
    }

    /**
     * With the force option, only the rows the scans return are removed — a row without a key is passed
     * over —, then the edges are dropped before the document collection.
     */
    public function testForceRemovesTheTargetedRowsAndDropsTheCollections() :void
    {
        $command = new AuthDropApplicationsDoubleCommand
        (
            held        : [ 'rbac' , ...self::LEGACY ] ,
            scanAnswers : [ $this->objectRows() , $this->subjectRows() ] ,
        ) ;

        [ $status , $output ] = $this->drop( $command , force : true ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertSame( [ [ 'key' => '100001' ] , [ 'key' => '100002' ] , [ 'key' => '100003' ] ] , $command->removals ) ;
        $this->assertSame( self::LEGACY , $command->dropped ) ;
        $this->assertStringNotContainsString( 'Dry-run mode' , $output ) ;
        $this->assertStringContainsString( 'Purged fictional-role on /applications (_key=100001)' , $output ) ;
        $this->assertStringContainsString( '2 rbac row(s) purged.' , $output ) ;
        $this->assertStringContainsString( 'Dropped api_has_applications (edge)' , $output ) ;
        $this->assertStringContainsString( 'Legacy applications residue dropped.' , $output ) ;
    }

    /**
     * Once everything is gone, a second run skips every step and still succeeds.
     */
    public function testNothingLeftSkipsEveryStep() :void
    {
        $command = new AuthDropApplicationsDoubleCommand() ;

        [ $status , $output ] = $this->drop( $command , force : true ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertSame( [] , $command->removals ) ;
        $this->assertSame( [] , $command->dropped ) ;
        $this->assertStringContainsString( 'rbac collection missing — skipping.' , $output ) ;
        $this->assertStringContainsString( 'applications collection missing — skipping subject sweep.' , $output ) ;
        $this->assertStringContainsString( 'Skipped applications (not present)' , $output ) ;
    }

    /**
     * An rbac without legacy rows is reported as such, and the subject sweep is skipped when the
     * `applications` collection is gone.
     */
    public function testAnRbacWithoutLegacyRowsMatchesNothing() :void
    {
        $command = new AuthDropApplicationsDoubleCommand( held : [ 'rbac' ] , scanAnswers : [ [] ] ) ;

        [ $status , $output ] = $this->drop( $command , force : true ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertSame( [] , $command->removals ) ;
        $this->assertStringContainsString( 'No rbac rows matched.' , $output ) ;
        $this->assertStringContainsString( 'applications collection missing — skipping subject sweep.' , $output ) ;
    }

    /**
     * The subject sweep needs the rbac as much as the `applications` collection.
     */
    public function testTheSubjectSweepIsSkippedWithoutRbac() :void
    {
        $command = new AuthDropApplicationsDoubleCommand( held : [ 'applications' ] ) ;

        [ $status , $output ] = $this->drop( $command , force : true ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertSame( [] , $command->removals ) ;
        $this->assertSame( [ 'applications' ] , $command->dropped ) ;
        $this->assertStringNotContainsString( 'skipping subject sweep' , $output ) ;
        $this->assertSame( 2 , substr_count( $output , 'rbac collection missing — skipping.' ) ) ;
    }

    /**
     * A scan that throws fails its step, without stopping the others.
     */
    public function testAFailedScanFailsTheCommand() :void
    {
        $command = new AuthDropApplicationsDoubleCommand
        (
            held        : [ 'rbac' , 'applications' ] ,
            scanAnswers : [ new RuntimeException( 'scan refused' ) , new RuntimeException( 'scan refused' ) ] ,
        ) ;

        [ $status , $output ] = $this->drop( $command , force : true ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertSame( 2 , substr_count( $output , 'Failed to scan rbac: scan refused' ) ) ;
        $this->assertSame( [ 'applications' ] , $command->dropped , 'the collections step still runs' ) ;
        $this->assertStringContainsString( 'One or more steps failed.' , $output ) ;
        $this->assertStringNotContainsString( 'Legacy applications residue dropped.' , $output ) ;
    }

    /**
     * A removal that throws, a drop answering false and a drop that throws are each named and counted,
     * while the other rows and collections still go.
     */
    public function testFailedWritesFailTheCommand() :void
    {
        $command = new AuthDropApplicationsDoubleCommand
        (
            held        : [ 'rbac' , ...self::LEGACY ] ,
            scanAnswers : [ $this->objectRows() , [] ] ,
            refusedKeys : [ '100001' ] ,
            dropAnswers :
            [
                'application_has_policies' => false ,
                'api_has_applications'     => new RuntimeException( 'drop refused' ) ,
            ] ,
        ) ;

        [ $status , $output ] = $this->drop( $command , force : true ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertSame( [ [ 'key' => '100002' ] ] , $command->removals ) ;
        $this->assertSame( [ 'application_has_permissions' , 'applications' ] , $command->dropped ) ;
        $this->assertStringContainsString( 'Error purging 100001: write refused' , $output ) ;
        $this->assertStringContainsString( 'Drop returned false for application_has_policies' , $output ) ;
        $this->assertStringContainsString( 'Error dropping api_has_applications: drop refused' , $output ) ;
        $this->assertStringContainsString( 'One or more steps failed.' , $output ) ;
    }

    /**
     * Runs the command, and returns the exit status with the output, its whitespace collapsed so a
     * wrapped line still reads as one.
     *
     * @return array{ 0: int, 1: string }
     */
    private function drop( AuthDropApplicationsCommand $command , bool $force = false ) :array
    {
        $tester = new CommandTester( $command ) ;
        $status = $tester->execute( $force ? [ '--' . AuthDropApplicationsCommand::OPTION_FORCE => true ] : [] , [ 'interactive' => false ] ) ;

        return [ $status , (string) preg_replace( '/\s+/' , ' ' , $tester->getDisplay() ) ] ;
    }

    /**
     * The rows of the object sweep : an array row, an object row, and a row without a key.
     *
     * @return array<int, mixed>
     */
    private function objectRows() :array
    {
        $row          = new stdClass() ;
        $row->_key    = '100002' ;
        $row->subject = 'fictional-role' ;
        $row->object  = '/me/applications' ;

        return
        [
            [ Schema::_KEY => '100001' , 'subject' => 'fictional-role' , 'object' => '/applications' ] ,
            $row ,
            [ 'subject' => 'fictional-role' , 'object' => '/applications/100004' ] ,
        ] ;
    }

    /**
     * The rows of the subject sweep.
     *
     * @return array<int, mixed>
     */
    private function subjectRows() :array
    {
        return [ [ Schema::_KEY => '100003' , 'subject' => 'service-100009' , 'object' => '/users' ] ] ;
    }
}
