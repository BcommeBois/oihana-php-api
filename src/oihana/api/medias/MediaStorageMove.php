<?php

namespace oihana\api\medias ;

/**
 * What a move of the files of a storage to another one would do, or did.
 *
 * {@see MediaStorageMover::plan()} fills the first part : the records chosen, their files, the room the target has. A
 * move ({@see MediaStorageMover::move()}) fills the second part too : the files moved, the records changed, the files
 * erased from the source, the failures, and whether the move stopped for want of room.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final readonly class MediaStorageMove
{
    /**
     * Creates the report.
     *
     * @param string       $source     The key of the storage the files leave.
     * @param string       $target     The key of the storage they go to.
     * @param list<string> $catalogues The catalogues whose records move ; empty for every record of the source.
     * @param int          $records    The records chosen, in the trash or not.
     * @param int          $files      The distinct files they hold.
     * @param int          $bytes      The bytes of those files.
     * @param int          $present    The files the target holds already : they are not copied again.
     * @param int          $shared     The files held too by records that do not move : copied, they stay in the source.
     * @param int          $needed     The bytes to copy : those of the files the target does not hold yet.
     * @param int|null     $free       The room left on the medium of the target, in bytes ; null when it does not tell.
     * @param int|null     $minFree    The room the target keeps free, in bytes ; null when it has no guard.
     * @param list<string> $missing    The files the source does not hold, though records name them.
     * @param list<string> $senders    The catalogues chosen that still send their new files to the source.
     * @param int          $moved      The files copied — or found — in the target, and checked.
     * @param int          $changed    The records that now name the target.
     * @param int          $erased     The files erased from the source.
     * @param list<string> $failures   A line by file that could not be moved : its hash, the cause.
     * @param bool         $stopped    Whether the move stopped before its end, for want of room in the target.
     */
    public function __construct
    (
        public string $source     ,
        public string $target     ,
        public array  $catalogues = [] ,
        public int    $records    = 0 ,
        public int    $files      = 0 ,
        public int    $bytes      = 0 ,
        public int    $present    = 0 ,
        public int    $shared     = 0 ,
        public int    $needed     = 0 ,
        public ?int   $free       = null ,
        public ?int   $minFree    = null ,
        public array  $missing    = [] ,
        public array  $senders    = [] ,
        public int    $moved      = 0 ,
        public int    $changed    = 0 ,
        public int    $erased     = 0 ,
        public array  $failures   = [] ,
        public bool   $stopped    = false
    )
    {
    }

    /**
     * Tells whether the files to copy fit in the target, its guard kept : always true when the target does not tell
     * the room it has left.
     *
     * @return bool
     */
    public function fits() :bool
    {
        return $this->free === null || $this->free - $this->needed >= ( $this->minFree ?? 0 ) ;
    }
}
