<?php

namespace oihana\api\commands\help ;

use InvalidArgumentException ;
use Throwable ;

use DI\Container ;
use DI\DependencyException ;
use DI\NotFoundException ;

use oihana\api\enums\AuditResource ;
use oihana\api\help\HelpImport ;
use oihana\api\help\HelpImporter ;
use oihana\api\help\HelpImportGuide ;
use oihana\api\help\HelpImportOutcome ;
use oihana\commands\enums\ExitCode ;
use oihana\commands\Kernel ;
use oihana\enums\Char ;
use oihana\files\exceptions\DirectoryException ;
use oihana\medias\commands\traits\MediaTraceTrait ;
use oihana\medias\enums\MediaTraceOutcome ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;

use Symfony\Component\Console\Formatter\OutputFormatter ;
use Symfony\Component\Console\Input\InputArgument ;
use Symfony\Component\Console\Input\InputInterface ;
use Symfony\Component\Console\Input\InputOption ;
use Symfony\Component\Console\Output\OutputInterface ;
use Symfony\Component\Console\Style\SymfonyStyle ;

use xyz\oihana\schema\constants\Oihana ;
use xyz\oihana\schema\enumerations\AuditActionType ;

use function oihana\core\container\resolveDependency ;

/**
 * Brings the help guides of a folder in this installation ({@see HelpImporter}), as drafts : the folder is written by
 * {@see HelpExportCommand}, or by hand.
 *
 * Without `--yes`, nothing is written : every guide is read and checked, and the command tells what would enter, what is already
 * there, what would be refused and why.
 *
 * A guide already there stays as it is. `--replace` gives it a new draft, unless somebody is correcting it : what is online stays
 * until the draft is published, and so do its subject, its color, its pages and its readers, that the command names when they are not as
 * in the folder. A guide kept for some readers never opens by itself : when nobody reads it here, the command says so.
 *
 * An import that stopped is run again : it takes what is missing. A guide refused is named, the others enter, and the command ends
 * in error.
 *
 * An import that writes leaves one trace in the audit : the user of the system, the folder, the guides. The trace is opened before
 * the first guide : an import cut on the way leaves it too, and tells so.
 *
 * ```shell
 * bin/console.php command:help:import /srv/api/backups/help
 * bin/console.php command:help:import /srv/api/backups/help --yes
 * bin/console.php command:help:import /srv/api/backups/help --replace --yes
 * ```
 *
 * @package oihana\api\commands\help
 * @author  Marc Alcaraz
 */
class HelpImportCommand extends Kernel
{
    /**
     * Creates the command.
     *
     * @param string|null         $name      The name of the command.
     * @param Container           $container The DI container.
     * @param array<string,mixed> $init      The options of a command, {@see self::IMPORTER}, the model of the audit and
     *                                       {@see self::PURGE_AFTER}, the days its traces are kept.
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

        if( !$importer instanceof HelpImporter )
        {
            throw new InvalidArgumentException( 'The import of the help guides needs the importer, as an instance or a service of the container.' ) ;
        }

        $this->importer = $importer ;

        $this->initializeMediaTraces( $init , $container ) ;
    }

    use MediaTraceTrait
    {
        traceOf as private mediaTraceOf ;
    }

    /**
     * The argument of the folder.
     */
    public const string ARGUMENT_FOLDER = 'folder' ;

    /**
     * The option of the importer : a {@see HelpImporter} instance, or its service in the container.
     */
    public const string IMPORTER = 'importer' ;

    /**
     * The option that gives a new draft to the guides already there.
     */
    public const string OPTION_REPLACE = 'replace' ;

    /**
     * The option that writes.
     */
    public const string OPTION_YES = 'yes' ;

    /**
     * The end of the event of the trace.
     */
    private const string ACTION_IMPORT = 'import' ;

    /**
     * What the events of the traces start with : the trait reads it.
     */
    protected const string EVENT_PREFIX = 'help.' ;

    /**
     * What is told of each guide, by outcome : when it is written, then when it is not.
     */
    private const array SENTENCES =
    [
        HelpImportOutcome::CREATED  => [ 'entered as a draft'                  , 'would enter as a draft'              ] ,
        HelpImportOutcome::REPLACED => [ 'received a new draft'                , 'would receive a new draft'           ] ,
        HelpImportOutcome::PRESENT  => [ 'already here, left as it is'         , 'already here, left as it is'         ] ,
        HelpImportOutcome::DRAFTED  => [ 'being corrected here, left as it is' , 'being corrected here, left as it is' ] ,
        HelpImportOutcome::REFUSED  => [ 'refused'                             , 'would be refused'                    ] ,
    ] ;

    /**
     * The importer.
     */
    protected HelpImporter $importer ;

    /**
     * Declares the argument and the options.
     *
     * @return void
     */
    protected function configure() :void
    {
        $this->addArgument( self::ARGUMENT_FOLDER , InputArgument::REQUIRED , 'The folder of the guides, written by the export or by hand.' ) ;

        $this->addOption( self::OPTION_REPLACE , null , InputOption::VALUE_NONE , 'Give a new draft to the guides already here ; what is online stays.' ) ;
        $this->addOption( self::OPTION_YES     , 'y'  , InputOption::VALUE_NONE , 'Write ; without it, the command only tells what would be.' ) ;
    }

    /**
     * Brings the guides in, or tells what would be.
     *
     * @param InputInterface  $input  The input.
     * @param OutputInterface $output The output.
     *
     * @return int {@see ExitCode::SUCCESS}, or {@see ExitCode::FAILURE} when the folder cannot be used, or when a guide is refused.
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws Throwable When the base or the storage cannot be read or written.
     */
    protected function execute( InputInterface $input , OutputInterface $output ) :int
    {
        [ $io , $timestamp ] = $this->startCommand( $input , $output ) ;

        $io->title( 'Help guides — import' ) ;

        $folder  = $input->getArgument( self::ARGUMENT_FOLDER ) ;
        $folder  = is_string( $folder ) ? $folder : Char::EMPTY ;
        $replace = (bool) $input->getOption( self::OPTION_REPLACE ) ;
        $yes     = (bool) $input->getOption( self::OPTION_YES ) ;
        $told    = [ self::ARGUMENT_FOLDER => basename( $folder ) , self::OPTION_REPLACE => $replace ] ;
        $close   = null ;

        // The trace is opened once the folder is read : an import that cannot start leaves none.
        $starts = function() use ( &$close , $told ) :void
        {
            $close = $this->openTrace( self::ACTION_IMPORT , AuditActionType::CREATE , Char::EMPTY , null , (object) $told ) ;
        } ;

        try
        {
            $import = $this->importer->import( $folder , $yes , $replace , $starts ) ;
        }
        catch( Throwable $exception )
        {
            if( $close !== null )
            {
                $close( MediaTraceOutcome::FAILURE , null , $exception->getMessage() ) ;
            }

            if( $exception instanceof DirectoryException || $exception instanceof InvalidArgumentException )
            {
                $io->error( $exception->getMessage() ) ;
                return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
            }

            throw $exception ;
        }

        if( $close !== null )
        {
            $guides = array_filter( array_map( $import->named( ... ) , array_combine( array_keys( self::SENTENCES ) , array_keys( self::SENTENCES ) ) ) ) ;

            $close( MediaTraceOutcome::SUCCESS , (object) [ ...$told , ...$guides ] ) ;
        }

        $this->report( $io , $import ) ;

        $refused = $import->named( HelpImportOutcome::REFUSED ) !== [] ;

        return $this->endCommand( $input , $output , $refused ? ExitCode::FAILURE : ExitCode::SUCCESS , $timestamp ) ;
    }

    /**
     * Tells what became of a guide.
     *
     * @param string          $name    Its short name.
     * @param HelpImportGuide $guide   What became of it.
     * @param bool            $applied Whether it was written.
     *
     * @return string
     */
    private static function line( string $name , HelpImportGuide $guide , bool $applied ) :string
    {
        $line = sprintf( ' %s : %s' , $name , self::SENTENCES[ $guide->outcome ][ $applied ? 0 : 1 ] ) ;

        if( $guide->reason !== null )
        {
            return $line . ' : ' . $guide->reason ;
        }

        if( !in_array( $guide->outcome , [ HelpImportOutcome::CREATED , HelpImportOutcome::REPLACED ] , true ) )
        {
            return $line ;
        }

        $icons = $guide->icons === 0 ? Char::EMPTY : sprintf( ', %d icon(s)' , $guide->icons ) ;
        $line .= sprintf( ' (%s, %d image(s)%s)' , $guide->languages === [] ? 'no text' : implode( ', ' , $guide->languages ) , $guide->images , $icons ) ;

        $line .= $guide->closed ? ' — nobody reads it : choose its readers' : Char::EMPTY ;

        return $guide->different === [] ? $line : $line . sprintf( ' — not as in the folder, and left as it is : %s' , implode( ', ' , $guide->different ) ) ;
    }

    /**
     * Tells what was written, or would be.
     *
     * @param SymfonyStyle $io     The output.
     * @param HelpImport   $import The account of the import.
     *
     * @return void
     */
    private function report( SymfonyStyle $io , HelpImport $import ) :void
    {
        foreach( $import->guides as $name => $guide )
        {
            $io->writeln( OutputFormatter::escape( self::line( (string) $name , $guide , $import->applied ) ) ) ;
        }

        $told = [] ;

        foreach( self::SENTENCES as $outcome => $sentences )
        {
            $count = count( $import->named( $outcome ) ) ;

            if( $count > 0 )
            {
                $told[] = sprintf( '%d guide(s) — %s.' , $count , $sentences[ $import->applied ? 0 : 1 ] ) ;
            }
        }

        $import->named( HelpImportOutcome::REFUSED ) === [] ? $io->success( $told ) : $io->warning( $told ) ;

        $written = [ ...$import->named( HelpImportOutcome::CREATED ) , ...$import->named( HelpImportOutcome::REPLACED ) ] ;

        if( !$import->applied && $written !== [] )
        {
            $io->writeln( sprintf( ' <comment>Nothing is written.</comment> Run again with <info>--%s</info> to write.' , self::OPTION_YES ) ) ;
            $io->newLine() ;
        }
    }

    /**
     * Returns the trace of a change, before it is written : it is one of the help guides, not of the media library.
     *
     * @param string      $action The action of the command, the end of the event.
     * @param string      $type   What the change does, one of {@see AuditActionType}.
     * @param string      $key    The key of what changes ; empty for several guides.
     * @param object|null $before What it was ; null when it is new.
     * @param object|null $after  What it is ; null when it is gone.
     *
     * @return array<string, mixed>
     */
    private function traceOf( string $action , string $type , string $key , ?object $before , ?object $after ) :array
    {
        return
        [
            ...$this->mediaTraceOf( $action , $type , $key , $before , $after ) ,
            Oihana::RESOURCE    => AuditResource::HELP ,
            Oihana::RESOURCE_ID => $key === Char::EMPTY ? null : $key ,
        ] ;
    }
}
