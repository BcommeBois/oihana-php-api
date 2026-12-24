<?php

namespace oihana\api\commands\medias ;

use InvalidArgumentException ;
use Throwable ;

use DI\Container ;
use DI\DependencyException ;
use DI\NotFoundException ;

use oihana\api\medias\MediaDepositExaminer ;
use oihana\commands\enums\ExitCode ;
use oihana\commands\Kernel ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;

use Symfony\Component\Console\Input\InputInterface ;
use Symfony\Component\Console\Output\OutputInterface ;

use function oihana\core\container\resolveDependency ;

/**
 * Examines the files sent by the share links that still wait ({@see MediaDepositExaminer}) : those not examined right after
 * they came, those whose examination broke off, and those that wait for some room or for their folder.
 *
 * It is made for a scheduled task, every few minutes : it stops by itself after {@see MediaDepositExaminer::MAX_SECONDS}
 * seconds, and two runs at once never examine the same file.
 *
 * It ends on a failure when an examination broke, or when the examiner does not answer and a file has waited for it more than
 * {@see MediaDepositExaminer::LATE_MINUTES} minutes : a short stop, an update of the examiner, alerts nobody.
 *
 * ```shell
 * bin/console.php command:medias:deposits:examine
 * ```
 *
 * @package oihana\api\commands\medias
 * @author  Marc Alcaraz
 */
class MediasDepositsExamineCommand extends Kernel
{
    /**
     * Creates the command.
     *
     * @param string|null         $name      The name of the command.
     * @param Container           $container The DI container.
     * @param array<string,mixed> $init      The options of a command, and {@see self::EXAMINER}.
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws InvalidArgumentException When what examines the files is missing.
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     */
    public function __construct( ?string $name , Container $container , array $init = [] )
    {
        parent::__construct( $name , $container , $init ) ;

        $examiner = resolveDependency( $init[ self::EXAMINER ] ?? null , $container ) ;

        if ( !$examiner instanceof MediaDepositExaminer )
        {
            throw new InvalidArgumentException( 'The files sent by the share links are examined by an examiner, as an instance or a service of the container.' ) ;
        }

        $this->examiner = $examiner ;
    }

    /**
     * The option of what examines the files : a {@see MediaDepositExaminer} instance, or its service in the container.
     */
    public const string EXAMINER = 'examiner' ;

    /**
     * What examines the files.
     */
    protected MediaDepositExaminer $examiner ;

    /**
     * Examines the files that wait.
     *
     * @param InputInterface  $input  The input.
     * @param OutputInterface $output The output.
     *
     * @return int {@see ExitCode::SUCCESS}, or {@see ExitCode::FAILURE} when someone must look at it.
     */
    protected function execute( InputInterface $input , OutputInterface $output ) :int
    {
        [ $io , $timestamp ] = $this->startCommand( $input , $output ) ;

        $io->title( 'Media library — the files sent by the share links' ) ;

        try
        {
            $run = $this->examiner->run() ;
        }
        catch ( Throwable $exception )
        {
            $io->error( sprintf( 'The files that wait cannot be read : %s' , $exception->getMessage() ) ) ;

            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        foreach ( $run->counts as $status => $count )
        {
            $io->writeln( sprintf( '  %s : %d' , $status , $count ) ) ;
        }

        foreach ( $run->failures as $failure )
        {
            $io->writeln( sprintf( '  <error>failed</error> %s' , $failure ) ) ;
        }

        $io->newLine() ;

        $failed = $run->failures !== [] || $run->late ;

        match ( true )
        {
            $run->late             => $io->error( sprintf( 'The examiner does not answer, and a file has waited for it more than %d minutes : %s' , MediaDepositExaminer::LATE_MINUTES , $run->stopped ) ) ,
            $run->failures !== []  => $io->error( sprintf( '%d examinations failed.' , count( $run->failures ) ) ) ,
            $run->stopped !== null => $io->warning( sprintf( 'The examiner does not answer, the files wait : %s' , $run->stopped ) ) ,
            $run->counts === []    => $io->success( 'No file to examine.' ) ,
            default                => $io->success( sprintf( '%d files examined.' , array_sum( $run->counts ) ) ) ,
        } ;

        return $this->endCommand( $input , $output , $failed ? ExitCode::FAILURE : ExitCode::SUCCESS , $timestamp ) ;
    }
}
