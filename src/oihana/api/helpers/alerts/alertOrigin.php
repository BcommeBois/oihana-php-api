<?php

namespace oihana\api\helpers\alerts ;

/**
 * Says where an alert comes from — the first line of an alert email : the environment, the machine and the
 * directory of the instance.
 *
 * The machine is the name the configuration gives it, followed by the system name between parentheses — the one
 * SSH shows, to find the machine : `api-vm (host-1)`. Without a name, or with the system name itself, the system
 * name stands alone. An empty part is left out.
 *
 * @param string      $environment The environment, already in capitals (`STAGING`).
 * @param mixed       $machine     The name of the machine, or nothing.
 * @param string      $directory   The directory of the instance.
 * @param string|null $hostname    The system name of the machine ; null reads it (`gethostname()`).
 *
 * @return string The origin, e.g. `STAGING — api-vm (host-1) — /srv/api`.
 *
 * @package oihana\api\helpers\alerts
 * @author  Marc Alcaraz
 */
function alertOrigin( string $environment , mixed $machine , string $directory , ?string $hostname = null ) :string
{
    $hostname = trim( $hostname ?? (string) gethostname() ) ;
    $name     = is_string( $machine ) ? trim( $machine ) : '' ;

    $where = match( true )
    {
        $name === '' , $name === $hostname => $hostname ,
        $hostname === ''                   => $name ,
        default                            => $name . ' (' . $hostname . ')' ,
    } ;

    return implode( ' — ' , array_filter( [ trim( $environment ) , $where , trim( $directory ) ] , fn( string $part ) => $part !== '' ) ) ;
}
