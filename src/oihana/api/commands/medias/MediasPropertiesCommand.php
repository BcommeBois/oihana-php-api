<?php

namespace oihana\api\commands\medias ;

use InvalidArgumentException ;
use JsonException ;

use DI\Container ;
use DI\DependencyException ;
use DI\NotFoundException ;

use oihana\api\medias\enums\MediaPropertyChange ;
use oihana\api\medias\MediaProperties ;
use oihana\commands\enums\ExitCode ;
use oihana\commands\Kernel ;
use oihana\files\exceptions\DirectoryException ;
use oihana\files\exceptions\FileException ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;

use Symfony\Component\Console\Input\InputArgument ;
use Symfony\Component\Console\Input\InputInterface ;
use Symfony\Component\Console\Input\InputOption ;
use Symfony\Component\Console\Output\OutputInterface ;

use function oihana\files\getFileContent ;
use function oihana\files\writeFileAtomic ;

/**
 * The export and the import of the properties of the types of resource that hold media ({@see MediaProperties}).
 *
 * The properties live in the data of each instance : the export writes them in a JSON file, the import writes such a
 * file into another instance — from a workstation to a server.
 *
 * - `export [file]` writes every property, in the order of their keys ; without a file, it prints them ;
 * - `import <file>` tells what each property of the file would become ; `--yes` writes them. Every property is read
 *   and checked before one is written ; a property the file does not name is left as it is.
 *
 * ```shell
 * bin/console.php command:medias:properties export storage/medias-properties.json
 * bin/console.php command:medias:properties import storage/medias-properties.json
 * bin/console.php command:medias:properties import storage/medias-properties.json --yes
 * ```
 *
 * @package oihana\api\commands\medias
 * @author  Marc Alcaraz
 */
class MediasPropertiesCommand extends Kernel
{
    /**
     * Creates the command.
     *
     * @param string|null         $name      The name of the command.
     * @param Container           $container The DI container.
     * @param array<string,mixed> $init      The options of a command, and {@see self::PROPERTIES}.
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws InvalidArgumentException When the properties are missing.
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     */
    public function __construct( ?string $name , Container $container , array $init = [] )
    {
        parent::__construct( $name , $container , $init ) ;

        $properties = $init[ self::PROPERTIES ] ?? null ;

        if ( is_string( $properties ) && $container->has( $properties ) )
        {
            $properties = $container->get( $properties ) ;
        }

        if ( !$properties instanceof MediaProperties )
        {
            throw new InvalidArgumentException( 'The export and the import of the properties need the properties, as an instance or a service of the container.' ) ;
        }

        $this->properties = $properties ;
    }

    /**
     * The action that writes the properties in a file.
     */
    public const string ACTION_EXPORT = 'export' ;

    /**
     * The action that writes a file into the properties.
     */
    public const string ACTION_IMPORT = 'import' ;

    /**
     * The argument of the action.
     */
    public const string ARGUMENT_ACTION = 'action' ;

    /**
     * The argument of the file.
     */
    public const string ARGUMENT_FILE = 'file' ;

    /**
     * The options of the JSON of the export : indented, slashes and accents as they are, an error thrown.
     */
    public const int JSON = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ;

    /**
     * The largest file the import reads, in bytes.
     */
    public const int MAX_BYTES = 1048576 ;

    /**
     * The option that writes, with `import`.
     */
    public const string OPTION_YES = 'yes' ;

    /**
     * The option of the properties : a {@see MediaProperties} instance, or its service in the container.
     */
    public const string PROPERTIES = 'properties' ;

    /**
     * The properties.
     */
    protected MediaProperties $properties ;

    /**
     * Declares the arguments and the options.
     *
     * @return void
     */
    protected function configure() :void
    {
        $this->addArgument( self::ARGUMENT_ACTION , InputArgument::REQUIRED , sprintf( 'The action : %s or %s.' , self::ACTION_EXPORT , self::ACTION_IMPORT ) ) ;
        $this->addArgument( self::ARGUMENT_FILE   , InputArgument::OPTIONAL , 'The JSON file : written by the export (printed without it), read by the import.' ) ;

        $this->addOption
        (
            name        : self::OPTION_YES ,
            shortcut    : 'y' ,
            mode        : InputOption::VALUE_NONE ,
            description : 'With import, write the properties.'
        ) ;
    }

    /**
     * Exports or imports the properties.
     *
     * @param InputInterface  $input  The input.
     * @param OutputInterface $output The output.
     *
     * @return int {@see ExitCode::SUCCESS}, or {@see ExitCode::FAILURE} when the action is unknown, the file cannot be
     *             read or written, or a property of the file cannot be imported.
     *
     * @throws JsonException When the properties cannot be printed.
     */
    protected function execute( InputInterface $input , OutputInterface $output ) :int
    {
        $action = $input->getArgument( self::ARGUMENT_ACTION ) ;
        $file   = $input->getArgument( self::ARGUMENT_FILE ) ;
        $file   = is_string( $file ) && $file !== '' ? $file : null ;

        if ( $action === self::ACTION_EXPORT && $file === null )
        {
            $output->write( json_encode( $this->properties->all() , self::JSON ) . PHP_EOL ) ;
            return ExitCode::SUCCESS ;
        }

        [ $io , $timestamp ] = $this->startCommand( $input , $output ) ;

        try
        {
            if ( $action === self::ACTION_EXPORT )
            {
                $io->title( 'Media library — export of the properties' ) ;

                $properties = $this->properties->all() ;

                writeFileAtomic( $file , json_encode( $properties , self::JSON ) . PHP_EOL ) ;

                $io->success( sprintf( '%d properties written in %s.' , count( $properties ) , $file ) ) ;

                return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
            }

            if ( $action !== self::ACTION_IMPORT || $file === null )
            {
                $io->error( sprintf( 'Run "%s [file]" or "%s <file> [--yes]".' , self::ACTION_EXPORT , self::ACTION_IMPORT ) ) ;
                return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
            }

            $io->title( 'Media library — import of the properties' ) ;

            $yes       = (bool) $input->getOption( self::OPTION_YES ) ;
            $documents = json_decode( getFileContent( $file , self::MAX_BYTES ) , true , 512 , JSON_THROW_ON_ERROR ) ;

            if ( !is_array( $documents ) || !array_is_list( $documents ) )
            {
                throw new InvalidArgumentException( sprintf( 'The file %s must hold a list of properties.' , $file ) ) ;
            }

            if ( !$yes )
            {
                $io->writeln( '  <comment>DRY-RUN</comment> — nothing is written. Run again with <info>--yes</info> to write.' ) ;
                $io->newLine() ;
            }

            $changes = $this->properties->import( $documents , $yes ) ;

            foreach ( $changes as $key => $change )
            {
                $io->writeln( sprintf( '  %s · %s' , $key , $change ) ) ;
            }

            $count = static fn( string $change ) :int => count( array_filter( $changes , static fn( string $value ) :bool => $value === $change ) ) ;

            $io->success
            (
                sprintf
                (
                    $yes ? '%d created, %d updated, %d unchanged.' : '%d would be created, %d updated, %d unchanged.' ,
                    $count( MediaPropertyChange::CREATED ) ,
                    $count( MediaPropertyChange::UPDATED ) ,
                    $count( MediaPropertyChange::UNCHANGED )
                )
            ) ;

            return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
        }
        catch ( DirectoryException | FileException | InvalidArgumentException | JsonException $exception )
        {
            $io->error( $exception->getMessage() ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }
    }
}
