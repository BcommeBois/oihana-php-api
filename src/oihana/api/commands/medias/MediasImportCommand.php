<?php

namespace oihana\api\commands\medias ;

use InvalidArgumentException ;

use DI\Container ;
use DI\DependencyException ;
use DI\NotFoundException ;

use oihana\api\commands\medias\traits\MediaTraceTrait ;
use oihana\api\medias\exceptions\MediaRejectedException ;
use oihana\api\medias\MediaImport ;
use oihana\api\medias\MediaImporter ;
use oihana\api\medias\MediaImportIssue ;
use oihana\commands\enums\ExitCode ;
use oihana\commands\Kernel ;
use oihana\enums\Char ;
use oihana\exceptions\BindException ;
use oihana\files\exceptions\DirectoryException ;
use oihana\files\exceptions\FileException ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;

use Symfony\Component\Console\Formatter\OutputFormatter ;
use Symfony\Component\Console\Input\InputArgument ;
use Symfony\Component\Console\Input\InputInterface ;
use Symfony\Component\Console\Input\InputOption ;
use Symfony\Component\Console\Output\OutputInterface ;
use Symfony\Component\Console\Style\SymfonyStyle ;

use xyz\oihana\schema\enumerations\AuditActionType ;

use function oihana\core\container\resolveDependency ;

/**
 * Brings the media of an archive ({@see MediasExportCommand}) in a catalogue ({@see MediaImporter}).
 *
 * Without `--yes`, nothing is written : every file is read and checked, and the command tells what would enter, what is
 * already there, what would be refused and why. `--to <catalogue>` names another catalogue than the one of the archive ; it
 * must be there.
 *
 * An import that stopped is run again : what is there stays, the rest enters. A media refused is named, and the others
 * enter ; the command then ends on a failure. An import that wrote something leaves one trace in the audit : the user of the
 * system, the archive, the counts.
 *
 * ```shell
 * bin/console.php command:medias:import /srv/api/exports/icons.zip
 * bin/console.php command:medias:import /srv/api/exports/icons.zip --yes
 * bin/console.php command:medias:import /srv/api/exports/icons.zip --to drawings --yes
 * ```
 *
 * @package oihana\api\commands\medias
 * @author  Marc Alcaraz
 */
class MediasImportCommand extends Kernel
{
    /**
     * Creates the command.
     *
     * @param string|null         $name      The name of the command.
     * @param Container           $container The DI container.
     * @param array<string,mixed> $init      The options of a command, {@see self::IMPORTER}, and the model of the audit.
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws InvalidArgumentException When the importer is missing.
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     */
    public function __construct( ?string $name , Container $container , array $init = [] )
    {
        parent::__construct( $name , $container , $init ) ;

        $importer = resolveDependency( $init[ self::IMPORTER ] ?? null , $container ) ;

        if ( !$importer instanceof MediaImporter )
        {
            throw new InvalidArgumentException( 'The import of the media needs the importer, as an instance or a service of the container.' ) ;
        }

        $this->importer = $importer ;

        $this->initializeAuditLogsModel( $init , $container ) ;
    }

    use MediaTraceTrait ;

    /**
     * The argument of the archive.
     */
    public const string ARGUMENT_FILE = 'file' ;

    /**
     * The option of the importer : a {@see MediaImporter} instance, or its service in the container.
     */
    public const string IMPORTER = 'importer' ;

    /**
     * The most lines of each list the report prints ; all of them with `-v`.
     */
    public const int LINES = 20 ;

    /**
     * The option of the catalogue the media enter.
     */
    public const string OPTION_TO = 'to' ;

    /**
     * The option that writes.
     */
    public const string OPTION_YES = 'yes' ;

    /**
     * The end of the event of the trace.
     */
    private const string ACTION_IMPORT = 'import' ;

    /**
     * What the events of the traces start with.
     */
    private const string EVENT_PREFIX = 'medias.' ;

    /**
     * The importer.
     */
    protected MediaImporter $importer ;

    /**
     * Declares the argument and the options.
     *
     * @return void
     */
    protected function configure() :void
    {
        $this->addArgument( self::ARGUMENT_FILE , InputArgument::REQUIRED , 'The archive, written by the export.' ) ;

        $this->addOption( self::OPTION_TO  , null , InputOption::VALUE_REQUIRED , 'The key of the catalogue the media enter ; the one of the archive by default.' ) ;
        $this->addOption( self::OPTION_YES , 'y'  , InputOption::VALUE_NONE     , 'Write ; without it, the command only tells what would be.' ) ;
    }

    /**
     * Brings the media in, or tells what would be.
     *
     * @param InputInterface  $input  The input.
     * @param OutputInterface $output The output.
     *
     * @return int {@see ExitCode::SUCCESS}, or {@see ExitCode::FAILURE} when the archive or the catalogue cannot be used, or a
     *             media stayed out of an import that writes.
     *
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    protected function execute( InputInterface $input , OutputInterface $output ) :int
    {
        [ $io , $timestamp ] = $this->startCommand( $input , $output ) ;

        $io->title( 'Media library — import' ) ;

        $file = $input->getArgument( self::ARGUMENT_FILE ) ;
        $file = is_string( $file ) ? $file : Char::EMPTY ;
        $to   = $input->getOption( self::OPTION_TO ) ;
        $yes  = (bool) $input->getOption( self::OPTION_YES ) ;

        try
        {
            $import = $this->importer->import( $file , is_string( $to ) ? $to : null , $yes ) ;
        }
        catch ( DirectoryException | FileException | InvalidArgumentException | MediaRejectedException $exception )
        {
            $io->error( $exception->getMessage() ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        if ( $yes && !$import->isEmpty() )
        {
            $this->trace( self::ACTION_IMPORT , AuditActionType::CREATE , $import->catalogue , null , (object) [ self::ARGUMENT_FILE => basename( $file ) , ...self::counts( $import ) ] ) ;
        }

        $this->report( $io , $import ) ;

        $failed = $yes && $import->refused !== [] ;

        return $this->endCommand( $input , $output , $failed ? ExitCode::FAILURE : ExitCode::SUCCESS , $timestamp ) ;
    }

    /**
     * Returns what is counted of an import, for its trace.
     *
     * @return array<string, int>
     */
    private static function counts( MediaImport $import ) :array
    {
        $counts = [] ;

        foreach ( get_object_vars( $import ) as $name => $value )
        {
            if ( is_int( $value ) || is_array( $value ) )
            {
                $counts[ (string) $name ] = is_array( $value ) ? count( $value ) : $value ;
            }
        }

        return $counts ;
    }

    /**
     * Names the media of a list, and why.
     *
     * @param SymfonyStyle           $io     The output.
     * @param string                 $title  What the list is.
     * @param list<MediaImportIssue> $issues The list.
     *
     * @return void
     */
    private static function issues( SymfonyStyle $io , string $title , array $issues ) :void
    {
        if ( $issues === [] )
        {
            return ;
        }

        $io->section( sprintf( '%s : %d' , $title , count( $issues ) ) ) ;

        $shown = $io->isVerbose() ? $issues : array_slice( $issues , 0 , self::LINES ) ;

        foreach ( $shown as $issue )
        {
            $io->writeln( OutputFormatter::escape( sprintf( ' %s — %s' , $issue->name , $issue->message ) ) ) ;
        }

        if ( count( $issues ) > count( $shown ) )
        {
            $io->writeln( sprintf( ' … and %d more : run again with -v to name them all.' , count( $issues ) - count( $shown ) ) ) ;
        }

        $io->newLine() ;
    }

    /**
     * Tells what was written, or would be.
     *
     * @param SymfonyStyle $io     The output.
     * @param MediaImport  $import The account of the import.
     *
     * @return void
     */
    private function report( SymfonyStyle $io , MediaImport $import ) :void
    {
        self::issues( $io , 'Refused' , $import->refused ) ;
        self::issues( $io , 'Links left aside, their resource is not here' , $import->lost ) ;
        self::issues( $io , 'Links left aside, their property keeps what it holds' , $import->kept ) ;
        self::issues( $io , 'Links left aside, their property does not take the media' , $import->unlinked ) ;

        $told =
        [
            sprintf( $import->applied ? 'Catalogue "%s" : %d media entered, %d of them public.' : 'Catalogue "%s" : %d media would enter, %d of them public.' , $import->catalogue , $import->medias , $import->published ) ,
            sprintf( $import->applied ? '%d folders and %d links to a resource were made.'      : '%d folders and %d links to a resource would be made.' , $import->folders , $import->links ) ,
            sprintf( '%d media are already there : they stay as they are.' , $import->present ) ,
        ] ;

        if ( $import->refused !== [] )
        {
            $told[] = sprintf( $import->applied ? '%d media were refused.' : '%d media would be refused.' , count( $import->refused ) ) ;

            $io->warning( $told ) ;
        }
        else
        {
            $io->success( $told ) ;
        }

        if ( !$import->applied && !$import->isEmpty() )
        {
            $io->writeln( sprintf( ' <comment>Nothing is written.</comment> Run again with <info>--%s</info> to write.' , self::OPTION_YES ) ) ;
            $io->newLine() ;
        }
    }
}
