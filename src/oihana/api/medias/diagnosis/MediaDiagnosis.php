<?php

namespace oihana\api\medias\diagnosis ;

use oihana\api\medias\MediaClosedFolders ;
use oihana\api\medias\MediaDoctor ;
use oihana\api\medias\MediaFolders ;
use oihana\api\medias\MediaPropertyDoctor ;
use oihana\api\medias\MediaShareLinks ;

/**
 * What a {@see MediaDoctor} found : the room of each storage, of its copies and of each catalogue, where the records
 * and the files of the media library no longer agree, and the links to the resources that are broken.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\diagnosis
 */
final readonly class MediaDiagnosis
{
    /**
     * Creates a diagnosis.
     *
     * @param array<string, StorageRoom>   $storages   Each storage, by its key.
     * @param array<string, CatalogueRoom> $catalogues Each catalogue, by its key : the declared ones, and those no longer
     *                                                 declared that still hold records.
     * @param list<FileIssue>              $missing    The records whose file is not on their storage, or whose storage
     *                                                 is no longer declared.
     * @param list<FileIssue>              $mismatched The records whose file does not weigh what the record says.
     * @param list<FileIssue>              $corrupt    The records whose file no longer gives its hash — only when the
     *                                                 content was read again.
     * @param list<OrphanFile>             $orphans    The files no record holds, in the trash or not.
     * @param bool                         $verified   Whether the content of every file was read again.
     * @param array<string, StorageRoom>   $copies     The room of the copies of each storage that keeps them, by the
     *                                                 key of the storage — measured, never checked : a copy is made
     *                                                 again whenever it is missing.
     * @param list<object>|null            $links      The broken links between the media and the resources — whose
     *                                                 resource or media is gone — ; null when they were not looked for.
     *                                                 Counted, never a disagreement : they hide nothing a reader sees.
     * @param list<string>                 $undated    The keys of the records of the trash whose day of purge was never
     *                                                 written — thrown away before it was. Counted, never a
     *                                                 disagreement : they are purged on the days their catalogue keeps
     *                                                 today ; a record of a catalogue no longer declared, never.
     * @param list<object>|null            $misplaced  The media and the folders whose mark `closedIn` is not the nearest
     *                                                 closed folder of their path ({@see MediaFolders::misplaced()}) ; null
     *                                                 when they were not looked for.
     * @param list<object>|null            $unmanaged  The closed folders no user manages any longer
     *                                                 ({@see MediaClosedFolders::orphans()}) ; null when they were not
     *                                                 looked for.
     * @param list<object>|null            $lost       The share links whose object or author is gone
     *                                                 ({@see MediaShareLinks::orphans()}) ; null when they were not looked
     *                                                 for. Counted, never a disagreement : they open nothing.
     * @param list<string>|null            $deposits   What must be looked at so that the files sent by the share links are
     *                                                 examined ({@see MediaDepositDoctor::alerts()}) ; null when it was not
     *                                                 looked for.
     * @param list<FileIssue>              $unsafe     The records whose SVG carries code, loads something from elsewhere, or
     *                                                 cannot be read — entered before the way in looked into it. The trash is
     *                                                 left out. Never a disagreement : the file is the one its record says.
     * @param list<string>|null            $properties What must be looked at in the properties of media
     *                                                 ({@see MediaPropertyDoctor::alerts()}) ; null when it was not looked for.
     * @param array<string, array{mediaCount: int, trashCount: int, unadmittedCount: int, unadmittedReasons: array<string, int>}>|null $measures
     *                                                 What each property of media holds ({@see MediaPropertyDoctor::measures()}) ;
     *                                                 null when it was not counted. The media a property no longer takes are
     *                                                 counted, never a disagreement : a rule changed, on purpose.
     */
    public function __construct
    (
        public array  $storages   = [] ,
        public array  $catalogues = [] ,
        public array  $missing    = [] ,
        public array  $mismatched = [] ,
        public array  $corrupt    = [] ,
        public array  $orphans    = [] ,
        public bool   $verified   = false ,
        public array  $copies     = [] ,
        public ?array $links      = null ,
        public array  $undated    = [] ,
        public ?array $misplaced  = null ,
        public ?array $unmanaged  = null ,
        public ?array $lost       = null ,
        public ?array $deposits   = null ,
        public array  $unsafe     = [] ,
        public ?array $properties = null ,
        public ?array $measures   = null
    )
    {
    }

    /**
     * Tells whether the records and the files agree : no record without its file, no file that changed. A file no
     * record holds is not a disagreement — it takes room, it loses nothing.
     *
     * @return bool
     */
    public function agrees() :bool
    {
        return $this->missing === [] && $this->mismatched === [] && $this->corrupt === [] ;
    }
}
