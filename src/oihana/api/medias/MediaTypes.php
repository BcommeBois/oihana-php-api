<?php

namespace oihana\api\medias ;

use Imagick ;

use oihana\api\medias\enums\MediaConfig ;
use oihana\api\medias\enums\MediaFamily ;
use oihana\api\medias\enums\MediaTypeField ;
use oihana\enums\Char ;
use oihana\files\enums\FileMimeType ;

use function oihana\api\medias\helpers\mediaHasPixels ;
use function oihana\files\matchesMimeType ;
use function oihana\files\normalizeMimeType ;

/**
 * The types of file the media library takes : the white list every catalogue chooses from.
 *
 * 1. {@see self::REPERTOIRE} — the types the media library knows, by family : the same on every instance.
 * 2. `extraTypes` — the types an instance adds, each with its family and its extensions. A type of
 *    {@see self::DENIED} is never added, whatever the configuration says : a page, a script, a program.
 * 3. `types` — the types an instance keeps, named or by a wildcard : it narrows the two above, it never adds. Every
 *    type when absent.
 *
 * A catalogue names types of this list, or one of the wildcards {@see self::WILDCARDS} ; a file whose type is not in
 * it is refused when it comes in, whatever its catalogue says. An entry of the configuration that cannot be read is
 * left out, and said in {@see self::$issues} — the diagnosis of the media library prints them.
 *
 * ```php
 * $types = MediaTypes::fromConfig( [ 'types' => [ 'image/*' , 'application/pdf' ] ] ) ;
 *
 * $types->admits( 'image/webp' ) ;        // true
 * $types->admits( 'audio/mpeg' ) ;        // false : not kept by the instance
 * $types->unknown( [ 'image/jepg' ] ) ;   // [ 'image/jepg' ]
 * $types->covers( 'image/*' ) ;           // every image kept, but SVG
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final readonly class MediaTypes
{
    /**
     * Creates the list of an instance.
     *
     * @param mixed             $types      The types it keeps (`[medias] types`) : a list of types and wildcards ; null
     *                                      for every type.
     * @param mixed             $extraTypes The types it adds (`[[medias.extraTypes]]`) : a list of tables `mimeType`,
     *                                      `family`, `extensions`.
     * @param list<string>|null $formats    The formats the ImageMagick of the server reads — null to ask it.
     */
    public function __construct( mixed $types = null , mixed $extraTypes = [] , ?array $formats = null )
    {
        $issues = [] ;
        $known  = [] ;

        foreach ( self::REPERTOIRE as $mimeType => $family )
        {
            $known[ $mimeType ] = new MediaType( $mimeType , $family , self::extensionsOf( $mimeType ) , mediaHasPixels( $mimeType ) ) ;
        }

        foreach ( self::extras( $extraTypes , $known , $issues ) as $type )
        {
            $known[ $type->mimeType ] = $type ;
        }

        $this->known   = self::sorted( $known ) ;
        $this->types   = self::sorted( self::kept( $types , $known , $issues ) ) ;
        $this->issues  = $issues ;
        $this->formats = $formats ?? ( class_exists( Imagick::class ) ? Imagick::queryFormats() : [] ) ;
    }

    /**
     * The types never taken, whatever an instance declares : what a browser shows as a page, a script, a program, an
     * installer, a document with macros. Written as `finfo` reads them in a content, as well as by their usual name.
     *
     * A Markdown or a note that holds an example of code may be read as one of them : its name then tells a text
     * ({@see \oihana\api\medias\helpers\mediaTextType()}), and it is kept and served as a text only.
     */
    public const array DENIED =
    [
        // A page, or what a browser shows as one.
        FileMimeType::HTML ,
        'application/xhtml+xml' ,
        'application/xslt+xml' ,
        'text/xsl' ,
        'multipart/related' ,
        'application/x-mimearchive' ,
        'message/rfc822' ,
        'text/x-component' ,
        'application/hta' ,
        'application/x-shockwave-flash' ,

        // A script.
        ...FileMimeType::JS  ,
        ...FileMimeType::PHP ,
        FileMimeType::SH ,
        'text/x-shellscript' ,
        FileMimeType::BAT ,
        'text/x-python' ,
        'application/x-python-code' ,
        'text/x-perl' ,
        'text/x-ruby' ,
        'text/vbscript' ,

        // A program.
        ...FileMimeType::EXE ,
        FileMimeType::JAR ,
        FileMimeType::DMG ,
        'application/x-executable' ,
        'application/x-pie-executable' ,
        'application/x-sharedlib' ,
        'application/x-mach-binary' ,
        'application/x-dosexec' ,
        'application/x-msdos-program' ,

        // An installer.
        'application/vnd.android.package-archive' ,
        'application/x-debian-package' ,
        'application/x-rpm' ,
        'application/x-msi' ,

        // A document with macros.
        'application/vnd.ms-word.document.macroenabled.12' ,
        'application/vnd.ms-excel.sheet.macroenabled.12' ,
        'application/vnd.ms-powerpoint.presentation.macroenabled.12' ,
    ] ;

    /**
     * The format ImageMagick reads a type by, when it is not the name of one of its extensions.
     */
    public const array IMAGICK_FORMATS =
    [
        FileMimeType::HEIF => 'HEIC' ,
    ] ;

    /**
     * The types the media library knows, and their family.
     */
    public const array REPERTOIRE =
    [
        FileMimeType::AVIF => MediaFamily::IMAGE ,
        FileMimeType::BMP  => MediaFamily::IMAGE ,
        FileMimeType::GIF  => MediaFamily::IMAGE ,
        FileMimeType::HEIC => MediaFamily::IMAGE ,
        FileMimeType::HEIF => MediaFamily::IMAGE ,
        FileMimeType::JPEG => MediaFamily::IMAGE ,
        FileMimeType::PNG  => MediaFamily::IMAGE ,
        FileMimeType::SVG  => MediaFamily::IMAGE ,
        FileMimeType::TIFF => MediaFamily::IMAGE ,
        FileMimeType::WEBP => MediaFamily::IMAGE ,

        FileMimeType::CSV  => MediaFamily::DOCUMENT ,
        FileMimeType::DOC  => MediaFamily::DOCUMENT ,
        FileMimeType::DOCX => MediaFamily::DOCUMENT ,
        FileMimeType::JSON => MediaFamily::DOCUMENT ,
        FileMimeType::MD   => MediaFamily::DOCUMENT ,
        FileMimeType::ODP  => MediaFamily::DOCUMENT ,
        FileMimeType::ODS  => MediaFamily::DOCUMENT ,
        FileMimeType::ODT  => MediaFamily::DOCUMENT ,
        FileMimeType::PDF  => MediaFamily::DOCUMENT ,
        FileMimeType::PPT  => MediaFamily::DOCUMENT ,
        FileMimeType::PPTX => MediaFamily::DOCUMENT ,
        FileMimeType::RTF  => MediaFamily::DOCUMENT ,
        FileMimeType::TXT  => MediaFamily::DOCUMENT ,
        FileMimeType::XLS  => MediaFamily::DOCUMENT ,
        FileMimeType::XLSX => MediaFamily::DOCUMENT ,

        FileMimeType::AAC        => MediaFamily::AUDIO ,
        FileMimeType::FLAC       => MediaFamily::AUDIO ,
        FileMimeType::M4A[ 0 ]   => MediaFamily::AUDIO ,
        FileMimeType::MP3        => MediaFamily::AUDIO ,
        FileMimeType::OGG        => MediaFamily::AUDIO ,
        FileMimeType::WAV        => MediaFamily::AUDIO ,
        FileMimeType::WEBM_AUDIO => MediaFamily::AUDIO ,

        FileMimeType::MOV  => MediaFamily::VIDEO ,
        FileMimeType::MP4  => MediaFamily::VIDEO ,
        FileMimeType::WEBM => MediaFamily::VIDEO ,

        FileMimeType::ZIP => MediaFamily::ARCHIVE ,
    ] ;

    /**
     * The types that are nothing but text : a page reads them and shows them itself, a browser saves them.
     */
    public const array TEXTS =
    [
        FileMimeType::CSV  ,
        FileMimeType::JSON ,
        FileMimeType::MD   ,
        FileMimeType::TXT  ,
    ] ;

    /**
     * The wildcards a catalogue may name, and their family. Each covers the types of the list its prefix starts, but
     * SVG ({@see matchesMimeType()}).
     */
    public const array WILDCARDS =
    [
        'image/*' => MediaFamily::IMAGE ,
        'audio/*' => MediaFamily::AUDIO ,
        'video/*' => MediaFamily::VIDEO ,
    ] ;

    /**
     * What could not be read in the configuration, and was left out.
     *
     * @var list<string>
     */
    public array $issues ;

    /**
     * The formats the ImageMagick of the server reads.
     *
     * @var list<string>
     */
    private array $formats ;

    /**
     * The types the media library knows and those the instance adds, before it narrows them, by type.
     *
     * @var array<string, MediaType>
     */
    private array $known ;

    /**
     * The types of the instance, by type.
     *
     * @var array<string, MediaType>
     */
    private array $types ;

    /**
     * Builds the list of an instance from its `[medias]` section : its keys `types` and `extraTypes`.
     *
     * @param array<string, mixed> $medias  The `[medias]` section.
     * @param list<string>|null    $formats The formats the ImageMagick of the server reads — null to ask it.
     *
     * @return MediaTypes
     */
    public static function fromConfig( array $medias , ?array $formats = null ) :MediaTypes
    {
        return new MediaTypes( $medias[ MediaConfig::TYPES ] ?? null , $medias[ MediaConfig::EXTRA_TYPES ] ?? [] , $formats ) ;
    }

    /**
     * Tells whether a file of a type may come in : the type is in the list.
     *
     * @param string $mimeType The type read in the file.
     *
     * @return bool
     */
    public function admits( string $mimeType ) :bool
    {
        return isset( $this->types[ normalizeMimeType( $mimeType ) ] ) ;
    }

    /**
     * Returns the types of the list, by family ({@see MediaFamily::ORDER}), then by type.
     *
     * @return list<MediaType>
     */
    public function all() :array
    {
        return array_values( $this->types ) ;
    }

    /**
     * Returns the types of the list a wildcard covers.
     *
     * @param string $wildcard A wildcard of {@see self::WILDCARDS}.
     *
     * @return list<string> The types, in the order of the list ; none for a wildcard it does not know.
     */
    public function covers( string $wildcard ) :array
    {
        $wildcard = strtolower( trim( $wildcard ) ) ;

        if ( !isset( self::WILDCARDS[ $wildcard ] ) )
        {
            return [] ;
        }

        return array_values( array_filter( array_keys( $this->types ) , static fn( string $mimeType ) :bool => matchesMimeType( $mimeType , [ $wildcard ] ) ) ) ;
    }

    /**
     * Returns the family of a type : the one of the list, before `types` narrows it, else the one its wildcard tells —
     * a type an instance added once, then removed, keeps the family of its prefix.
     *
     * ```php
     * $types->familyOf( 'application/pdf' ) ; // 'document'
     * $types->familyOf( 'image/x-example' ) ; // 'image'
     * $types->familyOf( 'model/gltf'      ) ; // null
     * ```
     *
     * @param string $mimeType The type.
     *
     * @return string|null One of {@see MediaFamily} ; null for a type it cannot tell.
     */
    public function familyOf( string $mimeType ) :?string
    {
        $mimeType = normalizeMimeType( $mimeType ) ;
        $wildcard = strstr( $mimeType , Char::SLASH , true ) . Char::SLASH . Char::ASTERISK ;

        return ( $this->known[ $mimeType ] ?? null )?->family ?? self::WILDCARDS[ $wildcard ] ?? null ;
    }

    /**
     * Returns the types the media library knows and those the instance adds, before `types` narrows them : what the
     * console shows, each kept or not ({@see self::admits()}).
     *
     * @return list<MediaType>
     */
    public function known() :array
    {
        return array_values( $this->known ) ;
    }

    /**
     * Tells whether a catalogue may name a type : a type of the list, or a wildcard of {@see self::WILDCARDS} that
     * covers one at least.
     *
     * @param string $mimeType The type, or the wildcard.
     *
     * @return bool
     */
    public function knows( string $mimeType ) :bool
    {
        $mimeType = strtolower( trim( $mimeType ) ) ;

        if ( isset( self::WILDCARDS[ $mimeType ] ) )
        {
            return $this->covers( $mimeType ) !== [] ;
        }

        return isset( $this->types[ $mimeType ] ) ;
    }

    /**
     * Tells whether the server reads the files of a type : for an image made of pixels, whether its ImageMagick opens
     * its format ; true for any other type, which is not opened ; false for a type the media library does not know.
     *
     * @param string $mimeType The type.
     *
     * @return bool
     */
    public function readable( string $mimeType ) :bool
    {
        $type = $this->known[ normalizeMimeType( $mimeType ) ] ?? null ;

        if ( $type === null )
        {
            return false ;
        }

        if ( !$type->pixels )
        {
            return true ;
        }

        $names = array_map( strtoupper( ... ) , $type->extensions ) ;

        if ( isset( self::IMAGICK_FORMATS[ $type->mimeType ] ) )
        {
            $names[] = self::IMAGICK_FORMATS[ $type->mimeType ] ;
        }

        return array_intersect( $names , $this->formats ) !== [] ;
    }

    /**
     * Returns the types a catalogue may not name : neither a type of the list, nor a wildcard that covers one.
     *
     * @param array<mixed> $mimeTypes The types a catalogue names.
     *
     * @return list<string> The types refused, as they were given.
     */
    public function unknown( array $mimeTypes ) :array
    {
        return array_values( array_filter( $mimeTypes , fn( mixed $mimeType ) :bool => is_string( $mimeType ) && !$this->knows( $mimeType ) ) ) ;
    }

    /**
     * Returns the wildcards a catalogue may name, each with the types it covers : those that cover one at least.
     *
     * @return array<string, list<string>>
     */
    public function wildcards() :array
    {
        $wildcards = [] ;

        foreach ( array_keys( self::WILDCARDS ) as $wildcard )
        {
            $covered = $this->covers( $wildcard ) ;

            if ( $covered !== [] )
            {
                $wildcards[ $wildcard ] = $covered ;
            }
        }

        return $wildcards ;
    }

    /**
     * Returns the extensions php-files knows for a type, without their dot.
     *
     * @param string $mimeType The type.
     *
     * @return list<string>
     */
    private static function extensionsOf( string $mimeType ) :array
    {
        $extensions = array_map( static fn( string $extension ) :string => ltrim( $extension , Char::DOT ) , array_filter( (array) FileMimeType::getExtension( $mimeType ) , is_string( ... ) ) ) ;

        sort( $extensions ) ;

        return $extensions ;
    }

    /**
     * Reads the types an instance adds : each a table `mimeType`, `family`, `extensions` ; one that cannot be read, of
     * {@see self::DENIED}, or known already, is left out and said.
     *
     * @param mixed                    $extraTypes The entries of `[[medias.extraTypes]]`.
     * @param array<string, MediaType> $known      The types known already.
     * @param list<string>             $issues     What is left out, completed.
     *
     * @return list<MediaType>
     */
    private static function extras( mixed $extraTypes , array $known , array &$issues ) :array
    {
        if ( $extraTypes === null || $extraTypes === [] )
        {
            return [] ;
        }

        if ( !is_array( $extraTypes ) || !array_is_list( $extraTypes ) )
        {
            $issues[] = sprintf( 'The key "%s" of [medias] must be a list of tables : it is left out.' , MediaConfig::EXTRA_TYPES ) ;
            return [] ;
        }

        $denied = array_map( normalizeMimeType( ... ) , self::DENIED ) ;
        $extras = [] ;

        foreach ( $extraTypes as $index => $entry )
        {
            $mimeType   = is_array( $entry ) ? ( $entry[ MediaTypeField::MIME_TYPE  ] ?? null ) : null ;
            $family     = is_array( $entry ) ? ( $entry[ MediaTypeField::FAMILY     ] ?? null ) : null ;
            $extensions = is_array( $entry ) ? ( $entry[ MediaTypeField::EXTENSIONS ] ?? null ) : null ;
            $label      = is_string( $mimeType ) ? $mimeType : '#' . ( $index + 1 ) ;

            if ( !is_string( $mimeType ) || preg_match( Catalogue::MIME_TYPE_PATTERN , strtolower( trim( $mimeType ) ) ) !== 1 || str_ends_with( $mimeType , Char::ASTERISK ) )
            {
                $issues[] = sprintf( 'The extra type %s of [medias] must name one type, written "family/type" : it is left out.' , $label ) ;
                continue ;
            }

            $mimeType = normalizeMimeType( $mimeType ) ;

            if ( in_array( $mimeType , $denied , true ) )
            {
                $issues[] = sprintf( 'The extra type "%s" of [medias] is never taken by the media library : it is left out.' , $mimeType ) ;
                continue ;
            }

            if ( isset( $known[ $mimeType ] ) )
            {
                $issues[] = sprintf( 'The extra type "%s" of [medias] is known already : it is left out.' , $mimeType ) ;
                continue ;
            }

            if ( !is_string( $family ) || !in_array( $family , MediaFamily::ORDER , true ) )
            {
                $issues[] = sprintf( 'The extra type "%s" of [medias] must give its family, one of %s : it is left out.' , $mimeType , implode( ', ' , MediaFamily::ORDER ) ) ;
                continue ;
            }

            $read = is_array( $extensions ) && $extensions !== [] ? array_map( static fn( mixed $extension ) :?string => is_string( $extension ) && preg_match( '/^\.?[a-z0-9]+$/i' , $extension ) === 1 ? strtolower( ltrim( $extension , Char::DOT ) ) : null , $extensions ) : [ null ] ;

            if ( in_array( null , $read , true ) )
            {
                $issues[] = sprintf( 'The extra type "%s" of [medias] must give the extensions of its files, letters and digits : it is left out.' , $mimeType ) ;
                continue ;
            }

            $read = array_values( array_unique( $read ) ) ;

            sort( $read ) ;

            $extras[] = new MediaType( $mimeType , $family , $read , mediaHasPixels( $mimeType ) ) ;
        }

        return $extras ;
    }

    /**
     * Narrows the types known to those an instance keeps : named, or covered by a wildcard of {@see self::WILDCARDS}.
     * A type it names that is not known is left out and said.
     *
     * @param mixed                    $types  The entries of `[medias] types` ; null for every type.
     * @param array<string, MediaType> $known  The types known.
     * @param list<string>             $issues What is left out, completed.
     *
     * @return array<string, MediaType>
     */
    private static function kept( mixed $types , array $known , array &$issues ) :array
    {
        if ( $types === null )
        {
            return $known ;
        }

        if ( !is_array( $types ) || !array_is_list( $types ) )
        {
            $issues[] = sprintf( 'The key "%s" of [medias] must be a list of types : every type is kept.' , MediaConfig::TYPES ) ;
            return $known ;
        }

        $kept = [] ;

        foreach ( $types as $entry )
        {
            $name = is_string( $entry ) ? strtolower( trim( $entry ) ) : null ;

            if ( $name !== null && isset( self::WILDCARDS[ $name ] ) )
            {
                foreach ( $known as $mimeType => $type )
                {
                    if ( matchesMimeType( $mimeType , [ $name ] ) )
                    {
                        $kept[ $mimeType ] = $type ;
                    }
                }

                continue ;
            }

            $mimeType = $name === null ? null : normalizeMimeType( $name ) ;

            if ( $mimeType === null || !isset( $known[ $mimeType ] ) )
            {
                $issues[] = sprintf( 'The type %s of [medias] types is not one the media library knows : it is left out.' , is_string( $entry ) ? '"' . $entry . '"' : json_encode( $entry ) ) ;
                continue ;
            }

            $kept[ $mimeType ] = $known[ $mimeType ] ;
        }

        return $kept ;
    }

    /**
     * Sorts the types by family ({@see MediaFamily::ORDER}), then by type.
     *
     * @param array<string, MediaType> $types The types.
     *
     * @return array<string, MediaType>
     */
    private static function sorted( array $types ) :array
    {
        $rank = array_flip( MediaFamily::ORDER ) ;

        uasort( $types , static fn( MediaType $a , MediaType $b ) :int => [ $rank[ $a->family ] , $a->mimeType ] <=> [ $rank[ $b->family ] , $b->mimeType ] ) ;

        return $types ;
    }
}
