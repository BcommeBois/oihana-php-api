<?php

namespace oihana\api\medias\interfaces ;

use Throwable ;

/**
 * Sends the mails of the media library : the application renders the template and sends it its own way.
 *
 * @package oihana\api\medias\interfaces
 * @author  Marc Alcaraz
 */
interface MediaMailer
{
    /**
     * Renders a template and sends it.
     *
     * @param string               $to        The address of the recipient.
     * @param string               $subject   The subject.
     * @param string               $template  The name of the template.
     * @param array<string, mixed> $variables The variables of the template, by the names of
     *                                        {@see \oihana\api\medias\enums\MediaMailVariable}.
     * @param string|null          $toName    The name of the recipient.
     *
     * @return void
     *
     * @throws Throwable When the mail does not leave.
     */
    public function sendTemplate
    (
        string  $to         ,
        string  $subject    ,
        string  $template   ,
        array   $variables  = [] ,
        ?string $toName     = null
    ) :void ;
}
