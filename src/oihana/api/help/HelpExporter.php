<?php

namespace oihana\api\help ;

use Generator ;
use InvalidArgumentException ;
use Throwable ;

use oihana\api\audience\AudienceRegister ;
use oihana\api\enums\MarkdownPattern ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;
use oihana\arango\models\Documents ;
use oihana\enums\Char ;
use oihana\files\exceptions\FileException ;
use oihana\medias\enums\MediaProp ;
use oihana\medias\Storages ;

use org\schema\constants\Schema ;

use xyz\oihana\schema\enumerations\HelpGuideStatus ;
use xyz\oihana\schema\help\HelpGuide ;

use function oihana\api\helpers\help\helpSubjectNames ;
use function oihana\api\helpers\markdown\replaceMarkdownIcons ;
use function oihana\api\helpers\markdown\replaceMarkdownImages ;
use function oihana\core\strings\slugify ;
use function oihana\files\deleteDirectory ;
use function oihana\medias\helpers\mediaFileName ;

/**
 * Writes the help guides in a folder ({@see HelpFolder}), to bring them in another installation.
 *
 * What changes from an installation to another is told otherwise : the subject, the profiles and the roles that read a guide by their
 * names, the images and the icons among the words by their files.
 *
 * The people a guide is kept for are not written : they are others elsewhere. The guide says that it is restricted, so that it never opens
 * by itself, and how many people stay behind is told.
 *
 * | The guide                | What is written                                              |
 * |--------------------------|--------------------------------------------------------------|
 * | online                   | what is online : its draft, if any, stays behind and is told |
 * | offline, with a draft    | its draft                                                    |
 * | offline, without a draft | what was online                                              |
 *
 * Its author, its dates, its former contents and its own icon are not written. This icon travels with its catalogue, by the export of
 * the media library.
 *
 * ```php
 * $exporter = new HelpExporter( $guides , $subjects , $medias , $storages ) ;
 *
 * $export = $exporter->export( '/srv/api/backups/help' ) ;
 *
 * $export->guides  ; // [ 'from-basket-to-quote' => 2 ]
 * $export->refused ; // [ 'send-a-file' => 'The image /medias/100042 is gone.' ]
 * ```
 *
 * @package oihana\api\help
 * @author  Marc Alcaraz
 */
final readonly class HelpExporter
{
    /**
     * Creates the exporter.
     *
     * @param Documents             $guides   The model of the guides : {@see HelpGuide}.
     * @param Documents             $subjects The model of the subjects. Each one has a `name`, the same in every installation.
     * @param HelpMedias|null       $medias   The media the contents name ; `null` when they name none.
     * @param Storages|null         $storages Where the files of the media are ; needed with `$medias`.
     * @param AudienceRegister|null $audience Who reads the guides ; `null` when each one is for everybody. One that is not is left out.
     *
     * @throws InvalidArgumentException When the media come without their storages.
     */
    public function __construct
    (
        private Documents         $guides ,
        private Documents         $subjects ,
        private ?HelpMedias       $medias   = null ,
        private ?Storages         $storages = null ,
        private ?AudienceRegister $audience = null
    )
    {
        if( $medias !== null && $storages === null )
        {
            throw new InvalidArgumentException( 'The export of the help guides needs the storages of their media.' ) ;
        }
    }

    /**
     * The bytes read at once from a file.
     */
    private const int CHUNK = 65536 ;

    /**
     * An icon, for the reasons of a refusal. It also names the file of one that has no name.
     */
    private const string ICON = 'icon' ;

    /**
     * An image, for the reasons of a refusal.
     */
    private const string IMAGE = 'image' ;

    /**
     * What is read of a guide, as it is stored.
     */
    private const array GUIDE_FIELDS =
    [
        HelpGuide::ABOUT       => Filter::DEFAULT ,
        HelpGuide::COLOR       => Filter::DEFAULT ,
        HelpGuide::DRAFT       => Filter::DEFAULT ,
        HelpGuide::PLACES      => Filter::DEFAULT ,
        HelpGuide::PROFILES    => Filter::DEFAULT ,
        HelpGuide::RESTRICTED  => Filter::DEFAULT ,
        HelpGuide::ROLES       => Filter::DEFAULT ,
        HelpGuide::STATUS      => Filter::DEFAULT ,
        HelpGuide::USERS       => Filter::DEFAULT ,
        Schema::_KEY           => Filter::DEFAULT ,
        Schema::ALTERNATE_NAME => Filter::DEFAULT ,
        Schema::DESCRIPTION    => Filter::DEFAULT ,
        Schema::KEYWORDS       => Filter::DEFAULT ,
        Schema::POSITION       => Filter::DEFAULT ,
        Schema::TEXT           => Filter::DEFAULT ,
    ] ;

    /**
     * Writes the guides in a new folder.
     *
     * A guide that cannot be written whole is left out and told : its subject, one of its images or of its icons is gone, or its text
     * names a media otherwise. The others are written.
     *
     * @param string       $directory The path of the folder : nothing may be there.
     * @param list<string> $names     The short names of the guides to write ; none for all of them.
     *
     * @return HelpExport What is written, and what is not. No folder is made when no guide is written.
     *
     * @throws InvalidArgumentException When something is already there, or when a guide that is asked does not exist.
     * @throws Throwable                When the base or a file cannot be read, or when the folder cannot be written : what was written
     *                                  of it is removed.
     */
    public function export( string $directory , array $names = [] ) :HelpExport
    {
        if( $directory === Char::EMPTY || file_exists( $directory ) || is_link( $directory ) )
        {
            throw new InvalidArgumentException( sprintf( '"%s" is already there : name another folder.' , $directory ) ) ;
        }

        $guides   = $this->read( $names ) ;
        $subjects = helpSubjectNames( $this->subjects ) ;
        $profiles = $this->audience?->profileNames() ?? [] ;
        $roles    = $this->audience?->roleNames() ?? [] ;
        $folder   = new HelpFolder( $directory ) ;
        $written  = [] ;
        $drafts   = [] ;
        $refused  = [] ;
        $counts   = [] ;
        $people   = [] ;

        try
        {
            foreach( $guides as $name => $guide )
            {
                $draft  = $guide->{ HelpGuide::DRAFT } ?? null ;
                $online = ( $guide->{ HelpGuide::STATUS } ?? null ) === HelpGuideStatus::PUBLISHED ;

                try
                {
                    [ $fields , $images , $icons ] = $this->told( $guide , $online || $draft === null ? $guide : (object) $draft , $subjects , $profiles , $roles ) ;
                }
                catch( FileException $exception )
                {
                    $refused[ $name ] = $exception->getMessage() ;
                    continue ;
                }

                $folder->write( new HelpFolderGuide( $name , $fields ) , $images , $icons ) ;

                $written[ $name ] = count( $images ) ;
                $counts [ $name ] = count( $icons  ) ;
                $people [ $name ] = count( (array) ( $guide->{ HelpGuide::USERS } ?? [] ) ) ;

                if( $online && $draft !== null )
                {
                    $drafts[] = $name ;
                }
            }
        }
        catch( Throwable $exception )
        {
            if( is_dir( $directory ) )
            {
                deleteDirectory( $directory ) ; // it was not there before
            }

            throw $exception ;
        }

        return new HelpExport( $directory , $written , $drafts , $refused , $counts , array_filter( $people ) ) ;
    }

    /**
     * Returns the values of a field by language, without the languages where nothing is written.
     *
     * @param mixed $values The values.
     *
     * @return array<string, mixed> In the order of the languages : two exports of a guide are the same.
     */
    private static function byLanguage( mixed $values ) :array
    {
        $kept = [] ;

        foreach( (array) $values as $language => $value )
        {
            if( $value !== null && $value !== Char::EMPTY && $value !== [] )
            {
                $kept[ (string) $language ] = $value ;
            }
        }

        ksort( $kept ) ;

        return $kept ;
    }

    /**
     * Returns the descriptions of the images some texts show.
     *
     * @param array<string, mixed> $texts The texts, by language.
     *
     * @return array<array-key, string> The first description of each image, by its key, in the order of the texts.
     */
    private static function descriptions( array $texts ) :array
    {
        $descriptions = [] ;

        foreach( $texts as $text )
        {
            preg_match_all( MarkdownPattern::MEDIA , is_string( $text ) ? $text : Char::EMPTY , $images , PREG_SET_ORDER ) ;

            foreach( $images as [ $image , $key ] )
            {
                $descriptions[ $key ] ??= substr( $image , 2 , (int) strpos( $image , '](' ) - 2 ) ;
            }
        }

        return $descriptions ;
    }

    /**
     * Finds the images or the icons some texts show, and gives each one a file.
     *
     * @param string                   $kind         {@see self::IMAGE} or {@see self::ICON}.
     * @param array<array-key, string> $descriptions The description of each one, by its key.
     *
     * @return array{array<array-key, string>, array<string, iterable<string>>} The name of the file of each one, by its key, then the
     *                                                                         contents of the files, by their names.
     *
     * @throws FileException When one of them or its file is gone.
     * @throws Throwable     When the base or the storage cannot be read.
     */
    private function files( string $kind , array $descriptions ) :array
    {
        $files    = [] ; // the name of each file, by its content : an image sent twice is written once
        $names    = [] ;
        $contents = [] ;

        foreach( $descriptions as $key => $description )
        {
            $key     = (string) $key ;
            $media   = $this->medias?->find( $key ) ?? throw new FileException( sprintf( 'The %s /medias/%s is gone.' , $kind , $key ) ) ;
            $sha256  = self::text( $media , Schema::SHA256 ) ;
            $storage = $this->storages?->get( self::text( $media , MediaProp::STORAGE ) ) ;

            if( $storage === null || $sha256 === Char::EMPTY || !$storage->has( $sha256 ) )
            {
                throw new FileException( sprintf( 'The file of the %s /medias/%s is missing.' , $kind , $key ) ) ;
            }

            $files[ $sha256 ] ??= self::fileName( $media , $description , $key , $files ) ;

            $contents[ $files[ $sha256 ] ] ??= self::pieces( static fn() :mixed => $storage->open( $sha256 ) ) ;
            $names[ $key ]                   = $files[ $sha256 ] ;
        }

        return [ $names , $contents ] ;
    }

    /**
     * Returns the name of the file of an image : its own, or its description when it has none, written so that a Markdown text can
     * name it.
     *
     * @param object                   $media       The image.
     * @param string                   $description Its description.
     * @param string                   $key         Its key, when nothing else can name a file.
     * @param array<array-key, string> $taken       The names already given.
     *
     * @return string
     */
    private static function fileName( object $media , string $description , string $key , array $taken ) :string
    {
        $file      = mediaFileName( self::text( $media , Schema::ENCODING_FORMAT ) , self::text( $media , Schema::NAME ) , $description ) ;
        $extension = strtolower( pathinfo( $file , PATHINFO_EXTENSION ) ) ;
        $extension = $extension === Char::EMPTY ? Char::EMPTY : Char::DOT . $extension ;
        $slug      = slugify( pathinfo( $file , PATHINFO_FILENAME ) ) ;
        $slug      = $slug === Char::EMPTY ? $key : $slug ;
        $name      = $slug . $extension ;

        for( $number = 2 ; in_array( $name , $taken , true ) ; $number++ )
        {
            $name = $slug . Char::HYPHEN . $number . $extension ;
        }

        return $name ;
    }

    /**
     * Reads a file piece by piece. It is opened when the first piece is asked.
     *
     * @param callable():mixed $open Opens the file.
     *
     * @return Generator<int, string>
     *
     * @throws FileException When it cannot be read to its end.
     */
    private static function pieces( callable $open ) :Generator
    {
        $stream = $open() ;

        if( !is_resource( $stream ) )
        {
            throw new FileException( 'The file of an image cannot be opened.' ) ;
        }

        try
        {
            while( !feof( $stream ) )
            {
                $piece = fread( $stream , self::CHUNK ) ;

                yield $piece === false ? throw new FileException( 'The file of an image cannot be read.' ) : $piece ;
            }
        }
        finally
        {
            fclose( $stream ) ;
        }
    }

    /**
     * Reads the guides.
     *
     * @param list<string> $names The short names asked ; none for all of them.
     *
     * @return array<string, object> By short name, in alphabetical order.
     *
     * @throws InvalidArgumentException When one of them does not exist.
     * @throws Throwable                When the base cannot be read.
     */
    private function read( array $names ) :array
    {
        $guides = [] ;

        /** @var list<object> $list */
        $list = $this->guides->list( [ Arango::QUERY_FIELDS => self::GUIDE_FIELDS ] ) ;

        foreach( $list as $guide )
        {
            $guides[ self::text( $guide , Schema::_KEY ) ] = $guide ;
        }

        $missing = array_diff( $names , array_keys( $guides ) ) ;

        if( $missing !== [] )
        {
            throw new InvalidArgumentException( sprintf( 'There is no guide "%s".' , implode( '", "' , $missing ) ) ) ;
        }

        ksort( $guides ) ;

        return $names === [] ? $guides : array_intersect_key( $guides , array_flip( $names ) ) ;
    }

    /**
     * Returns a field that is a text.
     *
     * @param object $document The document.
     * @param string $field    The name of the field.
     *
     * @return string Empty when it is missing.
     */
    private static function text( object $document , string $field ) :string
    {
        $value = $document->{ $field } ?? null ;

        return is_scalar( $value ) ? (string) $value : Char::EMPTY ;
    }

    /**
     * Returns the names of the profiles or of the roles a guide is for. One that is gone gives nothing to anybody : it is left out, and
     * the guide stays restricted.
     *
     * @param object                   $guide The guide.
     * @param string                   $field The field that holds their keys.
     * @param array<array-key, string> $names Their names, by key.
     *
     * @return list<string> Sorted : two exports of a guide are the same.
     */
    private static function readersOf( object $guide , string $field , array $names ) :array
    {
        $readers = array_intersect_key( $names , array_flip( array_filter( (array) ( $guide->{ $field } ?? [] ) , is_string( ... ) ) ) ) ;

        sort( $readers ) ;

        return $readers ;
    }

    /**
     * Returns what the folder tells of a guide.
     *
     * @param object                   $guide    The guide.
     * @param object                   $content  What it says : itself, or its draft.
     * @param array<array-key, string> $subjects The names of the subjects, by key.
     * @param array<array-key, string> $profiles The names of the profiles, by key.
     * @param array<array-key, string> $roles    The names of the roles, by key.
     *
     * @return array{array<string, mixed>, array<string, iterable<string>>, array<string, iterable<string>>} Its fields, then the
     *         contents of its images and those of its icons, by the names of their files.
     *
     * @throws FileException When it cannot be written whole.
     * @throws Throwable     When the base or the storage cannot be read.
     */
    private function told( object $guide , object $content , array $subjects , array $profiles , array $roles ) :array
    {
        $subject = $subjects[ self::text( $guide , HelpGuide::ABOUT ) ] ?? Char::EMPTY ;

        if( $subject === Char::EMPTY )
        {
            throw new FileException( 'Its subject is gone.' ) ;
        }

        $restricted = AudienceRegister::isRestricted( $guide ) ;

        if( $restricted && $this->audience === null )
        {
            throw new FileException( 'It is kept for some readers, and they cannot be told here : it would be for everybody elsewhere.' ) ;
        }

        $chosen = self::readersOf( $guide , HelpGuide::PROFILES , $profiles ) ;
        $shared = array_intersect( $chosen , AudienceRegister::sharedNames( $profiles ) ) ;

        if( $shared !== [] )
        {
            throw new FileException( sprintf( 'It is kept for the profile "%s", and several have this name : nothing would tell which one.' , reset( $shared ) ) ) ;
        }

        $texts = self::byLanguage( $content->{ Schema::TEXT } ?? null ) ;

        $shown = HelpMedias::iconsOf( $texts ) ;

        if( $shown !== [] && $this->medias?->showsIcons() !== true )
        {
            throw new FileException( sprintf( 'Its text shows the icon %s, and the icons of the guides do not travel : this number is another media elsewhere.' , $shown[ 0 ] ) ) ;
        }

        [ $names , $images ] = $this->files( self::IMAGE , self::descriptions( $texts ) ) ;
        [ $marks , $icons  ] = $this->files( self::ICON  , array_fill_keys( $shown , self::ICON ) ) ;

        $addresses = array_map( static fn( string $name ) :string => HelpFolder::IMAGES . Char::SLASH . $name , $names ) ;

        foreach( $texts as $language => $text )
        {
            $text = replaceMarkdownImages( is_string( $text ) ? $text : Char::EMPTY , MarkdownPattern::MEDIA , $addresses ) ;

            $texts[ $language ] = replaceMarkdownIcons( $text , MarkdownPattern::ICON , $marks ) ;

            if( preg_match( MarkdownPattern::MEDIA_ADDRESS , $texts[ $language ] , $address ) === 1 )
            {
                throw new FileException( sprintf( 'Its text names %s otherwise than by an image : this number is another media elsewhere.' , $address[ 0 ] ) ) ;
            }
        }

        $fields =
        [
            HelpGuide::ABOUT       => $subject ,
            HelpGuide::COLOR       => $guide->{ HelpGuide::COLOR } ?? null ,
            Schema::POSITION       => $guide->{ Schema::POSITION } ?? null ,
            HelpGuide::PLACES      => array_values( (array) ( $guide->{ HelpGuide::PLACES } ?? [] ) ) ,
            HelpGuide::RESTRICTED  => $restricted ? true : null ,
            HelpGuide::PROFILES    => $chosen ,
            HelpGuide::ROLES       => self::readersOf( $guide , HelpGuide::ROLES , $roles ) ,
            Schema::ALTERNATE_NAME => self::byLanguage( $content->{ Schema::ALTERNATE_NAME } ?? null ) ,
            Schema::DESCRIPTION    => self::byLanguage( $content->{ Schema::DESCRIPTION    } ?? null ) ,
            Schema::KEYWORDS       => self::byLanguage( $content->{ Schema::KEYWORDS       } ?? null ) ,
            Schema::TEXT           => $texts ,
        ] ;

        return [ array_filter( $fields , static fn( mixed $value ) :bool => $value !== null && $value !== [] ) , $images , $icons ] ;
    }
}
