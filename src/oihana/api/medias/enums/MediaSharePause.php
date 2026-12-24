<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * Why a share link is paused ({@see MediaShareStatus::PAUSED}) : the `pauseReason` of a link served to who governs it
 * ({@see \oihana\api\medias\MediaShareLinks::pauseOf()}). Who opens the link never learns it.
 *
 * One reason is given, the first true in this order : {@see CLOSED}, {@see TRASHED}, {@see NOT_ALLOWED},
 * {@see PASSWORD_MISSING}, {@see AUTHOR_DISABLED}, {@see CLOSED_AGAIN}, {@see NOT_MANAGER}. The last two alone are lifted
 * by resuming the link : they come last, so that a link is never offered to be resumed while something else keeps it
 * closed. The same order is written in AQL, {@see \oihana\api\medias\helpers\mediaShareLinkStateExpression()}.
 *
 * The first three are the refusals of the same name ({@see MediaShareRefusal}).
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaSharePause
{
    use ConstantsTrait ;

    /**
     * The account of the author of the link is disabled, or gone. Not for a link to a closed folder : there, who answers
     * for the link counts ({@see NOT_MANAGER}).
     */
    public const string AUTHOR_DISABLED = 'authorDisabled' ;

    /**
     * The object lies in a closed folder, and the link is not a personal link to that closed folder itself.
     */
    public const string CLOSED = MediaShareRefusal::CLOSED ;

    /**
     * The closed folder of a personal link was closed after the link was made there, or after it was last resumed.
     * Whoever manages the folder may resume it.
     */
    public const string CLOSED_AGAIN = 'closedAgain' ;

    /**
     * The catalogue of the object no longer lets it out by such a link — or, for a link that takes files, takes none by a
     * link any longer, or is archived —, or the object is not hosted.
     */
    public const string NOT_ALLOWED = MediaShareRefusal::NOT_ALLOWED ;

    /**
     * Who answers for a personal link to a closed folder manages the folder no longer, or is disabled, or gone. Whoever
     * manages the folder may resume it.
     */
    public const string NOT_MANAGER = 'notManager' ;

    /**
     * The link is not personal and has no password, while the catalogue of its object asks one. Giving it a password
     * resumes it.
     */
    public const string PASSWORD_MISSING = 'passwordMissing' ;

    /**
     * The object is in the trash.
     */
    public const string TRASHED = MediaShareRefusal::TRASHED ;
}
