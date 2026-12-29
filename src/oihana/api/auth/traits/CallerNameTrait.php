<?php

namespace oihana\api\auth\traits ;

use oihana\api\auth\CurrentCaller ;
use oihana\api\auth\m2m\ServiceCall ;

use oihana\arango\models\Documents ;

use org\schema\constants\Schema ;

use function oihana\core\env\processUserName ;

/**
 * Says, in a security alert, who did what the alert tells.
 *
 * The class that uses it has `$caller`, a {@see CurrentCaller} or `null`, `$serviceCall`, a {@see ServiceCall} or `null`,
 * `$console`, whether the code runs in a command of the server, and `$users`, the {@see Documents} of the accounts.
 *
 * @package oihana\api\auth\traits
 * @author  Marc Alcaraz
 */
trait CallerNameTrait
{
    use AccountAlertTrait ;

    /**
     * Names who is calling : a person, a service account, or a command of the server.
     *
     * @return string A name, or what is known of the author.
     */
    protected function callerName() :string
    {
        $identifier = $this->caller?->identifier ;

        if( $identifier !== null )
        {
            $service = $this->serviceCall?->verifiedKey() === null ? '' : $this->line( $this->serviceCall->name ?? $this->serviceCall->key ) ;

            if( $service !== '' )
            {
                return 'le compte de service ' . $service ;
            }

            $name = $this->name( $this->read( $this->users , Schema::IDENTIFIER , $identifier , [ Schema::GIVEN_NAME , Schema::FAMILY_NAME ] ) ) ;

            return $name !== '' ? $name : 'un compte sans nom (identifiant ' . $this->line( $identifier ) . ')' ;
        }

        return $this->console
            ? 'une commande du serveur, lancée par ' . ( processUserName() ?? 'un compte inconnu' )
            : 'personne de connecté' ;
    }
}
