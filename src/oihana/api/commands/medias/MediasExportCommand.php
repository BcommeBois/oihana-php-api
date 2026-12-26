<?php

namespace oihana\api\commands\medias ;

use InvalidArgumentException ;
use JsonException ;

use DI\Container ;
use DI\DependencyException ;
use DI\NotFoundException ;

use oihana\api\medias\MediaExporter ;
use oihana\commands\enums\ExitCode ;
use oihana\commands\Kernel ;
use oihana\enums\Char ;
use oihana\exceptions\BindException ;
use oihana\files\exceptions\DirectoryException ;
use oihana\files\exceptions\FileException ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;

use Symfony\Component\Console\Input\InputArgument ;
use Symfony\Component\Console\Input\InputInterface ;
use Symfony\Component\Console\Input\InputOption ;
use Symfony\Component\Console\Output\OutputInterface ;

use function oihana\core\container\resolveDependency ;
use function oihana\files\formatFileSize ;

/**
 * Writes the media of a catalogue in one archive ({@see MediaExporter}), to bring them in another instance
 * ({@see MediasImportCommand}).
 *
 * - `<catalogue>` is its key, `<file>` the archive to write : a file already there is never replaced ;
 * - `--folder <key>` writes only what a folder holds, at any depth.
 *
 * What stays out — the trash, the closed folders — is counted.
 *
 * ```shell
 * bin/console.php command:medias:export icons /srv/api/exports/icons.zip
 * bin/console.php command:medias:export posters summer.zip --folder 102
 * ```
 *
 * @package oihana\api\commands\medias
 * @author  Marc Alcaraz
 */
class MediasExportCommand extends Kernel
{
    /**
     * Creates the command.
     *
     * @param string|null         $name      The name of the command.
     * @param Container           $container The DI container.
     * @param array<string,mixed> $init      The options of a command, and {@see self::EXPORTER}.
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws InvalidArgumentException When the exporter is missing.
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     */
    public function __construct( ?string $name , Container $container , array $init = [] )
    {
        parent::__construct( $name , $container , $init ) ;

        $exporter = resolveDependency( $init[ self::EXPORTER ] ?? null , $container ) ;

        if ( !$exporter instanceof MediaExporter )
        {
            throw new InvalidArgumentException( 'The export of the media needs the exporter, as an instance or a service of the container.' ) ;
        }

        $this->exporter = $exporter ;
    }

    /**
     * The argument of the key of the catalogue.
     */
    public const string ARGUMENT_CATALOGUE = 'catalogue' ;

    /**
     * The argument of the archive to write.
     */
    public const string ARGUMENT_FILE = 'file' ;

    /**
     * The option of the exporter : a {@see MediaExporter} instance, or its service in the container.
     */
    public const string EXPORTER = 'exporter' ;

    /**
     * The option that writes only what a folder holds.
     */
    public const string OPTION_FOLDER = 'folder' ;

    /**
     * The exporter.
     */
    protected MediaExporter $exporter ;

    /**
     * Declares the arguments and the option.
     *
     * @return void
     */
    protected function configure() :void
    {
        $this->addArgument( self::ARGUMENT_CATALOGUE , InputArgument::REQUIRED , 'The key of the catalogue.' ) ;
        $this->addArgument( self::ARGUMENT_FILE      , InputArgument::REQUIRED , 'The archive to write : no file may be there.' ) ;

        $this->addOption( self::OPTION_FOLDER , null , InputOption::VALUE_REQUIRED , 'The key of a folder : only what it holds is written, at any depth.' ) ;
    }

    /**
     * Writes the archive.
     *
     * @param InputInterface  $input  The input.
     * @param OutputInterface $output The output.
     *
     * @return int {@see ExitCode::SUCCESS}, or {@see ExitCode::FAILURE} when the archive is not written.
     *
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    protected function execute( InputInterface $input , OutputInterface $output ) :int
    {
        [ $io , $timestamp ] = $this->startCommand( $input , $output ) ;

        $io->title( 'Media library — export' ) ;

        $catalogue = $input->getArgument( self::ARGUMENT_CATALOGUE ) ;
        $file      = $input->getArgument( self::ARGUMENT_FILE ) ;
        $folder    = $input->getOption( self::OPTION_FOLDER ) ;

        try
        {
            $export = $this->exporter->export
            (
                is_string( $catalogue ) ? $catalogue : Char::EMPTY ,
                is_string( $file ) ? $file : Char::EMPTY ,
                is_string( $folder ) ? $folder : null
            ) ;
        }
        catch ( DirectoryException | FileException | InvalidArgumentException | JsonException $exception )
        {
            $io->error( $exception->getMessage() ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        $out =
        [
            '%d media in the trash stay out.'                                              => $export->trashed ,
            '%d media of the closed folders stay out.'                                     => $export->closed ,
            '%d media whose file is not kept here stay out.'                               => $export->remote ,
            '%d links are not carried : nothing names their resource in another instance.' => $export->unidentified ,
        ] ;

        foreach ( array_filter( $out ) as $sentence => $count )
        {
            $io->writeln( Char::SPACE . sprintf( $sentence , $count ) ) ;
        }

        $io->success
        ([
            sprintf( '%d media, %d folders, %d links to a resource, %d files : %s.' , $export->medias , $export->folders , $export->usages , $export->files , formatFileSize( $export->bytes ) ) ,
            $export->file ,
        ]) ;

        return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
    }
}
