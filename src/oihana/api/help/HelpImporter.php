<?php

namespace oihana\api\help ;

use Closure ;
use InvalidArgumentException ;
use Throwable ;

use oihana\api\audience\AudienceRegister ;
use oihana\api\enums\MarkdownPattern ;
use oihana\api\exceptions\HelpMediaRefusedException ;
use oihana\api\exceptions\HelpRefusedException ;
use oihana\api\exceptions\InvalidFieldsException ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;
use oihana\arango\models\Documents ;
use oihana\enums\Char ;
use oihana\files\exceptions\DirectoryException ;
use oihana\files\exceptions\FileException ;
use oihana\medias\enums\MediaProvenance ;
use oihana\medias\exceptions\MediaRejectedException ;
use oihana\medias\MediaRecorder ;

use org\schema\constants\Schema ;

use xyz\oihana\schema\help\HelpGuide ;

use function oihana\api\helpers\help\helpSubjectNames ;
use function oihana\api\helpers\markdown\replaceMarkdownIcons ;
use function oihana\api\helpers\markdown\replaceMarkdownImages ;

/**
 * Brings the help guides of a folder ({@see HelpFolder}) in this installation : those another one wrote with {@see HelpExporter},
 * or those written by hand.
 *
 * | The guide                       | What happens                                                              |
 * |---------------------------------|---------------------------------------------------------------------------|
 * | is not here                     | it enters as a draft, after the guides of its subject                     |
 * | is here                         | it stays as it is                                                         |
 * | is here, and is to be replaced  | it receives a draft ; what is online, its subject, color and pages stay   |
 * | … and somebody is correcting it | it stays as it is : their work would be lost                              |
 * | cannot enter                    | it stays out, with the reason, and the others enter                       |
 *
 * Nothing is published, and nobody is the author of what enters. The texts pass the checks of the routes ({@see HelpInput}), the
 * images and the icons those of their catalogue ({@see MediaRecorder}) : every file of a guide is checked before the first one is
 * recorded, so that a guide refused leaves none behind. A file already in its catalogue is used again when the catalogue asks it.
 *
 * A guide kept for some readers never opens by itself : it stays out when one of its profiles or of its roles is not here, or when
 * several profiles have the name it tells, and enters without a reader when it names none. The readers of a guide already here stay.
 *
 * An import that stopped is run again : it takes what is missing.
 *
 * ```php
 * $importer = new HelpImporter( $guides , $subjects , $register , $input , $recorder , 'help' , 'icons' ) ;
 *
 * $importer->import( '/srv/api/backups/help' ) ;                // tells what would be, and writes nothing
 * $importer->import( '/srv/api/backups/help' , apply : true ) ;
 * ```
 *
 * @package oihana\api\help
 * @author  Marc Alcaraz
 */
final readonly class HelpImporter
{
    /**
     * Creates the importer.
     *
     * @param Documents          $guides    The model of the guides : {@see HelpGuide}.
     * @param Documents          $subjects  The model of the subjects. Each one has a `name`, the same in every installation.
     * @param HelpRegister       $register  What writes the guides. Those kept for some readers stay out when it has no `audience`.
     * @param HelpInput          $input     The checks of what the guides say. It has to take the images, when they have some.
     * @param MediaRecorder|null $recorder  The way in of the images ; `null` when the guides have none. The register then needs its
     *                                      media too.
     * @param string|null        $catalogue The key of the catalogue the images enter ; needed with `$recorder`.
     * @param string|null        $icons     The key of the catalogue the icons among the words enter ; `null` when a guide that shows one
     *                                      stays out. It needs `$recorder`, and guides that hold their icons
     *                                      ({@see HelpMedias::showsIcons()}).
     *
     * @throws InvalidArgumentException When the way in of the images comes without their catalogue, or without the media of the
     *                                  register, or when the catalogue of the icons comes without what it needs.
     */
    public function __construct
    (
        private Documents      $guides ,
        private Documents      $subjects ,
        private HelpRegister   $register ,
        private HelpInput      $input ,
        private ?MediaRecorder $recorder  = null ,
        private ?string        $catalogue = null ,
        private ?string        $icons     = null
    )
    {
        if( $recorder !== null && ( $catalogue === null || $register->medias === null ) )
        {
            throw new InvalidArgumentException( 'The import of the help guides needs the catalogue of their images, and a register that has the media.' ) ;
        }

        if( $icons !== null && ( $recorder === null || !$register->medias->showsIcons() ) )
        {
            throw new InvalidArgumentException( 'The import of the icons of the help guides needs their way in, and guides that hold their icons.' ) ;
        }
    }

    /**
     * The address of an image that is not recorded yet, for the checks of the text.
     */
    private const string PENDING = '/medias/0' ;

    /**
     * The key of an icon that is not recorded yet, for the checks of the text.
     */
    private const string PENDING_ICON = '0' ;

    /**
     * What is read of a guide already here.
     */
    private const array GUIDE_FIELDS =
    [
        HelpGuide::ABOUT      => Filter::DEFAULT ,
        HelpGuide::COLOR      => Filter::DEFAULT ,
        HelpGuide::DRAFT      => Filter::DEFAULT ,
        HelpGuide::PLACES     => Filter::DEFAULT ,
        HelpGuide::PROFILES   => Filter::DEFAULT ,
        HelpGuide::RESTRICTED => Filter::DEFAULT ,
        HelpGuide::ROLES      => Filter::DEFAULT ,
        HelpGuide::USERS      => Filter::DEFAULT ,
        Schema::_KEY          => Filter::DEFAULT ,
        Schema::TEXT          => Filter::DEFAULT ,
    ] ;

    /**
     * Brings the guides in, or tells what would be.
     *
     * @param string               $directory The path of the folder.
     * @param bool                 $apply     Whether it is written ; without it, everything is checked and nothing changes.
     * @param bool                 $replace   Whether a guide already here receives a new draft.
     * @param Closure():void|null  $starts    Called once the folder is read, before the first guide is written.
     *
     * @return HelpImport
     *
     * @throws DirectoryException       When the folder is not there, or cannot be read.
     * @throws InvalidArgumentException When it holds no guide.
     * @throws Throwable                When the base or the storage cannot be read or written : the guides already brought in stay.
     */
    public function import( string $directory , bool $apply = false , bool $replace = false , ?Closure $starts = null ) :HelpImport
    {
        $folder = new HelpFolder( $directory ) ;
        $names  = $folder->names() ;

        if( $names === [] )
        {
            throw new InvalidArgumentException( sprintf( '"%s" holds no guide.' , $directory ) ) ;
        }

        $here     = $this->here() ;
        $subjects = helpSubjectNames( $this->subjects ) ;
        $audience = $this->register->audience ;
        $readers  = [ HelpGuide::PROFILES => $audience?->profileNames() ?? [] , HelpGuide::ROLES => $audience?->roleNames() ?? [] ] ;
        $outcomes = array_fill_keys( $names , null ) ; // they are written in the order of their subject, and told in this one
        $entering = [] ;

        foreach( $names as $name )
        {
            $guide = $here[ $name ] ?? null ;

            if( $guide !== null && ( !$replace || ( $guide->{ HelpGuide::DRAFT } ?? null ) !== null ) )
            {
                $outcomes[ $name ] = new HelpImportGuide( $replace ? HelpImportOutcome::DRAFTED : HelpImportOutcome::PRESENT ) ;
                continue ;
            }

            try
            {
                $entering[] = $folder->read( $name ) ;
            }
            catch( DirectoryException | FileException $exception )
            {
                $outcomes[ $name ] = self::refused( $exception ) ;
            }
        }

        usort( $entering , self::compare( ... ) ) ;

        if( $apply && $starts !== null )
        {
            $starts() ;
        }

        $bytes = [] ; // what the files that would enter weigh, by catalogue, then by their content

        foreach( $entering as $guide )
        {
            try
            {
                $outcomes[ $guide->name ] = $this->enter( $folder , $guide , $here[ $guide->name ] ?? null , $subjects , $readers , $apply , $bytes ) ;
            }
            catch( FileException | HelpMediaRefusedException | HelpRefusedException | InvalidFieldsException | MediaRejectedException $exception )
            {
                $outcomes[ $guide->name ] = self::refused( $exception ) ;
            }
        }

        return new HelpImport( $apply , array_filter( $outcomes ) ) ;
    }

    /**
     * Returns the catalogue the images or the icons enter.
     *
     * @param string $kind {@see HelpFolder::IMAGES} or {@see HelpFolder::ICONS}.
     *
     * @return string|null Null when the guides take none here.
     */
    private function catalogueOf( string $kind ) :?string
    {
        return $kind === HelpFolder::ICONS ? $this->icons : $this->catalogue ;
    }

    /**
     * Checks the images or the icons of a guide. None is recorded.
     *
     * @param string                            $kind   {@see HelpFolder::IMAGES} or {@see HelpFolder::ICONS}.
     * @param HelpFolder                        $folder The folder.
     * @param HelpFolderGuide                   $guide  The guide.
     * @param object|null                       $here   The guide already here, if any : what it shows online stays linked to it.
     * @param array<string, array<string, int>> $bytes  What the files that would enter weigh, by catalogue, then by their content.
     *
     * @return array<string, array<string, int>> The same, with the files of this guide.
     *
     * @throws FileException          When a file cannot be read or is refused.
     * @throws MediaRejectedException When the guides hold no such media.
     * @throws Throwable              When the base or the storage cannot be read.
     */
    private function checkFiles( string $kind , HelpFolder $folder , HelpFolderGuide $guide , ?object $here , array $bytes ) :array
    {
        $isIcon    = $kind === HelpFolder::ICONS ;
        $word      = $isIcon ? 'icon' : 'image' ;
        $files     = $isIcon ? $guide->icons() : $guide->images() ;
        $catalogue = $this->catalogueOf( $kind ) ;

        if( $files === [] )
        {
            return $bytes ;
        }

        if( $this->recorder === null || $catalogue === null )
        {
            throw new FileException( sprintf( 'The guides take no %s here.' , $word ) ) ;
        }

        $online = $here->{ Schema::TEXT } ?? null ;
        $shown  = array_fill_keys( $isIcon ? HelpMedias::iconsOf( $online ) : HelpMedias::keysOf( $online ) , true ) ;

        foreach( $files as $file )
        {
            $entering = array_sum( $bytes[ $catalogue ] ?? [] ) ;
            $stored   = array_sum( array_map( array_sum( ... ) , $bytes ) ) ;

            try
            {
                $entry = $this->recorder->check( $catalogue , self::path( $kind , $folder , $guide->name , $file ) , $file , entering : $entering , stored : $stored ) ;
            }
            catch( MediaRejectedException $exception )
            {
                throw new FileException( sprintf( 'The %s "%s" is refused : %s' , $word , $file , $exception->getMessage() ) , previous : $exception ) ;
            }

            $key = $entry->existing === null ? null : self::keyOf( $entry->existing ) ;

            if( $key === null )
            {
                $bytes[ $catalogue ][ $entry->sha256 ] = $entry->size ;
            }

            $shown[ $key ?? $entry->sha256 ] = true ;
        }

        $max = $this->register->medias?->max( $isIcon ? HelpMedias::ICONS : HelpGuide::MEDIAS ) ?? 0 ;

        if( count( $shown ) > $max )
        {
            throw new FileException( sprintf( 'It would show %1$d %2$s, those that are online among them : a guide shows %3$d at most.' , count( $shown ) , $kind , $max ) ) ;
        }

        return $bytes ;
    }

    /**
     * Sorts the guides as they are in their installation : by subject, then by their place in it. A guide that tells no place comes
     * last.
     *
     * @param HelpFolderGuide $a A guide.
     * @param HelpFolderGuide $b Another one.
     *
     * @return int
     */
    private static function compare( HelpFolderGuide $a , HelpFolderGuide $b ) :int
    {
        $place = static function( HelpFolderGuide $guide ) :array
        {
            $about    = $guide->fields[ HelpGuide::ABOUT ] ?? null ;
            $position = $guide->fields[ Schema::POSITION ] ?? null ;

            return [ is_string( $about ) ? $about : Char::EMPTY , is_int( $position ) ? $position : PHP_INT_MAX , $guide->name ] ;
        } ;

        return $place( $a ) <=> $place( $b ) ;
    }

    /**
     * Names what belongs to a guide already here and is not as in the folder.
     *
     * @param object                                  $here     The guide already here.
     * @param array<string, mixed>                    $fields   What the folder tells.
     * @param array<array-key, string>                $subjects The names of the subjects, by key.
     * @param array<string, array<array-key, string>> $readers  The names of the profiles and of the roles, by field, then by key.
     *
     * @return list<string> The names of the fields.
     */
    private static function different( object $here , array $fields , array $subjects , array $readers ) :array
    {
        $about = $here->{ HelpGuide::ABOUT } ?? null ;

        $others = static function( string $field ) use ( $here , $fields , $readers ) :bool
        {
            $held = array_values( array_intersect_key( $readers[ $field ] , array_flip( self::texts( $here->{ $field } ?? null ) ) ) ) ;
            $told = array_values( array_unique( self::texts( $fields[ $field ] ?? null ) ) ) ;

            sort( $held ) ;
            sort( $told ) ;

            return $held !== $told ;
        } ;

        $different =
        [
            HelpGuide::ABOUT      => ( is_string( $about ) ? $subjects[ $about ] ?? null : null ) !== ( $fields[ HelpGuide::ABOUT ] ?? null ) ,
            HelpGuide::COLOR      => ( $here->{ HelpGuide::COLOR } ?? null ) !== ( $fields[ HelpGuide::COLOR ] ?? null ) ,
            HelpGuide::PLACES     => (array) ( $here->{ HelpGuide::PLACES } ?? [] ) !== (array) ( $fields[ HelpGuide::PLACES ] ?? [] ) ,
            HelpGuide::RESTRICTED => AudienceRegister::isRestricted( $here ) !== AudienceRegister::isRestricted( (object) $fields ) ,
            HelpGuide::PROFILES   => $others( HelpGuide::PROFILES ) ,
            HelpGuide::ROLES      => $others( HelpGuide::ROLES ) ,
        ] ;

        return array_keys( array_filter( $different ) ) ;
    }

    /**
     * Brings a guide in, or gives a new draft to the one already here.
     *
     * @param HelpFolder                              $folder   The folder.
     * @param HelpFolderGuide                         $guide    The guide.
     * @param object|null                             $here     The guide already here, if any : it has no draft.
     * @param array<array-key, string>                $subjects The names of the subjects, by key.
     * @param array<string, array<array-key, string>> $readers  The names of the profiles and of the roles, by field, then by key.
     * @param bool                                    $apply    Whether it is written.
     * @param array<string, array<string, int>>       $bytes    What the files that would enter weigh, by catalogue, then by their
     *                                                          content : those of this guide are added.
     *
     * @return HelpImportGuide
     *
     * @throws FileException             When its subject, one of its profiles or one of its roles is not here, or when an image or an
     *                                   icon cannot be read or is refused.
     * @throws HelpMediaRefusedException When it cannot show an image or an icon.
     * @throws HelpRefusedException      When somebody wrote it meanwhile.
     * @throws InvalidFieldsException    When something it tells is refused.
     * @throws Throwable                 When the base or the storage cannot be read or written.
     */
    private function enter( HelpFolder $folder , HelpFolderGuide $guide , ?object $here , array $subjects , array $readers , bool $apply , array &$bytes ) :HelpImportGuide
    {
        $unread  = false ;
        $icons   = $guide->icons() ;
        $images  = $guide->images() ;
        $content = array_intersect_key( $guide->fields , array_flip( HelpRegister::CONTENT_FIELDS ) ) ;
        $pending = self::shows( $guide , array_fill_keys( $images , self::PENDING ) , array_fill_keys( $icons , self::PENDING_ICON ) ) ;

        $closed  = $here === null && AudienceRegister::isRestricted( (object) $guide->fields ) ;

        if( $here === null )
        {
            $fields = $this->input->creation( [ ...self::withReaders( $guide->fields ) , ...$pending , Schema::NAME => $guide->name ] ) ;
            $name   = $fields[ HelpGuide::ABOUT ] ;
            $about  = array_search( $name , $subjects , true ) ;

            if( $about === false )
            {
                throw new FileException( sprintf( 'The subject "%s" is not here.' , is_string( $name ) ? $name : Char::EMPTY ) ) ;
            }

            if( $closed )
            {
                $profiles = $this->keysOf( HelpGuide::PROFILES , self::texts( $fields[ HelpGuide::PROFILES ] ?? null ) , $readers ) ;
                $roles    = $this->keysOf( HelpGuide::ROLES    , self::texts( $fields[ HelpGuide::ROLES    ] ?? null ) , $readers ) ;
                $fields   = [ ...$fields , HelpGuide::ROLES => $roles , HelpGuide::USERS => [] ] ;
                $fields   = $profiles === [] ? $fields : [ ...$fields , HelpGuide::PROFILES => $profiles ] ;
                $unread   = $profiles === [] && $roles === [] ;
            }

            unset( $fields[ Schema::NAME ] , $fields[ Schema::POSITION ] ) ; // it comes after the guides that are here
        }
        else
        {
            $fields = $this->input->draft( [ ...$content , ...$pending ] ) ;
            $fields = [ ...array_fill_keys( HelpRegister::CONTENT_FIELDS , null ) , ...$fields ] ; // what the folder does not say goes
            $about  = null ;
        }

        $weighed = $this->checkFiles( HelpFolder::IMAGES , $folder , $guide , $here , $apply ? [] : $bytes ) ;
        $weighed = $this->checkFiles( HelpFolder::ICONS  , $folder , $guide , $here , $weighed ) ;

        if( $apply )
        {
            $addresses = array_map( static fn( string $key ) :string => '/medias/' . $key , $this->record( HelpFolder::IMAGES , $folder , $guide->name , $images ) ) ;
            $keys      = $this->record( HelpFolder::ICONS , $folder , $guide->name , $icons ) ;
            $fields    = [ ...$fields , ...self::shows( $guide , $addresses , $keys ) ] ;

            if( $here === null )
            {
                $this->register->create( $guide->name , [ ...$fields , HelpGuide::ABOUT => (string) $about ] , null , closed : $closed ) ;
            }
            else
            {
                $this->register->write( $guide->name , $fields , null , null ) ;
            }
        }
        else
        {
            $bytes = $weighed ;
        }

        return new HelpImportGuide
        (
            $here === null ? HelpImportOutcome::CREATED : HelpImportOutcome::REPLACED ,
            array_keys( $guide->texts() ) ,
            count( $images ) ,
            $here === null ? [] : self::different( $here , $guide->fields , $subjects , $readers ) ,
            icons  : count( $icons ) ,
            closed : $unread
        ) ;
    }

    /**
     * Reads the guides already here.
     *
     * @return array<array-key, object> By short name.
     *
     * @throws Throwable When the base cannot be read.
     */
    private function here() :array
    {
        $guides = [] ;

        /** @var list<object> $list */
        $list = $this->guides->list( [ Arango::QUERY_FIELDS => self::GUIDE_FIELDS ] ) ;

        foreach( $list as $guide )
        {
            $guides[ self::keyOf( $guide ) ] = $guide ;
        }

        return $guides ;
    }

    /**
     * Returns the key of a document.
     *
     * @param mixed $document The document, as the base gives it.
     *
     * @return string
     */
    private static function keyOf( mixed $document ) :string
    {
        $key = is_object( $document ) ? $document->{ Schema::_KEY } ?? null : null ;

        return is_scalar( $key ) ? (string) $key : Char::EMPTY ;
    }

    /**
     * Returns the keys of the profiles or of the roles that read a guide.
     *
     * @param string                                  $field   The field that names them.
     * @param list<string>                            $names   Their names.
     * @param array<string, array<array-key, string>> $readers The names of those that are here, by field, then by key.
     *
     * @return list<string> Empty when it names none.
     *
     * @throws FileException When one of them is not here, when several have its name, or when every guide is for everybody here : it
     *                       would open.
     */
    private function keysOf( string $field , array $names , array $readers ) :array
    {
        if( $this->register->audience === null )
        {
            throw new FileException( 'It is kept for some readers, and every guide is for everybody here.' ) ;
        }

        $here    = $readers[ $field ] ;
        $missing = array_diff( $names , $here ) ;

        if( $missing !== [] )
        {
            throw new FileException( sprintf( 'It is kept for %s that are not here : "%s".' , $field , implode( '", "' , $missing ) ) ) ;
        }

        $shared = array_intersect( $names , AudienceRegister::sharedNames( $here ) ) ;

        if( $shared !== [] )
        {
            throw new FileException( sprintf( 'It is kept for %s whose name several have here : "%s".' , $field , implode( '", "' , $shared ) ) ) ;
        }

        return array_map( strval( ... ) , array_keys( array_intersect( $here , $names ) ) ) ;
    }

    /**
     * Returns the path of an image or of an icon in the folder.
     *
     * @param string     $kind   {@see HelpFolder::IMAGES} or {@see HelpFolder::ICONS}.
     * @param HelpFolder $folder The folder.
     * @param string     $guide  The short name of the guide.
     * @param string     $file   The name of the file.
     *
     * @return string
     *
     * @throws FileException When the guide has no such name.
     */
    private static function path( string $kind , HelpFolder $folder , string $guide , string $file ) :string
    {
        return $kind === HelpFolder::ICONS ? $folder->icon( $guide , $file ) : $folder->image( $guide , $file ) ;
    }

    /**
     * Records the images or the icons of a guide.
     *
     * @param string       $kind   {@see HelpFolder::IMAGES} or {@see HelpFolder::ICONS}.
     * @param HelpFolder   $folder The folder.
     * @param string       $guide  The short name of the guide.
     * @param list<string> $files  The names of their files. They were checked.
     *
     * @return array<string, string> Their keys in the media library, by the names of their files.
     *
     * @throws Throwable When the base or the storage cannot be written.
     */
    private function record( string $kind , HelpFolder $folder , string $guide , array $files ) :array
    {
        $keys = [] ;

        foreach( $files as $file )
        {
            $media = $this->recorder?->record
            (
                catalogue  : (string) $this->catalogueOf( $kind ) ,
                file       : self::path( $kind , $folder , $guide , $file ) ,
                provenance : MediaProvenance::UPLOADED ,
                fields     : [ Schema::NAME => $file ] ,
                filename   : $file ,
                examined   : true // by the check
            ) ;

            $keys[ $file ] = self::keyOf( $media ) ;
        }

        return $keys ;
    }

    /**
     * Returns the account of a guide that stays out.
     *
     * @param Throwable $exception What refuses it.
     *
     * @return HelpImportGuide
     */
    private static function refused( Throwable $exception ) :HelpImportGuide
    {
        return new HelpImportGuide( HelpImportOutcome::REFUSED , reason : $exception->getMessage() ) ;
    }

    /**
     * Returns the texts of a guide, with other addresses for its images and the keys of its icons.
     *
     * @param HelpFolderGuide       $guide     The guide.
     * @param array<string, string> $addresses The addresses of the images, by the names of their files.
     * @param array<string, string> $keys      The keys of the icons, by the names of their files.
     *
     * @return array<string, array<string, string>> The field of its texts ; empty when it has none.
     */
    private static function shows( HelpFolderGuide $guide , array $addresses , array $keys ) :array
    {
        $shows = static fn( string $text ) :string => replaceMarkdownIcons
        (
            replaceMarkdownImages( $text , MarkdownPattern::FILE , $addresses ) ,
            MarkdownPattern::ICON_FILE ,
            $keys
        ) ;

        $texts = array_map( $shows , $guide->texts() ) ;

        return $texts === [] ? [] : [ Schema::TEXT => $texts ] ;
    }

    /**
     * Returns the texts of a list, whatever else it holds.
     *
     * @param mixed $list The list.
     *
     * @return list<string>
     */
    private static function texts( mixed $list ) :array
    {
        return array_values( array_filter( (array) $list , is_string( ... ) ) ) ;
    }

    /**
     * Returns what the folder tells of a guide, as the checks of a request take its readers.
     *
     * @param array<string, mixed> $fields What the folder tells.
     *
     * @return array<string, mixed>
     *
     * @throws FileException When it does not tell clearly whether the guide is kept for some readers.
     */
    private static function withReaders( array $fields ) :array
    {
        $restricted = $fields[ HelpGuide::RESTRICTED ] ?? null ;
        $profiles   = $fields[ HelpGuide::PROFILES   ] ?? [] ;
        $roles      = $fields[ HelpGuide::ROLES      ] ?? [] ;
        $named      = $profiles !== [] || $roles !== [] ;

        if( ( $restricted !== null && !is_bool( $restricted ) ) || ( $restricted === false && $named ) )
        {
            throw new FileException( 'It must say "restricted = true" when it is kept for some readers, and name no profile and no role otherwise.' ) ;
        }

        // The register alone writes whether it is restricted.
        unset( $fields[ HelpGuide::PROFILES ] , $fields[ HelpGuide::RESTRICTED ] , $fields[ HelpGuide::ROLES ] ) ;

        if( $named )
        {
            $fields = [ ...$fields , HelpGuide::ROLES => $roles , HelpGuide::USERS => [] ] ;
        }

        return $profiles === [] ? $fields : [ ...$fields , HelpGuide::PROFILES => $profiles ] ;
    }
}
