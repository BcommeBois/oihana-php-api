<?php

namespace tests\oihana\api\contact ;

use Slim\Psr7\UploadedFile ;

/**
 * A file sent, that remembers where it was moved to.
 *
 * @package tests\oihana\api\contact
 * @author  Marc Alcaraz
 */
final class ContactUpload extends UploadedFile
{
    /**
     * Where it was moved to ; null while it was not.
     */
    public ?string $movedTo = null ;

    public function moveTo( $targetPath ) :void
    {
        $this->movedTo = $targetPath ;

        parent::moveTo( $targetPath ) ;
    }
}
