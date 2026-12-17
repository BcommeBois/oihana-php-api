<?php

namespace oihana\api\medias\diagnosis ;

/**
 * A file no record holds, in the trash or not : room taken for nothing.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\diagnosis
 */
final readonly class OrphanFile
{
    /**
     * Creates an orphan file.
     *
     * @param string   $storage  The key of its storage.
     * @param string   $key      Its key : the hash of its content.
     * @param int      $bytes    Its size, in bytes.
     * @param int|null $modified When it was stored, as a Unix time ; null when the storage cannot tell.
     */
    public function __construct
    (
        public string $storage ,
        public string $key ,
        public int    $bytes ,
        public ?int   $modified = null
    )
    {
    }
}
