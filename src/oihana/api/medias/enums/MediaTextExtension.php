<?php

namespace oihana\api\medias\enums ;

use oihana\files\enums\FileExtension ;
use oihana\reflect\traits\ConstantsTrait ;

/**
 * The extensions a file of text may have in the media library.
 *
 * Some tell the type of the file ({@see \oihana\api\medias\helpers\mediaTextType()}). The others name a text the
 * library knows as a plain text only : its file keeps its extension when it is saved
 * ({@see \oihana\api\medias\helpers\mediaFileName()}). Neither a page nor a script is one of them.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaTextExtension
{
    use ConstantsTrait ;

    /**
     * A table, its values separated by commas or semicolons.
     */
    public const string CSV = FileExtension::CSV ;

    /**
     * Data.
     */
    public const string JSON = FileExtension::JSON ;

    /**
     * A log.
     */
    public const string LOG = '.log' ;

    /**
     * A Markdown, under its long name.
     */
    public const string MARKDOWN = FileExtension::MARKDOWN ;

    /**
     * A Markdown.
     */
    public const string MD = FileExtension::MD ;

    /**
     * A table, its values separated by tabs.
     */
    public const string TSV = '.tsv' ;

    /**
     * A plain text.
     */
    public const string TXT = FileExtension::TXT ;

    /**
     * Data, or a configuration.
     */
    public const string YAML = FileExtension::YAML ;

    /**
     * Data, or a configuration, under its short name.
     */
    public const string YML = FileExtension::YML ;

    /**
     * The extensions a plain text keeps when it is saved.
     */
    public const array KEPT =
    [
        self::CSV      ,
        self::JSON     ,
        self::LOG      ,
        self::MARKDOWN ,
        self::MD       ,
        self::TSV      ,
        self::TXT      ,
        self::YAML     ,
        self::YML      ,
    ] ;
}
