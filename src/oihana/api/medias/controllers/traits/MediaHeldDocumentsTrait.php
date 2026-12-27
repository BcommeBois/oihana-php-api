<?php

namespace oihana\api\medias\controllers\traits ;

use Psr\Http\Message\ServerRequestInterface as Request ;

/**
 * Gives the records a document holds their media in every answer of a documents controller : its lists, its reading, and the
 * document read again after a write.
 *
 * The constructor of the class calls {@see MediaHeldTrait::initializeMediaHeld()}.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\controllers\traits
 */
trait MediaHeldDocumentsTrait
{
    use MediaHeldTrait ;

    /**
     * Completes what the model gave, before it is shown.
     *
     * @param Request|null            $request The current request.
     * @param array<array-key, mixed> $init    The init array given to the model (by reference).
     * @param mixed                   $result  What the model gave (by reference).
     *
     * @return void
     */
    protected function afterModelCall( ?Request $request , array &$init , mixed &$result ) :void
    {
        parent::afterModelCall( $request , $init , $result ) ;

        $this->showMediaHeld( $request , $result ) ;
    }
}
