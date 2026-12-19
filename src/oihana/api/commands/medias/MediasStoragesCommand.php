<?php

namespace oihana\api\commands\medias ;

use InvalidArgumentException ;
use JsonException ;
use ReflectionException ;
use Throwable ;

use Devium\Toml\TomlError ;

use DI\Container ;
use DI\DependencyException ;
use DI\NotFoundException ;

use oihana\api\enums\AuditResource ;
use oihana\api\medias\enums\MediaStorageChange ;
use oihana\api\medias\enums\MediaConfig ;
use oihana\api\medias\exceptions\MediaStorageRefusedException ;
use oihana\api\medias\MediaStorageMove ;
use oihana\api\medias\MediaStorageMover ;
use oihana\api\medias\MediaStorages ;
use oihana\api\medias\Storages ;
use oihana\arango\auth\traits\models\AuditLogsModelTrait ;
use oihana\arango\enums\Arango ;
use oihana\commands\enums\ExitCode ;
use oihana\commands\Kernel ;
use oihana\commands\traits\LockCommandTrait ;
use oihana\exceptions\BindException ;
use oihana\files\exceptions\DirectoryException ;
use oihana\files\exceptions\FileException ;
use oihana\files\storage\DiskStorage ;
use oihana\files\storage\StorageInventory ;

use org\schema\constants\Schema ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;

use Symfony\Component\Console\Input\InputArgument ;
use Symfony\Component\Console\Input\InputInterface ;
use Symfony\Component\Console\Input\InputOption ;
use Symfony\Component\Console\Output\OutputInterface ;
use Symfony\Component\Console\Style\SymfonyStyle ;

use xyz\oihana\schema\constants\Oihana ;
use xyz\oihana\schema\enumerations\AuditActionType ;
use xyz\oihana\schema\medias\MediaStorage ;

use function oihana\api\medias\helpers\mediaTrashLabel ;
use function oihana\core\container\resolveDependency ;
use function oihana\files\deleteDirectory ;
use function oihana\files\formatFileSize ;
use function oihana\files\getFileContent ;
use function oihana\files\makeDirectory ;
use function oihana\files\toml\resolveTomlConfig ;
use function oihana\files\writeFileAtomic ;

/**
 * The storages of the media library, managed from the server ({@see MediaStorages}) : what no route does — make a
 * storage, move its directories, destroy it, carry the storages from one instance to another.
 *
 * - `init [--min-free <bytes>] [--alert-free <bytes>] [--name …]` makes the storage of an instance,
 *   {@see self::DEFAULT_STORAGE}, when the base does not hold it yet — its directories as `create` makes them — ; when
 *   it is there, nothing changes ;
 * - `list` shows each storage : its state, what its records keep, its room, its directories ;
 * - `create <key> --driver disk --root <dir> [--cache <dir>] [--name …] [--min-free <bytes>] [--alert-free <bytes>]`
 *   makes its directories when they are missing — the mode and the owner of {@see self::CHMOD} and {@see self::CHOWN}
 *   —, then the storage ;
 * - `change <key> [--root <dir>] [--cache <dir>] [--name …] …` changes any field but its key — an empty value empties
 *   a field that may be — ; a new directory is made as by `create` ; no record is written again ; `--color` is
 *   `#RRGGBB` ;
 * - `protect <key> <true|false>` and `system <key> <true|false>` set its flags ;
 * - `archive <key>` and `restore <key>` close it to the catalogues, and open it again ;
 * - `move <key> --to <key> [--catalogue <key>]… [--keep] [--yes]` tells what moving the files of the records of a
 *   storage — of some catalogues only, with `--catalogue` — to another storage would do, and whether they fit ; `--yes`
 *   moves them, file by file, one move at a time on an instance ({@see MediaStorageMover}) ; `--keep` leaves the files
 *   in the source too ;
 * - `destroy <key> [--remove-dirs]` removes a storage nothing uses, once its key is typed again (or `--yes`) ; its
 *   directories stay, unless `--remove-dirs` — never one another storage uses ;
 * - `export [file]` writes every storage in a JSON file — or prints it —, a directory under the project written
 *   `{{{projectPath}}}` ;
 * - `import <file> [--yes] [--root <key>=<dir>]` tells what each storage of a JSON file — or of the `[medias]` section
 *   of a TOML file, the seed — would become ; `--yes` writes them. `--root` gives a storage another root.
 *
 * A storage `init` or `create` makes without a room takes the room of {@see self::MIN_FREE_BYTES} and
 * {@see self::ALERT_FREE_BYTES}, when given ; an empty option leaves it without one.
 *
 * Every action that writes leaves its trace in the audit : who ran it on the server, what, the storage before and
 * after.
 *
 * ```shell
 * bin/console.php command:medias:storages init
 * bin/console.php command:medias:storages list
 * bin/console.php command:medias:storages create archive --driver disk --root /srv/library/archive --min-free 1073741824
 * bin/console.php command:medias:storages import storages.json --root archive=/srv/other/archive --yes
 * bin/console.php command:medias:storages move disk --to archive --catalogue posters
 * ```
 *
 * @package oihana\api\commands\medias
 * @author  Marc Alcaraz
 */
class MediasStoragesCommand extends Kernel
{
    /**
     * Creates the command.
     *
     * @param string|null         $name      The name of the command.
     * @param Container           $container The DI container.
     * @param array<string,mixed> $init      The options of a command, {@see self::STORAGES}, {@see self::CHMOD},
     *                                       {@see self::CHOWN}, {@see self::PROJECT_PATH},
     *                                       {@see self::DEFAULT_STORAGE}, {@see self::MIN_FREE_BYTES},
     *                                       {@see self::ALERT_FREE_BYTES}, {@see self::MOVER},
     *                                       {@see self::LOCK_SCOPE} and the model of the audit.
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws InvalidArgumentException When the storages are missing, or the mode, the owner, the storage of the
     *                                  instance or a room cannot be read.
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     */
    public function __construct( ?string $name , Container $container , array $init = [] )
    {
        parent::__construct( $name , $container , $init ) ;

        $storages = resolveDependency( $init[ self::STORAGES ] ?? null , $container ) ;

        if ( !$storages instanceof MediaStorages )
        {
            throw new InvalidArgumentException( 'The command of the storages needs the storages, as an instance or a service of the container.' ) ;
        }

        $mover = resolveDependency( $init[ self::MOVER ] ?? null , $container ) ;
        $scope = $init[ self::LOCK_SCOPE ] ?? null ;

        $this->storages    = $storages ;
        $this->mover       = $mover instanceof MediaStorageMover ? $mover : null ;
        $this->lockScope   = is_string( $scope ) && $scope !== '' ? $scope : null ;
        $this->mode        = self::mode( $init[ self::CHMOD ] ?? null ) ;
        $this->projectPath = is_string( $init[ self::PROJECT_PATH ] ?? null ) && $init[ self::PROJECT_PATH ] !== '' ? $init[ self::PROJECT_PATH ] : null ;

        [ $this->owner , $this->group ] = self::owner( $init[ self::CHOWN ] ?? null ) ;

        $this->defaultStorage = self::defaultStorage( $init[ self::DEFAULT_STORAGE ] ?? null ) ;
        $this->room           = array_filter
        ([
            MediaStorage::MIN_FREE_BYTES   => self::room( self::MIN_FREE_BYTES   , $init[ self::MIN_FREE_BYTES   ] ?? null ) ,
            MediaStorage::ALERT_FREE_BYTES => self::room( self::ALERT_FREE_BYTES , $init[ self::ALERT_FREE_BYTES ] ?? null ) ,
        ] , static fn( ?int $value ) :bool => $value !== null ) ;

        $this->initializeAuditLogsModel( $init , $container ) ;
    }

    use AuditLogsModelTrait ,
        LockCommandTrait    ;

    /**
     * The action that closes a storage to the catalogues.
     */
    public const string ACTION_ARCHIVE = 'archive' ;

    /**
     * The action that changes the fields of a storage.
     */
    public const string ACTION_CHANGE = 'change' ;

    /**
     * The action that makes a storage.
     */
    public const string ACTION_CREATE = 'create' ;

    /**
     * The action that removes a storage nothing uses.
     */
    public const string ACTION_DESTROY = 'destroy' ;

    /**
     * The action that writes the storages in a file.
     */
    public const string ACTION_EXPORT = 'export' ;

    /**
     * The action that writes a file into the storages.
     */
    public const string ACTION_IMPORT = 'import' ;

    /**
     * The action that makes the storage of an instance, when the base does not hold it.
     */
    public const string ACTION_INIT = 'init' ;

    /**
     * The action that shows the storages.
     */
    public const string ACTION_LIST = 'list' ;

    /**
     * The action that moves the files of a storage to another one.
     */
    public const string ACTION_MOVE = 'move' ;

    /**
     * The action that sets or clears the flag `protected`.
     */
    public const string ACTION_PROTECT = 'protect' ;

    /**
     * The action that opens an archived storage again.
     */
    public const string ACTION_RESTORE = 'restore' ;

    /**
     * The action that sets or clears the flag `system`.
     */
    public const string ACTION_SYSTEM = 'system' ;

    /**
     * The option of the room under which the diagnosis alerts, in bytes, given to a storage that `init` or `create`
     * makes without one : the `alertFreeBytes` of `[medias]`.
     */
    public const string ALERT_FREE_BYTES = MediaConfig::ALERT_FREE_BYTES ;

    /**
     * The argument of the action.
     */
    public const string ARGUMENT_ACTION = 'action' ;

    /**
     * The argument of the key of the storage — or of the file, for `export` and `import`.
     */
    public const string ARGUMENT_KEY = 'key' ;

    /**
     * The argument of the value of a flag : `true` or `false`.
     */
    public const string ARGUMENT_VALUE = 'value' ;

    /**
     * The option of the mode of a directory the command makes : octal digits (`2770`), or a number.
     */
    public const string CHMOD = MediaConfig::CHMOD ;

    /**
     * The option of the owner and the group of a directory the command makes : `user:group`, `user` or `:group`.
     */
    public const string CHOWN = MediaConfig::CHOWN ;

    /**
     * The option of the storage of an instance, which `init` makes : the fields of a storage, its key in `_key`.
     *
     * ```php
     * [ '_key' => 'disk' , 'driver' => 'disk' , 'root' => '/srv/api/storage/medias' , 'cache' => '/srv/api/storage/medias-cache' ]
     * ```
     */
    public const string DEFAULT_STORAGE = 'defaultStorage' ;

    /**
     * The options of the JSON of the export : indented, slashes and accents as they are, an error thrown.
     */
    public const int JSON = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ;

    /**
     * The name of the lock of a move : one move at a time on an instance.
     */
    public const string LOCK = 'medias:storages:move' ;

    /**
     * The option of the scope of the lock of a move — the directory of an instance, say —, so that two instances on
     * one server each keep their own ; none when not given.
     */
    public const string LOCK_SCOPE = 'lockScope' ;

    /**
     * The largest file the import reads, in bytes.
     */
    public const int MAX_BYTES = 1048576 ;

    /**
     * The option of the room a storage keeps free, in bytes, given to a storage that `init` or `create` makes without
     * one : the `minFreeBytes` of `[medias]`.
     */
    public const string MIN_FREE_BYTES = MediaConfig::MIN_FREE_BYTES ;

    /**
     * The option of the move of the files, for `move` : a {@see MediaStorageMover} instance, or its service in the
     * container ; without it, `move` is refused.
     */
    public const string MOVER = 'mover' ;

    /**
     * The option of the room under which the diagnosis alerts.
     */
    public const string OPTION_ALERT_FREE = 'alert-free' ;

    /**
     * The option of the other name.
     */
    public const string OPTION_ALTERNATE_NAME = 'alternate-name' ;

    /**
     * The option of the directory of the copies.
     */
    public const string OPTION_CACHE = 'cache' ;

    /**
     * The option of a catalogue whose records move, for `move` — repeated for several.
     */
    public const string OPTION_CATALOGUE = 'catalogue' ;

    /**
     * The option of the color, `#RRGGBB`.
     */
    public const string OPTION_COLOR = 'color' ;

    /**
     * The option of the description.
     */
    public const string OPTION_DESCRIPTION = 'description' ;

    /**
     * The option of the driver.
     */
    public const string OPTION_DRIVER = 'driver' ;

    /**
     * The option that leaves the files in the source too, for `move`.
     */
    public const string OPTION_KEEP = 'keep' ;

    /**
     * The option of the room kept free.
     */
    public const string OPTION_MIN_FREE = 'min-free' ;

    /**
     * The option of the name.
     */
    public const string OPTION_NAME = 'name' ;

    /**
     * The option that removes the directories, with `destroy`.
     */
    public const string OPTION_REMOVE_DIRS = 'remove-dirs' ;

    /**
     * The option of the directory of the originals ; `<key>=<dir>` with `import`.
     */
    public const string OPTION_ROOT = 'root' ;

    /**
     * The option of the name of the setting of the credentials.
     */
    public const string OPTION_SECRET = 'secret' ;

    /**
     * The option of the target storage, for `move`.
     */
    public const string OPTION_TO = 'to' ;

    /**
     * The option that writes, with `import`, and confirms, with `destroy`.
     */
    public const string OPTION_YES = 'yes' ;

    /**
     * The option of the directory of the project, which `{{{projectPath}}}` stands for in an export.
     */
    public const string PROJECT_PATH = 'projectPath' ;

    /**
     * The option of the storages : a {@see MediaStorages} instance, or its service in the container.
     */
    public const string STORAGES = 'storages' ;

    /**
     * The field of the trace that names who ran the command.
     */
    private const string AUDIT_ACTOR = 'actor' ;

    /**
     * The field of the trace that names what happened.
     */
    private const string AUDIT_EVENT = 'event' ;

    /**
     * The `method` of the trace : the change goes through the console, not through HTTP.
     */
    private const string AUDIT_METHOD = 'CLI' ;

    /**
     * The options that give a number of bytes.
     */
    private const array BYTES = [ self::OPTION_ALERT_FREE , self::OPTION_MIN_FREE ] ;

    /**
     * What the event of a trace starts with.
     */
    private const string EVENT_PREFIX = 'medias.storages.' ;

    /**
     * The fields of a storage each option gives, by option.
     */
    private const array FIELDS =
    [
        self::OPTION_ALERT_FREE     => MediaStorage::ALERT_FREE_BYTES ,
        self::OPTION_ALTERNATE_NAME => Schema::ALTERNATE_NAME         ,
        self::OPTION_CACHE          => MediaStorage::CACHE            ,
        self::OPTION_COLOR          => MediaStorage::COLOR            ,
        self::OPTION_DESCRIPTION    => Schema::DESCRIPTION            ,
        self::OPTION_DRIVER         => MediaStorage::DRIVER           ,
        self::OPTION_MIN_FREE       => MediaStorage::MIN_FREE_BYTES   ,
        self::OPTION_NAME           => Schema::NAME                   ,
        self::OPTION_ROOT           => MediaStorage::ROOT             ,
        self::OPTION_SECRET         => MediaStorage::SECRET           ,
    ] ;

    /**
     * The values of a flag.
     */
    private const array FLAGS = [ 'true' => true , 'false' => false ] ;

    /**
     * A mode in octal digits : `2770`, `0770`.
     */
    private const string MODE_PATTERN = '/^0?[0-7]{3,4}$/' ;

    /**
     * What separates the owner and the group in the `chown` of the media library.
     */
    private const string OWNER_SEPARATOR = ':' ;

    /**
     * The field of the name of a user of the server, in what `posix_getpwuid()` returns.
     */
    private const string POSIX_NAME = 'name' ;

    /**
     * What separates the key and the directory of a `--root` of the import.
     */
    private const string ROOT_SEPARATOR = '=' ;

    /**
     * The extension of a TOML file : the seed of the storages.
     */
    private const string TOML_EXTENSION = 'toml' ;

    /**
     * The storage of the instance, which `init` makes ; null when not given.
     *
     * @var array<string, mixed>|null
     */
    protected ?array $defaultStorage ;

    /**
     * The group a directory the command makes is given ; null to leave it.
     */
    protected ?string $group ;

    /**
     * The scope of the lock of a move ; null when not given.
     */
    protected ?string $lockScope ;

    /**
     * The mode a directory the command makes is given.
     */
    protected int $mode ;

    /**
     * The move of the files ; null when not given.
     */
    protected ?MediaStorageMover $mover ;

    /**
     * The owner a directory the command makes is given ; null to leave it.
     */
    protected ?string $owner ;

    /**
     * The directory of the project ; null when not given.
     */
    protected ?string $projectPath ;

    /**
     * The room given to a storage made without one, by field : {@see MediaStorage::MIN_FREE_BYTES},
     * {@see MediaStorage::ALERT_FREE_BYTES}.
     *
     * @var array<string, int>
     */
    protected array $room ;

    /**
     * The storages.
     */
    protected MediaStorages $storages ;

    /**
     * Declares the arguments and the options.
     *
     * @return void
     */
    protected function configure() :void
    {
        $actions = implode( ', ' ,
        [
            self::ACTION_INIT , self::ACTION_LIST , self::ACTION_CREATE , self::ACTION_CHANGE , self::ACTION_PROTECT ,
            self::ACTION_SYSTEM ,
            self::ACTION_ARCHIVE , self::ACTION_RESTORE , self::ACTION_MOVE , self::ACTION_DESTROY , self::ACTION_EXPORT ,
            self::ACTION_IMPORT ,
        ]) ;

        $this->addArgument( self::ARGUMENT_ACTION , InputArgument::REQUIRED , sprintf( 'The action : %s.' , $actions ) ) ;
        $this->addArgument( self::ARGUMENT_KEY    , InputArgument::OPTIONAL , 'The key of the storage ; the JSON file of export and import.' ) ;
        $this->addArgument( self::ARGUMENT_VALUE  , InputArgument::OPTIONAL , 'true or false, for protect and system.' ) ;

        $this->addOption( self::OPTION_DRIVER         , null , InputOption::VALUE_REQUIRED , 'The driver of the storage : disk.' ) ;
        $this->addOption( self::OPTION_ROOT           , null , InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY , 'The directory of the originals ; with import, <key>=<dir> gives a storage another root.' ) ;
        $this->addOption( self::OPTION_CACHE          , null , InputOption::VALUE_REQUIRED , 'The directory of the copies ; empty for none.' ) ;
        $this->addOption( self::OPTION_NAME           , null , InputOption::VALUE_REQUIRED , 'The name of the storage.' ) ;
        $this->addOption( self::OPTION_ALTERNATE_NAME , null , InputOption::VALUE_REQUIRED , 'Its other name ; empty for none.' ) ;
        $this->addOption( self::OPTION_DESCRIPTION    , null , InputOption::VALUE_REQUIRED , 'Its description ; empty for none.' ) ;
        $this->addOption( self::OPTION_COLOR          , null , InputOption::VALUE_REQUIRED , 'Its color, #RRGGBB ; empty for none.' ) ;
        $this->addOption( self::OPTION_SECRET         , null , InputOption::VALUE_REQUIRED , 'The name of the setting of its credentials ; empty for none.' ) ;
        $this->addOption( self::OPTION_MIN_FREE       , null , InputOption::VALUE_REQUIRED , 'The room it keeps free, in bytes : no file enters below ; empty for no guard.' ) ;
        $this->addOption( self::OPTION_ALERT_FREE     , null , InputOption::VALUE_REQUIRED , 'The room under which the diagnosis alerts, in bytes ; empty for no alert.' ) ;
        $this->addOption( self::OPTION_REMOVE_DIRS    , null , InputOption::VALUE_NONE     , 'With destroy, remove its directories and their files too.' ) ;
        $this->addOption( self::OPTION_TO             , null , InputOption::VALUE_REQUIRED , 'With move, the key of the target storage.' ) ;
        $this->addOption( self::OPTION_CATALOGUE      , null , InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY , 'With move, a catalogue whose records move ; every record of the storage without it.' ) ;
        $this->addOption( self::OPTION_KEEP           , null , InputOption::VALUE_NONE     , 'With move, leave the files in the source too.' ) ;
        $this->addOption( self::OPTION_YES            , 'y'  , InputOption::VALUE_NONE     , 'With import, write the storages ; with move, move the files ; with destroy, do not ask for the key again.' ) ;
    }

    /**
     * Runs an action.
     *
     * @param InputInterface  $input  The input.
     * @param OutputInterface $output The output.
     *
     * @return int {@see ExitCode::SUCCESS}, or {@see ExitCode::FAILURE} when the action is unknown or refused, a value
     *             cannot be read, or a file or a directory cannot be read or written — a TOML file too.
     *
     * @throws BindException        If a bind variable of a move is already bound to another value.
     * @throws JsonException        When the storages cannot be printed.
     * @throws ReflectionException  When the lock of a move cannot be named.
     */
    protected function execute( InputInterface $input , OutputInterface $output ) :int
    {
        $action = $input->getArgument( self::ARGUMENT_ACTION ) ;
        $key    = $input->getArgument( self::ARGUMENT_KEY ) ;
        $key    = is_string( $key ) && $key !== '' ? $key : null ;

        if ( $action === self::ACTION_EXPORT && $key === null )
        {
            $output->write( json_encode( $this->storages->all( $this->projectPath ) , self::JSON ) . PHP_EOL ) ;
            return ExitCode::SUCCESS ;
        }

        [ $io , $timestamp ] = $this->startCommand( $input , $output ) ;

        try
        {
            $done = match ( $action )
            {
                self::ACTION_INIT    => $this->initStorage( $io , $input ) ,
                self::ACTION_LIST    => $this->list( $io ) ,
                self::ACTION_EXPORT  => $this->export( $io , (string) $key ) ,
                self::ACTION_IMPORT  => $this->import( $io , self::required( $key , 'file' ) , $input ) ,
                self::ACTION_CREATE  => $this->create( $io , self::required( $key ) , $input ) ,
                self::ACTION_CHANGE  => $this->change( $io , self::required( $key ) , $input ) ,
                self::ACTION_PROTECT ,
                self::ACTION_SYSTEM  => $this->flag( $io , $action , self::required( $key ) , $input->getArgument( self::ARGUMENT_VALUE ) ) ,
                self::ACTION_ARCHIVE ,
                self::ACTION_RESTORE => $this->state( $io , $action , self::required( $key ) ) ,
                self::ACTION_MOVE    => $this->move( $io , self::required( $key ) , $input , $output ) ,
                self::ACTION_DESTROY => $this->destroy( $io , self::required( $key ) , $input ) ,
                default              => throw new InvalidArgumentException( sprintf( 'The action "%s" is unknown : run init, list, create, change, protect, system, archive, restore, move, destroy, export or import.' , is_string( $action ) ? $action : '' ) ) ,
            } ;

            return $this->endCommand( $input , $output , $done ? ExitCode::SUCCESS : ExitCode::FAILURE , $timestamp ) ;
        }
        catch ( DirectoryException | FileException | InvalidArgumentException | JsonException | MediaStorageRefusedException | TomlError $exception )
        {
            $io->error( $exception->getMessage() ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }
    }

    /**
     * Returns the user of the server who runs the command.
     */
    private static function actor() :?string
    {
        $user = function_exists( 'posix_geteuid' ) ? posix_getpwuid( posix_geteuid() ) : false ;

        if ( is_array( $user ) )
        {
            return $user[ self::POSIX_NAME ] ;
        }

        $name = get_current_user() ;

        return $name !== '' ? $name : null ;
    }

    /**
     * Writes a room in bytes, or a dash.
     */
    private static function bytes( mixed $value ) :string
    {
        return is_int( $value ) ? formatFileSize( $value ) : '—' ;
    }

    /**
     * Changes the fields of a storage, its new directories made first.
     *
     * @throws DirectoryException       When a directory cannot be made.
     * @throws InvalidArgumentException When a value cannot be read, or the storage cannot be used.
     */
    private function change( SymfonyStyle $io , string $key , InputInterface $input ) :bool
    {
        $io->title( sprintf( 'Media library — the storage "%s" changes' , $key ) ) ;

        $before = $this->storages->find( $key ) ;

        if ( $before === null )
        {
            $io->error( sprintf( 'No storage has the key "%s".' , $key ) ) ;
            return false ;
        }

        $fields = $this->fields( $input ) ;

        $this->makeDirectories( $io , $fields ) ;

        $after = $this->storages->change( $key , $fields ) ;

        $this->trace( self::ACTION_CHANGE , AuditActionType::UPDATE , $key , $before , $after ) ;

        $io->success( sprintf( 'The storage "%s" is changed : %s.' , $key , implode( ', ' , array_keys( $fields ) ) ) ) ;

        return true ;
    }

    /**
     * Makes a storage, its directories made first.
     *
     * @throws DirectoryException       When a directory cannot be made.
     * @throws InvalidArgumentException When a value cannot be read, or the storage cannot be used.
     */
    private function create( SymfonyStyle $io , string $key , InputInterface $input ) :bool
    {
        $io->title( sprintf( 'Media library — the storage "%s" is made' , $key ) ) ;

        if ( $this->storages->find( $key ) !== null )
        {
            $io->error( sprintf( 'A storage already has the key "%s".' , $key ) ) ;
            return false ;
        }

        $fields = [ ...$this->room , ...$this->fields( $input ) ] ;

        $this->makeDirectories( $io , $fields ) ;

        $after = $this->storages->create( $key , $fields , self::actor() ) ;

        $this->trace( self::ACTION_CREATE , AuditActionType::CREATE , $key , null , $after ) ;

        $io->success( sprintf( 'The storage "%s" is made.' , $key ) ) ;

        return true ;
    }

    /**
     * Reads the storage of the instance : the fields of a storage, its key in `_key` ; null when not given.
     *
     * @return array<string, mixed>|null
     *
     * @throws InvalidArgumentException When the value is not a table with a key.
     */
    private static function defaultStorage( mixed $value ) :?array
    {
        if ( $value === null )
        {
            return null ;
        }

        if ( !is_array( $value ) || !is_string( $value[ Schema::_KEY ] ?? null ) || $value[ Schema::_KEY ] === '' )
        {
            throw new InvalidArgumentException( 'The storage of the instance is a table of the fields of a storage, its key in _key.' ) ;
        }

        $fields = [] ;

        foreach ( $value as $name => $field )
        {
            $fields[ (string) $name ] = $field ;
        }

        return $fields ;
    }

    /**
     * Destroys a storage nothing uses, once its key is typed again ; its directories too with `--remove-dirs`, unless
     * another storage uses them.
     *
     * @throws MediaStorageRefusedException When a catalogue names the storage, records keep their files in it, or it
     *                                      is a system storage.
     */
    private function destroy( SymfonyStyle $io , string $key , InputInterface $input ) :bool
    {
        $io->title( sprintf( 'Media library — the storage "%s" is destroyed' , $key ) ) ;

        $before = $this->storages->find( $key ) ;

        if ( $before === null )
        {
            $io->error( sprintf( 'No storage has the key "%s".' , $key ) ) ;
            return false ;
        }

        if ( !$input->getOption( self::OPTION_YES ) )
        {
            if ( !$input->isInteractive() )
            {
                $io->error( 'Destroying a storage asks for its key again : run it in a terminal, or with --yes.' ) ;
                return false ;
            }

            if ( $io->ask( sprintf( 'Type "%s" to destroy the storage' , $key ) ) !== $key )
            {
                $io->warning( 'The key typed is not the one of the storage : nothing is destroyed.' ) ;
                return false ;
            }
        }

        $this->storages->destroy( $key ) ;

        $this->trace( self::ACTION_DESTROY , AuditActionType::DELETE , $key , $before , null ) ;

        $io->success( sprintf( 'The storage "%s" is destroyed.' , $key ) ) ;

        if ( $input->getOption( self::OPTION_REMOVE_DIRS ) )
        {
            $this->removeDirectories( $io , $before ) ;
        }

        return true ;
    }

    /**
     * Writes every storage in a file.
     *
     * @throws DirectoryException When the directory of the file cannot be written.
     * @throws FileException      When the file cannot be written.
     */
    private function export( SymfonyStyle $io , string $file ) :bool
    {
        $io->title( 'Media library — export of the storages' ) ;

        $storages = $this->storages->all( $this->projectPath ) ;

        writeFileAtomic( $file , json_encode( $storages , self::JSON ) . PHP_EOL ) ;

        $io->success( sprintf( '%d storages written in %s.' , count( $storages ) , $file ) ) ;

        return true ;
    }

    /**
     * Reads the fields the options give : an empty value empties a field, a number of bytes is digits.
     *
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException When a value cannot be read, or two roots are given.
     */
    private function fields( InputInterface $input ) :array
    {
        $fields = [] ;

        foreach ( self::FIELDS as $option => $field )
        {
            $value = $input->getOption( $option ) ;

            if ( $option === self::OPTION_ROOT )
            {
                $roots = is_array( $value ) ? $value : [] ;

                if ( count( $roots ) > 1 )
                {
                    throw new InvalidArgumentException( 'A storage has one root : give --root once.' ) ;
                }

                $value = $roots[ 0 ] ?? null ;
            }

            if ( !is_string( $value ) )
            {
                continue ;
            }

            if ( $value === '' )
            {
                $fields[ $field ] = null ;
                continue ;
            }

            if ( in_array( $option , self::BYTES , true ) )
            {
                if ( !ctype_digit( $value ) )
                {
                    throw new InvalidArgumentException( sprintf( 'The option --%s is a number of bytes, "%s" given.' , $option , $value ) ) ;
                }

                $fields[ $field ] = (int) $value ;
                continue ;
            }

            $fields[ $field ] = $value ;
        }

        return $fields ;
    }

    /**
     * Sets or clears a flag of a storage.
     *
     * @throws InvalidArgumentException When the value is neither true nor false.
     */
    private function flag( SymfonyStyle $io , string $action , string $key , mixed $value ) :bool
    {
        if ( !is_string( $value ) || !array_key_exists( $value , self::FLAGS ) )
        {
            throw new InvalidArgumentException( sprintf( 'Run "%s <key> true" or "%s <key> false".' , $action , $action ) ) ;
        }

        $io->title( sprintf( 'Media library — the flag %s of the storage "%s"' , $action , $key ) ) ;

        $before = $this->storages->find( $key ) ;
        $flag   = self::FLAGS[ $value ] ;
        $after  = $action === self::ACTION_PROTECT ? $this->storages->protect( $key , $flag ) : $this->storages->system( $key , $flag ) ;

        if ( $after === null )
        {
            $io->error( sprintf( 'No storage has the key "%s".' , $key ) ) ;
            return false ;
        }

        $this->trace( $action , AuditActionType::UPDATE , $key , $before , $after ) ;

        $io->success( sprintf( $flag ? 'The storage "%s" is %s.' : 'The storage "%s" is no longer %s.' , $key , $action === self::ACTION_PROTECT ? 'protected' : 'a system storage' ) ) ;

        return true ;
    }

    /**
     * Imports the storages of a file : what would change, written with `--yes`.
     *
     * @param SymfonyStyle $io
     * @param string $file
     * @param InputInterface $input
     *
     * @return bool
     *
     * @throws DirectoryException When the file cannot be read.
     * @throws FileException When the file cannot be read.
     * @throws JsonException When the file is not JSON.
     * @throws TomlError
     */
    private function import( SymfonyStyle $io , string $file , InputInterface $input ) :bool
    {
        $io->title( 'Media library — import of the storages' ) ;

        $yes       = (bool) $input->getOption( self::OPTION_YES ) ;
        $documents = $this->read( $file ) ;
        $roots     = $this->roots( $input ) ;

        if ( !$yes )
        {
            $io->writeln( '  <comment>DRY-RUN</comment> — nothing is written. Run again with <info>--yes</info> to write.' ) ;
            $io->newLine() ;
        }

        $before = [] ;

        foreach ( $documents as $document )
        {
            $key = is_array( $document ) ? ( $document[ Schema::_KEY ] ?? null ) : null ;

            if ( is_string( $key ) )
            {
                $before[ $key ] = $this->storages->find( $key ) ;
            }
        }

        $changes = $this->storages->import( $documents , $yes , $this->projectPath , $roots ) ;

        foreach ( $changes as $key => $change )
        {
            $io->writeln( sprintf( '  %s · %s' , $key , $change ) ) ;

            if ( $yes && $change !== MediaStorageChange::UNCHANGED )
            {
                $this->trace
                (
                    self::ACTION_IMPORT ,
                    $change === MediaStorageChange::CREATED ? AuditActionType::CREATE : AuditActionType::UPDATE ,
                    $key ,
                    $before[ $key ] ?? null ,
                    $this->storages->find( $key )
                ) ;
            }
        }

        $count = static fn( string $change ) :int => count( array_filter( $changes , static fn( string $value ) :bool => $value === $change ) ) ;

        $io->success
        (
            sprintf
            (
                $yes ? '%d created, %d updated, %d unchanged.' : '%d would be created, %d updated, %d unchanged.' ,
                $count( MediaStorageChange::CREATED ) ,
                $count( MediaStorageChange::UPDATED ) ,
                $count( MediaStorageChange::UNCHANGED )
            )
        ) ;

        return true ;
    }

    /**
     * Makes the storage of the instance when the base does not hold it : its fields, the room of the options — or the
     * room of the instance —, its directories as `create` makes them. When it is there, nothing changes.
     *
     * @throws InvalidArgumentException When the instance has no storage of its own, or a value cannot be read.
     */
    private function initStorage( SymfonyStyle $io , InputInterface $input ) :bool
    {
        $key = $this->defaultStorage[ Schema::_KEY ] ?? null ;

        if ( $this->defaultStorage === null || !is_string( $key ) )
        {
            throw new InvalidArgumentException( 'This instance declares no storage of its own : make one with create.' ) ;
        }

        $io->title( sprintf( 'Media library — the storage "%s" of the instance' , $key ) ) ;

        if ( $this->storages->find( $key ) !== null )
        {
            $io->success( sprintf( 'The storage "%s" is already there : nothing changes.' , $key ) ) ;
            return true ;
        }

        $fields = [ ...array_diff_key( $this->defaultStorage , [ Schema::_KEY => true ] ) , ...$this->room , ...$this->fields( $input ) ] ;

        $this->makeDirectories( $io , $fields ) ;

        $after = $this->storages->create( $key , $fields , self::actor() ) ;

        $this->trace( self::ACTION_INIT , AuditActionType::CREATE , $key , null , $after ) ;

        $io->success( sprintf( 'The storage "%s" is made.' , $key ) ) ;

        return true ;
    }

    /**
     * Shows each storage : its state and its flags, what its records keep, its room, its directories.
     */
    private function list( SymfonyStyle $io ) :bool
    {
        $io->title( 'Media library — the storages' ) ;

        $documents = $this->storages->all() ;

        if ( $documents === [] )
        {
            $io->writeln( '  No storage.' ) ;
            return true ;
        }

        $register    = Storages::fromDocuments( $documents ) ;
        $usage       = $this->storages->usage() ;
        $rows        = [] ;
        $directories = [] ;

        foreach ( $documents as $document )
        {
            $key     = is_string( $document[ Schema::_KEY ] ?? null ) ? $document[ Schema::_KEY ] : '' ;
            $storage = $register->get( $key ) ;
            $free    = $storage instanceof StorageInventory ? $storage->freeBytes()  : null ;
            $total   = $storage instanceof StorageInventory ? $storage->totalBytes() : null ;
            $state   = $register->isUnreadable( $key ) ? 'unreadable' : ( $register->isActive( $key ) ? 'active' : 'archived' ) ;
            $flags   = array_keys( array_filter
            ([
                MediaStorage::SYSTEM    => ( $document[ MediaStorage::SYSTEM    ] ?? false ) === true ,
                MediaStorage::PROTECTED => ( $document[ MediaStorage::PROTECTED ] ?? false ) === true ,
            ])) ;

            $rows[] =
            [
                $key ,
                is_string( $document[ Schema::NAME ] ?? null ) ? $document[ Schema::NAME ] : '' ,
                implode( ', ' , [ $state , ...$flags ] ) ,
                (string) ( $usage[ $key ][ MediaStorages::COUNT ] ?? 0 ) ,
                mediaTrashLabel( $usage[ $key ][ MediaStorages::TRASH ] ?? 0 , $usage[ $key ][ MediaStorages::TRASH_BYTES ] ?? 0 ) ,
                formatFileSize( $usage[ $key ][ MediaStorages::BYTES ] ?? 0 ) ,
                $free === null ? '—' : formatFileSize( $free ) . ( $total === null ? '' : ' / ' . formatFileSize( $total ) ) ,
                self::bytes( $document[ MediaStorage::MIN_FREE_BYTES   ] ?? null ) ,
                self::bytes( $document[ MediaStorage::ALERT_FREE_BYTES ] ?? null ) ,
            ] ;

            $directories[] =
            [
                $key ,
                is_string( $document[ MediaStorage::DRIVER ] ?? null ) ? $document[ MediaStorage::DRIVER ] : '' ,
                is_string( $document[ MediaStorage::ROOT   ] ?? null ) ? $document[ MediaStorage::ROOT   ] : '' ,
                is_string( $document[ MediaStorage::CACHE  ] ?? null ) ? $document[ MediaStorage::CACHE  ] : '—' ,
            ] ;
        }

        $io->table( [ 'Storage' , 'Name' , 'State' , 'Media' , 'Trash' , 'Bytes' , 'Free / Size' , 'Keeps free' , 'Alerts under' ] , $rows ) ;
        $io->table( [ 'Storage' , 'Driver' , 'Root' , 'Copies' ] , $directories ) ;

        foreach ( $register->unreadable() as $key => $reason )
        {
            $io->warning( sprintf( '%s : %s' , $key , $reason ) ) ;
        }

        return true ;
    }

    /**
     * Makes the directories the fields give when they are missing : the mode, then the owner and the group — a
     * warning when they cannot be given, the directory kept.
     *
     * @param array<string, mixed> $fields The fields.
     *
     * @throws DirectoryException When a directory cannot be made.
     */
    private function makeDirectories( SymfonyStyle $io , array $fields ) :void
    {
        foreach ( [ MediaStorage::ROOT , MediaStorage::CACHE ] as $name )
        {
            $path = $fields[ $name ] ?? null ;

            if ( !is_string( $path ) || is_dir( $path ) )
            {
                continue ;
            }

            makeDirectory( $path , $this->mode ) ;

            if ( $this->owner !== null && !@chown( $path , $this->owner ) )
            {
                $io->warning( sprintf( 'The directory %s is made, its owner left : it cannot be given to "%s".' , $path , $this->owner ) ) ;
            }

            if ( $this->group !== null && !@chgrp( $path , $this->group ) )
            {
                $io->warning( sprintf( 'The directory %s is made, its group left : it cannot be given to "%s".' , $path , $this->group ) ) ;
            }

            if ( !@chmod( $path , $this->mode ) )
            {
                $io->warning( sprintf( 'The directory %s is made, its mode left : %o cannot be given.' , $path , $this->mode ) ) ;
            }

            $io->writeln( sprintf( '  The directory %s is made.' , $path ) ) ;
        }
    }

    /**
     * Reads the mode of a directory : octal digits, or a number ; {@see DiskStorage::DEFAULT_DIRECTORY_PERMISSIONS}
     * when none.
     *
     * @throws InvalidArgumentException When the mode cannot be read.
     */
    private static function mode( mixed $value ) :int
    {
        if ( $value === null || $value === '' )
        {
            return DiskStorage::DEFAULT_DIRECTORY_PERMISSIONS ;
        }

        if ( is_int( $value ) && $value >= 0 && $value <= 07777 )
        {
            return $value ;
        }

        if ( is_string( $value ) && preg_match( self::MODE_PATTERN , $value ) === 1 )
        {
            return (int) octdec( $value ) ;
        }

        throw new InvalidArgumentException( sprintf( 'The chmod of the media library is a mode in octal digits (2770), "%s" given.' , is_scalar( $value ) ? (string) $value : '' ) ) ;
    }

    /**
     * Moves the files of the records of a storage to another one. Without `--yes`, tells what would move, whether it
     * fits in the target, and writes nothing. With `--yes`, takes the lock of the moves of the instance, then moves the
     * files one by one ({@see MediaStorageMover::move()}), and leaves one trace in the audit.
     *
     * @throws BindException                If a bind variable is already bound to another value.
     * @throws InvalidArgumentException     When the command moves no file, the target is not given, or a storage or a
     *                                      catalogue cannot be used.
     * @throws MediaStorageRefusedException When the files do not fit in the target.
     * @throws ReflectionException          When the lock cannot be named.
     */
    private function move( SymfonyStyle $io , string $key , InputInterface $input , OutputInterface $output ) :bool
    {
        $mover = $this->mover ?? throw new InvalidArgumentException( 'The command of the storages moves no file : it is not given the move.' ) ;
        $to    = $input->getOption( self::OPTION_TO ) ;

        if ( !is_string( $to ) || $to === '' )
        {
            throw new InvalidArgumentException( 'The move needs the key of the target storage : --to <key>.' ) ;
        }

        $catalogues = array_values( array_filter
        (
            (array) $input->getOption( self::OPTION_CATALOGUE ) ,
            static fn( mixed $value ) :bool => is_string( $value ) && $value !== ''
        )) ;

        $io->title( sprintf( 'Media library — the files of the storage "%s" move to "%s"' , $key , $to ) ) ;

        $plan = $mover->plan( $key , $to , $catalogues ) ;

        $this->report( $io , $plan ) ;

        if ( !$plan->fits() )
        {
            $io->error( sprintf( 'The files do not fit in "%s" : make room, or lower its guard, before the move.' , $to ) ) ;
            return false ;
        }

        if ( !$input->getOption( self::OPTION_YES ) )
        {
            $io->note( 'Nothing is moved : run it again with --yes.' ) ;
            return true ;
        }

        if ( !$this->acquireLock( $input , $output , self::LOCK , env : $this->lockScope ) )
        {
            $io->error( 'Another move of files runs on this instance : run it again once it is done.' ) ;
            return false ;
        }

        try
        {
            $bar  = $io->createProgressBar( $plan->files ) ;
            $done = $mover->move( $key , $to , $catalogues , (bool) $input->getOption( self::OPTION_KEEP ) , static fn() => $bar->advance() ) ;

            $bar->finish() ;
            $io->newLine( 2 ) ;
        }
        finally
        {
            $this->unlock() ;
        }

        $this->trace( self::ACTION_MOVE , AuditActionType::UPDATE , $key , $plan , $done ) ;

        if ( $done->failures !== [] )
        {
            $io->listing( $done->failures ) ;
        }

        $io->writeln( sprintf( '%d files moved, %d records now name "%s", %d files erased from "%s".' , $done->moved , $done->changed , $to , $done->erased , $key ) ) ;

        if ( $done->stopped )
        {
            $io->error( sprintf( 'The move stopped : "%s" has no more room, its guard kept. Make room, then run it again : it goes on where it stopped.' , $to ) ) ;
            return false ;
        }

        $io->note( sprintf( 'The copies of the images are made again in the cache of "%s" when they are asked for ; command:medias:copies --catalogue <key> makes them at once. Those left in the cache of "%s" go at the next prune of the copies.' , $to , $key ) ) ;

        if ( $done->failures !== [] )
        {
            $io->warning( sprintf( '%d files did not move : their records still name "%s".' , count( $done->failures ) , $key ) ) ;
            return false ;
        }

        $io->success( sprintf( 'The files of "%s" moved to "%s".' , $key , $to ) ) ;

        return true ;
    }

    /**
     * Reads the owner and the group of a directory : `user:group`, `user` or `:group`.
     *
     * @return array{0: string|null, 1: string|null}
     *
     * @throws InvalidArgumentException When the value is not a text.
     */
    private static function owner( mixed $value ) :array
    {
        if ( $value === null || $value === '' )
        {
            return [ null , null ] ;
        }

        if ( !is_string( $value ) )
        {
            throw new InvalidArgumentException( 'The chown of the media library is a text : user:group.' ) ;
        }

        $parts = explode( self::OWNER_SEPARATOR , $value , 2 ) ;

        return [ $parts[ 0 ] !== '' ? $parts[ 0 ] : null , ( $parts[ 1 ] ?? '' ) !== '' ? $parts[ 1 ] : null ] ;
    }

    /**
     * Reads the storages of a file : a JSON list, or the `[medias]` section of a TOML file — the seed —, whose room
     * is the room of a storage that gives none.
     *
     * @param string $file
     * @return list<mixed>
     *
     * @throws DirectoryException When the file cannot be read.
     * @throws FileException When the file cannot be read.
     * @throws JsonException When the file is not JSON.
     * @throws TomlError
     */
    private function read( string $file ) :array
    {
        if ( strtolower( pathinfo( $file , PATHINFO_EXTENSION ) ) === self::TOML_EXTENSION )
        {
            $config  = resolveTomlConfig( $file ) ;
            $section = is_array( $config[ MediaConfig::SECTION ] ?? null ) ? $config[ MediaConfig::SECTION ] : $config ;
            $blocks  = $section[ MediaConfig::STORAGES ] ?? null ;

            if ( !is_array( $blocks ) || !array_is_list( $blocks ) )
            {
                throw new InvalidArgumentException( sprintf( 'The file %s holds no [[medias.storages]] blocks.' , $file ) ) ;
            }

            $defaults = array_filter
            ([
                MediaStorage::MIN_FREE_BYTES   => $section[ MediaConfig::MIN_FREE_BYTES   ] ?? null ,
                MediaStorage::ALERT_FREE_BYTES => $section[ MediaConfig::ALERT_FREE_BYTES ] ?? null ,
            ] , static fn( mixed $value ) :bool => $value !== null ) ;

            $documents = [] ;

            foreach ( $blocks as $block )
            {
                if ( !is_array( $block ) )
                {
                    $documents[] = $block ;
                    continue ;
                }

                $block = [ ...$defaults , ...$block ] ;

                if ( array_key_exists( MediaConfig::KEY , $block ) )
                {
                    $block = [ Schema::_KEY => $block[ MediaConfig::KEY ] , ...array_diff_key( $block , [ MediaConfig::KEY => true ] ) ] ;
                }

                $documents[] = $block ;
            }

            return $documents ;
        }

        $documents = json_decode( getFileContent( $file , self::MAX_BYTES ) , true , 512 , JSON_THROW_ON_ERROR ) ;

        if ( !is_array( $documents ) || !array_is_list( $documents ) )
        {
            throw new InvalidArgumentException( sprintf( 'The file %s must hold a list of storages.' , $file ) ) ;
        }

        return $documents ;
    }

    /**
     * Removes the directories of a storage destroyed, but one another storage uses — the same, inside or around it.
     */
    private function removeDirectories( SymfonyStyle $io , object $storage ) :void
    {
        $others = [] ;

        foreach ( $this->storages->all() as $document )
        {
            foreach ( [ MediaStorage::ROOT , MediaStorage::CACHE ] as $name )
            {
                if ( is_string( $document[ $name ] ?? null ) )
                {
                    $others[] = rtrim( $document[ $name ] , DIRECTORY_SEPARATOR ) ;
                }
            }
        }

        foreach ( [ MediaStorage::ROOT , MediaStorage::CACHE ] as $name )
        {
            $path = $storage->{ $name } ?? null ;

            if ( !is_string( $path ) || !is_dir( $path ) )
            {
                continue ;
            }

            $path   = rtrim( $path , DIRECTORY_SEPARATOR ) ;
            $shared = array_filter
            (
                $others ,
                static fn( string $other ) :bool => $other === $path
                    || str_starts_with( $other , $path . DIRECTORY_SEPARATOR )
                    || str_starts_with( $path , $other . DIRECTORY_SEPARATOR )
            ) ;

            if ( $shared !== [] )
            {
                $io->warning( sprintf( 'The directory %s is kept : another storage uses %s.' , $path , implode( ', ' , $shared ) ) ) ;
                continue ;
            }

            try
            {
                deleteDirectory( $path ) ;
                $io->writeln( sprintf( '  The directory %s is removed.' , $path ) ) ;
            }
            catch ( DirectoryException $exception )
            {
                $io->warning( sprintf( 'The directory %s is kept : %s' , $path , $exception->getMessage() ) ) ;
            }
        }
    }

    /**
     * Writes what a move would do : the records and their files, those the target holds already, those shared, those
     * missing, the room of the target, and the catalogues that still send their new files to the source.
     */
    private function report( SymfonyStyle $io , MediaStorageMove $plan ) :void
    {
        $io->writeln( sprintf
        (
            '%d records%s keep their files in "%s" : %d files, %s.' ,
            $plan->records ,
            $plan->catalogues === [] ? '' : ' of ' . implode( ', ' , $plan->catalogues ) ,
            $plan->source ,
            $plan->files ,
            formatFileSize( $plan->bytes )
        )) ;

        if ( $plan->present > 0 )
        {
            $io->writeln( sprintf( '%d files are in "%s" already : they are not copied again.' , $plan->present , $plan->target ) ) ;
        }

        if ( $plan->shared > 0 )
        {
            $io->writeln( sprintf( '%d files are held by records that do not move too : copied, they stay in "%s".' , $plan->shared , $plan->source ) ) ;
        }

        $io->writeln( sprintf
        (
            '"%s" has %s left, keeps %s free : %s to copy%s.' ,
            $plan->target ,
            self::bytes( $plan->free ) ,
            self::bytes( $plan->minFree ) ,
            formatFileSize( $plan->needed ) ,
            $plan->fits() ? ', it fits' : ', it does not fit'
        )) ;

        if ( $plan->missing !== [] )
        {
            $io->warning( sprintf( '%d files are missing from "%s" : their records do not move.' , count( $plan->missing ) , $plan->source ) ) ;
            $io->listing( $plan->missing ) ;
        }

        foreach ( $plan->senders as $catalogue )
        {
            $io->warning( sprintf( '%1$s sends its new files to "%2$s" : change it first (command:medias:catalogues change %1$s --storage %3$s), or they will keep landing there.' , $catalogue , $plan->source , $plan->target ) ) ;
        }
    }

    /**
     * Returns the argument an action needs.
     *
     * @throws InvalidArgumentException When it is missing.
     */
    private static function required( ?string $value , string $name = 'key' ) :string
    {
        return $value ?? throw new InvalidArgumentException( sprintf( 'The action needs its %s.' , $name ) ) ;
    }

    /**
     * Reads a room of the instance, in bytes ; null when not given.
     *
     * @throws InvalidArgumentException When the room is not a number of bytes.
     */
    private static function room( string $name , mixed $value ) :?int
    {
        if ( $value === null || $value === '' )
        {
            return null ;
        }

        if ( is_int( $value ) && $value >= 0 )
        {
            return $value ;
        }

        if ( is_string( $value ) && ctype_digit( $value ) )
        {
            return (int) $value ;
        }

        throw new InvalidArgumentException( sprintf( 'The %s of the media library is a number of bytes, "%s" given.' , $name , is_scalar( $value ) ? (string) $value : '' ) ) ;
    }

    /**
     * Reads the roots `--root <key>=<dir>` of the import.
     *
     * @return array<string, string>
     *
     * @throws InvalidArgumentException When a root does not name its storage.
     */
    private function roots( InputInterface $input ) :array
    {
        $roots  = [] ;
        $values = $input->getOption( self::OPTION_ROOT ) ;

        foreach ( is_array( $values ) ? $values : [] as $value )
        {
            $parts = is_string( $value ) ? explode( self::ROOT_SEPARATOR , $value , 2 ) : [] ;

            if ( count( $parts ) !== 2 || $parts[ 0 ] === '' || $parts[ 1 ] === '' )
            {
                throw new InvalidArgumentException( sprintf( 'With import, --root names its storage : --root <key>=<dir>, "%s" given.' , is_string( $value ) ? $value : '' ) ) ;
            }

            $roots[ $parts[ 0 ] ] = $parts[ 1 ] ;
        }

        return $roots ;
    }

    /**
     * Archives or restores a storage.
     *
     * @throws MediaStorageRefusedException When the storage cannot be archived.
     */
    private function state( SymfonyStyle $io , string $action , string $key ) :bool
    {
        $io->title( sprintf( 'Media library — the storage "%s" is %s' , $key , $action === self::ACTION_ARCHIVE ? 'archived' : 'restored' ) ) ;

        $before = $this->storages->find( $key ) ;
        $after  = $action === self::ACTION_ARCHIVE ? $this->storages->archive( $key ) : $this->storages->restore( $key ) ;

        if ( $after === null )
        {
            $io->error( sprintf( 'No storage has the key "%s".' , $key ) ) ;
            return false ;
        }

        $this->trace( $action , AuditActionType::UPDATE , $key , $before , $after ) ;

        $io->success( sprintf( $action === self::ACTION_ARCHIVE ? 'The storage "%s" is archived : its files are still read, no catalogue may name it.' : 'The storage "%s" is open again.' , $key ) ) ;

        return true ;
    }

    /**
     * Writes the trace of a change in the audit. Never throws : the change is done.
     */
    private function trace( string $action , string $type , string $key , ?object $before , ?object $after ) :void
    {
        if ( $this->auditLogsModel === null )
        {
            return ;
        }

        try
        {
            $this->auditLogsModel->insert
            ([
                Arango::DOC =>
                [
                    Schema::ADDITIONAL_TYPE => $type ,
                    self::AUDIT_EVENT       => self::EVENT_PREFIX . $action ,
                    self::AUDIT_ACTOR       => [ Schema::NAME => self::actor() ] ,
                    Oihana::METHOD          => self::AUDIT_METHOD ,
                    Oihana::PATH            => trim( $this->getName() . ' ' . $action ) ,
                    Oihana::RESOURCE        => AuditResource::MEDIAS ,
                    Oihana::RESOURCE_ID     => $key ,
                    Schema::OBJECT          => $before ,
                    Schema::RESULT          => $after ,
                ] ,
            ]) ;
        }
        catch ( Throwable )
        {
            // The trace failed : the change is done all the same.
        }
    }
}
