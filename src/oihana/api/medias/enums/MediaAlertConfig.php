<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * The keys of the settings an alert of the media library reads ({@see \oihana\api\medias\MediaRoomAlerter}) : who
 * receives it, where it comes from, who sends it.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaAlertConfig
{
    use ConstantsTrait ;

    /**
     * The addresses that receive the alerts.
     */
    public const string EMAILS = 'emails' ;

    /**
     * Whether the alerts leave.
     */
    public const string ENABLED = 'enabled' ;

    /**
     * The name of the environment, told by the alert.
     */
    public const string ENVIRONMENT = 'environment' ;

    /**
     * The address of the sender.
     */
    public const string FROM = 'from' ;

    /**
     * The name of the sender.
     */
    public const string FROM_NAME = 'fromName' ;

    /**
     * The name of the machine, told by the alert.
     */
    public const string MACHINE = 'machine' ;
}
