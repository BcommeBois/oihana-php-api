<?php

namespace oihana\api\controllers\auth\traits;

use Casbin\Exceptions\CasbinException;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use oihana\api\enums\ApiReason;
use oihana\api\enums\ApiRefusalField;
use oihana\api\http\Refusal;
use oihana\auth\casbin\traits\EnforcerTrait;
use oihana\arango\clients\exceptions\ArangoException;
use oihana\arango\enums\Arango;
use oihana\controllers\enums\Skin;
use oihana\exceptions\BindException;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

use ReflectionException;

use function oihana\auth\helpers\casbinSafeSubject;

/**
 * Anti-escalation guard for inline policy attachment at service creation.
 *
 * Both `POST /services` (admin) and `POST /me/services` (self-service) accept
 * a `policies: [...]` body that wires the freshly created M2M service to one
 * or more existing policies. Without this trait, an operator could attach a
 * policy whose permission set exceeds their own — the resulting M2M token
 * would then call routes the operator personally cannot reach, an indirect
 * privilege escalation through the inline body.
 *
 * The trait re-uses the same semantics as `AuthEdgesController::MODE_POLICY`
 * applied on the `POST /services/{id}/policies/{targetId}` edge route :
 * the caller must hold every `(object, action)` pair contained in each
 * policy. The check is keyed on the caller's Zitadel `sub` and runs against
 * the Casbin enforcer's implicit permissions for that subject.
 *
 * Required composition on the consumer :
 * - `protected ?Documents $policiesModel` — typically supplied via
 *   {@see ZitadelServiceTrait::initializeZitadelService()}.
 * - `protected ?LoggerInterface $logger` (inherited from the controller
 *   base) is optional and only used for diagnostic warnings.
 *
 * @package oihana\api\controllers\auth\traits
 * @author  Marc Alcaraz
 */
trait PolicyAttachmentValidationTrait
{
    use EnforcerTrait ;

    /**
     * Initialization key for the Casbin domain (e.g. the active API
     * identifier `my-api`).
     */
    public const string DOMAIN = 'domain' ;

    /**
     * The Casbin domain (= the active API identifier) the policies live in.
     */
    protected string $domain = '' ;

    /**
     * Wires the enforcer + domain dependencies from the controller `$init`.
     *
     * @param array          $init      The init array.
     * @param Container|null $container The DI container.
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     */
    protected function initializePolicyAttachmentValidation( array $init , ?Container $container ) :void
    {
        $this->initializeEnforcer( $init , $container ) ;
        $this->domain   = $init[ self::DOMAIN ] ?? '' ;
    }

    /**
     * Returns why the request is refused when the caller does NOT hold
     * every permission contained in the requested policies, null otherwise.
     *
     * Returns null silently (fail-open) when the enforcer or the policies
     * model is not wired — never blocks the call on a misconfigured DI,
     * the upstream `Authorized` middleware still gates the route.
     *
     * @param string $callerSub  The caller's Zitadel `sub` (used as the
     *                           Casbin subject after `safeSubject`).
     * @param array  $policyKeys The policy `_key`s about to be attached.
     *
     * @return Refusal|null Why the request is refused, or null when free to proceed.
     *
     * @throws ArangoException
     * @throws BindException
     * @throws CasbinException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    protected function validatePolicyAttachmentPermissions( string $callerSub , array $policyKeys ) :?Refusal
    {
        if( !$this->enforcer || !( $this->policiesModel ?? null ) )
        {
            return null ;
        }

        $userPermissions = $this->enforcer->getImplicitPermissionsForUser
        (
            casbinSafeSubject( $callerSub ) ,
            $this->domain
        ) ;

        $userPermSet = [] ;

        foreach( $userPermissions as $perm )
        {
            // perm format: [sub, domain, object, action, effect]
            $key = ( $perm[2] ?? '' ) . ':' . ( $perm[3] ?? '' ) ;
            $userPermSet[ $key ] = true ;
        }

        foreach( $policyKeys as $policyKey )
        {
            $policy = $this->policiesModel->get
            ([
                Arango::VALUE => $policyKey ,
                Arango::SKIN  => Skin::FULL ,
            ]) ;

            if( !$policy )
            {
                return new Refusal( ApiReason::POLICY_UNKNOWN , "Policy $policyKey not found" , [ ApiRefusalField::POLICY => $policyKey ] ) ;
            }

            $policyPermissions = $policy->permissions ?? [] ;

            foreach( $policyPermissions as $permission )
            {
                $key = ( $permission->object ?? '' ) . ':' . ( $permission->action ?? '' ) ;

                if( !isset( $userPermSet[ $key ] ) )
                {
                    $subject = $permission->subject ?? $key ;
                    $name    = $policy->name ?? $policyKey ;

                    return new Refusal
                    (
                        ApiReason::PERMISSION_NOT_HELD ,
                        "You do not have permission \"$subject\" required by policy \"$name\"" ,
                        [
                            ApiRefusalField::PERMISSION => $subject ,
                            ApiRefusalField::POLICY     => $name ,
                        ]
                    ) ;
                }
            }
        }

        return null ;
    }
}
