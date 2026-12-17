<?php

namespace oihana\api\medias\diagnosis ;

/**
 * The room a catalogue takes : its records and the bytes of their files, the part in the trash, and the room it has.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\diagnosis
 */
final readonly class CatalogueRoom
{
    /**
     * Creates the room of a catalogue.
     *
     * @param int      $records        Its records, in the trash or not.
     * @param int      $bytes          The bytes of their files, the trash included — a media thrown away keeps its file
     *                                 until the purge.
     * @param int      $trashedRecords The part of its records in the trash.
     * @param int      $trashedBytes   The part of the bytes in the trash.
     * @param int|null $maxTotalBytes  The room it has ; null for no limit, or for a catalogue no longer declared.
     */
    public function __construct
    (
        public int  $records        = 0 ,
        public int  $bytes          = 0 ,
        public int  $trashedRecords = 0 ,
        public int  $trashedBytes   = 0 ,
        public ?int $maxTotalBytes  = null
    )
    {
    }

    /**
     * The share of its room the catalogue takes, from 0 ; null when it has no limit.
     *
     * @return float|null
     */
    public function share() :?float
    {
        return $this->maxTotalBytes === null ? null : $this->bytes / $this->maxTotalBytes ;
    }
}
