<?php

namespace oihana\api\commands\medias ;

use InvalidArgumentException ;
use Throwable ;

use DI\Container ;
use DI\DependencyException ;
use DI\NotFoundException ;

use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\MediaPurger ;
use oihana\commands\enums\ExitCode ;
use oihana\commands\Kernel ;

use org\schema\constants\Schema ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;

use Symfony\Component\Console\Input\InputInterface ;
use Symfony\Component\Console\Input\InputOption ;
use Symfony\Component\Console\Output\OutputInterface ;

/**
 * Purges the trash of the media library : removes for good the media thrown away for longer than their catalogue
 * keeps them (`trashDays`), then their file when no record holds it any more ({@see MediaPurger}).
 *
 * - dry-run by default : it lists what it would remove, and removes nothing ;
 * - `--yes` (or `-y`) removes ;
 * - `--limit <n>` caps the records read in each catalogue, on one run.
 *
 * A record that cannot be purged is reported, and the others go on ; the command then ends on a failure.
 *
 * ```shell
 * bin/console.php command:medias:trash:purge
 * bin/console.php command:medias:trash:purge --yes
 * ```
 *
 * @package oihana\api\commands\medias
 * @author  Marc Alcaraz
 */
class MediasTrashPurgeCommand extends Kernel
{
    /**
     * Creates the command.
     *
     * @param string|null         $name      The name of the command.
     * @param Container           $container The DI container.
     * @param array<string,mixed> $init      The options of a command, and {@see self::PURGER}.
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws InvalidArgumentException When the way out is missing.
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     */
    public function __construct( ?string $name , Container $container , array $init = [] )
    {
        parent::__construct( $name , $container , $init ) ;

        $purger = $init[ self::PURGER ] ?? null ;

        if ( is_string( $purger ) && $container->has( $purger ) )
        {
            $purger = $container->get( $purger ) ;
        }

        if ( !$purger instanceof MediaPurger )
        {
            throw new InvalidArgumentException( 'The purge of the trash needs the way out of the media library, as an instance or a service of the container.' ) ;
        }

        $this->purger = $purger ;
    }

    /**
     * The option that caps the records read in each catalogue.
     */
    public const string OPTION_LIMIT = 'limit' ;

    /**
     * The option that removes, instead of listing.
     */
    public const string OPTION_YES = 'yes' ;

    /**
     * The option of the way out : a {@see MediaPurger} instance, or its service in the container.
     */
    public const string PURGER = 'purger' ;

    /**
     * The way out.
     */
    protected MediaPurger $purger ;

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
            description : 'Remove the expired media, instead of listing them.'
        ) ;

        $this->addOption
        (
            name        : self::OPTION_LIMIT ,
            mode        : InputOption::VALUE_REQUIRED ,
            description : 'The most records read in each catalogue, on one run. Default : all of them.'
        ) ;
    }

    /**
     * Lists, or removes, the expired media of the trash.
     *
     * @param InputInterface  $input  The input.
     * @param OutputInterface $output The output.
     *
     * @return int {@see ExitCode::SUCCESS}, or {@see ExitCode::FAILURE} when a record could not be purged.
     */
    protected function execute( InputInterface $input , OutputInterface $output ) :int
    {
        [ $io , $timestamp ] = $this->startCommand( $input , $output ) ;

        $io->title( 'Media library — purge of the trash' ) ;

        $yes   = (bool) $input->getOption( self::OPTION_YES ) ;
        $limit = $input->getOption( self::OPTION_LIMIT ) ;
        $limit = is_numeric( $limit ) && (int) $limit > 0 ? (int) $limit : null ;

        if ( !$yes )
        {
            $io->writeln( '  <comment>DRY-RUN</comment> — nothing is removed. Run again with <info>--yes</info> to remove.' ) ;
            $io->newLine() ;
        }

        $expired = $this->purger->expired( $limit ) ;

        if ( $expired === [] )
        {
            $io->writeln( '  <info>No media to purge.</info>' ) ;
            return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
        }

        $failures = 0 ;
        $files    = 0 ;

        foreach ( $expired as $media )
        {
            $line = vsprintf
            (
                '  %s · %s · %s · thrown away on %s' ,
                array_map
                (
                    static fn( string $property ) :string => is_scalar( $media->{ $property } ?? null ) ? (string) $media->{ $property } : '-' ,
                    [ Schema::_KEY , MediaProp::CATALOGUE , Schema::NAME , MediaProp::TRASHED ]
                )
            ) ;

            if ( !$yes )
            {
                $io->writeln( $line ) ;
                continue ;
            }

            try
            {
                $erased = $this->purger->purge( $media ) ;
                $files += $erased ? 1 : 0 ;
                $io->writeln( $line . ( $erased ? ' — purged, file erased' : ' — purged, file kept' ) ) ;
            }
            catch ( Throwable $exception )
            {
                $failures++ ;
                $io->writeln( $line . ' — <error>failed : ' . $exception->getMessage() . '</error>' ) ;
            }
        }

        $io->newLine() ;

        $count = count( $expired ) ;

        if ( !$yes )
        {
            $io->success( sprintf( 'Dry run complete. %d media would be purged.' , $count ) ) ;
            return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
        }

        if ( $failures > 0 )
        {
            $io->error( sprintf( '%d media purged, %d failed ; %d files erased.' , $count - $failures , $failures , $files ) ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        $io->success( sprintf( '%d media purged ; %d files erased.' , $count , $files ) ) ;

        return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
    }
}
