<?php

namespace oihana\api\controllers\legal ;

use Throwable ;

use oihana\arango\enums\Arango ;
use oihana\controllers\enums\Skin ;
use oihana\exceptions\http\Error404 ;

use org\schema\constants\Schema ;

use Psr\Http\Message\ResponseInterface as Response ;
use Psr\Http\Message\ServerRequestInterface as Request ;

use xyz\oihana\schema\auth\User ;

/**
 * The routes by which who follows the texts reads those of one person, and what they answered.
 *
 * | Route | Method |
 * |---|---|
 * | `GET /users/{id}/legal`            | {@see self::list()}           |
 * | `GET /users/{id}/legal/agreements` | {@see self::listAgreements()} |
 *
 * They answer what `GET /me/legal` and `GET /me/legal/agreements` answer to that person ({@see MeLegalController}). Nobody answers
 * for somebody else : nothing is written here.
 *
 * An account that is not found receives `404`. The routes decide who may ask.
 *
 * @package oihana\api\controllers\legal
 * @author  Marc Alcaraz
 */
class UsersLegalController extends LegalAgreementsController
{
    /**
     * Reads the texts of a person, without what they say : `GET /users/{id}/legal`. Each one tells whether it waits for them.
     *
     * @param Request|null         $request  The request.
     * @param Response|null        $response The response.
     * @param array<string, mixed> $args     The arguments of the route : `id`, the key of the account.
     * @param array<string, mixed> $init     The values the route gives to `lang` and `pending` when the request does not.
     *
     * @return mixed The texts.
     *
     * @throws Throwable When the base cannot be read.
     */
    public function list( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        return $this->answer( $request , $response , function() use ( $request , $response , $args , $init ) :mixed
        {
            $account = $this->accountOf( $args ) ;
            $roles   = $account->{ User::ROLES } ?? null ;
            $roles   = is_array( $roles ) ? $roles : [] ;

            return $this->documentsFor( $request , $response , $init , $account->{ Schema::_KEY } , $roles ) ;
        }) ;
    }

    /**
     * Reads what a person answered, the last one first, without what the texts say : `GET /users/{id}/legal/agreements`.
     *
     * @param Request|null         $request  The request.
     * @param Response|null        $response The response.
     * @param array<string, mixed> $args     The arguments of the route : `id`, the key of the account.
     * @param array<string, mixed> $init     The value the route gives to `lang` when the request does not.
     *
     * @return mixed The answers.
     *
     * @throws Throwable When the base cannot be read.
     */
    public function listAgreements( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        return $this->answer( $request , $response , function() use ( $request , $response , $args , $init ) :mixed
        {
            return $this->agreementsFor( $request , $response , $init , $this->accountOf( $args )->{ Schema::_KEY } ) ;
        }) ;
    }

    /**
     * Reads the account a route is about, with its roles.
     *
     * @param array<string, mixed> $args The arguments of the route.
     *
     * @return object
     *
     * @throws Error404  When there is no such account.
     * @throws Throwable When the base cannot be read.
     */
    private function accountOf( array $args ) :object
    {
        // The skin `default` holds the roles, without the permissions of each one.
        $key = (string) ( $args[ Arango::ID ] ?? '' ) ;

        return $this->usersModel?->get( [ Arango::VALUE => $key , Arango::SKIN => Skin::DEFAULT ] )
            ?? throw new Error404( 'Not found' ) ;
    }
}
