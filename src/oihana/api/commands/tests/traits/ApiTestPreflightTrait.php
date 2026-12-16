<?php

namespace oihana\api\commands\tests\traits ;

use Symfony\Component\Console\Style\SymfonyStyle ;

use GuzzleHttp\Client ;

use oihana\enums\http\HttpStatusCode ;
use oihana\enums\Pagination ;

/**
 * What a live test command checks before it seeds anything.
 *
 * 🚨 **A dead token makes a whole run look like a regression.** Every request
 * answers `401`, so each positive assertion finds nothing and fails, and each
 * « does NOT return » assertion passes trivially. The report then reads like a
 * broken surface when the only broken thing is the token. The same goes for a
 * server that is not up, and for a role that cannot read the surface under test.
 *
 * So the door is tried once, on the cheapest read there is, and the run stops
 * before a single fixture is posed.
 *
 * Consumes {@see \oihana\api\commands\tests\auth\traits\ApiClientTrait}
 * (`apiGetStatus()`) — the host command must compose it too.
 *
 * 🔑 Emptying the rate-limit counters lives apart, in
 * {@see ApiTestRateLimitTrait} : it needs a Memcached client where this needs an
 * HTTP one, and a command that tries the door does not necessarily hold a cache.
 *
 * @package oihana\api\commands\tests\traits
 * @author  Marc Alcaraz
 */
trait ApiTestPreflightTrait
{
    /**
     * The cheapest read there is : one row, so the probe costs nothing.
     *
     * 🔑 The parameter is named from the library's own vocabulary rather than
     * written out, so a surface that renames it renames this too.
     */
    private const string ONE_ROW = '?' . Pagination::LIMIT . '=1' ;

    /**
     * Tries the door once : is the server there, is the token alive, does the role
     * open the surface under test.
     *
     * The `403` sentence is the caller's, because it is the only part that is the
     * caller's business — **which** surface, and **which** permission opens it. The
     * other two are the same for everybody : a token to renew, or a server to start.
     *
     * @param Client   $client    The API client.
     * @param string   $probePath The surface to try, without a query.
     * @param string   $forbidden What a `403` means here — the surface and the permission that opens it.
     * @param string[] $andAlso   Extra lines shown with the `401`, when the command has something of its own to say.
     *
     * @return bool Whether the run may go on.
     */
    protected function assertApiReachableAndAuthorized
    (
        SymfonyStyle $io ,
        Client       $client ,
        string       $probePath ,
        string       $forbidden ,
        array        $andAlso = []
    )
    :bool
    {
        $status = $this->apiGetStatus( $client , $probePath . self::ONE_ROW ) ;

        // The ladder reads in the order the obstacles come : no server, no token,
        // no permission.
        if( $status === 0 )
        {
            $io->error
            ([
                'API unreachable — no HTTP response.' ,
                'Check that the server is up and that --url (or the configured baseUrl) points to the right host.' ,
            ]) ;

            return false ;
        }

        if( $status === HttpStatusCode::UNAUTHORIZED )
        {
            $io->error( array_merge
            (
                [ 'Authentication failed (HTTP 401) — generate a fresh PKCE token and re-run with --token <new_token>.' ] ,
                $andAlso
            )) ;

            return false ;
        }

        if( $status === HttpStatusCode::FORBIDDEN )
        {
            $io->error( "Authorization failed (HTTP 403) — $forbidden" ) ;

            return false ;
        }

        return true ;
    }
}
