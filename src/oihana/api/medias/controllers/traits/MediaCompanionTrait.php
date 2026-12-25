<?php

namespace oihana\api\medias\controllers\traits ;

use oihana\api\medias\enums\MediaNature ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\MediaCompanion ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\db\enums\Clause ;
use oihana\arango\db\options\UpdateOptions ;
use oihana\arango\enums\Arango ;
use oihana\exceptions\BindException ;
use oihana\files\exceptions\StorageException ;

use function oihana\api\medias\helpers\mediaCompanionsExpression ;
use function oihana\arango\db\binds\aqlBind ;
use function oihana\arango\db\helpers\aqlDocument ;

/**
 * Writes the files kept with a media in its record : the picture of a PDF or of a video, the subtitles of a video
 * ({@see MediaCompanion}).
 *
 * The class that uses it uses {@see MediaFileTrait} and {@see MediaTrashTrait}, whose way out erases a file no record holds
 * any more.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\controllers\traits
 */
trait MediaCompanionTrait
{
    /**
     * The name of the bind variable that holds the file that enters the record.
     */
    private const string BIND_COMPANION = 'mediaCompanion' ;

    /**
     * The name of the bind variable that holds the language of the file replaced.
     */
    private const string BIND_COMPANION_LANGUAGE = 'mediaCompanionLanguage' ;

    /**
     * The name of the bind variable that holds the role of the file replaced.
     */
    private const string BIND_COMPANION_ROLE = 'mediaCompanionRole' ;

    /**
     * The name of the bind variable that holds the storage of the files kept with a media of another site.
     */
    private const string BIND_COMPANION_STORAGE = 'mediaCompanionStorage' ;

    /**
     * Replaces a file kept with a media, or takes it away, then erases the former one if no record holds it any more. The
     * other files kept with the media stay as they are, those another request writes at the same instant too
     * ({@see mediaCompanionsExpression()}) : the collection is held for that instant (`exclusive`), so that two writings
     * follow each other, rather than one failing on the other.
     *
     * The record of a media of another site names a storage only while it has a file there.
     *
     * @param object              $media     The record, read with the fields of a media one manages.
     * @param string              $key       Its key.
     * @param string              $role      The role of the file, one of {@see \oihana\api\medias\enums\MediaCompanionRole}.
     * @param MediaCompanion|null $companion The new file ; null to take the former one away.
     * @param string              $storage   The key of the storage of the file.
     * @param string|null         $language  The language of the file replaced ; null for every file of the role.
     *
     * @return bool False when the record is no longer there : the new file is erased, as nothing holds it.
     *
     * @throws BindException
     * @throws StorageException When a file cannot be erased.
     */
    private function writeCompanion( object $media , string $key , string $role , ?MediaCompanion $companion , string $storage , ?string $language = null ) :bool
    {
        $binds   = [] ;
        $changes =
        [
            MediaProp::COMPANIONS => mediaCompanionsExpression( $role , $language , $companion , $binds , self::BIND_COMPANION_ROLE , self::BIND_COMPANION_LANGUAGE , self::BIND_COMPANION ) ,
        ] ;

        if ( self::text( $media , MediaProp::NATURE ) !== MediaNature::HOSTED )
        {
            $changes[ MediaProp::STORAGE ] = $companion === null && MediaCompanion::without( $media , $role ) === []
                                           ? AQL::NULL
                                           : aqlBind( $storage , $binds , self::BIND_COMPANION_STORAGE ) ;
        }

        $former = $this->model->update
        ([
            Arango::BINDS   => $binds ,
            Arango::DOC     => aqlDocument( $changes , [ AQL::RAW_KEYS => array_keys( $changes ) ] ) ,
            Arango::OPTIONS => [ UpdateOptions::EXCLUSIVE => true ] ,
            Arango::RETURN  => Clause::OLD ,
            Arango::VALUE   => $key ,
        ]) ;

        if ( !is_object( $former ) )
        {
            if ( $companion !== null )
            {
                $this->purger?->release( $storage , $companion->sha256 ) ;
            }

            return false ;
        }

        foreach ( MediaCompanion::of( $former , $role ) as $replaced )
        {
            if ( $language === null || $replaced->inLanguage === $language )
            {
                $this->purger?->release( $storage , $replaced->sha256 ) ;
            }
        }

        return true ;
    }
}
