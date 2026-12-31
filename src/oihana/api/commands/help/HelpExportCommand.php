<?php

namespace oihana\api\commands\help ;

use InvalidArgumentException ;
use Throwable ;

use DI\Container ;
use DI\DependencyException ;
use DI\NotFoundException ;

use oihana\api\help\HelpExporter ;
use oihana\commands\enums\ExitCode ;
use oihana\commands\Kernel ;
use oihana\enums\Char ;
use oihana\files\exceptions\DirectoryException ;
use oihana\files\exceptions\FileException ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;

use Symfony\Component\Console\Input\InputArgument ;
use Symfony\Component\Console\Input\InputInterface ;
use Symfony\Component\Console\Input\InputOption ;
use Symfony\Component\Console\Output\OutputInterface ;

use function oihana\core\container\resolveDependency ;

/**
 * Writes the help guides in a folder ({@see HelpExporter}), to bring them in another installation.
 *
 * - `<folder>` is the folder to write : nothing may be there ;
 * - `--guide <name>` writes this guide only, and can be given several times.
 *
 * A guide online whose draft stays behind is named. So is a guide left out, with the reason : the command then ends in error, and
 * the other guides are written.
 *
 * ```shell
 * bin/console.php command:help:export /srv/api/backups/help
 * bin/console.php command:help:export basket --guide from-basket-to-quote --guide send-a-quote
 * ```
 *
 * @package oihana\api\commands\help
 * @author  Marc Alcaraz
 */
class HelpExportCommand extends Kernel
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

        if( !$exporter instanceof HelpExporter )
        {
            throw new InvalidArgumentException( 'The export of the help guides needs the exporter, as an instance or a service of the container.' ) ;
        }

        $this->exporter = $exporter ;
    }

    /**
     * The argument of the folder to write.
     */
    public const string ARGUMENT_FOLDER = 'folder' ;

    /**
     * The option of the exporter : a {@see HelpExporter} instance, or its service in the container.
     */
    public const string EXPORTER = 'exporter' ;

    /**
     * The option that writes some guides only.
     */
    public const string OPTION_GUIDE = 'guide' ;

    /**
     * The exporter.
     */
    protected HelpExporter $exporter ;

    /**
     * Declares the argument and the option.
     *
     * @return void
     */
    protected function configure() :void
    {
        $this->addArgument( self::ARGUMENT_FOLDER , InputArgument::REQUIRED , 'The folder to write : nothing may be there.' ) ;

        $this->addOption( self::OPTION_GUIDE , null , InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY , 'The short name of a guide to write. Several can be given.' ) ;
    }

    /**
     * Writes the folder.
     *
     * @param InputInterface  $input  The input.
     * @param OutputInterface $output The output.
     *
     * @return int {@see ExitCode::SUCCESS}, or {@see ExitCode::FAILURE} when a guide that is asked is not written, or when none is.
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws Throwable When the base cannot be read.
     */
    protected function execute( InputInterface $input , OutputInterface $output ) :int
    {
        [ $io , $timestamp ] = $this->startCommand( $input , $output ) ;

        $io->title( 'Help guides — export' ) ;

        $folder = $input->getArgument( self::ARGUMENT_FOLDER ) ;
        $names  = array_values( array_filter( (array) $input->getOption( self::OPTION_GUIDE ) , is_string( ... ) ) ) ;

        try
        {
            $export = $this->exporter->export( is_string( $folder ) ? $folder : Char::EMPTY , $names ) ;
        }
        catch( DirectoryException | FileException | InvalidArgumentException $exception )
        {
            $io->error( $exception->getMessage() ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        foreach( $export->guides as $name => $images )
        {
            $icons = $export->icons[ $name ] ?? 0 ;

            $io->writeln( sprintf( ' %s : %d image(s)' , $name , $images ) . ( $icons === 0 ? Char::EMPTY : sprintf( ', %d icon(s)' , $icons ) ) ) ;
        }

        if( $export->drafts !== [] )
        {
            $io->note( [ 'Written as they are online. The draft of these guides stays behind :' , ...$export->drafts ] ) ;
        }

        if( $export->people !== [] )
        {
            $kept = static fn( string $name , int $people ) :string => sprintf( '%s : %d' , $name , $people ) ;

            $io->note( [ 'The people these guides are kept for stay behind :' , ...array_map( $kept , array_keys( $export->people ) , $export->people ) ] ) ;
        }

        if( $export->guides !== [] )
        {
            $io->writeln( [ Char::EMPTY , Char::SPACE . $export->directory ] ) ; // out of the frame, which would cut a long path
            $io->success( sprintf( '%d guide(s), %d image(s).' , count( $export->guides ) , array_sum( $export->guides ) ) ) ;
        }

        if( $export->refused !== [] )
        {
            $why = static fn( string $name , string $reason ) :string => $name . ' : ' . $reason ;

            $io->error( [ 'These guides are left out :' , ...array_map( $why , array_keys( $export->refused ) , $export->refused ) ] ) ;
        }
        elseif( $export->guides === [] )
        {
            $io->error( 'There is no guide to write.' ) ;
        }

        $complete = $export->guides !== [] && $export->refused === [] ;

        return $this->endCommand( $input , $output , $complete ? ExitCode::SUCCESS : ExitCode::FAILURE , $timestamp ) ;
    }
}
