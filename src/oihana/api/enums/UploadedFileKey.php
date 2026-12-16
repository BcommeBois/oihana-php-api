<?php

namespace oihana\api\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * The keys PHP gives each uploaded file, in `$_FILES` and in the files returned by
 * `request_parse_body()`.
 *
 * A single file holds one value per key ; a field sent as a list (`photos[]`) holds one
 * list per key, indexed like the files :
 *
 * ```php
 * [ 'photo'  => [ 'name' => 'a.jpg' , 'tmp_name' => '/tmp/phpA' , 'error' => 0 , … ] ]
 * [ 'photos' => [ 'name' => [ 'a.jpg' , 'b.jpg' ] , 'tmp_name' => [ '/tmp/phpA' , '/tmp/phpB' ] , … ] ]
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\enums
 */
class UploadedFileKey
{
    use ConstantsTrait ;

    /**
     * The `UPLOAD_ERR_*` code of the upload.
     */
    public const string ERROR = 'error' ;

    /**
     * The path the client gave the file, folders included (PHP 8.1+).
     */
    public const string FULL_PATH = 'full_path' ;

    /**
     * The name the client gave the file.
     */
    public const string NAME = 'name' ;

    /**
     * The size of the file, in bytes.
     */
    public const string SIZE = 'size' ;

    /**
     * The temporary path where PHP stored the file.
     */
    public const string TMP_NAME = 'tmp_name' ;

    /**
     * The media type the client declared for the file.
     */
    public const string TYPE = 'type' ;
}
