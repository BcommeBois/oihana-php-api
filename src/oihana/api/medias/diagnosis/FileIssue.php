<?php

namespace oihana\api\medias\diagnosis ;

/**
 * A record whose file, or a file kept with it, must be looked at : missing, of another weight, no longer giving its hash, or a
 * SVG that is not safe.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\diagnosis
 */
final readonly class FileIssue
{
    /**
     * Creates an issue.
     *
     * @param string      $key       The key of the record.
     * @param string      $catalogue The catalogue of the record.
     * @param string      $storage   The key of the storage of the file.
     * @param string      $sha256    The hash of the file.
     * @param int|null    $expected  The size the record says, in bytes — for a file of another weight.
     * @param int|null    $actual    The size of the file, in bytes — for a file of another weight.
     * @param string|null $companion The role of a file kept with the media ({@see \oihana\api\medias\MediaCompanion}) ;
     *                               null for the file of the media itself.
     * @param list<string> $threats  What makes a SVG unsafe, values of {@see \oihana\files\enums\SvgThreat} ; empty for the rest.
     */
    public function __construct
    (
        public string  $key ,
        public string  $catalogue ,
        public string  $storage ,
        public string  $sha256 ,
        public ?int    $expected  = null ,
        public ?int    $actual    = null ,
        public ?string $companion = null ,
        public array   $threats   = []
    )
    {
    }
}
