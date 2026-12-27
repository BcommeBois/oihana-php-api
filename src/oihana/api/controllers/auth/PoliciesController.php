<?php

namespace oihana\api\controllers\auth;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use Exception;

use oihana\api\controllers\traits\DeletedIdsTrait;
use oihana\api\enums\ApiReason;
use oihana\api\enums\ApiRefusalField;
use oihana\api\http\Refusal;
use oihana\api\medias\controllers\MediaDocumentsController;
use oihana\api\medias\enums\MediaRelation;
use oihana\arango\auth\traits\CasbinSyncTrait;
use oihana\arango\enums\Arango;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\Output;

use org\schema\constants\Schema;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

use ReflectionException;

/**
 * Controller for managing policys with protection enforcement.
 *
 * Extends the {@see MediaDocumentsController}, for a policy may have an icon, to add business rules:
 * - Policys marked as `protected: true` cannot be deleted
 * - Policys marked as `system: true` cannot be deleted or renamed
 *
 * Policys are groups of permissions designed for applications (M2M),
 * similar to how roles group permissions for users.
 *
 * @package oihana\api\controllers\auth
 * @author  Marc Alcaraz
 */
class PoliciesController extends MediaDocumentsController
{
    /**
     * Creates a new PoliciesController instance.
     *
     * @param Container $container The DI container reference.
     * @param array     $init      Supports:
     *                             - {@see self::CASBIN_SYNC}
     *                             - the keys of {@see MediaRelation}, when the policies have an icon
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function __construct( Container $container , array $init = [] )
    {
        parent::__construct( $container , $init ) ;

        $this->initializeCasbinSync( $init , $container ) ;
    }

    use CasbinSyncTrait ,
        DeletedIdsTrait ;

    /**
     * Deletes one or more policys with protection enforcement.
     *
     * @param Request|null $request The PSR-7 request object.
     * @param Response|null $response The PSR-7 response object.
     * @param array $args Route placeholders (expects 'id' key).
     * @param array $init Optional settings for the model layer.
     *
     * @return mixed A 403 response if any policy is restricted, otherwise the parent result.
     */
    public function delete
    (
        ?Request  $request  = null ,
        ?Response $response = null ,
        array     $args     = []   ,
        array     $init     = []
    )
    :mixed
    {
        try
        {
            $refusal = $this->checkProtection( $request , $args ) ;

            if( $refusal !== null )
            {
                return $this->fail
                (
                    request  : $request ,
                    response : $response ,
                    code     : HttpStatusCode::FORBIDDEN ,
                    details  : $refusal->details ,
                    options  : $refusal->options()
                ) ;
            }

            // The cleanup of Casbin tuples derived from this policy (rbac
            // rows keyed on every service / role currently attached to it)
            // is wired automatically via the policies model `beforeDelete`
            // signal — see CasbinPolicySync::registerPolicyDelete. So every
            // delete path (HTTP, CLI, raw model call, future cascade) now
            // cleans `rbac` without requiring controller-side glue.
            return parent::delete( $request , $response , $args , $init ) ;
        }
        catch( Exception $e )
        {
            return $this->fail
            (
                request  : $request ,
                response : $response ,
                code     : HttpStatusCode::INTERNAL_SERVER_ERROR ,
                details  : $e->getMessage()
            ) ;
        }
    }

    /**
     * Updates a policy with protection enforcement.
     *
     * @param Request|null  $request  The PSR-7 request object.
     * @param Response|null $response The PSR-7 response object.
     * @param array         $args     Route placeholders (expects 'id' key).
     * @param array         $init     Optional settings for the model layer.
     *
     * @return mixed A 403 response if restricted, otherwise the parent result.
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function patch
    (
        ?Request  $request  = null ,
        ?Response $response = null ,
        array     $args     = []   ,
        array     $init     = []
    )
    :mixed
    {
        try
        {
            $id = $args[ Arango::ID ] ?? null ;

            if( $id )
            {
                $policy = $this->model->get([ Arango::VALUE => $id ]) ;

                if( $policy )
                {
                    // Cannot rename a system policy
                    $body = $request?->getParsedBody() ;

                    if( ( $policy->system ?? false ) && is_array( $body ) && array_key_exists( Schema::NAME , $body ) )
                    {
                        return $this->fail
                        (
                            request  : $request ,
                            response : $response ,
                            code     : HttpStatusCode::FORBIDDEN ,
                            details  : "Cannot rename the system policy \"$policy->name\"" ,
                            options  : [ Output::REASON => ApiReason::POLICY_SYSTEM , ApiRefusalField::POLICY => $policy->name ]
                        ) ;
                    }
                }
            }

            return parent::patch( $request , $response , $args , $init ) ;
        }
        catch( Exception $e )
        {
            return $this->fail
            (
                request  : $request ,
                response : $response ,
                code     : HttpStatusCode::INTERNAL_SERVER_ERROR ,
                details  : $e->getMessage()
            ) ;
        }
    }

    /**
     * Creates a new policy.
     *
     * @param Request|null  $request  The PSR-7 request object.
     * @param Response|null $response The PSR-7 response object.
     * @param array         $args     Route placeholders.
     * @param array         $init     Optional settings for the model layer.
     *
     * @return mixed The parent result.
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function post
    (
        ?Request  $request  = null ,
        ?Response $response = null ,
        array     $args     = []   ,
        array     $init     = []
    )
    :mixed
    {
        try
        {
            return parent::post( $request , $response , $args , $init ) ;
        }
        catch( Exception $e )
        {
            return $this->fail
            (
                request  : $request ,
                response : $response ,
                code     : HttpStatusCode::INTERNAL_SERVER_ERROR ,
                details  : $e->getMessage()
            ) ;
        }
    }

    // =========================================================================
    // Private
    // =========================================================================

    /**
     * Check if any of the targeted policies are protected or system.
     *
     * @param Request|null $request The PSR-7 request, whose `id` query parameter lists the ids without a route id.
     * @param array        $args    Route arguments containing the document ID(s).
     *
     * @return Refusal|null Why a policy is restricted, null otherwise.
     */
    private function checkProtection( ?Request $request , array $args ) :?Refusal
    {
        $ids = $this->deletedIds( $request , $args ) ;

        foreach( $ids as $policyId )
        {
            $policy = $this->model->get([ Arango::VALUE => $policyId ]) ;

            if( !$policy )
            {
                continue ;
            }

            if( $policy->protected ?? false )
            {
                return new Refusal( ApiReason::POLICY_PROTECTED , "Cannot delete the protected policy \"$policy->name\"" , [ ApiRefusalField::POLICY => $policy->name ] ) ;
            }

            if( $policy->system ?? false )
            {
                return new Refusal( ApiReason::POLICY_SYSTEM , "Cannot delete the system policy \"$policy->name\"" , [ ApiRefusalField::POLICY => $policy->name ] ) ;
            }
        }

        return null ;
    }
}
