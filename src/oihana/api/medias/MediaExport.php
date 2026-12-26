<?php

namespace oihana\api\medias ;

/**
 * What an archive of a catalogue holds, and what stayed out of it ({@see MediaExporter::export()}).
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final readonly class MediaExport
{
    /**
     * Creates the account of an archive.
     *
     * @param string $file         The path of the archive.
     * @param int    $bytes        Its size, in bytes.
     * @param int    $medias       How many media it holds.
     * @param int    $folders      How many folders.
     * @param int    $files        How many files : a file two media share counts once ; their pictures and their subtitles
     *                             count too.
     * @param int    $usages       How many uses of the media, by a resource another instance finds.
     * @param int    $closed       How many media stayed out : they lie in a closed folder.
     * @param int    $remote       How many media stayed out : their file is not kept here.
     * @param int    $trashed      How many media stayed out : they are in the trash.
     * @param int    $unidentified How many uses stayed out : nothing names their resource in another instance.
     */
    public function __construct
    (
        public string $file ,
        public int    $bytes        = 0 ,
        public int    $medias       = 0 ,
        public int    $folders      = 0 ,
        public int    $files        = 0 ,
        public int    $usages       = 0 ,
        public int    $closed       = 0 ,
        public int    $remote       = 0 ,
        public int    $trashed      = 0 ,
        public int    $unidentified = 0
    )
    {
    }
}
