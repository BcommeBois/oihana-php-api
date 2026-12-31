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
     * A button of the application : `[Add](#button-basket.add)`, and nothing else. The first group is the name the application gives it,
     * without a space nor a parenthesis, and what is found is this name alone.
     */
    public const string BUTTON = '~\]\(#button-\K([^\s()]+)(?=\))~' ;

    /**
     * An image that is a file beside the text : `![description](images/basket.png)`, and nothing else. The first group is the name of
     * the file, which does not start with a dot and names no other directory.
     *
     * It is how a text is written out of the application, never how it is stored. The description is asked as in {@see self::MEDIA}.
     */
    public const string FILE = '~!\[(?=[^\[\]\\\\\r\n]*[^\[\]\\\\\s])[^\[\]\\\\\r\n]++\]\(images/((?!\.)[^\s()/\\\\<>]+)\)~' ;

    /**
     * An icon of the media library among the words of a text : in a sentence, `[Basket](#icon-100042)`, or in the title of a note,
     * `[Delivery](#note-success-100042)`, `[Delivery](#note-7C3AED-100042)`. The first group is the key of the media, and what is
     * found is this key alone.
     *
     * A note without an icon has none, even when its color is made of digits : `[Delivery](#note-123456)`.
     */
    public const string ICON = '~\]\(#(?:icon-|note-\w+-)\K(\d+)(?=\))~' ;

    /**
     * An icon that is a file beside the text : `[Basket](#icon-basket.svg)`, `[Delivery](#note-success-truck.svg)`. The first group is
     * the name of the file, with its extension, which does not start with a dot and names no other directory. What is found is this name
     * alone.
     *
     * It is how a text is written out of the application, never how it is stored.
     */
    public const string ICON_FILE = '~\]\(#(?:icon-|note-\w+-)\K((?!\.)[^\s()/\\\\<>]+\.[A-Za-z0-9]+)(?=\))~' ;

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
