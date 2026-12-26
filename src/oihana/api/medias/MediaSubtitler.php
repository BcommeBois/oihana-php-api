<?php

namespace oihana\api\medias ;

use Locale ;

use oihana\api\medias\enums\MediaCompanionRole ;
use oihana\api\medias\enums\MediaRejection ;
use oihana\api\medias\exceptions\MediaRejectedException ;
use oihana\enums\Char ;
use oihana\files\enums\FileMimeType ;
use oihana\files\exceptions\FileException ;
use oihana\files\exceptions\StorageException ;

use function oihana\api\medias\helpers\mediaAssertStorageRoom ;
use function oihana\controllers\helpers\isLanguageCode ;
use function oihana\core\strings\ucFirst ;
use function oihana\files\assertFile ;
use function oihana\files\fileChecksum ;
use function oihana\files\formatFileSize ;
use function oihana\files\isWebVttFile ;

/**
 * Keeps the subtitles sent for a video : a WebVTT, one for each language.
 *
 * WebVTT is the only format the player of a browser reads : another one, a SubRip (`.srt`) for example, is converted by the
 * sender. The file is kept as it came, by its hash, in the storage of the video.
 *
 * Subtitles that cannot be used are refused with one reason, {@see MediaRejection::SUBTITLE}, whatever is wrong with them —
 * the message says what : a sender knows then that the video is not at fault. Their weight does not count in the room of the
 * catalogue, as that of a thumbnail ; the storage keeps its `minFreeBytes` free ({@see mediaAssertStorageRoom()}).
 *
 * ```php
 * $companion = $subtitler->keep( 'films' , 'disk' , '/tmp/upload-7f3a' , 'fr' ) ;
 *
 * $companion->toArray() ; // [ 'role' => 'subtitle' , 'sha256' => '…' , 'encodingFormat' => 'text/vtt' , … , 'inLanguage' => 'fr' , 'name' => 'Français' ]
 * ```
 *
 * The file given is neither moved nor removed : the caller created it, the caller removes it.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final readonly class MediaSubtitler
{
    /**
     * Creates the keeper of the subtitles.
     *
     * @param Storages              $storages The storages of the media.
     * @param MediaRoomAlerter|null $alerter  Told when a file is refused for want of room, to email the team ; null : only
     *                                        the caller knows.
     */
    public function __construct
    (
        private Storages          $storages ,
        private ?MediaRoomAlerter $alerter = null
    )
    {
    }

    /**
     * The heaviest file taken, in bytes : 1 MiB.
     */
    public const int MAX_BYTES = 1048576 ;

    /**
     * The languages a video may have.
     */
    public const int MAX_LANGUAGES = 20 ;

    /**
     * The longest name taken, in characters.
     */
    public const int MAX_NAME_LENGTH = 100 ;

    /**
     * Refuses subtitles whose language or name cannot be read, that are too heavy, or are no WebVTT. Nothing is written.
     *
     * @param string      $catalogue The key of the catalogue of the video, for the refusals.
     * @param string      $file      The path of the file.
     * @param string      $language  Its language : `fr`, `pt-BR`.
     * @param string|null $name      The name a reader is shown ; null, or an empty text, for that of the language.
     *
     * @return string The code of the language, under its one spelling ({@see languageOf()}).
     *
     * @throws FileException          When the file does not exist, or cannot be read.
     * @throws MediaRejectedException When the subtitles cannot be used : {@see MediaRejection::SUBTITLE}.
     */
    public function check( string $catalogue , string $file , string $language , ?string $name = null ) :string
    {
        $code = self::languageOf( $language ) ;

        if ( $code === null )
        {
            throw self::refusal( $catalogue , sprintf( 'The language of the subtitles must be a code as "fr" or "pt-BR", "%s" given.' , $language ) ) ;
        }

        if ( mb_strlen( trim( $name ?? Char::EMPTY ) ) > self::MAX_NAME_LENGTH )
        {
            throw self::refusal( $catalogue , sprintf( 'The name of the subtitles has %d characters at most.' , self::MAX_NAME_LENGTH ) ) ;
        }

        assertFile( $file ) ;

        clearstatcache( true , $file ) ;

        $bytes = (int) filesize( $file ) ;

        if ( $bytes > self::MAX_BYTES )
        {
            throw self::refusal( $catalogue , sprintf( 'The subtitles weigh %s, %s at most is taken.' , formatFileSize( $bytes ) , formatFileSize( self::MAX_BYTES ) ) ) ;
        }

        if ( !isWebVttFile( $file ) )
        {
            throw self::refusal( $catalogue , 'The subtitles must be a WebVTT, in UTF-8, with one text at least.' ) ;
        }

        return $code ;
    }

    /**
     * Checks the subtitles of a video ({@see check()}) and stores them.
     *
     * @param string      $catalogue The key of the catalogue of the video, for the refusals.
     * @param string      $storage   The key of the storage of the video.
     * @param string      $file      The path of the file.
     * @param string      $language  Its language : `fr`, `pt-BR`.
     * @param string|null $name      The name a reader is shown ; null, or an empty text, for that of the language
     *                               ({@see nameOf()}).
     *
     * @return MediaCompanion The file kept, to name in the record of the video.
     *
     * @throws FileException          When the file does not exist, or cannot be read.
     * @throws MediaRejectedException When the subtitles cannot be used — {@see MediaRejection::SUBTITLE} —, or the storage
     *                                has no room for them — {@see MediaRejection::STORAGE_FULL} : nothing is stored.
     * @throws StorageException       When the file cannot be stored.
     */
    public function keep( string $catalogue , string $storage , string $file , string $language , ?string $name = null ) :MediaCompanion
    {
        $code   = $this->check( $catalogue , $file , $language , $name ) ;
        $name   = trim( $name ?? Char::EMPTY ) ;
        $bytes  = (int) filesize( $file ) ;
        $target = $this->storages->get( $storage ) ?? throw new StorageException( sprintf( 'The storage "%s" is not declared.' , $storage ) ) ;
        $sha256 = fileChecksum( $file ) ;

        mediaAssertStorageRoom( $this->storages , $storage , $catalogue , $sha256 , $bytes , $this->alerter ) ;

        $target->put( $sha256 , $file ) ;

        return new MediaCompanion
        (
            role           : MediaCompanionRole::SUBTITLE ,
            sha256         : $sha256 ,
            encodingFormat : FileMimeType::VTT ,
            contentSize    : $bytes ,
            inLanguage     : $code ,
            name           : $name === Char::EMPTY ? self::nameOf( $code ) : $name
        ) ;
    }

    /**
     * Returns the code of a language under its one spelling, so that `pt-br` and `pt-BR` are the same subtitles.
     *
     * ```php
     * MediaSubtitler::languageOf( 'pt-br'  ) ; // 'pt-BR'
     * MediaSubtitler::languageOf( 'FR'     ) ; // 'fr'
     * MediaSubtitler::languageOf( 'french' ) ; // null
     * ```
     *
     * @param string $language The code, as it is given.
     *
     * @return string|null The code ; null when it is not one.
     */
    public static function languageOf( string $language ) :?string
    {
        $language = trim( $language ) ;
        $code     = $language === Char::EMPTY ? null : Locale::canonicalize( $language ) ;
        $code     = is_string( $code ) ? str_replace( Char::UNDERLINE , Char::HYPHEN , $code ) : null ;

        return $code !== null && isLanguageCode( $code ) ? $code : null ;
    }

    /**
     * Returns the name of a language, in this language : what a reader looks for in a list. A language that has none gives
     * its code.
     *
     * ```php
     * MediaSubtitler::nameOf( 'fr'    ) ; // 'Français'
     * MediaSubtitler::nameOf( 'pt-BR' ) ; // 'Português (Brasil)'
     * ```
     *
     * @param string $language The code of the language.
     *
     * @return string
     */
    public static function nameOf( string $language ) :string
    {
        $name = Locale::getDisplayName( $language , $language ) ;

        return $name === false || $name === $language ? $language : ucFirst( $name ) ;
    }

    /**
     * Returns the refusal of subtitles that cannot be used.
     *
     * @param string $catalogue The key of the catalogue of the video.
     * @param string $message   What is wrong with them.
     *
     * @return MediaRejectedException
     */
    private static function refusal( string $catalogue , string $message ) :MediaRejectedException
    {
        return new MediaRejectedException( MediaRejection::SUBTITLE , $catalogue , $message ) ;
    }
}
