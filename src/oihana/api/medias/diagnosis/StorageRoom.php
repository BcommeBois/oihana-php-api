<?php

namespace oihana\api\medias\diagnosis ;

/**
 * The room of a storage : what is left on its medium, its size, and the files it keeps.
 *
 * A storage that does not list or measure itself tells nothing : every value is null.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\diagnosis
 */
final readonly class StorageRoom
{
    /**
     * Creates the room of a storage.
     *
     * @param int|null $free  The room left on its medium, in bytes.
     * @param int|null $total The size of its medium, in bytes.
     * @param int|null $files The files it keeps.
     * @param int|null $bytes The bytes of those files.
     */
    public function __construct
    (
        public ?int $free  = null ,
        public ?int $total = null ,
        public ?int $files = null ,
        public ?int $bytes = null
    )
    {
    }
}
