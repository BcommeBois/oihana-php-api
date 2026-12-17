<?php

namespace oihana\api\commands\medias ;

use InvalidArgumentException ;

use DI\Container ;
use DI\DependencyException ;
use DI\NotFoundException ;

use oihana\api\medias\diagnosis\OrphanFile ;
use oihana\api\medias\MediaCopier ;
use oihana\commands\enums\ExitCode ;
use oihana\commands\Kernel ;
use oihana\exceptions\BindException ;
use oihana\files\exceptions\StorageException ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;

use Symfony\Component\Console\Input\InputInterface ;
use Symfony\Component\Console\Input\InputOption ;
use Symfony\Component\Console\Output\OutputInterface ;

use function oihana\files\formatFileSize ;

/**
 * The copies of the images of the media library ({@see MediaCopier}).
 *
 * - without an option, it makes the copies that are missing, for the catalogues whose copies are made after the
 *   sending (`copies = "upload"`) ;
 * - `--catalogue <key>` makes them for one catalogue, whatever its moment — after its sizes changed ;
 * - `--prune` lists the copies no record and no setting expects any more — a media purged, a size removed ;
 *   `--prune --yes` removes them.
 *
 * A copy that cannot be made is reported, and the others go on ; the command then ends on a failure.
 *
 * ```shell
 * bin/console.php command:medias:copies
 * bin/console.php command:medias:copies --catalogue products
 * bin/console.php command:medias:copies --prune --yes
 * ```
 *
 * @package oihana\api\commands\medias
 * @author  Marc Alcaraz
 */
class MediasCopiesCommand extends Kernel
{
    /**
     * Creates the command.
     *
     * @param string|null         $name      The name of the command.
     * @param Container           $container The DI container.
     * @param array<string,mixed> $init      The options of a command, and {@see self::COPIER}.
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws InvalidArgumentException When the copier is missing.
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     */
    public function __construct( ?string $name , Container $container , array $init = [] )
    {
        parent::__construct( $name , $container , $init ) ;

        $copier = $init[ self::COPIER ] ?? null ;

        if ( is_string( $copier ) && $container->has( $copier ) )
        {
            $copier = $container->get( $copier ) ;
        }

        if ( !$copier instanceof MediaCopier )
        {
            throw new InvalidArgumentException( 'The copies of the media library need the copier, as an instance or a service of the container.' ) ;
        }

        $this->copier = $copier ;
    }

    /**
     * The option of the copier : a {@see MediaCopier} instance, or its service in the container.
     */
    public const string COPIER = 'copier' ;

    /**
     * The most lines of each list the report prints.
     */
    public const int LINES = 20 ;

    /**
     * The option that makes the copies of one catalogue.
     */
    public const string OPTION_CATALOGUE = 'catalogue' ;

    /**
     * The option that lists the copies no record expects any more.
     */
    public const string OPTION_PRUNE = 'prune' ;

    /**
     * The option that removes, with `--prune`.
     */
    public const string OPTION_YES = 'yes' ;

    /**
     * The copier.
     */
    protected MediaCopier $copier ;

    /**
     * Declares the options.
     *
     * @return void
     */
    protected function configure() :void
    {
        $this->addOption
        (
            name        : self::OPTION_CATALOGUE ,
            shortcut    : 'c' ,
            mode        : InputOption::VALUE_REQUIRED ,
            description : 'Make the copies of this catalogue only, whatever its moment.'
        ) ;

        $this->addOption
        (
            name        : self::OPTION_PRUNE ,
            mode        : InputOption::VALUE_NONE ,
            description : 'List the copies no record and no setting expects any more, instead of making copies.'
        ) ;

        $this->addOption
        (
            name        : self::OPTION_YES ,
            shortcut    : 'y' ,
            mode        : InputOption::VALUE_NONE ,
            description : 'With --prune, remove them.'
        ) ;
    }

    /**
     * Makes the missing copies, or lists — and removes — the copies no longer expected.
     *
     * @param InputInterface  $input  The input.
     * @param OutputInterface $output The output.
     *
     * @return int {@see ExitCode::SUCCESS}, or {@see ExitCode::FAILURE} when a copy could not be made, or the catalogue
     *             given makes no copies.
     *
     * @throws BindException
     * @throws StorageException When a storage of copies cannot be read, or a copy cannot be removed.
     */
    protected function execute( InputInterface $input , OutputInterface $output ) :int
    {
        [ $io , $timestamp ] = $this->startCommand( $input , $output ) ;

        $io->title( 'Media library — copies' ) ;

        if ( (bool) $input->getOption( self::OPTION_PRUNE ) )
        {
            $yes = (bool) $input->getOption( self::OPTION_YES ) ;

            if ( !$yes )
            {
                $io->writeln( '  <comment>DRY-RUN</comment> — nothing is removed. Run again with <info>--prune --yes</info> to remove.' ) ;
                $io->newLine() ;
            }

            $stale = $this->copier->prune( $yes ) ;

            if ( $stale === [] )
            {
                $io->success( 'No copy to remove.' ) ;
                return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
            }

            foreach ( array_slice( $stale , 0 , self::LINES ) as $copy )
            {
                $io->writeln( sprintf( '  %s · %s · %s' , $copy->storage , $copy->key , formatFileSize( $copy->bytes ) ) ) ;
            }

            if ( count( $stale ) > self::LINES )
            {
                $io->writeln( sprintf( '  … and %d more.' , count( $stale ) - self::LINES ) ) ;
            }

            $bytes = array_sum( array_map( static fn( OrphanFile $copy ) :int => $copy->bytes , $stale ) ) ;

            $io->success
            (
                sprintf( $yes ? '%d copies removed, %s.' : '%d copies would be removed, %s.' , count( $stale ) , formatFileSize( $bytes ) )
            ) ;

            return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
        }

        $catalogue = $input->getOption( self::OPTION_CATALOGUE ) ;
        $catalogue = is_string( $catalogue ) && $catalogue !== '' ? $catalogue : null ;

        try
        {
            $run = $this->copier->makeAll( $catalogue ) ;
        }
        catch ( InvalidArgumentException $exception )
        {
            $io->error( $exception->getMessage() ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        foreach ( array_slice( $run->failures , 0 , self::LINES ) as $failure )
        {
            $io->writeln( '  <error>' . $failure . '</error>' ) ;
        }

        if ( count( $run->failures ) > self::LINES )
        {
            $io->writeln( sprintf( '  … and %d more.' , count( $run->failures ) - self::LINES ) ) ;
        }

        $summary = sprintf( '%d copies made, %d already there.' , $run->made , $run->present ) ;

        if ( $run->failures !== [] )
        {
            $io->error( sprintf( '%s %d could not be made.' , $summary , count( $run->failures ) ) ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        $io->success( $summary ) ;

        return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
    }
}
