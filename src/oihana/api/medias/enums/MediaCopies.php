<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * When a catalogue makes the copies of its images — the images made smaller to its named sizes.
 *
 * A copy is never lost for good : it is made again from the original whenever it is missing. The moment only says
 * whether it is ready before the first reader asks for it.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaCopies
{
    use ConstantsTrait ;

    /**
     * When a reader first asks for it, in the request. The default.
     */
    public const string DEMAND = 'demand' ;

    /**
     * Never : the catalogue serves its originals only, even when it declares sizes.
     */
    public const string NONE = 'none' ;

    /**
     * After the sending, by the scheduled task of the copies — and in the request, when a reader asks for it before.
     */
    public const string UPLOAD = 'upload' ;
}
