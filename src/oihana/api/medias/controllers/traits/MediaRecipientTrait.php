<?php

namespace oihana\api\medias\controllers\traits ;

use InvalidArgumentException ;

use DI\Container ;

use oihana\api\medias\enums\MediaShareField ;
use oihana\api\medias\enums\MediaShareRecipient ;

use org\schema\constants\Schema ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;
use Psr\Http\Message\ServerRequestInterface as Request ;

/**
 * Gives the recipients of the shares what shows them, once they are read : a user, his photo ({@see MediaPortraitTrait}) ; a
 * role, its icon ({@see MediaHeldTrait}).
 *
 * A recipient is a user or a role, told by its `additionalType` : both may have the same key, and neither is given what belongs
 * to the other.
 *
 * ```php
 * new MediaSharesController( $container ,
 * [
 *     MediaRelation::HELD        => [ 'icon' => [ MediaShareField::RECIPIENT => 'model:roles' ] ] ,
 *     MediaRelation::HELD_READER => MediaHeldReader::class ,
 *     MediaRelation::PORTRAITS   => MediaPortraits::class ,
 * ]) ;
 *
 * $this->showMediaRecipients( $request , $recipients ) ;                          // [ { "additionalType" : "user" , "_key" : "12" , … } , … ]
 * $this->showMediaRecipients( $request , $shares , MediaShareField::RECIPIENT ) ; // [ { "role" : "view" , "recipient" : { … } } , … ]
 * ```
 *
 * In both cases, the model of the roles is given under {@see MediaShareField::RECIPIENT}.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\controllers\traits
 */
trait MediaRecipientTrait
{
    use MediaHeldTrait     ,
        MediaPortraitTrait ;

    /**
     * Sets what shows the recipients from the options of the controller : those of {@see MediaHeldTrait} and of
     * {@see MediaPortraitTrait}.
     *
     * @param Container               $container The DI container.
     * @param array<array-key, mixed> $init      The options of the controller.
     *
     * @return static
     *
     * @throws ContainerExceptionInterface
     * @throws InvalidArgumentException    If an option is not what it should be.
     * @throws NotFoundExceptionInterface
     */
    protected function initializeMediaRecipients( Container $container , array $init ) :static
    {
        return $this->initializeMediaHeld( $container , $init )
                    ->initializeMediaPortraits( $container , $init ) ;
    }

    /**
     * Gives the users among some recipients their photo, and the roles their icon : one reading for the users, one for the roles.
     *
     * @param Request|null            $request  The current request : who reads.
     * @param array<array-key, mixed> $result   The recipients, or the records that hold one each (by reference).
     * @param string|null             $property The property of these records that holds the recipient ; null for the recipients themselves.
     *
     * @return void
     */
    protected function showMediaRecipients( ?Request $request , array &$result , ?string $property = null ) :void
    {
        $roles = [] ;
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

            $type = is_array( $recipient ) ? ( $recipient[ Schema::ADDITIONAL_TYPE ] ?? null ) : null ;

            if ( $type === MediaShareRecipient::ROLE )
            {
                $roles[] = [ MediaShareField::RECIPIENT => &$recipient ] ;
            }
            elseif ( $type === MediaShareRecipient::USER )
            {
                $users[] = &$recipient ;
            }
        }

        unset( $record ) ;

        $this->showMediaHeld( $request , $roles ) ;
        $this->showMediaPortraits( $users ) ;
    }
}
