<?php

namespace tests\oihana\api\medias ;

use oihana\api\medias\enums\MediaProp ;

use org\schema\constants\Schema ;

/**
 * Tells, for a model in memory, whether a record holds a file of a storage — as its own, or kept with it —, the way the
 * base answers {@see \oihana\api\medias\helpers\mediaHolderConditions()}.
 */
trait HoldsFiles
{
    /**
     * @param array<string, mixed> $record
     */
    private static function holds( array $record , mixed $storage , mixed $sha256 ) :bool
    {
        $files = [ $record[ Schema::SHA256 ] ?? null , ...array_column( (array) ( $record[ MediaProp::COMPANIONS ] ?? [] ) , Schema::SHA256 ) ] ;

        return ( $record[ MediaProp::STORAGE ] ?? null ) === $storage && in_array( $sha256 , $files , true ) ;
    }
}
