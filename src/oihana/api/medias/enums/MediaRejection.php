<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * Why the entry of a file, the reading of a copy, or a link between a media and a resource, is refused : the reason a
 * {@see \oihana\api\medias\exceptions\MediaRejectedException} carries.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaRejection
{
    use ConstantsTrait ;

    /**
     * The media is already linked to the property of the resource.
     */
    public const string ALREADY_ATTACHED = 'alreadyAttached' ;

    /**
     * The catalogue is archived : its media are still read, it takes no new one.
     */
    public const string ARCHIVED_CATALOGUE = 'archivedCatalogue' ;

    /**
     * The files of the catalogue would take more room than it has (`maxTotalBytes`).
     */
    public const string CATALOGUE_FULL = 'catalogueFull' ;

    /**
     * The media lies in a closed folder : it is neither published nor linked to a resource.
     */
    public const string CLOSED = 'closed' ;

    /**
     * The catalogue refuses a file it already holds.
     */
    public const string DUPLICATE = 'duplicate' ;

    /**
     * The catalogue does not take the media of the site ({@see \oihana\api\medias\Catalogue::takes()}), or the media library
     * no longer does.
     */
    public const string EMBED_NOT_ALLOWED = 'embedNotAllowed' ;

    /**
     * The site says that it has no such media, or that it does not let another site play it.
     */
    public const string EMBED_NOT_FOUND = 'embedNotFound' ;

    /**
     * The file holds nothing.
     */
    public const string EMPTY = 'empty' ;

    /**
     * The property takes no new media (`active` is false).
     */
    public const string INACTIVE_PROPERTY = 'inactiveProperty' ;

    /**
     * The share link has taken all the files, or all the bytes, it takes.
     */
    public const string LINK_FULL = 'linkFull' ;

    /**
     * The link was set by a source — a connector —, not by hand : it is changed at the source.
     */
    public const string MANAGED_BY_SOURCE = 'managedBySource' ;

    /**
     * The media library does not keep the file of the media, that lives on another site : there is nothing to publish.
     */
    public const string NOT_HOSTED = 'notHosted' ;

    /**
     * A media of a catalogue that is not public cannot be published.
     */
    public const string NOT_PUBLIC = 'notPublic' ;

    /**
     * The property does not take the media : its catalogue, its type, its weight or its dimensions.
     */
    public const string NOT_ADMITTED = 'notAdmitted' ;

    /**
     * The media cannot be said to be sent for the resource ({@see MediaLinkField::OWN}) : the caller did not send it, or
     * another resource or property uses it already.
     */
    public const string NOT_OWN = 'notOwn' ;

    /**
     * The property holds as many media as it takes (`max`).
     */
    public const string PROPERTY_FULL = 'propertyFull' ;

    /**
     * The media is in a property that needs it ({@see MediaPropertyField::REQUIRED}) : it neither goes to the trash nor
     * stops being shown, even when the caller confirms it, nor is it taken out of the property when it is its last one. It is
     * replaced first. The refusal tells how many times, under `count`.
     */
    public const string REQUIRED_PROPERTY = 'requiredProperty' ;

    /**
     * The rights of use of the media have ended (`expires`) : it is not published.
     */
    public const string RIGHTS_ENDED = 'rightsEnded' ;

    /**
     * A media is moved to the catalogue it is already in.
     */
    public const string SAME_CATALOGUE = 'sameCatalogue' ;

    /**
     * The storage would have less room left than the media library keeps free (`minFreeBytes`).
     */
    public const string STORAGE_FULL = 'storageFull' ;

    /**
     * The subtitles sent for a video cannot be used : they are no WebVTT, too large, or without a language that can be read
     * — the file of the video is not at fault ; or the media takes none, or no more languages.
     */
    public const string SUBTITLE = 'subtitle' ;

    /**
     * The file weighs more than the catalogue takes.
     */
    public const string TOO_LARGE = 'tooLarge' ;

    /**
     * The image has more pixels than the catalogue takes.
     */
    public const string TOO_MANY_PIXELS = 'tooManyPixels' ;

    /**
     * A link asked for longer than the longest a link lives.
     */
    public const string TOO_LONG = 'tooLong' ;

    /**
     * The picture sent to show a media cannot be used : it is not an image, cannot be read, or is too large — the file of
     * the media is not at fault ; or the media takes none, an image showing itself.
     */
    public const string THUMBNAIL = 'thumbnail' ;

    /**
     * The type read in the content of the file is not one the catalogue takes.
     */
    public const string TYPE_NOT_ALLOWED = 'typeNotAllowed' ;

    /**
     * No catalogue is declared under the key given.
     */
    public const string UNKNOWN_CATALOGUE = 'unknownCatalogue' ;

    /**
     * No media of the key given can be linked : it is not there, or in the trash.
     */
    public const string UNKNOWN_MEDIA = 'unknownMedia' ;

    /**
     * The type of resource has no property of the name given.
     */
    public const string UNKNOWN_PROPERTY = 'unknownProperty' ;

    /**
     * The size asked for is not one of the catalogue, or the media has no copies — a catalogue without copies, a file
     * that is not an image the API can open.
     */
    public const string UNKNOWN_SIZE = 'unknownSize' ;

    /**
     * The address is not the one of a single media of a site the media library takes
     * ({@see \oihana\api\medias\embeds\MediaEmbeds::read()}).
     */
    public const string UNREADABLE_EMBED = 'unreadableEmbed' ;

    /**
     * The content says an image, but its dimensions cannot be read.
     */
    public const string UNREADABLE_IMAGE = 'unreadableImage' ;

    /**
     * The SVG carries code, loads something from elsewhere, or cannot be read as a browser reads it
     * ({@see \oihana\files\images\getSvgThreats()}). The refusal lists why, under
     * {@see \oihana\api\medias\MediaRecorder::THREATS}.
     */
    public const string UNSAFE_SVG = 'unsafeSvg' ;

    /**
     * The media is used by a resource, which would no longer show it : the caller confirms it ({@see MediaQuery::FORCE}).
     * The refusal tells how many times, under `count`.
     */
    public const string USED = 'used' ;
}
