<?php

namespace oihana\api\medias\controllers\traits ;

use oihana\api\medias\enums\MediaShareRecipient ;

use org\schema\constants\Schema ;

/**
 * Gives the recipients of the shares what shows them, once they are read : a user, his photo ({@see MediaPortraitTrait}).
 *
 * A recipient is a user or a role, told by its `additionalType` : a role never has the photo of the user of the same key.
 *
 * ```php
 * $this->showMediaRecipients( $recipients ) ;                          // [ { "additionalType" : "user" , "_key" : "12" , … } , … ]
 * $this->showMediaRecipients( $shares , MediaShareField::RECIPIENT ) ; // [ { "role" : "view" , "recipient" : { … } } , … ]
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\controllers\traits
 */
trait MediaRecipientTrait
{
    use MediaPortraitTrait ;

    /**
     * Gives the users among some recipients the photo to show, all of them in one reading.
     *
     * @param array<array-key, mixed> $result   The recipients, or the records that hold one each (by reference).
     * @param string|null             $property The property of these records that holds the recipient ; null for the recipients themselves.
     *
     * @return void
     */
    protected function showMediaRecipients( array &$result , ?string $property = null ) :void
    {
        $users = [] ;

        foreach ( $result as &$record )
        {
            if ( $property === null )
            {
                $recipient = &$record ;
            }
            elseif ( is_array( $record ) && isset( $record[ $property ] ) )
            {
                $recipient = &$record[ $property ] ;
            }
            else
            {
                continue ;
            }

            if ( is_array( $recipient ) && ( $recipient[ Schema::ADDITIONAL_TYPE ] ?? null ) === MediaShareRecipient::USER )
            {
                $users[] = &$recipient ;
            }
        }

        unset( $record ) ;

        $this->showMediaPortraits( $users ) ;
    }
}
