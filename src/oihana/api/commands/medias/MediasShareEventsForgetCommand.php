<?php

namespace oihana\api\commands\medias ;

use InvalidArgumentException ;
use Throwable ;

use DI\Container ;
use DI\DependencyException ;
use DI\NotFoundException ;

use oihana\api\medias\MediaShareEvents ;
use oihana\commands\enums\ExitCode ;
use oihana\commands\Kernel ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;

use Symfony\Component\Console\Input\InputInterface ;
use Symfony\Component\Console\Input\InputOption ;
use Symfony\Component\Console\Output\OutputInterface ;

use function oihana\core\container\resolveDependency ;

/**
 * Erases the address of the visitor from the lines of the journal of the shares older than the days it is kept
 * ({@see MediaShareEvents::forget()}) ; the lines stay, until their own retention removes them.
 *
 * - dry-run by default : it counts the lines that would lose their address, and changes nothing ;
 * - `--yes` (or `-y`) erases.
 *
 * ```shell
 * bin/console.php command:medias:shares:events:forget
 * bin/console.php command:medias:shares:events:forget --yes
 * ```
 *
 * @package oihana\api\commands\medias
 * @author  Marc Alcaraz
 */
class MediasShareEventsForgetCommand extends Kernel
{
    /**
     * Creates the command.
     *
     * @param string|null         $name      The name of the command.
     * @param Container           $container The DI container.
     * @param array<string,mixed> $init      The options of a command, and {@see self::EVENTS}.
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws InvalidArgumentException When the journal is missing.
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     */
    public function __construct( ?string $name , Container $container , array $init = [] )
    {
        parent::__construct( $name , $container , $init ) ;

        $events = resolveDependency( $init[ self::EVENTS ] ?? null , $container ) ;

        if ( !$events instanceof MediaShareEvents )
        {
            throw new InvalidArgumentException( 'The addresses are erased from the journal of the shares, as an instance or a service of the container.' ) ;
        }

        $this->events = $events ;
    }

    /**
     * The option of the journal : a {@see MediaShareEvents} instance, or its service in the container.
     */
    public const string EVENTS = 'events' ;

    /**
     * The option that erases, instead of counting.
     */
    public const string OPTION_YES = 'yes' ;

    /**
     * The journal.
     */
    protected MediaShareEvents $events ;

    /**
     * Declares the options.
     *
     * @return void
     */
    protected function configure() :void
    {
        $this->addOption
        (
            name        : self::OPTION_YES ,
            shortcut    : 'y' ,
            mode        : InputOption::VALUE_NONE ,
            description : 'Erase the addresses, instead of counting them.'
        ) ;
    }

    /**
     * Counts, or erases, the addresses older than the days they are kept.
     *
     * @param InputInterface  $input  The input.
     * @param OutputInterface $output The output.
     *
     * @return int {@see ExitCode::SUCCESS}, or {@see ExitCode::FAILURE} when the journal cannot be read or written.
     */
    protected function execute( InputInterface $input , OutputInterface $output ) :int
    {
        [ $io , $timestamp ] = $this->startCommand( $input , $output ) ;

        $io->title( 'Media library — the addresses of the journal of the shares' ) ;

        $yes = (bool) $input->getOption( self::OPTION_YES ) ;

        try
        {
            if ( !$yes )
            {
                $io->writeln( '  <comment>DRY-RUN</comment> — nothing is erased. Run again with <info>--yes</info> to erase.' ) ;
                $io->newLine() ;
                $io->success( sprintf( 'Dry run complete. %d lines older than %d days would lose their address.' , $this->events->aged() , $this->events->ipDays ) ) ;
            }
            else
            {
                $io->success( sprintf( 'Addresses erased : %d lines older than %d days.' , $this->events->forget() , $this->events->ipDays ) ) ;
            }
        }
        catch ( Throwable $exception )
        {
            $io->error( sprintf( 'The journal of the shares cannot be %s : %s' , $yes ? 'written' : 'read' , $exception->getMessage() ) ) ;

            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
    }
}
