<?php

namespace oihana\api\commands\medias ;

use InvalidArgumentException ;

use DI\Container ;
use DI\DependencyException ;
use DI\NotFoundException ;

use oihana\api\medias\MediaDoctor ;
use oihana\api\medias\MediaShareRights ;
use oihana\api\medias\enums\MediaLinkField ;
use oihana\api\medias\enums\MediaOnRemove ;
use oihana\api\medias\enums\MediaPropertyField ;
use oihana\api\medias\enums\MediaPruneTarget ;
use oihana\api\medias\diagnosis\FileIssue ;
use oihana\api\medias\diagnosis\MediaDiagnosis ;
use oihana\api\medias\diagnosis\OrphanFile ;
use oihana\commands\enums\ExitCode ;
use oihana\commands\Kernel ;
use oihana\enums\Char ;
use oihana\exceptions\BindException ;
use oihana\files\exceptions\StorageException ;

use org\schema\constants\Schema ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;

use Symfony\Component\Console\Input\InputInterface ;
use Symfony\Component\Console\Input\InputOption ;
use Symfony\Component\Console\Output\OutputInterface ;
use Symfony\Component\Console\Style\SymfonyStyle ;

use function oihana\core\container\resolveDependency ;
use function oihana\files\formatFileSize ;

/**
 * The diagnosis of the media library ({@see MediaDoctor}) : the room of each storage, of its copies, and of each catalogue, the records
 * without their file, the files that changed, the SVGs that are not safe, the files no record holds, the broken links to the
 * resources, the media their property no longer takes.
 *
 * - it reads, and writes nothing — but the journal of the media library, when its doctor has an alerter ;
 * - `--verify` reads every file again and compares its hash : as long as reading the whole storage ;
 * - `--prune` lists what may go — the files no record holds that are old enough, the copies no original asks for, the
 *   links whose resource or media is gone ({@see MediaPruneTarget}) — ; `--prune --yes` removes it. `--only` and
 *   `--except` name what the prune touches, separated by commas ; `--type` keeps the links of one type of resource.
 *
 * It ends on a failure when something must be looked at — a storage short of room, a record without its file, a file
 * that changed, a SVG that is not safe, a catalogue near its room, a property of media that is missing or no longer holds — so
 * that the task that runs it sends its alert. A file no record holds, a broken link, and a media its property no longer takes,
 * are reported, and are no failure.
 *
 * When its doctor has a {@see \oihana\api\medias\MediaRoomAlerter}, the room goes by the email of the media library
 * instead — readable, with its trend — and is no failure : one email a problem. It is a failure again when that email
 * cannot leave.
 *
 * ```shell
 * bin/console.php command:medias:doctor
 * bin/console.php command:medias:doctor --verify
 * bin/console.php command:medias:doctor --prune --yes
 * bin/console.php command:medias:doctor --prune --only=links --type=shops --yes
 * bin/console.php command:medias:doctor --prune --except=copies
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

        $doctor = resolveDependency( $init[ self::DOCTOR ] ?? null , $container ) ;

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
     * The option that leaves out of the prune what it names ({@see MediaPruneTarget}), separated by commas.
     */
    public const string OPTION_EXCEPT = 'except' ;

    /**
     * The option that keeps the prune to what it names ({@see MediaPruneTarget}), separated by commas.
     */
    public const string OPTION_ONLY = 'only' ;

    /**
     * The option that lists what may go ; with `--yes`, removes it.
     */
    public const string OPTION_PRUNE = 'prune' ;

    /**
     * The option that keeps the prune of the links to one type of resource.
     */
    public const string OPTION_TYPE = 'type' ;

    /**
     * What the prune touches, when `--only` and `--except` say nothing.
     */
    public const array TARGETS = [ MediaPruneTarget::FILES , MediaPruneTarget::COPIES , MediaPruneTarget::LINKS ] ;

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
            description : 'List what may go — files, copies, links — ; with --yes, remove it.'
        ) ;

        $this->addOption
        (
            name        : self::OPTION_ONLY ,
            mode        : InputOption::VALUE_REQUIRED ,
            description : sprintf( 'With --prune : touch only these, separated by commas (%s).' , implode( ', ' , self::TARGETS ) )
        ) ;

        $this->addOption
        (
            name        : self::OPTION_EXCEPT ,
            mode        : InputOption::VALUE_REQUIRED ,
            description : sprintf( 'With --prune : touch all but these, separated by commas (%s).' , implode( ', ' , self::TARGETS ) )
        ) ;

        $this->addOption
        (
            name        : self::OPTION_TYPE ,
            mode        : InputOption::VALUE_REQUIRED ,
            description : 'With --prune : touch only the links of this type of resource.'
        ) ;

        $this->addOption
        (
            name        : self::OPTION_YES ,
            shortcut    : 'y' ,
            mode        : InputOption::VALUE_NONE ,
            description : 'With --prune : remove, instead of listing.'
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
        $type   = $input->getOption( self::OPTION_TYPE ) ;
        $type   = is_string( $type ) && $type !== '' ? $type : null ;

        try
        {
            $targets = $this->targets( $input->getOption( self::OPTION_ONLY ) , $input->getOption( self::OPTION_EXCEPT ) , $type ) ;
        }
        catch ( InvalidArgumentException $exception )
        {
            $io->error( $exception->getMessage() ) ;
            return $this->endCommand( $input , $output , ExitCode::INVALID , $timestamp ) ;
        }

        $diagnosis = $this->doctor->diagnose( $verify ) ;

        $this->storages( $io , $diagnosis ) ;
        $this->catalogues( $io , $diagnosis ) ;
        $this->issues( $io , 'Records without their file' , $diagnosis->missing ) ;
        $this->issues( $io , 'Files that do not weigh what their record says' , $diagnosis->mismatched ) ;

        if ( $verify )
        {
            $this->issues( $io , 'Files that no longer give their hash' , $diagnosis->corrupt ) ;
        }

        $this->issues( $io , 'SVGs that are not safe' , $diagnosis->unsafe ) ;

        $this->orphans( $io , 'Files no record holds' , $diagnosis->orphans ) ;

        if ( $diagnosis->links !== null )
        {
            $this->links( $io , 'Broken links — their resource or their media is gone' , $diagnosis->links ) ;
        }

        if ( $diagnosis->measures !== null )
        {
            $this->unadmitted( $io , $diagnosis->measures ) ;
        }

        if ( $diagnosis->misplaced !== null )
        {
            $keys = array_map( MediaShareRights::keyOf( ... ) , $diagnosis->misplaced ) ;

            $io->section( sprintf( 'Media and folders whose mark of a closed folder is wrong : %d' , count( $keys ) ) ) ;

            if ( $keys !== [] )
            {
                $io->writeln( '  ' . implode( ' · ' , array_slice( $keys , 0 , self::LINES ) ) ) ;
                $this->more( $io , count( $keys ) ) ;
            }
        }

        if ( $diagnosis->unmanaged !== null )
        {
            $names = array_map
            (
                static fn( object $folder ) :string => sprintf( '%s « %s »' , MediaShareRights::keyOf( $folder ) , is_string( $folder->{ Schema::NAME } ?? null ) ? $folder->{ Schema::NAME } : '' ) ,
                $diagnosis->unmanaged
            ) ;

            $io->section( sprintf( 'Closed folders nobody manages any longer : %d' , count( $names ) ) ) ;

            if ( $names !== [] )
            {
                $io->writeln( '  ' . implode( ' · ' , array_slice( $names , 0 , self::LINES ) ) ) ;
                $this->more( $io , count( $names ) ) ;
            }
        }

        if ( $diagnosis->lost !== null )
        {
            $keys = array_map( MediaShareRights::keyOf( ... ) , $diagnosis->lost ) ;

            $io->section( sprintf( 'Share links whose object or author is gone : %d' , count( $keys ) ) ) ;

            if ( $keys !== [] )
            {
                $io->writeln( '  ' . implode( ' · ' , array_slice( $keys , 0 , self::LINES ) ) ) ;
                $this->more( $io , count( $keys ) ) ;
            }
        }

        if ( $diagnosis->undated !== [] )
        {
            $io->section( sprintf( 'Records of the trash without their day of purge — kept the days of their catalogue today : %d' , count( $diagnosis->undated ) ) ) ;
            $io->writeln( '  ' . implode( ' · ' , array_slice( $diagnosis->undated , 0 , self::LINES ) ) ) ;
            $this->more( $io , count( $diagnosis->undated ) ) ;
        }

        if ( $prune )
        {
            $this->prune( $io , $diagnosis , $yes , $targets , $type ) ;
        }

        $told   = $this->doctor->tellRoom( $diagnosis ) ;
        $alerts = $this->doctor->alerts( $diagnosis , room : $told !== true ) ;

        if ( $told === true )
        {
            $room = array_values( array_diff( $this->doctor->alerts( $diagnosis ) , $alerts ) ) ;

            if ( $room !== [] )
            {
                $io->warning( [ ...$room , 'Told by the email of the media library.' ] ) ;
            }
        }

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
     * Prints a list of records whose file must be looked at.
     *
     * @param list<FileIssue> $issues
     */
    private function issues( SymfonyStyle $io , string $title , array $issues ) :void
    {
        $io->section( sprintf( '%s : %d' , $title , count( $issues ) ) ) ;

        foreach ( array_slice( $issues , 0 , self::LINES ) as $issue )
        {
            $line = sprintf( '  %s · %s · %s · %s' , $issue->key , $issue->catalogue , $issue->storage , $issue->sha256 ) ;

            if ( $issue->companion !== null )
            {
                $line .= sprintf( ' · %s' , $issue->companion ) ;
            }

            if ( $issue->threats !== [] )
            {
                $line .= sprintf( ' — %s' , implode( ', ' , $issue->threats ) ) ;
            }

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
     * Prints a list of links.
     *
     * @param list<object> $links
     */
    private function links( SymfonyStyle $io , string $title , array $links ) :void
    {
        $io->section( sprintf( '%s : %d' , $title , count( $links ) ) ) ;

        $text = static fn( mixed $value ) :string => is_string( $value ) || is_int( $value ) ? (string) $value : '-' ;

        foreach ( array_slice( $links , 0 , self::LINES ) as $link )
        {
            $io->writeln
            (
                sprintf
                (
                    '  %s · %s · %s → %s' ,
                    $text( $link->{ Schema::_KEY } ?? null ) ,
                    $text( $link->{ Schema::_FROM } ?? null ) ,
                    $text( $link->{ MediaLinkField::PROPERTY } ?? null ) ,
                    $text( $link->{ Schema::_TO } ?? null )
                )
            ) ;
        }

        $this->more( $io , count( $links ) ) ;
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
     * Lists, or removes, what may go : the files no record holds that are old enough, the copies no original asks for,
     * the broken links — those the targets name.
     *
     * @param list<string> $targets What the prune touches, of {@see MediaPruneTarget}.
     * @param string|null  $type    The key of a type of resource, for the links ; null for every type.
     *
     * @throws BindException
     * @throws StorageException When a file or a copy cannot be removed.
     */
    private function prune( SymfonyStyle $io , MediaDiagnosis $diagnosis , bool $yes , array $targets , ?string $type ) :void
    {
        $dryRun = $yes ? '' : ' (DRY-RUN : --yes removes)' ;

        if ( in_array( MediaPruneTarget::FILES , $targets , true ) )
        {
            $title = $yes
                   ? sprintf( 'Removed — stored more than %d days ago, held by no record' , $this->doctor->pruneAfterDays )
                   : sprintf( 'Would be removed — stored more than %d days ago, held by no record%s' , $this->doctor->pruneAfterDays , $dryRun ) ;

            $this->orphans( $io , $title , $this->doctor->prune( $diagnosis , $yes ) ) ;
        }

        if ( in_array( MediaPruneTarget::COPIES , $targets , true ) )
        {
            $copies = $this->doctor->pruneCopies( $yes ) ;

            if ( $copies === null )
            {
                $io->section( 'Copies : the diagnosis has no copier, none is touched' ) ;
            }
            else
            {
                $this->orphans( $io , ( $yes ? 'Removed' : 'Would be removed' ) . ' — copies no original asks for' . $dryRun , $copies ) ;
            }
        }

        if ( in_array( MediaPruneTarget::LINKS , $targets , true ) )
        {
            $released = [] ;
            $links    = $this->doctor->pruneLinks( $yes , $type , $released ) ;

            if ( $links === null )
            {
                $io->section( 'Links : the diagnosis has no links, none is touched' ) ;
            }
            else
            {
                $this->links( $io , ( $yes ? 'Removed' : 'Would be removed' ) . ' — broken links' . ( $type === null ? '' : sprintf( ' of the type "%s"' , $type ) ) . $dryRun , $links ) ;
                $this->released( $io , $released , $yes ) ;
            }
        }
    }

    /**
     * Tells what became — or would become — of the media sent for the resources that are gone ; nothing when none leaves.
     *
     * @param array<array-key, string> $released One of {@see MediaOnRemove}, by key of media.
     * @param bool                     $yes      Whether they left.
     */
    private function released( SymfonyStyle $io , array $released , bool $yes ) :void
    {
        if ( $released === [] )
        {
            return ;
        }

        $count = array_count_values( $released ) ;

        $io->warning( sprintf
        (
            $yes
                ? 'Sent for the resources that are gone : %d media went to the trash, %d were erased.'
                : 'Sent for the resources that are gone : %d media would go to the trash, %d would be erased.' ,
            $count[ MediaOnRemove::TRASH ] ?? 0 ,
            $count[ MediaOnRemove::PURGE ] ?? 0
        )) ;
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

    /**
     * Returns what the prune touches : every target, those `--only` names, or all but those `--except` names.
     *
     * @param mixed       $only   The value of `--only`.
     * @param mixed       $except The value of `--except`.
     * @param string|null $type   The value of `--type`.
     *
     * @return list<string>
     *
     * @throws InvalidArgumentException When both options are given, one names a target that does not exist, or a type
     *                                  is given and the links are not touched.
     */
    private function targets( mixed $only , mixed $except , ?string $type ) :array
    {
        $all   = self::TARGETS ;
        $split = static fn( mixed $value ) :array => is_string( $value ) && trim( $value ) !== ''
                                                   ? array_values( array_filter( array_map( trim( ... ) , explode( Char::COMMA , $value ) ) , static fn( string $item ) :bool => $item !== '' ) )
                                                   : [] ;

        $only   = $split( $only ) ;
        $except = $split( $except ) ;

        if ( $only !== [] && $except !== [] )
        {
            throw new InvalidArgumentException( sprintf( '--%s and --%s cannot be given together.' , self::OPTION_ONLY , self::OPTION_EXCEPT ) ) ;
        }

        $unknown = array_diff( [ ...$only , ...$except ] , $all ) ;

        if ( $unknown !== [] )
        {
            throw new InvalidArgumentException( sprintf( 'The prune knows %s, not %s.' , implode( ', ' , $all ) , implode( ', ' , $unknown ) ) ) ;
        }

        $targets = $only !== [] ? array_values( array_intersect( $all , $only ) ) : array_values( array_diff( $all , $except ) ) ;

        if ( $type !== null && !in_array( MediaPruneTarget::LINKS , $targets , true ) )
        {
            throw new InvalidArgumentException( sprintf( '--%s keeps the links of a type : the prune must touch the links.' , self::OPTION_TYPE ) ) ;
        }

        return $targets ;
    }

    /**
     * Prints the media a property no longer takes : they stay, and are shown — a rule changed after them, on purpose.
     *
     * @param array<string, array{mediaCount: int, trashCount: int, unadmittedCount: int, unadmittedReasons: array<string, int>}> $measures
     *        What each property holds, by key.
     */
    private function unadmitted( SymfonyStyle $io , array $measures ) :void
    {
        $refused = array_filter( $measures , static fn( array $measure ) :bool => $measure[ MediaPropertyField::UNADMITTED_COUNT ] > 0 ) ;
        $total   = array_sum( array_column( $refused , MediaPropertyField::UNADMITTED_COUNT ) ) ;

        $io->section( sprintf( 'Media their property no longer takes — they stay : %d' , $total ) ) ;

        foreach ( array_slice( $refused , 0 , self::LINES , true ) as $key => $measure )
        {
            $reasons = $measure[ MediaPropertyField::UNADMITTED_REASONS ] ;

            $io->writeln( sprintf
            (
                '  %s · %d of %d — %s' ,
                $key ,
                $measure[ MediaPropertyField::UNADMITTED_COUNT ] ,
                $measure[ MediaPropertyField::MEDIA_COUNT ] ,
                implode( ', ' , array_map( static fn( string $reason , int $count ) :string => sprintf( '%s %d' , $reason , $count ) , array_keys( $reasons ) , $reasons ) )
            )) ;
        }

        $this->more( $io , count( $refused ) ) ;
    }
}
