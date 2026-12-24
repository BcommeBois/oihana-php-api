<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * Why a file sent by a share link is not in its folder ({@see \oihana\api\medias\MediaDeposits}). A file its catalogue does
 * not take gives the reason of the way in, one of {@see MediaRejection}.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaDepositReason
{
    use ConstantsTrait ;

    /**
     * Its first examination failed, or broke off : it is examined a second time, the last.
     */
    public const string EXAMINATION_FAILED = 'examinationFailed' ;

    /**
     * It is being examined.
     */
    public const string EXAMINING = 'examining' ;

    /**
     * Its file is missing, or is not the one received.
     */
    public const string FILE_LOST = 'fileLost' ;

    /**
     * Its folder is gone.
     */
    public const string FOLDER_GONE = 'folderGone' ;

    /**
     * The examiner found something in it.
     */
    public const string INFECTED = 'infected' ;

    /**
     * It is clean, and could not be stored.
     */
    public const string NOT_STORED = 'notStored' ;

    /**
     * Someone removed it, rather than let it in.
     */
    public const string REMOVED = 'removed' ;

    /**
     * The examiner could not look into it.
     */
    public const string UNEXAMINED = 'unexamined' ;
}
