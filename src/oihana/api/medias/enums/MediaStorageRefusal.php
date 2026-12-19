<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * Why a change of a storage is refused, though its fields can be read : the reason a
 * {@see \oihana\api\medias\exceptions\MediaStorageRefusedException} carries. A field that cannot be read is an
 * `InvalidArgumentException`, not a refusal.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaStorageRefusal
{
    use ConstantsTrait ;

    /**
     * Media records still keep their files in the storage : it cannot be destroyed.
     */
    public const string HOLDS_MEDIA = 'holdsMedia' ;

    /**
     * A catalogue still names the storage : it cannot be archived, nor destroyed.
     */
    public const string IN_USE = 'inUse' ;

    /**
     * The files to move do not fit in the target storage, its guard kept : nothing is copied.
     */
    public const string NO_ROOM = 'noRoom' ;

    /**
     * The storage is protected : its rules — its room — do not change through a route.
     */
    public const string PROTECTED = 'protected' ;

    /**
     * The caller may not change the rules — the room — of a storage.
     */
    public const string RULES = 'rules' ;

    /**
     * The storage is a system storage : it cannot be archived, nor destroyed, while the flag is set.
     */
    public const string SYSTEM = 'system' ;
}
