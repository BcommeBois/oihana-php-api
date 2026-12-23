<?php

namespace oihana\api\medias\diagnosis ;

/**
 * A record whose file, or a file kept with it, does not agree with it : missing, of another weight, or no longer giving its hash.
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
     */
    public function __construct
    (
        public string  $key ,
        public string  $catalogue ,
        public string  $storage ,
        public string  $sha256 ,
        public ?int    $expected  = null ,
        public ?int    $actual    = null ,
        public ?string $companion = null
    )
    {
    }
}
