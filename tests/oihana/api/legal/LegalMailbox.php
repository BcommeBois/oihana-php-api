<?php

namespace tests\oihana\api\legal ;

use Closure ;

use oihana\medias\interfaces\MediaMailer ;

/**
 * Keeps the mails instead of sending them.
 *
 * @package tests\oihana\api\legal
 * @author  Marc Alcaraz
 */
final class LegalMailbox implements MediaMailer
{
    /**
     * What happens when a mail leaves, if anything.
     */
    public ?Closure $onSend = null ;

    /**
     * The mails, the first one first : each one holds what {@see self::sendTemplate()} received.
     *
     * @var list<array<string, mixed>>
     */
    public array $mails = [] ;

    /**
     * @param array<string, mixed> $variables
     */
    public function sendTemplate( string $to , string $subject , string $template , array $variables = [] , ?string $toName = null ) :void
    {
        if( $this->onSend !== null )
        {
            ( $this->onSend )( $to ) ;
        }

        $this->mails[] = [ 'to' => $to , 'subject' => $subject , 'template' => $template , 'variables' => $variables , 'toName' => $toName ] ;
    }
}
