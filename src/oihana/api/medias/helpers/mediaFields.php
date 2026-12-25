<?php

namespace oihana\api\medias\helpers ;

use oihana\api\medias\enums\MediaNature ;
use oihana\api\medias\enums\MediaPath ;
use oihana\api\medias\enums\MediaProp ;
use oihana\arango\enums\Field ;
use oihana\arango\enums\Filter ;
use oihana\arango\models\enums\filters\FilterLogic ;
use oihana\controllers\enums\Skin ;

use org\schema\constants\Schema ;

/**
 * Returns the fields of a media, as the `AQL::FIELDS` of its model.
 *
 * The rule of reading of the media library rests on some of them — `catalogue` above all : a model that wrote them
 * another way would break it. An API spreads the list, and adds its own fields after it :
 *
 * ```php
 * AQL::FIELDS => [ ...mediaFields( '/medias' ) , 'rating' => Filter::NUMBER ] ,
 * AQL::JOINS  => [ ...mediaAccountJoins( 'users.model' , 'services.model' ) , ...mediaFolderJoins( 'folders.model' ) ] ,
 * ```
 *
 * The accounts a media names — `owner`, `author`, `contributor`, `service`, `trashedBy`, `publishedBy` — are kept by
 * their `_key` and read as joins : the model spreads {@see mediaAccountJoins()} in its `AQL::JOINS`. Its path,
 * `ancestors`, and the closed folder it lies in, `closedIn`, are read the same way : {@see mediaFolderJoins()}.
 *
 * | Group        | Fields                                                                                          |
 * | :--          | :--                                                                                             |
 * | Identity     | `_key`, `url`, `additionalType`, `name`, `alternateName`, `description`, `caption`, `keywords`, `inLanguage` |
 * | Rules        | `catalogue`, `isPartOf` (its folder, null at the root), `ancestors` (its path), `closedIn` (its closed folder, null when there is none), `nature` |
 * | File         | `encodingFormat`, `contentSize`, `sha256`, `width`, `height`, `uploadDate`                      |
 * | Told of it   | `duration`, `numberOfPages`, `peaks`, and the `width` and `height` of a video                   |
 * | Addresses    | `contentUrl` (the file), `embedUrl` (an embedded media)                                         |
 * | Origin       | `owner`, `author`, `contributor`, `service`, `dateCreated`, `source`, `provenance`, `depositedBy` (who sent it by a share link) |
 * | Photo        | `contentLocation` (its position), `exifData` (its camera, its author, its copyright)            |
 * | Rights       | `license`, `copyrightHolder`, `creditText`, `expires`                                           |
 * | Dates        | `created`, `modified`                                                                           |
 * | Trash        | `trashed`, `trashedBy`, `purgeDate` — null out of the trash                                     |
 * | Publication  | `datePublished`, `publishedBy` — null while the media is not published                         |
 *
 * `width` and `height` are those of the original turned upright — as it is seen —, read once when the file comes in ;
 * those of a video, its `duration`, its `peaks` and the `numberOfPages` of a PDF are what its sender told
 * ({@see \oihana\api\medias\MediaFacts}). Each is null when it is not known, and so is `contentSize` for a media whose file
 * is not here.
 *
 * `peaks`, the waveform of a sound, is read in the skin `full` only : a list of media would weigh twice as much.
 *
 * `contentLocation` and `exifData` are what a photo tells of itself, kept as its catalogue says ; the controller reads
 * `contentLocation` only for a caller who may read the position (`FIELDS:location.read`).
 *
 * `contentUrl` is computed when the media is read, never stored, for a file the API keeps (`nature` = `hosted`) : the
 * `url` of the media followed by {@see MediaPath::CONTENT} — `https://api.example.org/medias/42/content`. A remote media
 * keeps the address it stores.
 *
 * `companions`, the files kept with the media ({@see \oihana\api\medias\MediaCompanion}), is read to give the media its
 * copies and its `subtitles`, and never served : {@see mediaThumbnails()} takes it out of the record. So does it with the
 * `contentUrl` of a media of another site (`nature` = `embedded`), computed the same way for the address of its copies : it
 * has no file here.
 *
 * @param string $path The path of the media route, from which the `url` of a media is built.
 *
 * @return array<string, mixed>
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaFields( string $path ) :array
{
    return
    [
        Schema::_KEY             => Filter::DEFAULT ,
        Schema::URL              => [ Field::FILTER => Filter::URL , Field::PATH => $path ] ,
        Schema::ADDITIONAL_TYPE  => Filter::DEFAULT ,
        Schema::NAME             => Filter::DEFAULT ,
        Schema::ALTERNATE_NAME   => Filter::DEFAULT ,
        Schema::DESCRIPTION      => Filter::DEFAULT ,
        Schema::CAPTION          => Filter::DEFAULT ,
        Schema::KEYWORDS         => Filter::DEFAULT ,
        Schema::IN_LANGUAGE      => Filter::DEFAULT ,

        MediaProp::CATALOGUE     => Filter::DEFAULT ,
        Schema::IS_PART_OF       => Filter::DEFAULT ,
        MediaProp::ANCESTORS     => [ Field::FILTER => Filter::JOINS , Field::ELSE => true ] ,
        MediaProp::CLOSED_IN     => [ Field::FILTER => Filter::JOIN , Field::ELSE => true ] ,
        MediaProp::COMPANIONS    => Filter::DEFAULT ,
        MediaProp::NATURE        => Filter::DEFAULT ,

        Schema::ENCODING_FORMAT  => Filter::DEFAULT ,
        Schema::CONTENT_SIZE     => [ Field::FILTER => Filter::NUMBER , Field::NULLABLE => true ] ,
        Schema::SHA256           => Filter::DEFAULT ,
        Schema::WIDTH            => [ Field::FILTER => Filter::NUMBER , Field::NULLABLE => true ] ,
        Schema::HEIGHT           => [ Field::FILTER => Filter::NUMBER , Field::NULLABLE => true ] ,
        Schema::DURATION         => Filter::DEFAULT ,
        Schema::NUMBER_OF_PAGES  => Filter::DEFAULT ,
        MediaProp::PEAKS         => [ Field::FILTER => Filter::DEFAULT , Field::SKINS => [ Skin::FULL ] ] ,
        Schema::UPLOAD_DATE      => Filter::DATETIME ,

        Schema::CONTENT_URL      =>
        [
            Field::FILTER => Filter::URL ,
            Field::PATH   => $path ,
            Field::SUFFIX => MediaPath::CONTENT ,
            Field::WHEN   => [ FilterLogic::OR , [ MediaProp::NATURE , MediaNature::HOSTED ] , [ MediaProp::NATURE , MediaNature::EMBEDDED ] ] ,
            Field::ELSE   => [ Field::PROPERTY => Schema::CONTENT_URL ] ,
        ] ,
        Schema::EMBED_URL        => Filter::DEFAULT ,

        Schema::OWNER            => Filter::JOIN  ,
        Schema::AUTHOR           => Filter::JOIN  ,
        Schema::CONTRIBUTOR      => Filter::JOINS ,
        MediaProp::SERVICE       => Filter::JOIN  ,
        Schema::DATE_CREATED     => Filter::DATETIME ,
        MediaProp::SOURCE        => Filter::DEFAULT ,
        MediaProp::PROVENANCE    => Filter::DEFAULT ,
        MediaProp::DEPOSITED_BY  => Filter::DEFAULT ,

        Schema::CONTENT_LOCATION => Filter::DEFAULT ,
        Schema::EXIF_DATA        => Filter::DEFAULT ,

        Schema::LICENSE          => Filter::DEFAULT ,
        Schema::COPYRIGHT_HOLDER => Filter::DEFAULT ,
        Schema::CREDIT_TEXT      => Filter::DEFAULT ,
        Schema::EXPIRES          => Filter::DATETIME ,

        Schema::CREATED          => Filter::DATETIME ,
        Schema::MODIFIED         => Filter::DATETIME ,

        MediaProp::TRASHED       => Filter::DATETIME ,
        MediaProp::TRASHED_BY    => Filter::JOIN     ,
        MediaProp::PURGE_DATE    => Filter::DEFAULT  ,

        Schema::DATE_PUBLISHED   => Filter::DATETIME ,
        MediaProp::PUBLISHED_BY  => Filter::JOIN     ,
    ] ;
}
