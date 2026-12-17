<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * What a catalogue does with one data of a photo ({@see MediaPhotoData}), and what a sending may ask.
 *
 * | Rule   | In a catalogue                                   | In a sending                          |
 * | :--    | :--                                              | :--                                   |
 * | `keep` | kept in the record, unless the sending drops it  | keeps a data its catalogue `ask`s for |
 * | `ask`  | dropped, unless the sending keeps it             | —                                     |
 * | `drop` | never kept, whatever the sending says            | drops a data its catalogue `keep`s    |
 *
 * A sending never keeps more than its catalogue allows.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaPhotoRule
{
    use ConstantsTrait ;

    /**
     * Dropped, unless the sending keeps it.
     */
    public const string ASK = 'ask' ;

    /**
     * Never kept.
     */
    public const string DROP = 'drop' ;

    /**
     * Kept, unless the sending drops it.
     */
    public const string KEEP = 'keep' ;
}
