<?php

namespace oihana\api\medias\helpers ;

use oihana\api\medias\MediaTypes ;
use oihana\api\medias\enums\MediaTextExtension ;
use oihana\enums\Char ;
use oihana\files\enums\FileMimeType ;

use function oihana\files\normalizeMimeType ;

/**
 * Returns the type the name of a file tells, when its content is text — null when the type read in it stands.
 *
 * `finfo` is often wrong about a text : it reads the example of code a Markdown holds, and says a script or a page ; it
 * says a plain text for a CSV written with semicolons. The extension tells better, for a few types that a browser never
 * runs :
 *
 * - `.md` and `.markdown` tell a Markdown, `.txt` and `.log` a plain text, whatever text was read ;
 * - `.csv` tells a CSV and `.json` a JSON, for a content read as a plain text only.
 *
 * A type of file the media library knows and that is not one of its texts ({@see MediaTypes::TEXTS}) stands, whatever the
 * name : a PDF, an RTF and an SVG may be written in text. Any other extension tells nothing : a page named `.html` is
 * still a page, and one named `.csv` too.
 *
 * It opens no file : the caller checks that the content is text ({@see \oihana\files\isTextFile()}), and that the catalogue
 * takes the type told.
 *
 * ```php
 * mediaTextType( 'application/javascript' , 'README.md'  , $types ) ; // 'text/markdown'
 * mediaTextType( 'text/plain'             , 'cities.csv' , $types ) ; // 'text/csv'
 * mediaTextType( 'application/pdf'        , 'sheet.md'   , $types ) ; // null : a PDF
 * mediaTextType( 'text/html'              , 'page.html'  , $types ) ; // null
 * ```
 *
 * @param string     $mimeType The type read in the content of the file.
 * @param string     $filename The name of the file, with its extension.
 * @param MediaTypes $types    The types of file of the media library.
 *
 * @return string|null
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaTextType( string $mimeType , string $filename , MediaTypes $types ) :?string
{
    $mimeType = normalizeMimeType( $mimeType ) ;

    if ( !in_array( $mimeType , MediaTypes::TEXTS , true ) && $types->familyOf( $mimeType ) !== null )
    {
        return null ;
    }

    $plain = $mimeType === FileMimeType::TXT ;

    return match ( strtolower( Char::DOT . pathinfo( trim( $filename ) , PATHINFO_EXTENSION ) ) )
    {
        MediaTextExtension::MARKDOWN ,
        MediaTextExtension::MD   => FileMimeType::MD ,
        MediaTextExtension::LOG  ,
        MediaTextExtension::TXT  => FileMimeType::TXT ,
        MediaTextExtension::CSV  => $plain ? FileMimeType::CSV  : null ,
        MediaTextExtension::JSON => $plain ? FileMimeType::JSON : null ,
        default                  => null ,
    } ;
}
