<?php

namespace oihana\api\commands\tests\auth\traits ;

use GuzzleHttp\Client;

use Symfony\Component\Console\Style\SymfonyStyle;
use org\schema\constants\Schema;

/**
 * Self-healing housekeeping helpers for the `auth:test:*` integration commands.
 *
 * Two safety nets that keep a live instance clean across runs, even when a
 * previous run crashed mid-way (e.g. a 500 after a `POST /users` created the
 * row but before the command captured its `_key`) :
 *
 * - {@see self::sweepTestUsers()} / {@see self::sweepTestResources()} — a
 *   start-of-run sweep that removes any leftover artifact whose name / email
 *   starts with the reserved {@see self::TEST_PREFIX}. Deletions go through the
 *   API so the regular cascade runs (a swept user is removed from Zitadel +
 *   Casbin + its edges, not just from ArangoDB).
 * - {@see self::resolveUserKeyByEmail()} — recovers the `_key` of a user that
 *   was created but whose creation response did not surface it (the exact gap
 *   that orphaned a row once), so the caller can still register it for cleanup.
 *
 * Consumes {@see ApiClientTrait} (`apiGet()` / `apiDelete()`), so the host
 * command must also use that trait. API-only : no ArangoDB dependency, so any
 * `auth:test:*` command can compose it as-is.
 *
 * @package oihana\api\commands\tests\auth\traits
 * @author  Marc Alcaraz
 */
trait ApiTestHousekeepingTrait
{
    /**
     * The reserved prefix every ephemeral test artifact is named / emailed with.
     * A sweep only ever touches documents carrying it — never real data.
     */
    public const string TEST_PREFIX = '__test_' ;

    /**
     * Resolves a user `_key` from its (unique) email.
     *
     * Used as a fallback when a `POST /users` succeeded server-side but the
     * response did not expose the `_key` (so the caller can still schedule the
     * row for cleanup instead of leaking it).
     *
     * @param Client $client The API client.
     * @param string $email  The exact email to look up.
     *
     * @return string|null The matching user `_key`, or `null`.
     */
    protected function resolveUserKeyByEmail( Client $client , string $email ) : ?string
    {
        if( $email === '' )
        {
            return null ;
        }

        $users = $this->apiGet( $client , '/users?limit=500' ) ;

        if( !is_array( $users ) )
        {
            return null ;
        }

        foreach( $users as $user )
        {
            if( is_array( $user ) && ( $user[ Schema::EMAIL ] ?? null ) === $email )
            {
                $key = $user[ Schema::_KEY ] ?? null ;

                return is_string( $key ) ? $key : null ;
            }
        }

        return null ;
    }

    /**
     * Removes leftover test users (email starting with {@see self::TEST_PREFIX}).
     *
     * Best-effort, capped at the first page : intended for a development /
     * staging instance where the test residue is tiny. Each removal goes through
     * `DELETE /users/{key}` so the Zitadel + Casbin + edge cascade runs.
     *
     * @param Client       $client The API client.
     * @param SymfonyStyle $io     The IO style (reports how many were swept).
     * @param string       $prefix The email prefix to match. Default {@see self::TEST_PREFIX}.
     */
    protected function sweepTestUsers( Client $client , SymfonyStyle $io , string $prefix = self::TEST_PREFIX ) : void
    {
        $users = $this->apiGet( $client , '/users?limit=500' ) ;

        if( !is_array( $users ) )
        {
            return ;
        }

        $removed = 0 ;

        foreach( $users as $user )
        {
            $email = is_array( $user ) ? (string) ( $user[ Schema::EMAIL ] ?? '' ) : '' ;
            $key   = is_array( $user ) ? ( $user[ Schema::_KEY ] ?? null )         : null ;

            if( $key !== null && str_starts_with( $email , $prefix ) && $this->apiDelete( $client , "/users/$key" ) )
            {
                $removed++ ;
            }
        }

        if( $removed > 0 )
        {
            $io->writeln( "  <comment>· swept $removed leftover test user(s)</comment>" ) ;
        }
    }

    /**
     * Removes leftover documents of a CRUD resource whose `name` starts with
     * {@see self::TEST_PREFIX} (e.g. `/profiles`, `/roles`).
     *
     * Best-effort, capped at the first page. Each removal goes through
     * `DELETE {route}/{key}`.
     *
     * @param Client       $client The API client.
     * @param SymfonyStyle $io     The IO style (reports how many were swept).
     * @param string       $route  The collection route, e.g. `/profiles`.
     * @param string       $prefix The name prefix to match. Default {@see self::TEST_PREFIX}.
     */
    protected function sweepTestResources( Client $client , SymfonyStyle $io , string $route , string $prefix = self::TEST_PREFIX ) : void
    {
        $rows = $this->apiGet( $client , "$route?limit=500" ) ;

        if( !is_array( $rows ) )
        {
            return ;
        }

        $removed = 0 ;

        foreach( $rows as $row )
        {
            $name = is_array( $row ) ? (string) ( $row[ Schema::NAME ] ?? '' ) : '' ;
            $key  = is_array( $row ) ? ( $row[ Schema::_KEY ] ?? null )        : null ;

            if( $key !== null && str_starts_with( $name , $prefix ) && $this->apiDelete( $client , "$route/$key" ) )
            {
                $removed++ ;
            }
        }

        if( $removed > 0 )
        {
            $io->writeln( "  <comment>· swept $removed leftover " . trim( $route , '/' ) . "</comment>" ) ;
        }
    }
}
