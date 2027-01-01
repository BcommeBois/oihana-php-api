<?php

namespace oihana\api\help ;

use Devium\Toml\Toml ;
use Devium\Toml\TomlError ;

use SplFileInfo ;

use oihana\api\enums\MarkdownPattern ;
use oihana\enums\Char ;
use oihana\files\enums\FileExtension ;
use oihana\files\enums\FindFilesOption ;
use oihana\files\enums\FindMode ;
use oihana\files\exceptions\DirectoryException ;
use oihana\files\exceptions\FileException ;

use org\schema\constants\Schema ;

use xyz\oihana\schema\help\HelpGuide ;

use function oihana\files\findFiles ;
use function oihana\files\makeDirectory ;
use function oihana\files\path\joinPaths ;
use function oihana\files\writeFileAtomic ;

/**
 * A folder of help guides, to carry them from an installation to another, or to write them by hand.
 *
 * ```
 * help/
 * └── from-basket-to-quote/     the short name of the guide
 *     ├── guide.toml            its subject, its color, its pages, its titles…
 *     ├── fr.md                 what it says in French
 *     ├── en.md                 what it says in English
 *     ├── icons/
 *     │   └── basket.svg        shown by `[Basket](#icon-basket.svg)`, or by a note, `[Delivery](#note-success-basket.svg)`
 *     └── images/
 *         └── basket.png        shown by `![The basket](images/basket.png)`
 * ```
 *
 * A guide kept for some readers says `restricted = true`, and names its profiles and its roles : `profiles = [ "Seller" ]`,
 * `roles = [ "admin" ]`. It cannot name people, who are others in another installation.
 *
 * The texts are plain Markdown : any viewer opens them, with their images.
 *
 * ```php
 * $folder = new HelpFolder( '/srv/api/backups/help' ) ;
 *
 * $folder->write( new HelpFolderGuide( 'from-basket-to-quote' , [ 'about' => 'selling' , 'text' => [ 'fr' => '…' ] ] ) ) ;
 *
 * foreach( $folder->names() as $name )
 * {
 *     $guide = $folder->read( $name ) ;
 * }
 * ```
 *
 * It checks how the folder is made, not what the guides say : {@see HelpInput} does.
 *
 * An image may show something private : the folder is read by the account that writes it, and by no other.
 *
 * @package oihana\api\help
 * @author  Marc Alcaraz
 */
final readonly class HelpFolder
{
    /**
     * Creates the folder. Nothing is read nor written yet.
     *
     * @param string $directory Its path.
     */
    public function __construct( public string $directory )
    {
    }

    /**
     * What the settings of a guide hold, in the order they are written. The texts by language are last : TOML asks it.
     */
    public const array FIELDS =
    [
        HelpGuide::ABOUT       ,
        HelpGuide::COLOR       ,
        Schema::POSITION       ,
        HelpGuide::PLACES      ,
        HelpGuide::RESTRICTED  ,
        HelpGuide::PROFILES    ,
        HelpGuide::ROLES       ,
        Schema::ALTERNATE_NAME ,
        Schema::DESCRIPTION    ,
        Schema::KEYWORDS       ,
    ] ;

    /**
     * The directory of the icons among the words of a guide.
     */
    public const string ICONS = 'icons' ;

    /**
     * The directory of the images of a guide.
     */
    public const string IMAGES = 'images' ;

    /**
     * The file of the settings of a guide.
     */
    public const string SETTINGS = 'guide.toml' ;

    /**
     * The permissions of the directories : only the account that writes them opens them.
     */
    private const int DIRECTORY_PERMISSIONS = 0700 ;

    /**
     * The permissions of the files : only the account that writes them reads them.
     */
    private const int FILE_PERMISSIONS = 0600 ;

    /**
     * What names a language : `fr`, `pt-BR`.
     */
    private const string LANGUAGE_PATTERN = '/^[a-z]{2,3}(-[A-Za-z0-9]+)*\z/' ;

    /**
     * Returns the path of an icon of a guide.
     *
     * @param string $guide The short name of the guide.
     * @param string $icon  The name of the file, as {@see HelpFolderGuide::icons()} gives it.
     *
     * @return string
     *
     * @throws FileException When the guide has no such name.
     */
    public function icon( string $guide , string $icon ) :string
    {
        return joinPaths( $this->path( $guide ) , self::ICONS , basename( $icon ) ) ;
    }

    /**
     * Returns the path of an image of a guide.
     *
     * @param string $guide The short name of the guide.
     * @param string $image The name of the file, as {@see HelpFolderGuide::images()} gives it.
     *
     * @return string
     *
     * @throws FileException When the guide has no such name.
     */
    public function image( string $guide , string $image ) :string
    {
        return joinPaths( $this->path( $guide ) , self::IMAGES , basename( $image ) ) ;
    }

    /**
     * Returns the names of the guides the folder holds.
     *
     * @return list<string> In alphabetical order.
     *
     * @throws DirectoryException When the folder is not there, or cannot be read.
     */
    public function names() :array
    {
        $names = array_map( static fn( SplFileInfo $directory ) :string => $directory->getFilename() , findFiles( $this->directory , [ FindFilesOption::MODE => FindMode::DIRS ] ) ) ;

        sort( $names ) ;

        return $names ;
    }

    /**
     * Reads a guide.
     *
     * @param string $name Its short name.
     *
     * @return HelpFolderGuide
     *
     * @throws DirectoryException When its directory cannot be read.
     * @throws FileException      When its settings are missing or cannot be read, when they tell something unknown, when a text is not
     *                            named by its language or names a media by its number, or when an image or an icon is
     *                            missing.
     */
    public function read( string $name ) :HelpFolderGuide
    {
        $directory = $this->path( $name ) ;
        $fields    = $this->settings( joinPaths( $directory , self::SETTINGS ) ) ;
        $texts     = [] ;

        foreach( findFiles( $directory , [ FindFilesOption::PATTERN => Char::ASTERISK . FileExtension::MD ] ) as $file )
        {
            $language = $file->getBasename( FileExtension::MD ) ;

            if( preg_match( self::LANGUAGE_PATTERN , $language ) !== 1 )
            {
                throw new FileException( sprintf( '"%s" is not named by a language, as "fr.md" is.' , $file->getFilename() ) ) ;
            }

            $texts[ $language ] = $this->text( $file->getPathname() ) ;
        }

        ksort( $texts ) ;

        $guide = new HelpFolderGuide( $name , $texts === [] ? $fields : [ ...$fields , Schema::TEXT => $texts ] ) ;

        foreach( $guide->images() as $image )
        {
            if( !$this->holds( $this->image( $name , $image ) ) )
            {
                throw new FileException( sprintf( 'The image "%s" is not beside the text.' , $image ) ) ;
            }
        }

        foreach( $guide->icons() as $icon )
        {
            if( !$this->holds( $this->icon( $name , $icon ) ) )
            {
                throw new FileException( sprintf( 'The icon "%s" is not beside the text.' , $icon ) ) ;
            }
        }

        return $guide ;
    }

    /**
     * Writes a guide. A text, an image or an icon already there is replaced.
     *
     * @param HelpFolderGuide                 $guide  The guide. What it does not tell is not written.
     * @param array<string, iterable<string>> $images The contents of its images, piece by piece, by the name of their file.
     * @param array<string, iterable<string>> $icons  The contents of its icons, in the same way.
     *
     * @return void
     *
     * @throws DirectoryException When a directory cannot be made.
     * @throws FileException      When the guide or a language has no name a file can have, or when a file cannot be written.
     */
    public function write( HelpFolderGuide $guide , array $images = [] , array $icons = [] ) :void
    {
        $directory = $this->path( $guide->name ) ;
        $settings  = [] ;

        foreach( self::FIELDS as $field )
        {
            $value = $guide->fields[ $field ] ?? null ;

            if( $value !== null && $value !== [] )
            {
                $settings[ $field ] = $value ;
            }
        }

        makeDirectory( $directory , self::DIRECTORY_PERMISSIONS ) ;

        self::put( joinPaths( $directory , self::SETTINGS ) , Toml::encode( $settings ) ) ;

        foreach( $guide->texts() as $language => $text )
        {
            if( preg_match( self::LANGUAGE_PATTERN , $language ) !== 1 )
            {
                throw new FileException( sprintf( '"%s" is not a language.' , $language ) ) ;
            }

            self::put( joinPaths( $directory , $language . FileExtension::MD ) , $text ) ;
        }

        foreach( [ self::IMAGES => $images , self::ICONS => $icons ] as $kind => $files )
        {
            if( $files !== [] )
            {
                makeDirectory( joinPaths( $directory , $kind ) , self::DIRECTORY_PERMISSIONS ) ;
            }

            foreach( $files as $file => $content )
            {
                writeFileAtomic( joinPaths( $directory , $kind , basename( $file ) ) , $content , self::FILE_PERMISSIONS ) ;
            }
        }
    }

    /**
     * Whether a file is in the folder. A link that leads out of it would bring a file from anywhere.
     *
     * @param string $file The path of the file.
     *
     * @return bool
     */
    private function holds( string $file ) :bool
    {
        $path = realpath( $file ) ;

        return $path !== false && is_file( $path ) && str_starts_with( $path , realpath( $this->directory ) . DIRECTORY_SEPARATOR ) ;
    }

    /**
     * Returns the directory of a guide.
     *
     * @param string $name Its short name.
     *
     * @return string
     *
     * @throws FileException When it is not a short name : it could lead out of the folder.
     */
    private function path( string $name ) :string
    {
        if( preg_match( HelpInput::NAME_PATTERN , $name ) !== 1 )
        {
            throw new FileException( sprintf( '"%s" is not the short name of a guide : lower case letters, digits and hyphens.' , $name ) ) ;
        }

        return joinPaths( $this->directory , $name ) ;
    }

    /**
     * Writes a text, with one end of line at its end.
     *
     * @param string $file The path of the file.
     * @param string $text The text.
     *
     * @return void
     *
     * @throws DirectoryException
     * @throws FileException
     */
    private static function put( string $file , string $text ) :void
    {
        writeFileAtomic( $file , rtrim( $text , PHP_EOL ) . PHP_EOL , self::FILE_PERMISSIONS ) ;
    }

    /**
     * Reads the settings of a guide.
     *
     * @param string $file The path of the file.
     *
     * @return array<string, mixed>
     *
     * @throws FileException When the file is missing or cannot be read, or when it tells something unknown : a field misspelled would
     *                       be lost without a word.
     */
    private function settings( string $file ) :array
    {
        if( !$this->holds( $file ) )
        {
            throw new FileException( sprintf( 'It has no "%s".' , self::SETTINGS ) ) ;
        }

        try
        {
            $settings = Toml::decode( (string) file_get_contents( $file ) , true ) ;
        }
        catch( TomlError $error )
        {
            throw new FileException( sprintf( 'Its "%s" cannot be read : %s' , self::SETTINGS , $error->getMessage() ) , previous : $error ) ;
        }

        $fields = [] ;

        foreach( (array) $settings as $field => $value )
        {
            if( !in_array( $field , self::FIELDS , true ) )
            {
                throw new FileException( sprintf( 'Its "%s" tells "%s", which is unknown. It takes %s.' , self::SETTINGS , $field , implode( ', ' , self::FIELDS ) ) ) ;
            }

            $fields[ $field ] = $value ;
        }

        return $fields ;
    }

    /**
     * Reads a text. The ends of line of another system are taken, and those at its end are left out.
     *
     * @param string $file The path of the file.
     *
     * @return string
     *
     * @throws FileException When it is a link out of the folder, or when it names a media by its number : here, it is another one.
     */
    private function text( string $file ) :string
    {
        if( !$this->holds( $file ) )
        {
            throw new FileException( sprintf( '"%s" leads out of the folder.' , basename( $file ) ) ) ;
        }

        $text = rtrim( str_replace( [ "\r\n" , "\r" ] , "\n" , (string) file_get_contents( $file ) ) , "\n" ) ;

        if( preg_match( MarkdownPattern::MEDIA_ADDRESS , $text , $address ) === 1 )
        {
            throw new FileException( sprintf( '"%s" names "%s" : this number is another media here. Put the image in "%s".' , basename( $file ) , $address[ 0 ] , self::IMAGES ) ) ;
        }

        if( preg_match( MarkdownPattern::ICON , $text , $icon ) === 1 )
        {
            throw new FileException( sprintf( '"%s" names the icon "%s" : this number is another media here. Put the icon in "%s".' , basename( $file ) , $icon[ 1 ] , self::ICONS ) ) ;
        }

        return $text ;
    }
}
