<?php

namespace oihana\api\medias ;

/**
 * What an import wrote, or would write ({@see MediaImporter::import()}).
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final readonly class MediaImport
{
    /**
     * Creates the account of an import.
     *
     * @param string                 $catalogue The key of the catalogue the media enter.
     * @param bool                   $applied   Whether it was written ; false for a run that only tells.
     * @param int                    $medias    How many media enter.
     * @param int                    $present   How many are already there : they stay as they are.
     * @param int                    $published How many of those that enter are read without a token.
     * @param int                    $folders   How many folders are made.
     * @param int                    $links     How many links to a resource are made.
     * @param list<MediaImportIssue> $refused   The media that do not enter.
     * @param list<MediaImportIssue> $kept      The links left aside : their property is full, and keeps what it holds.
     * @param list<MediaImportIssue> $lost      The links left aside : no resource here has their identifier.
     * @param list<MediaImportIssue> $unlinked  The links left aside : their property does not take the media.
     */
    public function __construct
    (
        public string $catalogue ,
        public bool   $applied ,
        public int    $medias    = 0 ,
        public int    $present   = 0 ,
        public int    $published = 0 ,
        public int    $folders   = 0 ,
        public int    $links     = 0 ,
        public array  $refused   = [] ,
        public array  $kept      = [] ,
        public array  $lost      = [] ,
        public array  $unlinked  = []
    )
    {
    }

    /**
     * Tells whether the import has nothing to write.
     *
     * @return bool
     */
    public function isEmpty() :bool
    {
        return $this->medias === 0 && $this->folders === 0 && $this->links === 0 ;
    }
}
