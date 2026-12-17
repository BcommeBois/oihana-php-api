<?php

namespace oihana\api\commands\medias ;

use InvalidArgumentException ;

use DI\Container ;
use DI\DependencyException ;
use DI\NotFoundException ;

use oihana\api\medias\MediaDoctor ;
use oihana\api\medias\diagnosis\FileIssue ;
use oihana\api\medias\diagnosis\MediaDiagnosis ;
use oihana\api\medias\diagnosis\OrphanFile ;
use oihana\commands\enums\ExitCode ;
use oihana\commands\Kernel ;
use oihana\exceptions\BindException ;
use oihana\files\exceptions\StorageException ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;

use Symfony\Component\Console\Input\InputInterface ;
use Symfony\Component\Console\Input\InputOption ;
use Symfony\Component\Console\Output\OutputInterface ;
use Symfony\Component\Console\Style\SymfonyStyle ;

use function oihana\files\formatFileSize ;

/**
 * The diagnosis of the media library ({@see MediaDoctor}) : the room of each storage, of its copies, and of each catalogue, the records
 * without their file, the files that changed, the files no record holds.
 *
 * - it reads, and writes nothing ;
 * - `--verify` reads every file again and compares its hash : as long as reading the whole storage ;
 * - `--prune` lists the files no record holds that are old enough to go ; `--prune --yes` removes them.
 *
 * It ends on a failure when something must be looked at — a storage short of room, a record without its file, a file
 * that changed, a catalogue near its room — so that the task that runs it sends its alert. A file no record holds is
 * reported, and is no failure.
 *
 * ```shell
 * bin/console.php command:medias:doctor
 * bin/console.php command:medias:doctor --verify
 * bin/console.php command:medias:doctor --prune --yes
 * ```
 *
 * @package oihana\api\commands\medias
 * @author  Marc Alcaraz
 */
class MediasDoctorCommand extends Kernel
{
    /**
     * Creates the command.
     *
     * @param string|null         $name      The name of the command.
     * @param Container           $container The DI container.
     * @param array<string,mixed> $init      The options of a command, and {@see self::DOCTOR}.
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws InvalidArgumentException When the diagnosis is missing.
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     */
    public function __construct( ?string $name , Container $container , array $init = [] )
    {
        parent::__construct( $name , $container , $init ) ;

        $doctor = $init[ self::DOCTOR ] ?? null ;

        if ( is_string( $doctor ) && $container->has( $doctor ) )
        {
            $doctor = $container->get( $doctor ) ;
        }

        if ( !$doctor instanceof MediaDoctor )
        {
            throw new InvalidArgumentException( 'The diagnosis of the media library needs its doctor, as an instance or a service of the container.' ) ;
        }

        $this->doctor = $doctor ;
    }

    /**
     * The label of the line of the copies of a storage, under its own.
     */
    public const string COPIES_LABEL = '%s · copies' ;

    /**
     * The option of the diagnosis : a {@see MediaDoctor} instance, or its service in the container.
     */
    public const string DOCTOR = 'doctor' ;

    /**
     * The most lines of each list the report prints.
     */
    public const int LINES = 20 ;

    /**
     * The option that lists the files no record holds that are old enough to go.
     */
    public const string OPTION_PRUNE = 'prune' ;

    /**
     * The option that reads every file again.
     */
    public const string OPTION_VERIFY = 'verify' ;

    /**
     * The option that removes, with `--prune`.
     */
    public const string OPTION_YES = 'yes' ;

    /**
     * The diagnosis.
     */
    protected MediaDoctor $doctor ;

    /**
     * Declares the options.
     *
     * @return void
     */
    protected function configure() :void
    {
        $this->addOption
        (
            name        : self::OPTION_VERIFY ,
            mode        : InputOption::VALUE_NONE ,
            description : 'Read every file again and compare its hash : as long as reading the whole storage.'
        ) ;

        $this->addOption
        (
            name        : self::OPTION_PRUNE ,
            mode        : InputOption::VALUE_NONE ,
            description : 'List the files no record holds that are old enough to go ; with --yes, remove them.'
        ) ;

        $this->addOption
        (
            name        : self::OPTION_YES ,
            shortcut    : 'y' ,
            mode        : InputOption::VALUE_NONE ,
            description : 'With --prune : remove the files, instead of listing them.'
        ) ;
    }

    /**
     * Runs the diagnosis, prints its report, and prunes when asked.
     *
     * @param InputInterface  $input  The input.
     * @param OutputInterface $output The output.
     *
     * @return int {@see ExitCode::SUCCESS}, or {@see ExitCode::FAILURE} when something must be looked at.
     *
     * @throws BindException
     * @throws StorageException When a storage cannot be read, or a file cannot be removed.
     */
    protected function execute( InputInterface $input , OutputInterface $output ) :int
    {
        [ $io , $timestamp ] = $this->startCommand( $input , $output ) ;

        $io->title( 'Media library — diagnosis' ) ;

        $verify = (bool) $input->getOption( self::OPTION_VERIFY ) ;
        $prune  = (bool) $input->getOption( self::OPTION_PRUNE  ) ;
        $yes    = (bool) $input->getOption( self::OPTION_YES    ) ;

        $diagnosis = $this->doctor->diagnose( $verify ) ;

        $this->storages( $io , $diagnosis ) ;
        $this->catalogues( $io , $diagnosis ) ;
        $this->issues( $io , 'Records without their file' , $diagnosis->missing ) ;
        $this->issues( $io , 'Files that do not weigh what their record says' , $diagnosis->mismatched ) ;

        if ( $verify )
        {
            $this->issues( $io , 'Files that no longer give their hash' , $diagnosis->corrupt ) ;
        }

        $this->orphans( $io , 'Files no record holds' , $diagnosis->orphans ) ;

        if ( $prune )
        {
            $this->prune( $io , $diagnosis , $yes ) ;
        }

        $alerts = $this->doctor->alerts( $diagnosis ) ;

        if ( $alerts !== [] )
        {
            $io->error( $alerts ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        $io->success( $verify ? 'The media library is sound : every file was read again.' : 'The media library is sound.' ) ;

        return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
    }

    /**
     * Prints the room of each catalogue.
     */
    private function catalogues( SymfonyStyle $io , MediaDiagnosis $diagnosis ) :void
    {
        $io->section( 'Catalogues' ) ;

        if ( $diagnosis->catalogues === [] )
        {
            $io->writeln( '  No catalogue is declared.' ) ;
            return ;
        }

        $rows = [] ;

        foreach ( $diagnosis->catalogues as $key => $room )
        {
            $share = $room->share() ;

            $rows[] =
            [
                $key ,
                $room->records ,
                formatFileSize( $room->bytes ) ,
                sprintf( '%d · %s' , $room->trashedRecords , formatFileSize( $room->trashedBytes ) ) ,
                $room->maxTotalBytes === null ? '-' : formatFileSize( $room->maxTotalBytes ) ,
                $share === null ? '-' : sprintf( '%d %%' , (int) floor( $share * 100 ) ) ,
            ] ;
        }

        $io->table( [ 'Catalogue' , 'Records' , 'Bytes' , 'In the trash' , 'Room' , 'Taken' ] , $rows ) ;
    }

    /**
     * Prints a list of records whose file does not agree.
     *
     * @param list<FileIssue> $issues
     */
    private function issues( SymfonyStyle $io , string $title , array $issues ) :void
    {
        $io->section( sprintf( '%s : %d' , $title , count( $issues ) ) ) ;

        foreach ( array_slice( $issues , 0 , self::LINES ) as $issue )
        {
            $line = sprintf( '  %s · %s · %s · %s' , $issue->key , $issue->catalogue , $issue->storage , $issue->sha256 ) ;

            if ( $issue->expected !== null && $issue->actual !== null )
            {
                $line .= sprintf
                (
                    ' — %s (%d bytes) said, %s (%d bytes) found' ,
                    formatFileSize( $issue->expected ) ,
                    $issue->expected ,
                    formatFileSize( $issue->actual ) ,
                    $issue->actual
                ) ;
            }

            $io->writeln( $line ) ;
        }

        $this->more( $io , count( $issues ) ) ;
    }

    /**
     * Says how many lines of a list were not printed.
     */
    private function more( SymfonyStyle $io , int $count ) :void
    {
        if ( $count > self::LINES )
        {
            $io->writeln( sprintf( '  … and %d more.' , $count - self::LINES ) ) ;
        }
    }

    /**
     * Prints a list of files no record holds.
     *
     * @param list<OrphanFile> $orphans
     */
    private function orphans( SymfonyStyle $io , string $title , array $orphans ) :void
    {
        $bytes = array_sum( array_map( static fn( OrphanFile $orphan ) :int => $orphan->bytes , $orphans ) ) ;

        $io->section( sprintf( '%s : %d (%s)' , $title , count( $orphans ) , formatFileSize( $bytes ) ) ) ;

        foreach ( array_slice( $orphans , 0 , self::LINES ) as $orphan )
        {
            $io->writeln
            (
                sprintf
                (
                    '  %s · %s · %s · stored on %s' ,
                    $orphan->storage ,
                    $orphan->key ,
                    formatFileSize( $orphan->bytes ) ,
                    $orphan->modified === null ? '-' : gmdate( 'Y-m-d H:i' , $orphan->modified ) . ' UTC'
                )
            ) ;
        }

        $this->more( $io , count( $orphans ) ) ;
    }

    /**
     * Lists, or removes, the files no record holds that are old enough to go.
     *
     * @throws BindException
     * @throws StorageException When a file cannot be removed.
     */
    private function prune( SymfonyStyle $io , MediaDiagnosis $diagnosis , bool $yes ) :void
    {
        $pruned = $this->doctor->prune( $diagnosis , $yes ) ;

        $title = $yes
               ? sprintf( 'Removed — stored more than %d days ago, held by no record' , $this->doctor->pruneAfterDays )
               : sprintf( 'Would be removed — stored more than %d days ago, held by no record (DRY-RUN : --yes removes)' , $this->doctor->pruneAfterDays ) ;

        $this->orphans( $io , $title , $pruned ) ;
    }

    /**
     * Prints the room of each storage, and of its copies under it.
     */
    private function storages( SymfonyStyle $io , MediaDiagnosis $diagnosis ) :void
    {
        $io->section( 'Storages' ) ;

        $size = static fn( ?int $bytes ) :string => $bytes === null ? '-' : formatFileSize( $bytes ) ;

        $rows = [] ;

        foreach ( $diagnosis->storages as $key => $room )
        {
            $rows[] = [ $key , $size( $room->free ) , $size( $room->total ) , $room->files ?? '-' , $size( $room->bytes ) ] ;

            $copies = $diagnosis->copies[ $key ] ?? null ;

            if ( $copies !== null )
            {
                $rows[] = [ sprintf( self::COPIES_LABEL , $key ) , $size( $copies->free ) , $size( $copies->total ) , $copies->files ?? '-' , $size( $copies->bytes ) ] ;
            }
        }

        $io->table( [ 'Storage' , 'Free' , 'Size' , 'Files' , 'Bytes' ] , $rows ) ;
    }
}
