<?php

namespace oihana\api\controllers\traits ;

use oihana\arango\controllers\traits\AuthorizationContextTrait ;
use oihana\auth\controllers\traits\CapabilityContextTrait ;
use oihana\auth\controllers\traits\PermissionAuthorizerTrait ;
use oihana\controllers\traits\prepare\PrepareBoolean ;
use oihana\exceptions\http\Error403 ;

use Psr\Http\Message\ServerRequestInterface as Request ;

/**
 * Tells whether the caller asks to see what its readers do not : `?manage=true`.
 *
 * It needs the permission that {@see self::PERMISSION} names. When nothing can tell whether the caller holds it, they do not.
 *
 * @package oihana\api\controllers\traits
 * @author  Marc Alcaraz
 */
trait ManageTrait
{
    use AuthorizationContextTrait ,
        CapabilityContextTrait    ,
        PermissionAuthorizerTrait ,
        PrepareBoolean            ;

    /**
     * The parameter that asks to see everything : `?manage=true`.
     */
    public const string MANAGE = 'manage' ;

    /**
     * The option of the permission `?manage=true` needs : its subject, `legal.draft:get` for instance.
     */
    public const string PERMISSION = 'permission' ;

    /**
     * The subject of the permission `?manage=true` needs, if any.
     */
    protected readonly ?string $permission ;

    /**
     * Whether the caller asks to see everything, and may.
     *
     * @param Request|null         $request The request.
     * @param array<string, mixed> $init    The options of the route.
     *
     * @return bool False when they do not ask.
     *
     * @throws Error403 When they ask without the permission.
     */
    protected function manages( ?Request $request , array $init ) :bool
    {
        if( $this->prepareBoolean( $request , $init , name : self::MANAGE ) !== true )
        {
            return false ;
        }

        if( !$this->mayManage( $request ) )
        {
            throw new Error403( 'Seeing everything needs the permission to write it' ) ;
        }

        return true ;
    }

    /**
     * Whether the caller may see everything, whether they ask or not.
     *
     * @param Request|null $request The request.
     *
     * @return bool False when nothing can tell it.
     */
    protected function mayManage( ?Request $request ) :bool
    {
        $authorizer = $this->buildPermissionAuthorizer( $request ) ;

        return $authorizer !== null && $this->permission !== null && $authorizer( $this->permission ) ;
    }
}
