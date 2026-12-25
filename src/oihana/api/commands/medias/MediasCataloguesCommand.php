<?php

namespace oihana\api\commands\medias ;

use InvalidArgumentException ;
use JsonException ;
use Throwable ;

use Devium\Toml\TomlError ;

use DI\Container ;
use DI\DependencyException ;
use DI\NotFoundException ;

use oihana\api\enums\AuditResource ;
use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\embeds\MediaEmbeds ;
use oihana\api\medias\embeds\MediaEmbedService ;
use oihana\api\medias\enums\MediaCatalogueChange ;
use oihana\api\medias\enums\MediaConfig ;
use oihana\api\medias\enums\MediaCopies ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaRejection ;
use oihana\api\medias\exceptions\MediaCatalogueRefusedException ;
use oihana\api\medias\MediaCatalogueDestroyer ;
use oihana\api\medias\MediaCatalogueProperties ;
use oihana\api\medias\MediaCatalogueRights ;
use oihana\api\medias\MediaCatalogues ;
use oihana\api\medias\MediaMover ;
use oihana\api\medias\MediaTypes ;
use oihana\exceptions\BindException ;
use oihana\api\medias\exceptions\MediaRejectedException ;
use oihana\arango\auth\traits\models\AuditLogsModelTrait ;
use oihana\arango\enums\Arango ;
use oihana\commands\enums\ExitCode ;
use oihana\commands\Kernel ;
use oihana\files\exceptions\DirectoryException ;
use oihana\files\exceptions\FileException ;
use oihana\files\exceptions\StorageException ;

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
use xyz\oihana\schema\medias\MediaCatalogue ;

use function oihana\api\medias\helpers\mediaTrashLabel ;
use function oihana\core\container\resolveDependency ;
use function oihana\core\env\processUserName ;
use function oihana\files\formatFileSize ;
use function oihana\files\getFileContent ;
use function oihana\files\toml\resolveTomlConfig ;
use function oihana\files\writeFileAtomic ;

/**
 * The catalogues of the media library, managed from the server ({@see MediaCatalogues}) : make a catalogue with its
 * rights, change any of its fields, set its flags, archive it, carry the catalogues from one instance to another.
 *
 * - `init` makes the catalogues of the instance — {@see self::DEFAULT_CATALOGUES} — the base does not hold yet, with
 *   their flags, then gives them their rights ; a catalogue already there is never touched ;
 * - `list` shows each catalogue : its state and its flags, its storage, what its records hold, its room, its types ;
 * - `create <key> --types <type>… --max-bytes <bytes> [--storage <key>] [--max-pixels …] [--public true] [--policy <key>…] …`
 *   makes the catalogue, then its capabilities ({@see MediaCatalogueRights}), given to the superadmin and to the
 *   policies named ;
 * - `change <key> [--name …] [--types …] [--storage …] … [--narrow-properties]` changes any field but its key and its
 *   flags — an empty value empties a field that may be. A change of the rules that a property of media naming the
 *   catalogue would no longer hold is refused ; `--narrow-properties` narrows those properties instead
 *   ({@see MediaCatalogueProperties}), each one told and traced. `--public true` gives the capability that publishes,
 *   `--public false` takes it away ({@see MediaCatalogueRights::withdraw()}) ; `--auto-publish true` publishes each file as
 *   soon as it enters a public catalogue ;
 * - `grant <key> [--policy <key>…]` writes the capabilities of a catalogue again — those missing —, and gives them to
 *   the superadmin and to the policies named ;
 * - `protect <key> <true|false>` and `system <key> <true|false>` set its flags ;
 * - `archive <key>` and `restore <key>` close it to new media, and open it again — a system catalogue is never
 *   archived ;
 * - `trash <key> [--yes]` tells how many media of the catalogue would go to the trash ; `--yes` sends them, then
 *   archives the catalogue ;
 * - `destroy <key> [--now [--backup <file>]] [--yes]` tells what would go ; `--yes` destroys a catalogue that holds no
 *   media, the trash included — its folders and its four capabilities with it. `--now` writes the catalogue and all
 *   its media in a JSON file first — `--backup`, or a dated file in the directory of the backups —, then purges every
 *   media, then destroys it. Neither on a system or a protected catalogue, nor while a property of media names it ;
 * - `move <from> --to <key> [--types <type>…] [--folder <key>] [--yes]` tells how many media of a catalogue would move to
 *   another one, and which would be refused and why ({@see MediaMover}) ; `--yes` moves them, one by one — a media
 *   refused stays where it is ;
 * - `export [file]` writes every catalogue in a JSON file — or prints it — ;
 * - `import <file> [--yes]` tells what each catalogue of a JSON file — or of the `[medias]` section of a TOML file,
 *   the seed — would become ; `--yes` writes them, and takes the capability that publishes away from each catalogue
 *   updated that is not public ;
 * - `types` shows the types of file the media library knows ({@see MediaTypes}) : the family of each, its extensions,
 *   whether it is an image made of pixels, whether the ImageMagick of the server reads it, whether the instance keeps
 *   it ; then the wildcards, the sites whose media enter without their file ({@see MediaEmbeds}), and what the
 *   configuration could not give.
 *
 * A catalogue names only the types the instance keeps, or the wildcards `image/*`, `audio/*`, `video/*` : `create`,
 * `change` and `import` refuse any other. The sites (`--embeds`) follow the same rule : only those the instance keeps, none
 * by default.
 *
 * A label (`--alternate-name`, `--description`) is a text, or a text by language, the option given once a language :
 * `--alternate-name fr=Affiches --alternate-name en=Posters`. A size is `<name>:<width>[x<height>][:<fit>]`, a rule of
 * the data of a photo `<data>=<rule>`, what is made on the spot `<type>[:<seconds>]` (`--capture voice:300`,
 * `--capture photo`), a list (`--types`, `--formats`, `--embeds`) the option given again or its values separated by commas. A color
 * (`--color`) is `#RRGGBB` ; empty, it is erased.
 *
 * `trash` and `destroy` ask for the key of the catalogue again, in a terminal.
 *
 * Every action that writes leaves its trace in the audit : who ran it on the server, what, the catalogue before and
 * after.
 *
 * ```shell
 * bin/console.php command:medias:catalogues init
 * bin/console.php command:medias:catalogues list
 * bin/console.php command:medias:catalogues create posters --types image/* --max-bytes 20971520 --max-pixels 50000000 --alternate-name fr=Affiches --alternate-name en=Posters --policy library_readers
 * bin/console.php command:medias:catalogues change posters --size thumb:160x160:cover --size medium:640
 * bin/console.php command:medias:catalogues change posters --embeds youtube,vimeo
 * bin/console.php command:medias:catalogues change posters --public true --auto-publish true
 * bin/console.php command:medias:catalogues import seed.toml --yes
 * bin/console.php command:medias:catalogues move drafts --to posters --types image/* --yes
 * bin/console.php command:medias:catalogues destroy drafts --now --yes
 * bin/console.php command:medias:catalogues types
 * ```
 *
 * @package oihana\api\commands\medias
 * @author  Marc Alcaraz
 */
class MediasCataloguesCommand extends Kernel
{
    /**
     * Creates the command.
     *
     * @param string|null         $name      The name of the command.
     * @param Container           $container The DI container.
     * @param array<string,mixed> $init      The options of a command, {@see self::CATALOGUES}, {@see self::RIGHTS},
     *                                       {@see self::DESTROYER} and {@see self::BACKUPS} to empty and destroy a
     *                                       catalogue, {@see self::DEFAULT_CATALOGUES} for `init`, {@see self::MOVER}
     *                                       for `move`, {@see self::EMBEDS} and {@see self::TYPES} for `types`, and the
     *                                       model of the audit.
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws InvalidArgumentException When the catalogues, or their rights, are missing.
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     */
    public function __construct( ?string $name , Container $container , array $init = [] )
    {
        parent::__construct( $name , $container , $init ) ;

        $catalogues = resolveDependency( $init[ self::CATALOGUES ] ?? null , $container ) ;

        if ( !$catalogues instanceof MediaCatalogues )
        {
            throw new InvalidArgumentException( 'The command of the catalogues needs the catalogues, as an instance or a service of the container.' ) ;
        }

        $rights = resolveDependency( $init[ self::RIGHTS ] ?? null , $container ) ;

        if ( !$rights instanceof MediaCatalogueRights )
        {
            throw new InvalidArgumentException( 'The command of the catalogues needs the rights of a catalogue, as an instance or a service of the container.' ) ;
        }

        $backups   = $init[ self::BACKUPS ] ?? null ;
        $destroyer = resolveDependency( $init[ self::DESTROYER ] ?? null , $container ) ;
        $embeds    = resolveDependency( $init[ self::EMBEDS    ] ?? null , $container ) ;
        $mover     = resolveDependency( $init[ self::MOVER     ] ?? null , $container ) ;
        $types     = resolveDependency( $init[ self::TYPES     ] ?? null , $container ) ;

        $this->backups           = is_string( $backups ) && $backups !== '' ? $backups : null ;
        $this->catalogues        = $catalogues ;
        $this->defaultCatalogues = self::defaultCatalogues( $init[ self::DEFAULT_CATALOGUES ] ?? null ) ;
        $this->destroyer         = $destroyer instanceof MediaCatalogueDestroyer ? $destroyer : null ;
        $this->embeds            = $embeds    instanceof MediaEmbeds             ? $embeds    : new MediaEmbeds() ;
        $this->mover             = $mover     instanceof MediaMover              ? $mover     : null ;
        $this->rights            = $rights ;
        $this->types             = $types instanceof MediaTypes ? $types : new MediaTypes() ;

        $this->initializeAuditLogsModel( $init , $container ) ;
    }

    use AuditLogsModelTrait ;

    /**
     * The action that closes a catalogue to new media.
     */
    public const string ACTION_ARCHIVE = 'archive' ;

    /**
     * The action that changes a catalogue.
     */
    public const string ACTION_CHANGE = 'change' ;

    /**
     * The action that makes a catalogue, and its rights.
     */
    public const string ACTION_CREATE = 'create' ;

    /**
     * The action that destroys a catalogue.
     */
    public const string ACTION_DESTROY = 'destroy' ;

    /**
     * The action that writes every catalogue in a file.
     */
    public const string ACTION_EXPORT = 'export' ;

    /**
     * The action that writes the rights of a catalogue again.
     */
    public const string ACTION_GRANT = 'grant' ;

    /**
     * The action that writes the catalogues of a file.
     */
    public const string ACTION_IMPORT = 'import' ;

    /**
     * The action that makes the catalogues of the instance the base does not hold yet.
     */
    public const string ACTION_INIT = 'init' ;

    /**
     * The action that shows the catalogues.
     */
    public const string ACTION_LIST = 'list' ;

    /**
     * The action that moves the media of a catalogue to another one.
     */
    public const string ACTION_MOVE = 'move' ;

    /**
     * The action that sets the flag `protected`.
     */
    public const string ACTION_PROTECT = 'protect' ;

    /**
     * The action that opens an archived catalogue again.
     */
    public const string ACTION_RESTORE = 'restore' ;

    /**
     * The action that sets the flag `system`.
     */
    public const string ACTION_SYSTEM = 'system' ;

    /**
     * The action that sends every media of a catalogue to the trash, then archives it.
     */
    public const string ACTION_TRASH = 'trash' ;

    /**
     * The action that shows the types of file the media library knows.
     */
    public const string ACTION_TYPES = 'types' ;

    /**
     * The argument of the action.
     */
    public const string ARGUMENT_ACTION = 'action' ;

    /**
     * The argument of the key of the catalogue — the file of export and import.
     */
    public const string ARGUMENT_KEY = 'key' ;

    /**
     * The argument of the value of a flag.
     */
    public const string ARGUMENT_VALUE = 'value' ;

    /**
     * The option of the directory of the backups : where `destroy --now` writes its export without `--backup`.
     */
    public const string BACKUPS = 'backups' ;

    /**
     * The option of the catalogues : a {@see MediaCatalogues} instance, or its service in the container.
     */
    public const string CATALOGUES = 'catalogues' ;

    /**
     * The option of the catalogues of the instance, made by `init` : a list of catalogues as an import reads them —
     * each with its key (`_key`), its fields, its flags.
     */
    public const string DEFAULT_CATALOGUES = 'defaultCatalogues' ;

    /**
     * The option of the way a catalogue goes : a {@see MediaCatalogueDestroyer} instance, or its service in the
     * container. Without it, `trash` and `destroy` are refused.
     */
    public const string DESTROYER = 'destroyer' ;

    /**
     * The option of the sites of the instance, for `types` : a {@see MediaEmbeds} instance, or its service in the
     * container ; every site the media library reads when absent.
     */
    public const string EMBEDS = 'embeds' ;

    /**
     * The options of the JSON of the export : indented, slashes and accents as they are, an error thrown.
     */
    public const int JSON = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ;

    /**
     * The option of the move of a media to another catalogue, for `move` : a {@see MediaMover} instance, or its service
     * in the container.
     */
    public const string MOVER = 'mover' ;

    /**
     * The largest file an import reads, in bytes.
     */
    public const int MAX_BYTES = 1048576 ;

    /**
     * The state {@see list()} gives a catalogue that takes images without the sizes of their copies, nor saying it
     * makes none ({@see Catalogue::lacksSizes()}).
     */
    public const string NO_COPIES = 'no copies' ;

    /**
     * The option : its label.
     */
    public const string OPTION_ALTERNATE_NAME = 'alternate-name' ;

    /**
     * The option of the publication of a file as soon as it enters : `true` or `false`.
     */
    public const string OPTION_AUTO_PUBLISH = 'auto-publish' ;

    /**
     * The option : the file `destroy --now` writes its export in.
     */
    public const string OPTION_BACKUP = 'backup' ;

    /**
     * The option : what an application offers to make on the spot in it.
     */
    public const string OPTION_CAPTURE = 'capture' ;

    /**
     * The option : its color, `#RRGGBB`.
     */
    public const string OPTION_COLOR = 'color' ;

    /**
     * The option : when its copies are made.
     */
    public const string OPTION_COPIES = 'copies' ;

    /**
     * The option : its description.
     */
    public const string OPTION_DESCRIPTION = 'description' ;

    /**
     * The option : what it does with a file it holds already.
     */
    public const string OPTION_DUPLICATES = 'duplicates' ;

    /**
     * The option : the sites whose media it takes without their file.
     */
    public const string OPTION_EMBEDS = 'embeds' ;

    /**
     * The option of `move` : the key of the folder of the target the media go in ; its root by default.
     */
    public const string OPTION_FOLDER = 'folder' ;

    /**
     * The option : the formats of its copies.
     */
    public const string OPTION_FORMATS = 'formats' ;

    /**
     * The option : the largest file it takes.
     */
    public const string OPTION_MAX_BYTES = 'max-bytes' ;

    /**
     * The option : the largest image it takes.
     */
    public const string OPTION_MAX_PIXELS = 'max-pixels' ;

    /**
     * The option : the room all its files may take.
     */
    public const string OPTION_MAX_TOTAL_BYTES = 'max-total-bytes' ;

    /**
     * The option : its name.
     */
    public const string OPTION_NAME = 'name' ;

    /**
     * The option : narrow the properties of media a change of the rules would break, rather than refuse it.
     */
    public const string OPTION_NARROW_PROPERTIES = 'narrow-properties' ;

    /**
     * The option : destroy a catalogue that still holds media, once they are exported and purged.
     */
    public const string OPTION_NOW = 'now' ;

    /**
     * The option : its rank among the catalogues.
     */
    public const string OPTION_ORDER = 'order' ;

    /**
     * The option : what it keeps of a data of a photo.
     */
    public const string OPTION_PHOTO_DATA = 'photo-data' ;

    /**
     * The option : a policy that receives its capabilities too.
     */
    public const string OPTION_POLICY = 'policy' ;

    /**
     * The option : whether its media may be read without a token.
     */
    public const string OPTION_PUBLIC = 'public' ;

    /**
     * The option : the quality of its copies.
     */
    public const string OPTION_QUALITY = 'quality' ;

    /**
     * The option : a size of its copies.
     */
    public const string OPTION_SIZE = 'size' ;

    /**
     * The option : the key of its storage.
     */
    public const string OPTION_STORAGE = 'storage' ;

    /**
     * The option of `move` : the key of the target catalogue.
     */
    public const string OPTION_TO = 'to' ;

    /**
     * The option : how many days a media stays in its trash.
     */
    public const string OPTION_TRASH_DAYS = 'trash-days' ;

    /**
     * The option : the types of file it takes.
     */
    public const string OPTION_TYPES = 'types' ;

    /**
     * The option : write the catalogues of an import ; send the media to the trash ; destroy a catalogue.
     */
    public const string OPTION_YES = 'yes' ;

    /**
     * The option of the rights of a catalogue : a {@see MediaCatalogueRights} instance, or its service in the container.
     */
    public const string RIGHTS = 'rights' ;

    /**
     * The option of the types of file of the instance, for `types` : a {@see MediaTypes} instance, or its service in
     * the container ; every type the media library knows when absent.
     */
    public const string TYPES = 'types' ;

    /**
     * The actor of a trace : who ran the command.
     */
    private const string AUDIT_ACTOR = 'actor' ;

    /**
     * The event of a trace.
     */
    private const string AUDIT_EVENT = 'event' ;

    /**
     * The method of a trace : the console.
     */
    private const string AUDIT_METHOD = 'CLI' ;

    /**
     * The permissions a grant writes, in its trace.
     */
    private const string AUDIT_PERMISSIONS = 'permissions' ;

    /**
     * The format of the date in the name of an export.
     */
    private const string BACKUP_DATE = 'Ymd-His' ;

    /**
     * The name of the export of a catalogue destroyed : its key, the date.
     */
    private const string BACKUP_FILE = 'medias-catalogue-%s-%s.json' ;

    /**
     * What is made on the spot : `<type>[:<seconds>]`.
     */
    private const string CAPTURE_PATTERN = '/^([^:]+)(?::(\d+))?$/' ;

    /**
     * What separates the values of a list given in one option.
     */
    private const string COMMA = ',' ;

    /**
     * The event of a property of media narrowed by a change of a catalogue.
     */
    private const string EVENT_NARROW = 'properties.narrow' ;

    /**
     * What a trace of the catalogues starts with.
     */
    private const string EVENT_PREFIX = 'medias.catalogues.' ;

    /**
     * The event of the capability that publishes, given to a catalogue made public.
     */
    private const string EVENT_PUBLISH = 'rights.publish' ;

    /**
     * The event of the capabilities a catalogue no longer receives, taken away.
     */
    private const string EVENT_WITHDRAW = 'rights.withdraw' ;

    /**
     * The values of a flag, and of `--public`.
     */
    private const array FLAGS = [ 'true' => true , 'false' => false ] ;

    /**
     * The fields of a label, a text or a text by language, by option.
     */
    private const array LABELS =
    [
        self::OPTION_ALTERNATE_NAME => Schema::ALTERNATE_NAME ,
        self::OPTION_DESCRIPTION    => Schema::DESCRIPTION    ,
    ] ;

    /**
     * What separates a language and its text, a data and its rule.
     */
    private const string LANGUAGE_SEPARATOR = '=' ;

    /**
     * The fields of a rule that is true or false, by option.
     */
    private const array BOOLEANS =
    [
        self::OPTION_AUTO_PUBLISH => MediaCatalogue::AUTO_PUBLISH ,
        self::OPTION_PUBLIC       => MediaCatalogue::PUBLIC       ,
    ] ;

    /**
     * The fields of a list, by option.
     */
    private const array LISTS =
    [
        self::OPTION_EMBEDS  => MediaCatalogue::EMBEDS     ,
        self::OPTION_FORMATS => MediaCatalogue::FORMATS    ,
        self::OPTION_TYPES   => MediaCatalogue::MIME_TYPES ,
    ] ;

    /**
     * The fields of a number, by option.
     */
    private const array NUMBERS =
    [
        self::OPTION_MAX_BYTES       => MediaCatalogue::MAX_BYTES       ,
        self::OPTION_MAX_PIXELS      => MediaCatalogue::MAX_PIXELS      ,
        self::OPTION_MAX_TOTAL_BYTES => MediaCatalogue::MAX_TOTAL_BYTES ,
        self::OPTION_ORDER           => MediaCatalogue::ORDER           ,
        self::OPTION_QUALITY         => MediaCatalogue::QUALITY         ,
        self::OPTION_TRASH_DAYS      => MediaCatalogue::TRASH_DAYS      ,
    ] ;

    /**
     * A size : `<name>:<width>[x<height>][:<fit>]`.
     */
    private const string SIZE_PATTERN = '/^([^:]+):(\d+)(?:x(\d+))?(?::([a-z-]+))?$/' ;

    /**
     * The fields of a text, by option.
     */
    private const array TEXTS =
    [
        self::OPTION_COLOR      => MediaCatalogue::COLOR      ,
        self::OPTION_COPIES     => MediaCatalogue::COPIES     ,
        self::OPTION_DUPLICATES => MediaCatalogue::DUPLICATES ,
        self::OPTION_NAME       => Schema::NAME               ,
        self::OPTION_STORAGE    => MediaCatalogue::STORAGE    ,
    ] ;

    /**
     * The extension of a TOML file : the seed of the catalogues.
     */
    private const string TOML_EXTENSION = 'toml' ;

    /**
     * The directory of the backups, where `destroy --now` writes its export ; null when none is given.
     */
    protected ?string $backups = null ;

    /**
     * The catalogues.
     */
    protected MediaCatalogues $catalogues ;

    /**
     * The catalogues of the instance, made by `init` ; empty when it declares none.
     *
     * @var list<array<string, mixed>>
     */
    protected array $defaultCatalogues = [] ;

    /**
     * The way a catalogue goes ; null when the command neither empties nor destroys one.
     */
    protected ?MediaCatalogueDestroyer $destroyer = null ;

    /**
     * The sites of the instance.
     */
    protected MediaEmbeds $embeds ;

    /**
     * The move of a media to another catalogue ; null when the command moves none.
     */
    protected ?MediaMover $mover = null ;

    /**
     * The rights of a catalogue.
     */
    protected MediaCatalogueRights $rights ;

    /**
     * The types of file of the instance.
     */
    protected MediaTypes $types ;

    /**
     * Declares the arguments and the options.
     *
     * @return void
     */
    protected function configure() :void
    {
        $actions = implode( ', ' ,
        [
            self::ACTION_INIT , self::ACTION_LIST , self::ACTION_CREATE , self::ACTION_CHANGE , self::ACTION_GRANT , self::ACTION_PROTECT ,
            self::ACTION_SYSTEM , self::ACTION_ARCHIVE , self::ACTION_RESTORE , self::ACTION_TRASH , self::ACTION_DESTROY ,
            self::ACTION_MOVE , self::ACTION_EXPORT , self::ACTION_IMPORT , self::ACTION_TYPES ,
        ]) ;

        $many = InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY ;

        $this->addArgument( self::ARGUMENT_ACTION , InputArgument::REQUIRED , sprintf( 'The action : %s.' , $actions ) ) ;
        $this->addArgument( self::ARGUMENT_KEY    , InputArgument::OPTIONAL , 'The key of the catalogue ; the file of export and import.' ) ;
        $this->addArgument( self::ARGUMENT_VALUE  , InputArgument::OPTIONAL , 'true or false, for protect and system.' ) ;

        $this->addOption( self::OPTION_NAME            , null , InputOption::VALUE_REQUIRED , 'Its name, the handle : its key by default.' ) ;
        $this->addOption( self::OPTION_ALTERNATE_NAME  , null , $many                       , 'Its label : a text, or <language>=<text> once a language ; empty for none.' ) ;
        $this->addOption( self::OPTION_DESCRIPTION     , null , $many                       , 'Its description : a text, or <language>=<text> once a language ; empty for none.' ) ;
        $this->addOption( self::OPTION_ORDER           , null , InputOption::VALUE_REQUIRED , 'Its rank among the catalogues ; empty for none.' ) ;
        $this->addOption( self::OPTION_COLOR           , null , InputOption::VALUE_REQUIRED , 'Its color, #RRGGBB ; empty for none.' ) ;
        $this->addOption( self::OPTION_STORAGE         , null , InputOption::VALUE_REQUIRED , 'The key of its storage ; empty for the only one.' ) ;
        $this->addOption( self::OPTION_TYPES           , null , $many                       , 'The types of file it takes : image/*, application/pdf… ; with move, the types of the media moved, all by default.' ) ;
        $this->addOption( self::OPTION_MAX_BYTES       , null , InputOption::VALUE_REQUIRED , 'The largest file it takes, in bytes.' ) ;
        $this->addOption( self::OPTION_MAX_PIXELS      , null , InputOption::VALUE_REQUIRED , 'The largest image it takes, in pixels ; required when it takes images.' ) ;
        $this->addOption( self::OPTION_MAX_TOTAL_BYTES , null , InputOption::VALUE_REQUIRED , 'The room all its files may take, in bytes ; empty for no limit.' ) ;
        $this->addOption( self::OPTION_DUPLICATES      , null , InputOption::VALUE_REQUIRED , 'What it does with a file it holds already : allow, refuse, reuse.' ) ;
        $this->addOption( self::OPTION_AUTO_PUBLISH    , null , InputOption::VALUE_REQUIRED , 'true when a file is published as soon as it enters ; only in a public catalogue.' ) ;
        $this->addOption( self::OPTION_PUBLIC          , null , InputOption::VALUE_REQUIRED , 'true when its media may be read without a token, once published.' ) ;
        $this->addOption( self::OPTION_TRASH_DAYS      , null , InputOption::VALUE_REQUIRED , 'How many days a media stays in its trash.' ) ;
        $this->addOption( self::OPTION_SIZE            , null , $many                       , 'A size of its copies : <name>:<width>[x<height>][:<fit>] ; empty for none.' ) ;
        $this->addOption( self::OPTION_COPIES          , null , InputOption::VALUE_REQUIRED , 'When its copies are made : demand, upload, none.' ) ;
        $this->addOption( self::OPTION_FORMATS         , null , $many                       , 'The formats of its copies, in the order it prefers them.' ) ;
        $this->addOption( self::OPTION_QUALITY         , null , InputOption::VALUE_REQUIRED , 'The quality of its copies, from 1 to 100.' ) ;
        $this->addOption( self::OPTION_PHOTO_DATA      , null , $many                       , 'What it keeps of a data of a photo : <data>=<rule>.' ) ;
        $this->addOption( self::OPTION_CAPTURE         , null , $many                       , 'What an application offers to make on the spot : <type>[:<seconds>], voice, video or photo ; empty for none.' ) ;
        $this->addOption( self::OPTION_EMBEDS          , null , $many                       , 'The sites whose media it takes without their file : youtube, vimeo… ; empty for none.' ) ;
        $this->addOption( self::OPTION_POLICY          , null , $many                       , 'With create and grant, a policy that receives its capabilities too.' ) ;
        $this->addOption( self::OPTION_NARROW_PROPERTIES , null , InputOption::VALUE_NONE   , 'With change, narrow the properties of media the change would break, rather than refuse it.' ) ;
        $this->addOption( self::OPTION_NOW             , null , InputOption::VALUE_NONE     , 'With destroy, export then purge the media of the catalogue first.' ) ;
        $this->addOption( self::OPTION_BACKUP          , null , InputOption::VALUE_REQUIRED , 'With destroy --now, the file of the export ; a dated file in the directory of the backups by default.' ) ;
        $this->addOption( self::OPTION_TO              , null , InputOption::VALUE_REQUIRED , 'With move, the key of the target catalogue.' ) ;
        $this->addOption( self::OPTION_FOLDER          , null , InputOption::VALUE_REQUIRED , 'With move, the key of the folder of the target the media go in ; its root by default.' ) ;
        $this->addOption( self::OPTION_YES             , 'y'  , InputOption::VALUE_NONE     , 'With import, write the catalogues ; with trash, destroy and move, do it.' ) ;
    }

    /**
     * Runs an action.
     *
     * @param InputInterface  $input  The input.
     * @param OutputInterface $output The output.
     *
     * @return int {@see ExitCode::SUCCESS}, or {@see ExitCode::FAILURE} when the action is unknown or refused, a value
     *             cannot be read, or a file cannot be read or written.
     *
     * @throws JsonException When the catalogues cannot be printed.
     */
    protected function execute( InputInterface $input , OutputInterface $output ) :int
    {
        $action = $input->getArgument( self::ARGUMENT_ACTION ) ;
        $key    = $input->getArgument( self::ARGUMENT_KEY ) ;
        $key    = is_string( $key ) && $key !== '' ? $key : null ;

        if ( $action === self::ACTION_EXPORT && $key === null )
        {
            $output->write( json_encode( $this->catalogues->all() , self::JSON ) . PHP_EOL ) ;
            return ExitCode::SUCCESS ;
        }

        [ $io , $timestamp ] = $this->startCommand( $input , $output ) ;

        try
        {
            $done = match ( $action )
            {
                self::ACTION_INIT    => $this->initCatalogues( $io , $input ) ,
                self::ACTION_LIST    => $this->list( $io ) ,
                self::ACTION_EXPORT  => $this->export( $io , (string) $key ) ,
                self::ACTION_IMPORT  => $this->import( $io , self::required( $key , 'file' ) , $input ) ,
                self::ACTION_CREATE  => $this->create( $io , self::required( $key ) , $input ) ,
                self::ACTION_CHANGE  => $this->change( $io , self::required( $key ) , $input ) ,
                self::ACTION_GRANT   => $this->grant( $io , self::required( $key ) , $input ) ,
                self::ACTION_PROTECT ,
                self::ACTION_SYSTEM  => $this->flag( $io , $action , self::required( $key ) , $input->getArgument( self::ARGUMENT_VALUE ) ) ,
                self::ACTION_ARCHIVE ,
                self::ACTION_RESTORE => $this->state( $io , $action , self::required( $key ) ) ,
                self::ACTION_TRASH   => $this->trash( $io , self::required( $key ) , $input ) ,
                self::ACTION_DESTROY => $this->destroy( $io , self::required( $key ) , $input ) ,
                self::ACTION_MOVE    => $this->move( $io , self::required( $key ) , $input ) ,
                self::ACTION_TYPES   => $this->listTypes( $io ) ,
                default              => throw new InvalidArgumentException( sprintf( 'The action "%s" is unknown : run init, list, create, change, grant, protect, system, archive, restore, trash, destroy, move, export, import or types.' , is_string( $action ) ? $action : '' ) ) ,
            } ;

            return $this->endCommand( $input , $output , $done ? ExitCode::SUCCESS : ExitCode::FAILURE , $timestamp ) ;
        }
        catch ( DirectoryException | FileException | InvalidArgumentException | JsonException | MediaCatalogueRefusedException | StorageException | TomlError $exception )
        {
            $io->error( $exception->getMessage() ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }
    }

    /**
     * Returns the file the export of `destroy --now` is written in : `--backup`, or a dated file in the directory of
     * the backups.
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
            throw new InvalidArgumentException( sprintf( 'destroy --now writes the catalogue and its media first : give the file with --%s.' , self::OPTION_BACKUP ) ) ;
        }

        return rtrim( $this->backups , DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR . sprintf( self::BACKUP_FILE , $key , date( self::BACKUP_DATE ) ) ;
    }

    /**
     * Reads what is made on the spot : `<type>[:<seconds>]` ; an empty value for none.
     *
     * @param list<string> $values The values of the option.
     *
     * @return list<array<string, int|string>>
     *
     * @throws InvalidArgumentException When a value cannot be read.
     */
    private static function captures( array $values ) :array
    {
        if ( $values === [ '' ] )
        {
            return [] ;
        }

        $captures = [] ;

        foreach ( $values as $value )
        {
            if ( preg_match( self::CAPTURE_PATTERN , $value , $matches ) !== 1 )
            {
                throw new InvalidArgumentException( sprintf( 'The option --%s is <type>[:<seconds>], "%s" given.' , self::OPTION_CAPTURE , $value ) ) ;
            }

            $captures[] =
            [
                Schema::ADDITIONAL_TYPE => $matches[ 1 ] ,
                ...( isset( $matches[ 2 ] ) ? [ Oihana::MAX_DURATION => (int) $matches[ 2 ] ] : [] ) ,
            ] ;
        }

        return $captures ;
    }

    /**
     * Returns the catalogue a document makes, or null when it cannot be read.
     */
    private static function catalogue( ?object $document , string $key ) :?Catalogue
    {
        return $document === null ? null : Catalogues::fromDocuments( [ $document ] )->get( $key ) ;
    }

    /**
     * Changes the fields of a catalogue ; narrows the properties of media it would break with `--narrow-properties`. A
     * catalogue made public — not public before — receives the capability that publishes in it, and nothing else ; one
     * public already keeps its rights. One made not public loses it.
     *
     * @throws InvalidArgumentException       When a value cannot be read, the catalogue cannot be used, or a property
     *                                        cannot be narrowed.
     * @throws MediaCatalogueRefusedException When the change would break properties of media, not narrowed.
     */
    private function change( SymfonyStyle $io , string $key , InputInterface $input ) :bool
    {
        $io->title( sprintf( 'Media library — the catalogue "%s" changes' , $key ) ) ;

        $before = $this->catalogues->find( $key ) ;

        if ( $before === null )
        {
            $io->error( sprintf( 'No catalogue has the key "%s".' , $key ) ) ;
            return false ;
        }

        $fields   = $this->fields( $input ) ;
        $narrowed = [] ;
        $after    = $this->catalogues->change( $key , $fields , (bool) $input->getOption( self::OPTION_NARROW_PROPERTIES ) , $narrowed ) ;

        $this->trace( self::ACTION_CHANGE , AuditActionType::UPDATE , $key , $before , $after ) ;

        foreach ( $narrowed as $property => $rules )
        {
            $rules = is_array( $rules ) ? $rules : [] ;

            $this->trace
            (
                self::EVENT_NARROW ,
                AuditActionType::UPDATE ,
                (string) $property ,
                (object) ( $rules[ MediaCatalogueProperties::BEFORE ] ?? [] ) ,
                (object) ( $rules[ MediaCatalogueProperties::AFTER ] ?? [] )
            ) ;

            $io->writeln( sprintf( 'The property of media "%s" is narrowed : %s.' , $property , json_encode( $rules[ MediaCatalogueProperties::AFTER ] ?? [] , self::JSON & ~JSON_PRETTY_PRINT ) ) ) ;
        }

        $io->success( sprintf( 'The catalogue "%s" is changed : %s.' , $key , implode( ', ' , array_keys( $fields ) ) ) ) ;

        if ( ( $fields[ MediaCatalogue::PUBLIC ] ?? null ) === true )
        {
            if ( self::catalogue( $before , $key )?->public === true )
            {
                $io->writeln( sprintf( '  The catalogue "%s" was public : no right changes.' , $key ) ) ;
                return true ;
            }

            return $this->publish( $io , $key , $after ) ;
        }

        if ( ( $fields[ MediaCatalogue::PUBLIC ] ?? null ) === false )
        {
            $this->withdraw( $io , $key , $after ) ;
        }

        return true ;
    }

    /**
     * Whether the key of a catalogue is typed again, in a terminal.
     */
    private static function confirm( SymfonyStyle $io , InputInterface $input , string $key , string $what ) :bool
    {
        if ( !$input->isInteractive() )
        {
            $io->error( sprintf( 'To %s a catalogue asks for its key again : run it in a terminal.' , $what ) ) ;
            return false ;
        }

        if ( $io->ask( sprintf( 'Type "%s" to %s the catalogue' , $key , $what ) ) !== $key )
        {
            $io->warning( 'The key typed is not the one of the catalogue : nothing is done.' ) ;
            return false ;
        }

        return true ;
    }

    /**
     * Makes a catalogue, then its rights.
     *
     * @throws InvalidArgumentException When a value cannot be read, the catalogue cannot be used, or its rights cannot
     *                                  be given — the catalogue is made, `grant` gives them once the cause is mended.
     */
    private function create( SymfonyStyle $io , string $key , InputInterface $input ) :bool
    {
        $io->title( sprintf( 'Media library — the catalogue "%s" is made' , $key ) ) ;

        if ( $this->catalogues->find( $key ) !== null )
        {
            $io->error( sprintf( 'A catalogue already has the key "%s".' , $key ) ) ;
            return false ;
        }

        $after = $this->catalogues->create( $key , $this->fields( $input ) ) ;

        $this->trace( self::ACTION_CREATE , AuditActionType::CREATE , $key , null , $after ) ;

        $io->success( sprintf( 'The catalogue "%s" is made.' , $key ) ) ;

        return $this->give( $io , $key , $after , $input ) ;
    }

    /**
     * Returns the catalogues of the instance an option gives : each a table with its key ; anything else is left out.
     *
     * @return list<array<string, mixed>>
     */
    private static function defaultCatalogues( mixed $value ) :array
    {
        $catalogues = [] ;

        foreach ( is_array( $value ) ? $value : [] as $catalogue )
        {
            if ( !is_array( $catalogue ) || !is_string( $catalogue[ Schema::_KEY ] ?? null ) )
            {
                continue ;
            }

            $fields = [] ;

            foreach ( $catalogue as $name => $field )
            {
                $fields[ (string) $name ] = $field ;
            }

            $catalogues[] = $fields ;
        }

        return $catalogues ;
    }

    /**
     * Destroys a catalogue : one that holds no media ; with `--now`, once its media are exported and purged. Without
     * `--yes`, tells what would go.
     *
     * @throws DirectoryException             When the directory of the export cannot be used.
     * @throws FileException                  When the export cannot be written.
     * @throws InvalidArgumentException       When the command cannot destroy a catalogue, or has nowhere to write the
     *                                        export.
     * @throws JsonException                  When the export cannot be written as JSON.
     * @throws MediaCatalogueRefusedException When the catalogue is a system or a protected catalogue, a property of
     *                                        media names it, or it still holds media without `--now`.
     * @throws StorageException               When a file cannot be erased.
     */
    private function destroy( SymfonyStyle $io , string $key , InputInterface $input ) :bool
    {
        $now = (bool) $input->getOption( self::OPTION_NOW ) ;

        $io->title( sprintf( 'Media library — the catalogue "%s" is destroyed%s' , $key , $now ? ', its media first' : '' ) ) ;

        $destroyer = $this->destroyer() ;
        $before    = $this->catalogues->find( $key ) ;

        if ( $before === null )
        {
            $io->error( sprintf( 'No catalogue has the key "%s".' , $key ) ) ;
            return false ;
        }

        $file  = $now ? $this->backup( $key , $input ) : null ;
        $usage = $this->catalogues->usage()[ $key ] ?? [] ;
        $count = ( $usage[ MediaCatalogues::COUNT ] ?? 0 ) + ( $usage[ MediaCatalogues::TRASH ] ?? 0 ) ;

        if ( !$input->getOption( self::OPTION_YES ) )
        {
            $io->writeln( sprintf( 'The catalogue "%s" holds %d media, the trash included.' , $key , $count ) ) ;

            if ( $file !== null )
            {
                $io->writeln( sprintf( 'They would be written in %s, then purged — their links, their files no other media holds.' , $file ) ) ;
            }
            elseif ( $count > 0 )
            {
                $io->warning( 'A catalogue that holds media is not destroyed : send them to the trash and purge it, or run destroy --now.' ) ;
            }

            $io->note( 'Nothing is destroyed : run it again with --yes.' ) ;

            return true ;
        }

        if ( !self::confirm( $io , $input , $key , self::ACTION_DESTROY ) )
        {
            return false ;
        }

        $purged    = $file !== null ? $destroyer->destroyNow( $key , $file ) : null ;
        $destroyed = $file !== null ? $purged : $destroyer->destroy( $key ) ;

        if ( $destroyed === null )
        {
            $io->error( sprintf( 'No catalogue has the key "%s".' , $key ) ) ;
            return false ;
        }

        $this->trace( self::ACTION_DESTROY , AuditActionType::DELETE , $key , $before , (object) $destroyed ) ;

        if ( $purged !== null )
        {
            $io->writeln( sprintf( '%d media written in %s, then purged.' , $purged[ MediaCatalogueDestroyer::MEDIA ] , $purged[ MediaCatalogueDestroyer::FILE ] ) ) ;
        }

        $io->success( sprintf
        (
            'The catalogue "%s" is destroyed, with %d folders and %d capabilities.' ,
            $key ,
            $destroyed[ MediaCatalogueDestroyer::FOLDERS ] ,
            count( $destroyed[ MediaCatalogueDestroyer::PERMISSIONS ] )
        )) ;

        return true ;
    }

    /**
     * Returns the way a catalogue goes.
     *
     * @throws InvalidArgumentException When the command is not given one.
     */
    private function destroyer() :MediaCatalogueDestroyer
    {
        return $this->destroyer ?? throw new InvalidArgumentException( 'The command of the catalogues neither empties nor destroys one : it is not given the way a catalogue goes.' ) ;
    }

    /**
     * Writes every catalogue in a file.
     *
     * @throws JsonException When the catalogues cannot be written as JSON.
     * @throws FileException When the file cannot be written.
     * @throws DirectoryException When the directory of the file cannot be used.
     */
    private function export( SymfonyStyle $io , string $file ) :bool
    {
        $io->title( 'Media library — export of the catalogues' ) ;

        $catalogues = $this->catalogues->all() ;

        writeFileAtomic( $file , json_encode( $catalogues , self::JSON ) . PHP_EOL ) ;

        $io->success( sprintf( '%d catalogues written in %s.' , count( $catalogues ) , $file ) ) ;

        return true ;
    }

    /**
     * Reads the fields the options give : an empty value empties a field.
     *
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException When a value cannot be read.
     */
    private function fields( InputInterface $input ) :array
    {
        $fields = [] ;

        foreach ( self::TEXTS as $option => $field )
        {
            $value = $input->getOption( $option ) ;

            if ( is_string( $value ) )
            {
                $fields[ $field ] = $value === '' ? null : $value ;
            }
        }

        foreach ( self::NUMBERS as $option => $field )
        {
            $value = $input->getOption( $option ) ;

            if ( !is_string( $value ) )
            {
                continue ;
            }

            if ( $value !== '' && !ctype_digit( $value ) )
            {
                throw new InvalidArgumentException( sprintf( 'The option --%s is a number, "%s" given.' , $option , $value ) ) ;
            }

            $fields[ $field ] = $value === '' ? null : (int) $value ;
        }

        foreach ( self::LABELS as $option => $field )
        {
            $values = self::values( $input , $option ) ;

            if ( $values !== null )
            {
                $fields[ $field ] = self::label( $option , $values ) ;
            }
        }

        foreach ( self::LISTS as $option => $field )
        {
            $values = self::values( $input , $option ) ;

            if ( $values !== null )
            {
                $fields[ $field ] = array_values( array_filter( array_map( trim( ... ) , explode( self::COMMA , implode( self::COMMA , $values ) ) ) , static fn( string $value ) :bool => $value !== '' ) ) ;
            }
        }

        foreach ( self::BOOLEANS as $option => $field )
        {
            $value = $input->getOption( $option ) ;

            if ( !is_string( $value ) )
            {
                continue ;
            }

            if ( !array_key_exists( $value , self::FLAGS ) )
            {
                throw new InvalidArgumentException( sprintf( 'The option --%s is true or false, "%s" given.' , $option , $value ) ) ;
            }

            $fields[ $field ] = self::FLAGS[ $value ] ;
        }

        $sizes = self::values( $input , self::OPTION_SIZE ) ;

        if ( $sizes !== null )
        {
            $fields[ MediaCatalogue::SIZES ] = self::sizes( $sizes ) ;
        }

        $captures = self::values( $input , self::OPTION_CAPTURE ) ;

        if ( $captures !== null )
        {
            $fields[ MediaCatalogue::CAPTURES ] = self::captures( $captures ) ;
        }

        $photoData = self::values( $input , self::OPTION_PHOTO_DATA ) ;

        if ( $photoData !== null )
        {
            $fields[ MediaCatalogue::PHOTO_DATA ] = self::pairs( self::OPTION_PHOTO_DATA , $photoData ) ;
        }

        return $fields ;
    }

    /**
     * Sets or clears a flag of a catalogue.
     *
     * @throws InvalidArgumentException When the value is neither true nor false.
     */
    private function flag( SymfonyStyle $io , string $action , string $key , mixed $value ) :bool
    {
        if ( !is_string( $value ) || !array_key_exists( $value , self::FLAGS ) )
        {
            throw new InvalidArgumentException( sprintf( 'Run "%s <key> true" or "%s <key> false".' , $action , $action ) ) ;
        }

        $io->title( sprintf( 'Media library — the flag %s of the catalogue "%s"' , $action , $key ) ) ;

        $before = $this->catalogues->find( $key ) ;
        $flag   = self::FLAGS[ $value ] ;
        $after  = $action === self::ACTION_PROTECT ? $this->catalogues->protect( $key , $flag ) : $this->catalogues->system( $key , $flag ) ;

        if ( $after === null )
        {
            $io->error( sprintf( 'No catalogue has the key "%s".' , $key ) ) ;
            return false ;
        }

        $this->trace( $action , AuditActionType::UPDATE , $key , $before , $after ) ;

        $io->success( sprintf( $flag ? 'The catalogue "%s" is %s.' : 'The catalogue "%s" is no longer %s.' , $key , $action === self::ACTION_PROTECT ? 'protected' : 'a system catalogue' ) ) ;

        return true ;
    }

    /**
     * Gives a catalogue its rights, and says which permissions are written.
     *
     * @throws InvalidArgumentException When the role, or a policy, is not in the base.
     */
    private function give( SymfonyStyle $io , string $key , ?object $document , InputInterface $input ) :bool
    {
        $catalogue = self::catalogue( $document , $key ) ;

        if ( $catalogue === null )
        {
            $io->error( sprintf( 'The catalogue "%s" cannot be read : its rights are not given.' , $key ) ) ;
            return false ;
        }

        $policies = self::values( $input , self::OPTION_POLICY ) ?? [] ;
        $written  = $this->rights->grant( $catalogue , $policies ) ;

        $this->trace( self::ACTION_GRANT , AuditActionType::UPDATE , $key , null , (object) [ self::OPTION_POLICY => $policies , self::AUDIT_PERMISSIONS => $written ] ) ;

        $io->success
        (
            sprintf
            (
                'Its capabilities %s : %s%s.' ,
                $written === [] ? 'were there' : 'are written' ,
                implode( ', ' , $written === [] ? array_values( $this->rights->given( $catalogue ) ) : $written ) ,
                $policies === [] ? '' : sprintf( ' — given to the policies %s too' , implode( ', ' , $policies ) )
            )
        ) ;

        return true ;
    }

    /**
     * Writes the rights of a catalogue again : those missing, and the edges to the role and to the policies named.
     *
     * @throws InvalidArgumentException When the role, or a policy, is not in the base.
     */
    private function grant( SymfonyStyle $io , string $key , InputInterface $input ) :bool
    {
        $io->title( sprintf( 'Media library — the rights of the catalogue "%s"' , $key ) ) ;

        $document = $this->catalogues->find( $key ) ;

        if ( $document === null )
        {
            $io->error( sprintf( 'No catalogue has the key "%s".' , $key ) ) ;
            return false ;
        }

        return $this->give( $io , $key , $document , $input ) ;
    }

    /**
     * Imports the catalogues of a file : what would change, written with `--yes`.
     *
     * @throws DirectoryException When the file cannot be read.
     * @throws FileException      When the file cannot be read.
     * @throws JsonException      When the file is not JSON.
     * @throws TomlError          When the file is not TOML.
     */
    private function import( SymfonyStyle $io , string $file , InputInterface $input ) :bool
    {
        $io->title( 'Media library — import of the catalogues' ) ;

        $yes       = (bool) $input->getOption( self::OPTION_YES ) ;
        $documents = $this->read( $file ) ;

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
                $before[ $key ] = $this->catalogues->find( $key ) ;
            }
        }

        $changes = $this->catalogues->import( $documents , $yes ) ;

        foreach ( $changes as $key => $change )
        {
            $io->writeln( sprintf( '  %s · %s' , $key , $change ) ) ;

            if ( $yes && $change !== MediaCatalogueChange::UNCHANGED )
            {
                $after = $this->catalogues->find( $key ) ;

                $this->trace
                (
                    self::ACTION_IMPORT ,
                    $change === MediaCatalogueChange::CREATED ? AuditActionType::CREATE : AuditActionType::UPDATE ,
                    $key ,
                    $before[ $key ] ?? null ,
                    $after
                ) ;

                if ( $change === MediaCatalogueChange::UPDATED )
                {
                    $this->withdraw( $io , $key , $after ) ;
                }
            }
        }

        $count = static fn( string $change ) :int => count( array_filter( $changes , static fn( string $value ) :bool => $value === $change ) ) ;

        $io->success
        (
            sprintf
            (
                $yes ? '%d created, %d updated, %d unchanged.' : '%d would be created, %d updated, %d unchanged.' ,
                $count( MediaCatalogueChange::CREATED ) ,
                $count( MediaCatalogueChange::UPDATED ) ,
                $count( MediaCatalogueChange::UNCHANGED )
            )
        ) ;

        if ( $yes && $count( MediaCatalogueChange::CREATED ) > 0 )
        {
            $io->note( 'A catalogue imported has no capability yet : run grant <key> for each one made, unless the seeds of the rights hold them.' ) ;
        }

        return true ;
    }

    /**
     * Makes the catalogues of the instance the base does not hold yet — all of them read and checked before one is
     * written, with their flags —, then gives each its rights. A catalogue already there is never touched.
     *
     * @throws InvalidArgumentException When the instance declares no catalogue, one cannot be used, or the role is not
     *                                  in the base.
     */
    private function initCatalogues( SymfonyStyle $io , InputInterface $input ) :bool
    {
        if ( $this->defaultCatalogues === [] )
        {
            throw new InvalidArgumentException( 'This instance declares no catalogue of its own : make one with create.' ) ;
        }

        $io->title( 'Media library — the catalogues of the instance' ) ;

        $missing = [] ;

        foreach ( $this->defaultCatalogues as $catalogue )
        {
            $key = $catalogue[ Schema::_KEY ] ?? null ;

            if ( !is_string( $key ) )
            {
                continue ;
            }

            if ( $this->catalogues->find( $key ) !== null )
            {
                $io->writeln( sprintf( '  The catalogue "%s" is already there : nothing changes.' , $key ) ) ;
                continue ;
            }

            $missing[] = $catalogue ;
        }

        if ( $missing === [] )
        {
            $io->success( 'Every catalogue of the instance is there : nothing changes.' ) ;
            return true ;
        }

        $this->catalogues->import( $missing , true ) ;

        $done = true ;

        foreach ( $missing as $catalogue )
        {
            $key = $catalogue[ Schema::_KEY ] ?? null ;

            if ( !is_string( $key ) )
            {
                continue ;
            }

            $after = $this->catalogues->find( $key ) ;

            $this->trace( self::ACTION_INIT , AuditActionType::CREATE , $key , null , $after ) ;

            $io->success( sprintf( 'The catalogue "%s" is made.' , $key ) ) ;

            $done = $this->give( $io , $key , $after , $input ) && $done ;
        }

        return $done ;
    }

    /**
     * Reads a label : one text, or `<language>=<text>` once a language ; an empty value for none.
     *
     * @param list<string> $values The values of the option.
     *
     * @return array<string, string>|string|null
     *
     * @throws InvalidArgumentException When a text by language does not name its language.
     */
    private static function label( string $option , array $values ) :array|string|null
    {
        if ( $values === [ '' ] )
        {
            return null ;
        }

        if ( count( $values ) === 1 && !str_contains( $values[ 0 ] , self::LANGUAGE_SEPARATOR ) )
        {
            return $values[ 0 ] ;
        }

        return self::pairs( $option , $values ) ;
    }

    /**
     * Shows each catalogue : its state and its flags, its storage, what its records hold and how many of them its types
     * no longer take (out of the trash), its room, its types, its sites. A catalogue of images without the sizes of their copies
     * is named apart, with what to do.
     */
    private function list( SymfonyStyle $io ) :bool
    {
        $io->title( 'Media library — the catalogues' ) ;

        $documents = $this->catalogues->all() ;

        if ( $documents === [] )
        {
            $io->writeln( '  No catalogue.' ) ;
            return true ;
        }

        $register = Catalogues::fromDocuments( $documents ) ;
        $usage      = $this->catalogues->usage() ;
        $unadmitted = $this->catalogues->unadmitted( $register ) ;
        $rows       = [] ;

        foreach ( $register->values() as $catalogue )
        {
            $label = $catalogue->alternateName ;
            $label = is_array( $label ) ? implode( ' / ' , $label ) : ( $label ?? $catalogue->name ) ;
            $state = array_keys( array_filter
            ([
                'active'                     => $catalogue->active ,
                'archived'                   => !$catalogue->active ,
                MediaCatalogue::SYSTEM       => $catalogue->system ,
                MediaCatalogue::PROTECTED    => $catalogue->protected ,
                MediaCatalogue::PUBLIC       => $catalogue->public ,
                MediaCatalogue::AUTO_PUBLISH => $catalogue->autoPublish ,
                self::NO_COPIES              => $catalogue->lacksSizes() ,
            ])) ;

            $rows[] =
            [
                $catalogue->key ,
                $label ,
                implode( ', ' , $state ) ,
                $catalogue->storage ?? '—' ,
                (string) ( $usage[ $catalogue->key ][ MediaCatalogues::COUNT ] ?? 0 ) ,
                mediaTrashLabel( $usage[ $catalogue->key ][ MediaCatalogues::TRASH ] ?? 0 , $usage[ $catalogue->key ][ MediaCatalogues::TRASH_BYTES ] ?? 0 ) ,
                (string) ( $unadmitted[ $catalogue->key ] ?? 0 ) ,
                formatFileSize( $usage[ $catalogue->key ][ MediaCatalogues::BYTES ] ?? 0 ) ,
                $catalogue->maxTotalBytes === null ? '—' : formatFileSize( $catalogue->maxTotalBytes ) ,
                implode( ', ' , $catalogue->mimeTypes ) ,
                $catalogue->embeds === [] ? '—' : implode( ', ' , $catalogue->embeds ) ,
            ] ;
        }

        $io->table( [ 'Catalogue' , 'Label' , 'State' , 'Storage' , 'Media' , 'Trash' , 'Unadmitted' , 'Bytes' , 'Room' , 'Types' , 'Sites' ] , $rows ) ;

        foreach ( $register->values() as $catalogue )
        {
            if ( $catalogue->lacksSizes() )
            {
                $io->warning( sprintf
                (
                    '%1$s takes images without the sizes of their copies : its images have no thumbnail. Name them (change %1$s --%2$s <name>:<width>[x<height>]), or say it makes none (--%3$s %4$s).' ,
                    $catalogue->key ,
                    self::OPTION_SIZE ,
                    self::OPTION_COPIES ,
                    MediaCopies::NONE
                )) ;
            }
        }

        foreach ( $register->unreadable() as $key => $reason )
        {
            $io->warning( sprintf( '%s : %s' , $key , $reason ) ) ;
        }

        return true ;
    }

    /**
     * Shows the types of file the media library knows : each with its family, its extensions, whether it is an image
     * made of pixels, whether the ImageMagick of the server reads it, and whether the instance keeps it ; then the
     * wildcards and the types each covers, the sites whose media enter without their file, and what the configuration
     * could not give.
     *
     * @param SymfonyStyle $io The output.
     *
     * @return bool
     */
    private function listTypes( SymfonyStyle $io ) :bool
    {
        $io->title( 'Media library — the types of file' ) ;

        $rows = [] ;

        foreach ( $this->types->known() as $type )
        {
            $kept = $this->types->admits( $type->mimeType ) ;

            $rows[] =
            [
                $type->mimeType ,
                $type->family ,
                implode( ', ' , $type->extensions ) ,
                $type->pixels ? 'yes' : 'no' ,
                $this->types->readable( $type->mimeType ) ? 'yes' : 'NO' ,
                $kept ? 'yes' : 'no' ,
            ] ;
        }

        $io->table( [ 'Type' , 'Family' , 'Extensions' , 'Pixels' , 'Readable' , 'Kept' ] , $rows ) ;

        foreach ( $this->types->wildcards() as $wildcard => $covered )
        {
            $io->writeln( sprintf( '  %s covers %d type(s) : %s' , $wildcard , count( $covered ) , implode( ', ' , $covered ) ) ) ;
        }

        $io->newLine() ;

        $io->table
        (
            [ 'Site' , 'Name' , 'Kept' ] ,
            array_map
            (
                fn( MediaEmbedService $site ) :array => [ $site->label , $site->name , $this->embeds->knows( $site->name ) ? 'yes' : 'no' ] ,
                array_values( MediaEmbeds::all() )
            )
        ) ;

        foreach ( [ ...$this->types->issues , ...$this->embeds->issues ] as $issue )
        {
            $io->warning( $issue ) ;
        }

        return true ;
    }

    /**
     * Moves the media of a catalogue to another one, one by one, each checked as {@see MediaMover} checks a move.
     * Without `--yes`, tells how many would move and which would be refused, and why ; a media refused stays where it
     * is. Each media moved leaves its trace in the audit. `--yes` confirms the media the resources use, which would no longer
     * be shown there : they are counted before.
     *
     * @throws BindException            If a bind variable is already bound to another value.
     * @throws InvalidArgumentException When the command moves no media, or the target is not given.
     */
    private function move( SymfonyStyle $io , string $key , InputInterface $input ) :bool
    {
        $mover  = $this->mover ?? throw new InvalidArgumentException( 'The command of the catalogues moves no media : it is not given the move.' ) ;
        $to     = $input->getOption( self::OPTION_TO ) ;
        $folder = $input->getOption( self::OPTION_FOLDER ) ;
        $folder = is_string( $folder ) && $folder !== '' ? $folder : null ;

        if ( !is_string( $to ) || $to === '' )
        {
            throw new InvalidArgumentException( 'The move needs the key of the target catalogue : --to <key>.' ) ;
        }

        $io->title( sprintf( 'Media library — the media of the catalogue "%s" move to "%s"' , $key , $to ) ) ;

        if ( $this->catalogues->find( $key ) === null )
        {
            $io->error( sprintf( 'No catalogue has the key "%s".' , $key ) ) ;
            return false ;
        }

        $write   = (bool) $input->getOption( self::OPTION_YES ) ;
        $moved   = 0 ;
        $refused = [] ;
        $used    = 0 ;

        foreach ( $mover->keys( $key , self::values( $input , self::OPTION_TYPES ) ?? [] ) as $media )
        {
            try
            {
                if ( !$write )
                {
                    $mover->check( $media , $to , $folder ) ;
                    $moved++ ;
                    continue ;
                }

                $fields = $mover->move( $media , $to , $folder , confirmed : true ) ;

                $this->trace( self::ACTION_MOVE , AuditActionType::UPDATE , $media , (object) [ MediaProp::CATALOGUE => $key ] , (object) $fields ) ;

                $moved++ ;
            }
            catch ( MediaRejectedException $rejection )
            {
                if ( $rejection->reason === MediaRejection::USED )
                {
                    $moved++ ;
                    $used++ ;
                    continue ;
                }

                $refused[] = [ $media , $rejection->reason , $rejection->getMessage() ] ;
            }
        }

        if ( $refused !== [] )
        {
            $io->table( [ 'Media' , 'Reason' , 'Why' ] , $refused ) ;
        }

        if ( !$write )
        {
            $io->writeln( sprintf( '%d media of the catalogue "%s" would move to "%s" ; %d would be refused.' , $moved , $key , $to , count( $refused ) ) ) ;

            if ( self::catalogue( $this->catalogues->find( $to ) , $to )?->autoPublish === true )
            {
                $io->warning( sprintf( 'The catalogue "%s" publishes its files as soon as they enter : the media moved would be read without a token.' , $to ) ) ;
            }

            if ( $used > 0 )
            {
                $io->warning( sprintf( '%d of them are used : the resources would no longer show them.' , $used ) ) ;
            }

            $io->note( 'Nothing is moved : run it again with --yes.' ) ;
            return true ;
        }

        $io->success( sprintf( '%d media of the catalogue "%s" moved to "%s" ; %d refused, where they were.' , $moved , $key , $to , count( $refused ) ) ) ;

        return $refused === [] ;
    }

    /**
     * Reads values `<name>=<value>`, by name.
     *
     * @param list<string> $values The values of the option.
     *
     * @return array<string, string>
     *
     * @throws InvalidArgumentException When a value does not name what it gives.
     */
    private static function pairs( string $option , array $values ) :array
    {
        $pairs = [] ;

        foreach ( $values as $value )
        {
            $parts = explode( self::LANGUAGE_SEPARATOR , $value , 2 ) ;

            if ( count( $parts ) !== 2 || $parts[ 0 ] === '' )
            {
                throw new InvalidArgumentException( sprintf( 'The option --%s is <name>=<value> here, "%s" given.' , $option , $value ) ) ;
            }

            $pairs[ $parts[ 0 ] ] = $parts[ 1 ] ;
        }

        return $pairs ;
    }

    /**
     * Gives a catalogue made public the capability that publishes, to the roles of the rights that read it, and says to
     * which.
     *
     * @throws InvalidArgumentException When a role of the rights is not in the base.
     */
    private function publish( SymfonyStyle $io , string $key , ?object $document ) :bool
    {
        $catalogue = self::catalogue( $document , $key ) ;

        if ( $catalogue === null )
        {
            $io->error( sprintf( 'The catalogue "%s" cannot be read : the capability that publishes is not given.' , $key ) ) ;
            return false ;
        }

        $roles = $this->rights->publish( $catalogue ) ;

        $this->trace( self::EVENT_PUBLISH , AuditActionType::UPDATE , $key , null , (object) [ Oihana::ROLES => $roles ] ) ;

        $io->writeln
        (
            $roles === []
            ? sprintf( '  No role of the rights reads "%s" : the capability that publishes is given to none.' , $key )
            : sprintf( '  The capability that publishes is given to : %s.' , implode( ', ' , $roles ) )
        ) ;

        return true ;
    }

    /**
     * Reads the catalogues of a file : a JSON list, or the `[[medias.catalogues]]` blocks of a TOML file — their `key`
     * read as `_key`.
     *
     * @return list<mixed>
     *
     * @throws DirectoryException       When the file cannot be read.
     * @throws FileException            When the file cannot be read.
     * @throws InvalidArgumentException When the file holds no list of catalogues.
     * @throws JsonException            When the file is not JSON.
     * @throws TomlError                When the file is not TOML.
     */
    private function read( string $file ) :array
    {
        if ( strtolower( pathinfo( $file , PATHINFO_EXTENSION ) ) === self::TOML_EXTENSION )
        {
            $config  = resolveTomlConfig( $file ) ;
            $section = is_array( $config[ MediaConfig::SECTION ] ?? null ) ? $config[ MediaConfig::SECTION ] : $config ;
            $blocks  = $section[ MediaConfig::CATALOGUES ] ?? null ;

            if ( !is_array( $blocks ) || !array_is_list( $blocks ) )
            {
                throw new InvalidArgumentException( sprintf( 'The file %s holds no [[medias.catalogues]] blocks.' , $file ) ) ;
            }

            return array_map
            (
                static fn( mixed $block ) :mixed => is_array( $block ) && array_key_exists( MediaConfig::KEY , $block )
                    ? [ Schema::_KEY => $block[ MediaConfig::KEY ] , ...array_diff_key( $block , [ MediaConfig::KEY => true ] ) ]
                    : $block ,
                $blocks
            ) ;
        }

        $documents = json_decode( getFileContent( $file , self::MAX_BYTES ) , true , 512 , JSON_THROW_ON_ERROR ) ;

        if ( !is_array( $documents ) || !array_is_list( $documents ) )
        {
            throw new InvalidArgumentException( sprintf( 'The file %s must hold a list of catalogues.' , $file ) ) ;
        }

        return $documents ;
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
     * Reads the sizes : `<name>:<width>[x<height>][:<fit>]` ; an empty value for none.
     *
     * @param list<string> $values The values of the option.
     *
     * @return list<array<string, int|string>>
     *
     * @throws InvalidArgumentException When a size cannot be read.
     */
    private static function sizes( array $values ) :array
    {
        if ( $values === [ '' ] )
        {
            return [] ;
        }

        $sizes = [] ;

        foreach ( $values as $value )
        {
            if ( preg_match( self::SIZE_PATTERN , $value , $matches ) !== 1 )
            {
                throw new InvalidArgumentException( sprintf( 'The option --%s is <name>:<width>[x<height>][:<fit>], "%s" given.' , self::OPTION_SIZE , $value ) ) ;
            }

            $sizes[] = array_filter
            (
                [
                    MediaConfig::NAME   => $matches[ 1 ] ,
                    MediaConfig::WIDTH  => (int) $matches[ 2 ] ,
                    MediaConfig::HEIGHT => ( $matches[ 3 ] ?? '' ) === '' ? null : (int) $matches[ 3 ] ,
                    MediaConfig::FIT    => ( $matches[ 4 ] ?? '' ) === '' ? null : $matches[ 4 ] ,
                ] ,
                static fn( mixed $part ) :bool => $part !== null
            ) ;
        }

        return $sizes ;
    }

    /**
     * Archives or restores a catalogue.
     *
     * @throws MediaCatalogueRefusedException When the catalogue cannot be archived.
     */
    private function state( SymfonyStyle $io , string $action , string $key ) :bool
    {
        $io->title( sprintf( 'Media library — the catalogue "%s" is %s' , $key , $action === self::ACTION_ARCHIVE ? 'archived' : 'restored' ) ) ;

        $before = $this->catalogues->find( $key ) ;
        $after  = $action === self::ACTION_ARCHIVE ? $this->catalogues->archive( $key ) : $this->catalogues->restore( $key ) ;

        if ( $after === null )
        {
            $io->error( sprintf( 'No catalogue has the key "%s".' , $key ) ) ;
            return false ;
        }

        $this->trace( $action , AuditActionType::UPDATE , $key , $before , $after ) ;

        $io->success( sprintf( $action === self::ACTION_ARCHIVE ? 'The catalogue "%s" is archived : its media are still read, it takes no new one.' : 'The catalogue "%s" is open again.' , $key ) ) ;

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
                    self::AUDIT_ACTOR       => [ Schema::NAME => processUserName() ] ,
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

    /**
     * Sends every media of a catalogue to the trash, then archives it. Without `--yes`, tells how many, and how many the
     * resources use : `--yes` confirms them.
     *
     * @throws InvalidArgumentException       When the command cannot empty a catalogue.
     * @throws MediaCatalogueRefusedException When the catalogue is a system or a protected catalogue, or a property needs
     *                                        one of its media.
     */
    private function trash( SymfonyStyle $io , string $key , InputInterface $input ) :bool
    {
        $io->title( sprintf( 'Media library — the media of the catalogue "%s" go to the trash' , $key ) ) ;

        $destroyer = $this->destroyer() ;
        $before    = $this->catalogues->find( $key ) ;
        $count     = $before === null ? null : $destroyer->trash( $key ) ;

        if ( $before === null || $count === null )
        {
            $io->error( sprintf( 'No catalogue has the key "%s".' , $key ) ) ;
            return false ;
        }

        if ( !$input->getOption( self::OPTION_YES ) )
        {
            $io->writeln( sprintf( '%d media of the catalogue "%s" would go to the trash, then the catalogue would be archived.' , $count , $key ) ) ;
            $used = $destroyer->used( $key ) ;

            if ( $used > 0 )
            {
                $io->warning( sprintf( '%d of them are used : the resources would no longer show them.' , $used ) ) ;
            }

            $io->note( 'Nothing is sent : run it again with --yes.' ) ;
            return true ;
        }

        if ( !self::confirm( $io , $input , $key , self::ACTION_TRASH ) )
        {
            return false ;
        }

        $count = $destroyer->trash( $key , apply : true ) ;

        $this->trace( self::ACTION_TRASH , AuditActionType::UPDATE , $key , $before , (object) [ MediaCatalogueDestroyer::CATALOGUE => $this->catalogues->find( $key ) , MediaCatalogueDestroyer::MEDIA => $count ] ) ;

        $io->success( sprintf( '%d media of the catalogue "%s" are in the trash ; the catalogue is archived.' , $count ?? 0 , $key ) ) ;

        return true ;
    }

    /**
     * Returns the values of an option given several times, or null when it is not given.
     *
     * @return list<string>|null
     */
    private static function values( InputInterface $input , string $option ) :?array
    {
        $values = $input->getOption( $option ) ;

        if ( !is_array( $values ) || $values === [] )
        {
            return null ;
        }

        return array_values( array_filter( $values , is_string( ... ) ) ) ;
    }

    /**
     * Takes away the capabilities a catalogue no longer receives — the one that publishes, from a catalogue that is not
     * public — and says which ; nothing is said when there is none.
     */
    private function withdraw( SymfonyStyle $io , string $key , ?object $document ) :void
    {
        $catalogue = self::catalogue( $document , $key ) ;
        $removed   = $catalogue === null ? [] : $this->rights->withdraw( $catalogue ) ;

        if ( $removed === [] )
        {
            return ;
        }

        $this->trace( self::EVENT_WITHDRAW , AuditActionType::DELETE , $key , (object) [ self::AUDIT_PERMISSIONS => $removed ] , null ) ;

        $io->writeln( sprintf( '  The capability that publishes is withdrawn from "%s" : %s.' , $key , implode( ', ' , $removed ) ) ) ;
    }
}
