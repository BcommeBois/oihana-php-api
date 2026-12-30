<?php

namespace oihana\api\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * How some parts of a text in Markdown are written.
 *
 * @package oihana\api\enums
 * @author  Marc Alcaraz
 */
class MarkdownPattern
{
    use ConstantsTrait ;

    /**
     * An image that is a file beside the text : `![description](images/basket.png)`, and nothing else. The first group is the name of
     * the file, which does not start with a dot and names no other directory.
     *
     * It is how a text is written out of the application, never how it is stored. The description is asked as in {@see self::MEDIA}.
     */
    public const string FILE = '~!\[(?=[^\[\]\\\\\r\n]*[^\[\]\\\\\s])[^\[\]\\\\\r\n]++\]\(images/((?!\.)[^\s()/\\\\<>]+)\)~' ;

    /**
     * An image of the media library : `![description](/medias/100042)`, and nothing else. The first group is the key of the media.
     *
     * The description is needed : it is read aloud, and shown when the image is gone. It stands on one line, without a square
     * bracket nor a backslash, so that no other image, nor another way to end it, hides in it.
     */
    public const string MEDIA = '~!\[(?=[^\[\]\\\\\r\n]*[^\[\]\\\\\s])[^\[\]\\\\\r\n]++\]\(/medias/(\d+)\)~' ;

    /**
     * The address of a media of the media library, in an image, in a link or alone, but not the one of another site. The first group is
     * its key, which is another one in another installation.
     */
    public const string MEDIA_ADDRESS = '~(?<![\w.:\-/])/medias/(\d+)~' ;
}
