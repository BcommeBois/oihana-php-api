<?php

namespace tests\oihana\api\commands\tests\auth ;

use ReflectionClass;
use ReflectionException;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;

use oihana\api\commands\tests\auth\AuthTestUserPasswordChangeCommand;
use oihana\zitadel\enums\ZitadelErrorId;

/**
 * What the run says when the identity provider stops naming a refusal.
 *
 * 🚨 **Red means this API is broken, and nothing else.** How the provider names
 * its refusals is theirs ; this surface no longer depends on it, so a change of
 * name is **noted**, never failed on. A command that stays red on something
 * nobody can fix stops being read — which is the same broken signal as a green
 * that proves nothing.
 *
 * The notice still has to carry everything needed to act one day : the id that
 * was pinned, the one that came back, the HTTP status — which decides whether the
 * mapping reads the refusal as a fault on their side or as something about the
 * password — and the message, which is what the keyword fallback looks at.
 *
 * Nothing here reaches the provider : the report alone, fed each shape on purpose.
 *
 * The command itself is a live end-to-end runner excluded from the coverage
 * scope (see phpunit.xml `<source><exclude>`), so these checks declare
 * {@see CoversNothing} rather than targeting the excluded class.
 *
 * @package tests\oihana\api\commands\tests\auth
 * @author  Marc Alcaraz
 */
#[CoversNothing]
final class AuthTestUserPasswordChangeCommandTest extends TestCase
{
    /**
     * The body the provider really answers for an unchanged password : a bare
     * internal error, naming no failure mode.
     */
    private const string UNNAMED_INTERNAL_ERROR =
        '{"code":13, "message":"An internal error occurred (COMMAND-CahN2)", "details":[{"id":"COMMAND-CahN2","message":"An internal error occurred"}]}' ;

    /**
     * Runs the notice on a body and answers what was written, and how many drifts
     * the run holds afterwards.
     *
     * @return array{0: string, 1: int} What was written, and the drift tally.
     * @throws ReflectionException
     */
    private function note( string $rawBody , string $expected , ?int $status = null ) :array
    {
        $class   = new ReflectionClass( AuthTestUserPasswordChangeCommand::class ) ;
        $command = $class->newInstanceWithoutConstructor() ;
        $output  = new BufferedOutput() ;
        $io      = new SymfonyStyle( new ArrayInput( [] ) , $output ) ;

        $class->getMethod( 'notePinnedErrorId' )
              ->invokeArgs( $command , [ $io , $rawBody , $expected , $status ] ) ;

        return [ $output->fetch() , (int) $class->getProperty( 'drifts' )->getValue( $command ) ] ;
    }

    /**
     * @throws ReflectionException
     */
    public function testThePinnedIdIsNotedAsSuchAndCountsNoDrift() :void
    {
        [ $written , $drifts ] = $this->note
        (
            '{"message":"Errors.User.Password.Invalid (COMMAND-3M0fs)"}' ,
            ZitadelErrorId::PASSWORD_INVALID ,
            400
        ) ;

        $this->assertSame( 0 , $drifts ) ;
        $this->assertStringContainsString( 'as pinned' , $written ) ;

        // Nothing is dumped when there is nothing to look at.
        $this->assertStringNotContainsString( 'raw body' , $written ) ;
        $this->assertStringNotContainsString( 'http status' , $written ) ;
    }

    /**
     * The shape a drift takes : an id the catalogue does not pin, on a failure mode
     * it does.
     *
     * @throws ReflectionException
     */
    public function testADriftIsNotedWithEverythingNeededToActOnIt() :void
    {
        [ $written , $drifts ] = $this->note( self::UNNAMED_INTERNAL_ERROR , ZitadelErrorId::PASSWORD_NOT_CHANGED , 500 ) ;

        $this->assertSame( 1 , $drifts ) ;

        // what was pinned, and what came back
        $this->assertStringContainsString( ZitadelErrorId::PASSWORD_NOT_CHANGED , $written ) ;
        $this->assertStringContainsString( 'COMMAND-CahN2' , $written ) ;

        // the status, which decides how the mapping reads it
        $this->assertStringContainsString( '500' , $written ) ;

        // and the message, which is what the keyword fallback looks at
        $this->assertStringContainsString( 'An internal error occurred' , $written ) ;
    }

    /**
     * 🚨 A drift is a notice, not a failure : nothing in the wording claims the run
     * went wrong.
     *
     * @throws ReflectionException
     */
    public function testADriftIsNotWordedAsAFailure() :void
    {
        [ $written ] = $this->note( self::UNNAMED_INTERNAL_ERROR , ZitadelErrorId::PASSWORD_NOT_CHANGED , 500 ) ;

        $this->assertStringContainsString( 'drifted' , $written ) ;
        $this->assertStringNotContainsString( '✗' , $written ) ;
    }

    /**
     * @throws ReflectionException
     */
    public function testABodyWithoutAnyIdReadsAsNothing() :void
    {
        [ $written , $drifts ] = $this->note( '{"message":"the tag was stripped"}' , ZitadelErrorId::PASSWORD_INVALID ) ;

        $this->assertSame( 1 , $drifts ) ;
        $this->assertStringContainsString( 'nothing came back' , $written ) ;
        $this->assertStringContainsString( 'the tag was stripped' , $written ) ;
    }

    /**
     * @throws ReflectionException
     */
    public function testAnEmptyBodyReadsAsNothingToo() :void
    {
        [ $written , $drifts ] = $this->note( '' , ZitadelErrorId::PASSWORD_INVALID ) ;

        $this->assertSame( 1 , $drifts ) ;
        $this->assertStringContainsString( 'nothing came back' , $written ) ;
    }

    /**
     * A status is only shown when there was one to show.
     *
     * @throws ReflectionException
     */
    public function testNoStatusIsInventedWhenThereWasNone() :void
    {
        [ $written ] = $this->note( self::UNNAMED_INTERNAL_ERROR , ZitadelErrorId::PASSWORD_NOT_CHANGED ) ;

        $this->assertStringNotContainsString( 'http status' , $written ) ;
        $this->assertStringContainsString( 'raw body' , $written ) ;
    }

    /**
     * A body is excerpted, so one unreadable answer does not bury the report.
     *
     * @throws ReflectionException
     */
    public function testALongBodyIsCutShort() :void
    {
        [ $written ] = $this->note( '(COMMAND-Zzz999) ' . str_repeat( 'x' , 2000 ) , ZitadelErrorId::PASSWORD_INVALID ) ;

        $this->assertStringNotContainsString( str_repeat( 'x' , 1000 ) , $written ) ;
        $this->assertStringContainsString( 'raw body' , $written ) ;
    }

    /**
     * Two drifts in one run are two, not one : the report has to say how much moved.
     *
     * @throws ReflectionException
     */
    public function testDriftsAccumulate() :void
    {
        $class   = new ReflectionClass( AuthTestUserPasswordChangeCommand::class ) ;
        $command = $class->newInstanceWithoutConstructor() ;
        $io      = new SymfonyStyle( new ArrayInput( [] ) , new BufferedOutput() ) ;
        $method  = $class->getMethod( 'notePinnedErrorId' ) ;

        $method->invokeArgs( $command , [ $io , self::UNNAMED_INTERNAL_ERROR , ZitadelErrorId::PASSWORD_NOT_CHANGED , 500 ] ) ;
        $method->invokeArgs( $command , [ $io , '' , ZitadelErrorId::PASSWORD_INVALID , null ] ) ;

        $this->assertSame( 2 , (int) $class->getProperty( 'drifts' )->getValue( $command ) ) ;
    }

    /**
     * The wording of a refusal is theirs too, so where it falls in the catalogue is
     * noted the same way.
     *
     * @throws ReflectionException
     */
    public function testWhereARefusalFallsInTheCatalogueIsNotedNotAsserted() :void
    {
        $class   = new ReflectionClass( AuthTestUserPasswordChangeCommand::class ) ;
        $command = $class->newInstanceWithoutConstructor() ;
        $output  = new BufferedOutput() ;
        $io      = new SymfonyStyle( new ArrayInput( [] ) , $output ) ;
        $method  = $class->getMethod( 'noteCatalogueMatch' ) ;

        // it falls where it is expected to
        $method->invokeArgs( $command , [ $io , '{"message":"(COMMAND-3M0fs)"}' , true , 'in the wrong-password family' ] ) ;

        $this->assertSame( 0 , (int) $class->getProperty( 'drifts' )->getValue( $command ) ) ;

        // and it no longer does
        $method->invokeArgs( $command , [ $io , self::UNNAMED_INTERNAL_ERROR , true , 'in the wrong-password family' ] ) ;

        $this->assertSame( 1 , (int) $class->getProperty( 'drifts' )->getValue( $command ) ) ;
        $this->assertStringContainsString( 'no longer true' , $output->fetch() ) ;
    }
}
