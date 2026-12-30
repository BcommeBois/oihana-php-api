<?php

namespace oihana\api\help ;

use Closure ;
use InvalidArgumentException ;
use Throwable ;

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
 * images those of their catalogue ({@see MediaRecorder}) : every image of a guide is checked before the first one is recorded, so
 * that a guide refused leaves none behind. An image already in the catalogue is used again when the catalogue asks it.
 *
 * An import that stopped is run again : it takes what is missing.
 *
 * ```php
 * $importer = new HelpImporter( $guides , $subjects , $register , $input , $recorder , 'help' ) ;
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
     * @param HelpRegister       $register  What writes the guides.
     * @param HelpInput          $input     The checks of what the guides say. It has to take the images, when they have some.
     * @param MediaRecorder|null $recorder  The way in of the images ; `null` when the guides have none. The register then needs its
     *                                      media too.
     * @param string|null        $catalogue The key of the catalogue the images enter ; needed with `$recorder`.
     *
     * @throws InvalidArgumentException When the way in of the images comes without their catalogue, or without the media of the
     *                                  register.
     */
    public function __construct
    (
        private Documents      $guides ,
        private Documents      $subjects ,
        private HelpRegister   $register ,
        private HelpInput      $input ,
        private ?MediaRecorder $recorder  = null ,
        private ?string        $catalogue = null
    )
    {
        if( $recorder !== null && ( $catalogue === null || $register->medias === null ) )
        {
            throw new InvalidArgumentException( 'The import of the help guides needs the catalogue of their images, and a register that has the media.' ) ;
        }
    }

    /**
     * The address of an image that is not recorded yet, for the checks of the text.
     */
    private const string PENDING = '/medias/0' ;

    /**
     * What is read of a guide already here.
     */
    private const array GUIDE_FIELDS =
    [
        HelpGuide::ABOUT  => Filter::DEFAULT ,
        HelpGuide::COLOR  => Filter::DEFAULT ,
        HelpGuide::DRAFT  => Filter::DEFAULT ,
        HelpGuide::PLACES => Filter::DEFAULT ,
        Schema::_KEY      => Filter::DEFAULT ,
        Schema::TEXT      => Filter::DEFAULT ,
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

        $bytes = [] ; // what the images that would enter weigh, by their content

        foreach( $entering as $guide )
        {
            try
            {
                $outcomes[ $guide->name ] = $this->enter( $folder , $guide , $here[ $guide->name ] ?? null , $subjects , $apply , $bytes ) ;
            }
            catch( FileException | HelpMediaRefusedException | HelpRefusedException | InvalidFieldsException | MediaRejectedException $exception )
            {
                $outcomes[ $guide->name ] = self::refused( $exception ) ;
            }
        }

        return new HelpImport( $apply , array_filter( $outcomes ) ) ;
    }

    /**
     * Checks the images of a guide. None is recorded.
     *
     * @param HelpFolder           $folder The folder.
     * @param HelpFolderGuide      $guide  The guide.
     * @param object|null          $here   The guide already here, if any : what it shows online stays linked to it.
     * @param array<string, int>   $bytes  What the images that would enter weigh, by their content.
     *
     * @return array<string, int> The same, with the images of this guide.
     *
     * @throws FileException          When an image cannot be read.
     * @throws MediaRejectedException When its catalogue refuses it.
     * @throws Throwable              When the base or the storage cannot be read.
     */
    private function checkImages( HelpFolder $folder , HelpFolderGuide $guide , ?object $here , array $bytes ) :array
    {
        $images = $guide->images() ;

        if( $images === [] )
        {
            return $bytes ;
        }

        if( $this->recorder === null || $this->catalogue === null )
        {
            throw new FileException( 'The guides take no image here.' ) ;
        }

        $shown = array_fill_keys( HelpMedias::keysOf( $here->{ Schema::TEXT } ?? null ) , true ) ;

        foreach( $images as $image )
        {
            $path  = $folder->image( $guide->name , $image ) ;
            $total = array_sum( $bytes ) ;

            try
            {
                $entry = $this->recorder->check( $this->catalogue , $path , $image , entering : $total , stored : $total ) ;
            }
            catch( MediaRejectedException $exception )
            {
                throw new FileException( sprintf( 'The image "%s" is refused : %s' , $image , $exception->getMessage() ) , previous : $exception ) ;
            }

            $key = $entry->existing === null ? null : self::keyOf( $entry->existing ) ;

            if( $key === null )
            {
                $bytes[ $entry->sha256 ] = $entry->size ;
            }

            $shown[ $key ?? $entry->sha256 ] = true ;
        }

        $max = $this->register->medias?->max() ?? 0 ;

        if( count( $shown ) > $max )
        {
            throw new FileException( sprintf( 'It would show %d images, those that are online among them : a guide shows %d at most.' , count( $shown ) , $max ) ) ;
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
     * @param object                   $here     The guide already here.
     * @param array<string, mixed>     $fields   What the folder tells.
     * @param array<array-key, string> $subjects The names of the subjects, by key.
     *
     * @return list<string> The names of the fields.
     */
    private static function different( object $here , array $fields , array $subjects ) :array
    {
        $about = $here->{ HelpGuide::ABOUT } ?? null ;

        $different =
        [
            HelpGuide::ABOUT  => ( is_string( $about ) ? $subjects[ $about ] ?? null : null ) !== ( $fields[ HelpGuide::ABOUT ] ?? null ) ,
            HelpGuide::COLOR  => ( $here->{ HelpGuide::COLOR } ?? null ) !== ( $fields[ HelpGuide::COLOR ] ?? null ) ,
            HelpGuide::PLACES => (array) ( $here->{ HelpGuide::PLACES } ?? [] ) !== (array) ( $fields[ HelpGuide::PLACES ] ?? [] ) ,
        ] ;

        return array_keys( array_filter( $different ) ) ;
    }

    /**
     * Brings a guide in, or gives a new draft to the one already here.
     *
     * @param HelpFolder               $folder   The folder.
     * @param HelpFolderGuide          $guide    The guide.
     * @param object|null              $here     The guide already here, if any : it has no draft.
     * @param array<array-key, string> $subjects The names of the subjects, by key.
     * @param bool                     $apply    Whether it is written.
     * @param array<string, int>       $bytes    What the images that would enter weigh, by their content : those of this guide are added.
     *
     * @return HelpImportGuide
     *
     * @throws FileException             When its subject is not here, or when an image cannot be read or is refused.
     * @throws HelpMediaRefusedException When it cannot show an image.
     * @throws HelpRefusedException      When somebody wrote it meanwhile.
     * @throws InvalidFieldsException    When something it tells is refused.
     * @throws Throwable                 When the base or the storage cannot be read or written.
     */
    private function enter( HelpFolder $folder , HelpFolderGuide $guide , ?object $here , array $subjects , bool $apply , array &$bytes ) :HelpImportGuide
    {
        $images  = $guide->images() ;
        $content = array_intersect_key( $guide->fields , array_flip( HelpRegister::CONTENT_FIELDS ) ) ;
        $pending = self::shows( $guide , array_fill_keys( $images , self::PENDING ) ) ;

        if( $here === null )
        {
            $fields = $this->input->creation( [ ...$guide->fields , ...$pending , Schema::NAME => $guide->name ] ) ;
            $name   = $fields[ HelpGuide::ABOUT ] ;
            $about  = array_search( $name , $subjects , true ) ;

            if( $about === false )
            {
                throw new FileException( sprintf( 'The subject "%s" is not here.' , is_string( $name ) ? $name : Char::EMPTY ) ) ;
            }

            unset( $fields[ Schema::NAME ] , $fields[ Schema::POSITION ] ) ; // it comes after the guides that are here
        }
        else
        {
            $fields = $this->input->draft( [ ...$content , ...$pending ] ) ;
            $fields = [ ...array_fill_keys( HelpRegister::CONTENT_FIELDS , null ) , ...$fields ] ; // what the folder does not say goes
            $about  = null ;
        }

        $weighed = $this->checkImages( $folder , $guide , $here , $apply ? [] : $bytes ) ;

        if( $apply )
        {
            $fields = [ ...$fields , ...self::shows( $guide , $this->record( $folder , $guide->name , $images ) ) ] ;

            if( $here === null )
            {
                $this->register->create( $guide->name , [ ...$fields , HelpGuide::ABOUT => (string) $about ] , null ) ;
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
            $here === null ? [] : self::different( $here , $guide->fields , $subjects )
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
     * Records the images of a guide.
     *
     * @param HelpFolder   $folder The folder.
     * @param string       $guide  The short name of the guide.
     * @param list<string> $images The names of their files. They were checked.
     *
     * @return array<string, string> Their addresses in the media library, by the names of their files.
     *
     * @throws Throwable When the base or the storage cannot be written.
     */
    private function record( HelpFolder $folder , string $guide , array $images ) :array
    {
        $addresses = [] ;

        foreach( $images as $image )
        {
            $media = $this->recorder?->record
            (
                catalogue  : (string) $this->catalogue ,
                file       : $folder->image( $guide , $image ) ,
                provenance : MediaProvenance::UPLOADED ,
                fields     : [ Schema::NAME => $image ] ,
                filename   : $image ,
                examined   : true // by the check
            ) ;

            $addresses[ $image ] = '/medias/' . self::keyOf( $media ) ;
        }

        return $addresses ;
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
     * Returns the texts of a guide, with other addresses for its images.
     *
     * @param HelpFolderGuide       $guide     The guide.
     * @param array<string, string> $addresses The addresses, by the names of the files.
     *
     * @return array<string, array<string, string>> The field of its texts ; empty when it has none.
     */
    private static function shows( HelpFolderGuide $guide , array $addresses ) :array
    {
        $shows = static fn( string $text ) :string => replaceMarkdownImages( $text , MarkdownPattern::FILE , $addresses ) ;
        $texts = array_map( $shows , $guide->texts() ) ;

        return $texts === [] ? [] : [ Schema::TEXT => $texts ] ;
    }
}
