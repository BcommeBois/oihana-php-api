<?php

namespace oihana\api\commands\medias ;

use InvalidArgumentException ;
use Throwable ;

use DI\Container ;
use DI\DependencyException ;
use DI\NotFoundException ;

use oihana\api\medias\MediaDepositExaminer ;
use oihana\api\medias\MediaDepositNotifier ;
use oihana\commands\enums\ExitCode ;
use oihana\commands\heartbeat\HeartbeatState ;
use oihana\commands\Kernel ;
use oihana\enums\Char ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;

use Symfony\Component\Console\Input\InputInterface ;
use Symfony\Component\Console\Output\OutputInterface ;
use Symfony\Component\Console\Style\SymfonyStyle ;

use function oihana\core\container\resolveDependency ;

/**
 * Examines the files sent by the share links that still wait ({@see MediaDepositExaminer}) : those not examined right after
 * they came, those whose examination broke off, and those that wait for some room or for their folder. Then it tells those
 * who made the links of what came, with the option {@see self::NOTIFIER} ({@see MediaDepositNotifier}).
 *
 * It is made for a scheduled task, every few minutes : it stops by itself after {@see MediaDepositExaminer::MAX_SECONDS}
 * seconds, and two runs at once never examine the same file.
 *
 * It ends on a failure when an examination broke, or when the examiner does not answer and a file has waited for it more than
 * {@see MediaDepositExaminer::LATE_MINUTES} minutes : a short stop, an update of the examiner, alerts nobody.
 *
 * With {@see self::STATE_DIR}, a failure that lasts ends the command on a failure once, then once every
 * {@see self::ALERT_EVERY} seconds : a task run every few minutes does not alert each time.
 *
 * A library without an examiner takes no file by a link : when its service gives null, the command does nothing, and ends well.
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
     * @param array<string,mixed> $init      The options of a command, {@see self::EXAMINER}, and maybe {@see self::NOTIFIER},
     *                                       {@see self::STATE_DIR} and {@see self::ALERT_EVERY}.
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

        $service  = $init[ self::EXAMINER ] ?? null ;
        $examiner = resolveDependency( $service , $container ) ;
        $none     = $examiner === null && is_string( $service ) && $container->has( $service ) ;

        if ( !$examiner instanceof MediaDepositExaminer && !$none )
        {
            throw new InvalidArgumentException( 'The files sent by the share links are examined by an examiner, as an instance or a service of the container.' ) ;
        }

        $notifier = resolveDependency( $init[ self::NOTIFIER ] ?? null , $container ) ;
        $every    = $init[ self::ALERT_EVERY ] ?? null ;
        $stateDir = $init[ self::STATE_DIR   ] ?? null ;

        $this->alertEvery = is_int( $every ) && $every > 0 ? $every : self::DEFAULT_ALERT_EVERY ;
        $this->examiner   = $examiner instanceof MediaDepositExaminer ? $examiner : null ;
        $this->notifier   = $notifier instanceof MediaDepositNotifier ? $notifier : null ;
        $this->stateDir   = is_string( $stateDir ) && $stateDir !== Char::EMPTY ? $stateDir : null ;
    }

    /**
     * The option of the seconds between two alerts of a failure that lasts, {@see self::DEFAULT_ALERT_EVERY} by default.
     */
    public const string ALERT_EVERY = 'alertEvery' ;

    /**
     * The seconds between two alerts of a failure that lasts, by default : an hour.
     */
    public const int DEFAULT_ALERT_EVERY = 3600 ;

    /**
     * The option of what examines the files : a {@see MediaDepositExaminer} instance, or its service in the container, which
     * gives null when the library has no examiner.
     */
    public const string EXAMINER = 'examiner' ;

    /**
     * The option of the mails to those who made the links : a {@see MediaDepositNotifier} instance, or its service in the
     * container. Without it, nobody is told.
     */
    public const string NOTIFIER = 'notifier' ;

    /**
     * The option of the directory where a failure is remembered. Without it, every run that fails alerts.
     */
    public const string STATE_DIR = 'stateDir' ;

    /**
     * The file of {@see self::STATE_DIR} that remembers a failure.
     */
    public const string STATE_FILE = 'medias-deposits-examine.json' ;

    /**
     * The seconds between two alerts of a failure that lasts.
     */
    protected int $alertEvery ;

    /**
     * What examines the files ; null when the library has no examiner.
     */
    protected ?MediaDepositExaminer $examiner ;

    /**
     * The mails to those who made the links ; null sends none.
     */
    protected ?MediaDepositNotifier $notifier ;

    /**
     * The directory where a failure is remembered ; null remembers none.
     */
    protected ?string $stateDir ;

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

        if ( $this->examiner === null )
        {
            $io->writeln( '  No examiner : the library takes no file by a link, there is nothing to do.' ) ;

            return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
        }

        try
        {
            $run = $this->examiner->run() ;
        }
        catch ( Throwable $exception )
        {
            $error = sprintf( 'The files that wait cannot be read : %s' , $exception->getMessage() ) ;

            $io->error( $error ) ;

            return $this->endCommand( $input , $output , $this->exitCodeOf( $io , $error ) , $timestamp ) ;
        }

        foreach ( $run->counts as $status => $count )
        {
            $io->writeln( sprintf( '  %s : %d' , $status , $count ) ) ;
        }

        foreach ( $run->failures as $failure )
        {
            $io->writeln( sprintf( '  <error>failed</error> %s' , $failure ) ) ;
        }

        $error = match ( true )
        {
            $run->late            => sprintf( 'The examiner does not answer, and a file has waited for it more than %d minutes : %s' , MediaDepositExaminer::LATE_MINUTES , $run->stopped ) ,
            $run->failures !== [] => sprintf( '%d examinations failed.' , count( $run->failures ) ) ,
            default               => null ,
        } ;

        try
        {
            $told = $this->notifier?->run() ?? 0 ;

            if ( $told > 0 )
            {
                $io->writeln( sprintf( '  mails sent : %d' , $told ) ) ;
            }
        }
        catch ( Throwable $exception )
        {
            $untold = sprintf( 'Those who made the links cannot be told : %s' , $exception->getMessage() ) ;
            $error  = $error === null ? $untold : $error . PHP_EOL . $untold ;
        }

        $io->newLine() ;

        match ( true )
        {
            $error !== null        => $io->error( $error ) ,
            $run->stopped !== null => $io->warning( sprintf( 'The examiner does not answer, the files wait : %s' , $run->stopped ) ) ,
            $run->counts === []    => $io->success( 'No file to examine.' ) ,
            default                => $io->success( sprintf( '%d files examined.' , array_sum( $run->counts ) ) ) ,
        } ;

        return $this->endCommand( $input , $output , $this->exitCodeOf( $io , $error ) , $timestamp ) ;
    }

    /**
     * The current time, in seconds.
     *
     * @return int
     */
    protected function now() :int
    {
        return time() ;
    }

    /**
     * Says how the command ends : on a failure when someone must be told now, and not when they were told a short while ago.
     *
     * @param SymfonyStyle $io    The console.
     * @param string|null  $error What failed ; null when all is well, and a failure remembered is forgotten.
     *
     * @return int {@see ExitCode::SUCCESS} or {@see ExitCode::FAILURE}.
     */
    private function exitCodeOf( SymfonyStyle $io , ?string $error ) :int
    {
        $file = $this->stateDir !== null && is_dir( $this->stateDir ) ? rtrim( $this->stateDir , Char::SLASH ) . Char::SLASH . self::STATE_FILE : null ;

        if ( $error === null )
        {
            if ( $file !== null && HeartbeatState::read( $file )->isFailing() )
            {
                HeartbeatState::clear( $file ) ;
            }

            return ExitCode::SUCCESS ;
        }

        if ( $file === null )
        {
            return ExitCode::FAILURE ;
        }

        $now   = $this->now() ;
        $state = HeartbeatState::read( $file )->fail( $now , $error ) ;

        if ( $state->isAlertDue( $now , $this->alertEvery ) )
        {
            $state->alert( $now )->write( $file ) ;

            return ExitCode::FAILURE ;
        }

        $state->write( $file ) ;

        $io->writeln( sprintf( '  Told less than %d seconds ago : this run does not alert.' , $this->alertEvery ) ) ;

        return ExitCode::SUCCESS ;
    }
}
