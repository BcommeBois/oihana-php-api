<?php

namespace oihana\api\medias\interfaces ;

use Closure ;

/**
 * Keeps a task for after the response : who calls does not wait for the mails to leave, nor for a file to be examined.
 *
 * @package oihana\api\medias\interfaces
 * @author  Marc Alcaraz
 */
interface MediaDeferrer
{
    /**
     * Keeps a task for after the response ; runs it at once when none can wait.
     *
     * A task that fails never stops the others, nor the response.
     *
     * @param Closure $task The task ; what it returns is lost.
     *
     * @return void
     */
    public function defer( Closure $task ) :void ;

    /**
     * Whether a task can wait for the response to be sent.
     *
     * @return bool
     */
    public function isAvailable() :bool ;
}
