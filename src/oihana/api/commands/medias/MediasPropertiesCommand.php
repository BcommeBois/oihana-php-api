<?php

namespace oihana\api\commands\medias ;

use InvalidArgumentException ;
use JsonException ;

use DI\Container ;
use DI\DependencyException ;
use DI\NotFoundException ;

use oihana\api\commands\medias\traits\MediaTraceTrait ;
use oihana\api\medias\enums\MediaPropertyChange ;
use oihana\api\medias\enums\MediaPropertyField ;
use oihana\api\medias\MediaProperties ;
use oihana\api\medias\MediaProperty ;
use oihana\api\medias\MediaPropertyDestroyer ;
use oihana\api\medias\MediaPropertyDoctor ;
use oihana\commands\enums\ExitCode ;
use oihana\commands\Kernel ;
use oihana\exceptions\BindException ;
use oihana\files\exceptions\DirectoryException ;
use oihana\files\exceptions\FileException ;

use org\schema\constants\Schema ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;

use Symfony\Component\Console\Input\InputArgument ;
use Symfony\Component\Console\Input\InputInterface ;
use Symfony\Component\Console\Input\InputOption ;
use Symfony\Component\Console\Output\OutputInterface ;
use Symfony\Component\Console\Style\SymfonyStyle ;

use xyz\oihana\schema\enumerations\AuditActionType ;

use function oihana\api\medias\helpers\mediaDocumentFields ;
use function oihana\core\container\resolveDependency ;
use function oihana\files\getFileContent ;
use function oihana\files\writeFileAtomic ;

/**
 * The properties of the types of resource that hold media ({@see MediaProperties}), managed from the server — what no route
 * does : install those of the instance, set their flag, remove one that is used, carry them to another instance.
 *
 * - `list` shows each property : its media, those of the trash, those it no longer takes, its state, what goes wrong ; then
 *   what the daily diagnosis would tell ({@see MediaPropertyDoctor}) ;
 * - `init` makes the properties of the instance — {@see self::DEFAULT_PROPERTIES} — the base does not hold yet, with their
 *   flags ; a property already there is never touched. Every one is read and checked before one is made : a catalogue that is
 *   not there stops it. Without a property declared, it says so and ends well ;
 * - `system <key> <true|false>` sets the flag of a property the application needs : it is neither removed nor closed ;
 * - `destroy <key> [--backup <file>] [--yes]` tells how many links and media would go ; `--yes` asks for the key again, writes
 *   the property and its links in a JSON file — `--backup`, or a dated file in the directory of the backups —, removes the
 *   links, then the property ({@see MediaPropertyDestroyer}). It cleans the links of a property that is gone, too. Never a
 *   property the application needs ;
 * - `export [file]` writes every property, in the order of their keys ; without a file, it prints them ;
 * - `import <file>` tells what each property of the file would become ; `--yes` writes them. Every property is read
 *   and checked before one is written ; a property the file does not name is left as it is.
 *
 * Every change leaves its trace in the audit, but those of an import.
 *
 * ```shell
 * bin/console.php command:medias:properties list
 * bin/console.php command:medias:properties init
 * bin/console.php command:medias:properties system shops.logo true
 * bin/console.php command:medias:properties destroy shops.photos --yes
 * bin/console.php command:medias:properties export storage/medias-properties.json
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
     * @param array<string,mixed> $init      The options of a command, and {@see self::PROPERTIES} ; {@see self::DOCTOR} to count and
     *                                       check them with `list`, {@see self::DESTROYER} and {@see self::BACKUPS} for `destroy`,
     *                                       {@see self::DEFAULT_PROPERTIES} for `init`, and the model of the audit.
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws InvalidArgumentException When the properties are missing, or those of the instance are no list of tables.
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     */
    public function __construct( ?string $name , Container $container , array $init = [] )
    {
        parent::__construct( $name , $container , $init ) ;

        $properties = resolveDependency( $init[ self::PROPERTIES ] ?? null , $container ) ;

        if ( !$properties instanceof MediaProperties )
        {
            throw new InvalidArgumentException( 'The command of the properties needs the properties, as an instance or a service of the container.' ) ;
        }

        $backups   = $init[ self::BACKUPS ] ?? null ;
        $destroyer = resolveDependency( $init[ self::DESTROYER ] ?? null , $container ) ;
        $doctor    = resolveDependency( $init[ self::DOCTOR    ] ?? null , $container ) ;

        $this->backups           = is_string( $backups ) && $backups !== '' ? $backups : null ;
        $this->defaultProperties = self::defaultProperties( $init[ self::DEFAULT_PROPERTIES ] ?? [] ) ;
        $this->destroyer         = $destroyer instanceof MediaPropertyDestroyer ? $destroyer : null ;
        $this->doctor            = $doctor instanceof MediaPropertyDoctor ? $doctor : null ;
        $this->properties        = $properties ;

        $this->initializeAuditLogsModel( $init , $container ) ;
    }

    use MediaTraceTrait ;

    /**
     * The action that removes a property, its links first.
     */
    public const string ACTION_DESTROY = 'destroy' ;

    /**
     * The action that writes the properties in a file.
     */
    public const string ACTION_EXPORT = 'export' ;

    /**
     * The action that writes a file into the properties.
     */
    public const string ACTION_IMPORT = 'import' ;

    /**
     * The action that makes the properties of the instance the base does not hold yet.
     */
    public const string ACTION_INIT = 'init' ;

    /**
     * The action that shows the properties.
     */
    public const string ACTION_LIST = 'list' ;

    /**
     * The action that sets the flag of a property the application needs.
     */
    public const string ACTION_SYSTEM = 'system' ;

    /**
     * The actions, as the help names them.
     */
    public const array ACTIONS =
    [
        self::ACTION_LIST    ,
        self::ACTION_INIT    ,
        self::ACTION_SYSTEM  ,
        self::ACTION_DESTROY ,
        self::ACTION_EXPORT  ,
        self::ACTION_IMPORT  ,
    ] ;

    /**
     * The argument of the action.
     */
    public const string ARGUMENT_ACTION = 'action' ;

    /**
     * The argument of the key of a property — of the file, for the export and the import.
     */
    public const string ARGUMENT_KEY = 'key' ;

    /**
     * The argument of the value of the flag.
     */
    public const string ARGUMENT_VALUE = 'value' ;

    /**
     * The option of the directory of the backups, where `destroy` writes its file.
     */
    public const string BACKUPS = 'backups' ;

    /**
     * The option of the properties of the instance, for `init` : a list of tables, with the fields of
     * {@see MediaProperties::IMPORT_FIELDS}.
     */
    public const string DEFAULT_PROPERTIES = 'defaultProperties' ;

    /**
     * The option of the way a property goes, for `destroy` : a {@see MediaPropertyDestroyer} instance, or its service in the
     * container.
     */
    public const string DESTROYER = 'destroyer' ;

    /**
     * The option of the diagnosis of the properties, for `list` : a {@see MediaPropertyDoctor} instance, or its service in the
     * container.
     */
    public const string DOCTOR = 'doctor' ;

    /**
     * The options of the JSON of the export : indented, slashes and accents as they are, an error thrown.
     */
    public const int JSON = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ;

    /**
     * The largest file the import reads, in bytes.
     */
    public const int MAX_BYTES = 1048576 ;

    /**
     * The option of the file `destroy` writes.
     */
    public const string OPTION_BACKUP = 'backup' ;

    /**
     * The option that writes, with `import`, and removes, with `destroy`.
     */
    public const string OPTION_YES = 'yes' ;

    /**
     * The option of the properties : a {@see MediaProperties} instance, or its service in the container.
     */
    public const string PROPERTIES = 'properties' ;

    /**
     * The date in the name of the file `destroy` writes.
     */
    private const string BACKUP_DATE = 'Ymd-His' ;

    /**
     * The name of the file `destroy` writes : the key of the property, the date.
     */
    private const string BACKUP_FILE = 'medias-property-%s-%s.json' ;

    /**
     * What the events of the traces start with.
     */
    private const string EVENT_PREFIX = 'medias.properties.' ;

    /**
     * The values of the flag.
     */
    private const array FLAGS = [ 'true' => true , 'false' => false ] ;

    /**
     * What a table shows for a count that was not made, or a list that is empty.
     */
    private const string NONE = '—' ;

    /**
     * The directory of the backups ; null when the command is not given one.
     */
    protected ?string $backups = null ;

    /**
     * The properties of the instance.
     *
     * @var list<array<string, mixed>>
     */
    protected array $defaultProperties = [] ;

    /**
     * The way a property goes ; null when the command removes none.
     */
    protected ?MediaPropertyDestroyer $destroyer = null ;

    /**
     * The diagnosis of the properties ; null when the command counts nothing.
     */
    protected ?MediaPropertyDoctor $doctor = null ;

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
        $this->addArgument( self::ARGUMENT_ACTION , InputArgument::REQUIRED , sprintf( 'The action : %s.' , implode( ', ' , self::ACTIONS ) ) ) ;
        $this->addArgument( self::ARGUMENT_KEY    , InputArgument::OPTIONAL , 'The key of the property ; the JSON file of export — printed without it — and of import.' ) ;
        $this->addArgument( self::ARGUMENT_VALUE  , InputArgument::OPTIONAL , 'true or false, for system.' ) ;

        $this->addOption( self::OPTION_BACKUP , null , InputOption::VALUE_REQUIRED , 'With destroy, the file the property and its links are written in ; a dated file in the directory of the backups by default.' ) ;
        $this->addOption( self::OPTION_YES    , 'y'  , InputOption::VALUE_NONE     , 'With import, write the properties ; with destroy, do it.' ) ;
    }

    /**
     * Runs an action.
     *
     * @param InputInterface  $input  The input.
     * @param OutputInterface $output The output.
     *
     * @return int {@see ExitCode::SUCCESS}, or {@see ExitCode::FAILURE} when the action is unknown or refused, a file cannot be
     *             read or written, or a property cannot be used.
     *
     * @throws BindException
     * @throws JsonException When the properties cannot be printed.
     */
    protected function execute( InputInterface $input , OutputInterface $output ) :int
    {
        $action = $input->getArgument( self::ARGUMENT_ACTION ) ;
        $key    = $input->getArgument( self::ARGUMENT_KEY ) ;
        $key    = is_string( $key ) && $key !== '' ? $key : null ;

        if ( $action === self::ACTION_EXPORT && $key === null )
        {
            $output->write( json_encode( $this->properties->all() , self::JSON ) . PHP_EOL ) ;
            return ExitCode::SUCCESS ;
        }

        [ $io , $timestamp ] = $this->startCommand( $input , $output ) ;

        try
        {
            $done = match ( $action )
            {
                self::ACTION_DESTROY => $this->destroy( $io , self::required( $key ) , $input ) ,
                self::ACTION_EXPORT  => $this->export( $io , (string) $key ) ,
                self::ACTION_IMPORT  => $this->import( $io , self::required( $key , 'file' ) , (bool) $input->getOption( self::OPTION_YES ) ) ,
                self::ACTION_INIT    => $this->initProperties( $io ) ,
                self::ACTION_LIST    => $this->list( $io ) ,
                self::ACTION_SYSTEM  => $this->flag( $io , self::required( $key ) , $input->getArgument( self::ARGUMENT_VALUE ) ) ,
                default              => throw new InvalidArgumentException( sprintf( 'The action "%s" is unknown : run %s.' , is_string( $action ) ? $action : '' , implode( ', ' , self::ACTIONS ) ) ) ,
            } ;
        }
        catch ( DirectoryException | FileException | InvalidArgumentException | JsonException $exception )
        {
            $io->error( $exception->getMessage() ) ;

            $done = false ;
        }

        return $this->endCommand( $input , $output , $done ? ExitCode::SUCCESS : ExitCode::FAILURE , $timestamp ) ;
    }

    /**
     * Returns the file `destroy` writes : `--backup`, or a dated file in the directory of the backups.
     *
     * @throws InvalidArgumentException When neither is given.
     */
    private function backup( string $key , InputInterface $input ) :string
    {
        $file = $input->getOption( self::OPTION_BACKUP ) ;

        if ( is_string( $file ) && $file !== '' )
        {
            return $file ;
        }

        if ( $this->backups === null )
        {
            throw new InvalidArgumentException( sprintf( 'destroy writes the property and its links first : give the file with --%s.' , self::OPTION_BACKUP ) ) ;
        }

        return rtrim( $this->backups , DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR . sprintf( self::BACKUP_FILE , $key , date( self::BACKUP_DATE ) ) ;
    }

    /**
     * Whether the key of a property is typed again, in a terminal.
     */
    private static function confirm( SymfonyStyle $io , InputInterface $input , string $key ) :bool
    {
        if ( !$input->isInteractive() )
        {
            $io->error( 'To destroy a property asks for its key again : run it in a terminal.' ) ;
            return false ;
        }

        if ( $io->ask( sprintf( 'Type "%s" to destroy the property' , $key ) ) !== $key )
        {
            $io->warning( 'The key typed is not the one of the property : nothing is done.' ) ;
            return false ;
        }

        return true ;
    }

    /**
     * Reads the properties of the instance.
     *
     * @return list<array<string, mixed>>
     *
     * @throws InvalidArgumentException When they are no list of tables.
     */
    private static function defaultProperties( mixed $value ) :array
    {
        $properties = [] ;

        foreach ( is_array( $value ) ? $value : [ $value ] as $property )
        {
            if ( !is_array( $property ) )
            {
                throw new InvalidArgumentException( 'The properties of the instance must be a list of tables.' ) ;
            }

            $properties[] = mediaDocumentFields( $property ) ;
        }

        return $properties ;
    }

    /**
     * Removes a property, its links first. Without `--yes`, tells what would go.
     *
     * @throws BindException
     * @throws DirectoryException       When the directory of the file cannot be used.
     * @throws FileException            When the file cannot be written.
     * @throws InvalidArgumentException When the command removes none, the application needs the property, or the command has
     *                                  nowhere to write the file.
     * @throws JsonException            When the property cannot be written as JSON.
     */
    private function destroy( SymfonyStyle $io , string $key , InputInterface $input ) :bool
    {
        if ( $this->destroyer === null )
        {
            throw new InvalidArgumentException( 'The command of the properties destroys none : it is not given the way a property goes.' ) ;
        }

        $io->title( sprintf( 'Media library — the property "%s" is destroyed' , $key ) ) ;

        $plan = $this->destroyer->plan( $key ) ;

        if ( $plan === null )
        {
            $io->error( sprintf( 'No property has the key "%s", nor any link.' , $key ) ) ;
            return false ;
        }

        $file = $this->backup( $key , $input ) ;

        if ( !$plan[ MediaPropertyDestroyer::PROPERTY ] )
        {
            $io->writeln( sprintf( 'The property "%s" is no longer there : only its links are left.' , $key ) ) ;
        }

        $io->writeln( sprintf
        (
            '%d links to %d media would be removed, and written in %s first ; %d media sent for these resources alone would go to the trash.' ,
            $plan[ MediaPropertyDestroyer::LINKS    ] ,
            $plan[ MediaPropertyDestroyer::MEDIAS   ] ,
            $file ,
            $plan[ MediaPropertyDestroyer::RELEASED ]
        )) ;

        if ( !$input->getOption( self::OPTION_YES ) )
        {
            $io->note( 'Nothing is destroyed : run it again with --yes.' ) ;
            return true ;
        }

        if ( !self::confirm( $io , $input , $key ) )
        {
            return false ;
        }

        $before    = $this->properties->find( $key ) ;
        $destroyed = $this->destroyer->destroy( $key , $file ) ?? $plan ;

        $this->trace( self::ACTION_DESTROY , AuditActionType::DELETE , $key , $before , (object) [ ...$destroyed , self::OPTION_BACKUP => $file ] ) ;

        $io->success( sprintf
        (
            'The property "%s" is destroyed : %d links removed, %d media in the trash. Written in %s.' ,
            $key ,
            $destroyed[ MediaPropertyDestroyer::LINKS    ] ,
            $destroyed[ MediaPropertyDestroyer::RELEASED ] ,
            $file
        )) ;

        return true ;
    }

    /**
     * Writes every property in a file.
     *
     * @throws DirectoryException When the directory of the file cannot be used.
     * @throws FileException      When the file cannot be written.
     * @throws JsonException      When the properties cannot be written as JSON.
     */
    private function export( SymfonyStyle $io , string $file ) :bool
    {
        $io->title( 'Media library — export of the properties' ) ;

        $properties = $this->properties->all() ;

        writeFileAtomic( $file , json_encode( $properties , self::JSON ) . PHP_EOL ) ;

        $io->success( sprintf( '%d properties written in %s.' , count( $properties ) , $file ) ) ;

        return true ;
    }

    /**
     * Sets or clears the flag of a property the application needs.
     *
     * @throws InvalidArgumentException When the value is neither true nor false.
     */
    private function flag( SymfonyStyle $io , string $key , mixed $value ) :bool
    {
        if ( !is_string( $value ) || !array_key_exists( $value , self::FLAGS ) )
        {
            throw new InvalidArgumentException( sprintf( 'Run "%1$s <key> true" or "%1$s <key> false".' , self::ACTION_SYSTEM ) ) ;
        }

        $io->title( sprintf( 'Media library — the flag system of the property "%s"' , $key ) ) ;

        $before = $this->properties->find( $key ) ;
        $flag   = self::FLAGS[ $value ] ;
        $after  = $this->properties->system( $key , $flag ) ;

        if ( $after === null )
        {
            $io->error( sprintf( 'No property has the key "%s".' , $key ) ) ;
            return false ;
        }

        $this->trace( self::ACTION_SYSTEM , AuditActionType::UPDATE , $key , $before , $after ) ;

        $io->success( sprintf( $flag ? 'The application needs the property "%s" : it is neither removed nor closed.' : 'The application no longer needs the property "%s".' , $key ) ) ;

        return true ;
    }

    /**
     * Writes the properties of a file ; without `$yes`, tells what each would become.
     *
     * @throws FileException            When the file cannot be read.
     * @throws InvalidArgumentException When the file holds no list, or a property that cannot be used.
     * @throws JsonException            When the file is no JSON.
     */
    private function import( SymfonyStyle $io , string $file , bool $yes ) :bool
    {
        $io->title( 'Media library — import of the properties' ) ;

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

        return true ;
    }

    /**
     * Makes the properties of the instance the base does not hold yet — all of them read and checked before one is written.
     *
     * @throws InvalidArgumentException When one cannot be used : nothing is made.
     */
    private function initProperties( SymfonyStyle $io ) :bool
    {
        $io->title( 'Media library — the properties of the instance' ) ;

        if ( $this->defaultProperties === [] )
        {
            $io->writeln( '  This instance declares no property of its own : nothing changes.' ) ;
            return true ;
        }

        $missing = [] ;

        foreach ( $this->defaultProperties as $property )
        {
            $key = MediaProperty::fromArray( $property )->key() ;

            if ( $this->properties->find( $key ) !== null )
            {
                $io->writeln( sprintf( '  The property "%s" is already there : nothing changes.' , $key ) ) ;
                continue ;
            }

            $missing[] = $property ;
        }

        foreach ( array_keys( $this->properties->import( $missing , true ) ) as $key )
        {
            $this->trace( self::ACTION_INIT , AuditActionType::CREATE , $key , null , $this->properties->find( $key ) ) ;

            $io->writeln( sprintf( '  The property "%s" is made.' , $key ) ) ;
        }

        $io->success( $missing === [] ? 'Every property of the instance is there : nothing changes.' : sprintf( '%d properties made.' , count( $missing ) ) ) ;

        return true ;
    }

    /**
     * Shows each property, then what the daily diagnosis would tell.
     *
     * @throws BindException
     * @throws InvalidArgumentException When a property of the instance cannot be read.
     */
    private function list( SymfonyStyle $io ) :bool
    {
        $io->title( 'Media library — the properties' ) ;

        $documents = $this->properties->all() ;
        $measures  = $this->doctor?->measures() ?? [] ;
        $rows      = [] ;

        foreach ( $documents as $document )
        {
            $key     = $document[ Schema::_KEY ] ?? null ;
            $key     = is_string( $key ) ? $key : self::NONE ;
            $measure = $measures[ $key ] ?? [] ;
            $issues  = $this->properties->issues( $document ) ;
            $active  = ( $document[ MediaPropertyField::ACTIVE ] ?? true ) === true ;
            $state   = array_keys( array_filter
            ([
                'active'                     => $active ,
                'closed'                     => !$active ,
                MediaPropertyField::REQUIRED => ( $document[ MediaPropertyField::REQUIRED ] ?? false ) === true ,
                MediaPropertyField::SYSTEM   => ( $document[ MediaPropertyField::SYSTEM   ] ?? false ) === true ,
                'shown nowhere'              => $this->properties->declared( $document ) === false ,
            ])) ;

            $rows[] =
            [
                $key ,
                (string) ( $measure[ MediaPropertyField::MEDIA_COUNT      ] ?? self::NONE ) ,
                (string) ( $measure[ MediaPropertyField::TRASH_COUNT      ] ?? self::NONE ) ,
                (string) ( $measure[ MediaPropertyField::UNADMITTED_COUNT ] ?? self::NONE ) ,
                implode( ', ' , $state ) ,
                $issues === [] ? self::NONE : implode( ', ' , $issues ) ,
            ] ;
        }

        if ( $rows === [] )
        {
            $io->writeln( '  No property.' ) ;
        }
        else
        {
            $io->table( [ 'Property' , 'Media' , 'In the trash' , 'Unadmitted' , 'State' , 'Issues' ] , $rows ) ;
        }

        $alerts = $this->doctor?->alerts() ?? [] ;

        if ( $alerts !== [] )
        {
            $io->warning( $alerts ) ;
        }

        return true ;
    }

    /**
     * Returns the argument an action needs.
     *
     * @throws InvalidArgumentException When it is missing.
     */
    private static function required( ?string $value , string $name = self::ARGUMENT_KEY ) :string
    {
        return $value ?? throw new InvalidArgumentException( sprintf( 'This action needs its %s.' , $name ) ) ;
    }
}
