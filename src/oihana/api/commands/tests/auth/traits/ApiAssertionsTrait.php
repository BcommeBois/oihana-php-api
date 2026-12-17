<?php

namespace oihana\api\commands\tests\auth\traits ;

use GuzzleHttp\Client;

use Symfony\Component\Console\Style\SymfonyStyle;
use org\schema\constants\Schema;
use xyz\oihana\schema\constants\Oihana;

/**
 * Shared assertion + scenario helpers for the `auth:test:*` integration
 * commands.
 *
 * Every smoke command of the suite reports a stream of pass / fail
 * results on a `SymfonyStyle` io, decides whether a DELETE actually
 * removed something, picks a permission the caller owns, drops a
 * cleanup entry once it ran, and compares an i18n description map
 * against the API response. Before this trait those snippets were
 * copy-pasted across 12+ commands ; the trait centralises them so
 * a future fix lands once.
 *
 * Usage in a consumer command :
 *
 * ```php
 * class AuthTestXxxCommand extends Kernel
 * {
 *     use ApiClientTrait      ,
 *         ApiAssertionsTrait  ;
 *
 *     // ... use $this->check() / $this->dropCleanup() / etc.
 * }
 * ```
 *
 * `pickOwnedPermissionKey()` calls `$this->apiGet( ... )` so the
 * consumer must also use {@see ApiClientTrait} (or expose a compatible
 * `apiGet( Client $client , string $path ) :mixed` method). Every
 * `auth:test:*` command already does.
 *
 * @package oihana\api\commands\tests\auth\traits
 * @author  Marc Alcaraz
 */
trait ApiAssertionsTrait
{
    /**
     * Reports a single assertion to `$io` and returns the updated
     * `[ passed , errors ]` counters.
     *
     * The condition is loosely tested (any truthy value passes) so
     * the helper accepts the variety of shapes the API returns —
     * arrays, strings, booleans, integers.
     *
     * @param SymfonyStyle $io        The IO style used to print the
     *                                check line.
     * @param mixed        $condition The assertion's value.
     * @param string       $label     The label printed next to the
     *                                check mark.
     * @param int          $passed    The current passed counter.
     * @param int          $errors    The current errors counter.
     *
     * @return array{0: int, 1: int} The updated `[ passed , errors ]`.
     */
    protected function check( SymfonyStyle $io , mixed $condition , string $label , int $passed , int $errors ) :array
    {
        if( $condition )
        {
            $io->writeln( "  <info>✓</info> $label" ) ;
            return [ $passed + 1 , $errors ] ;
        }

        $io->writeln( "  <error>✗</error> $label" ) ;
        return [ $passed , $errors + 1 ] ;
    }

    /**
     * Detects whether a DELETE response proves that something was
     * actually removed.
     *
     * The API surfaces several shapes depending on whether one or many
     * keys were targeted :
     *
     *   - A single string `_key` (convention in the route controller).
     *   - The full OLD document as an associative array or stdClass.
     *   - A non-empty list of removed documents.
     *
     * Returns `false` for a `null`, an empty string, an empty list, or
     * an object / array without `_key` / `_id` — every case where the
     * Arango DELETE was a silent no-op.
     */
    protected function deleteReturnedOld( mixed $result ) :bool
    {
        if( $result === null )
        {
            return false ;
        }

        if( is_string( $result ) )
        {
            return $result !== '' ;
        }

        if( is_array( $result ) )
        {
            if( array_is_list( $result ) )
            {
                return count( $result ) > 0 ;
            }

            return !empty( $result[ Schema::_KEY ] ?? $result[ Schema::_ID ] ?? null ) ;
        }

        if( is_object( $result ) )
        {
            return !empty( $result->_key ?? $result->_id ?? null ) ;
        }

        return false ;
    }

    /**
     * Compares an API-returned description against the expected i18n map.
     *
     * The server may surface the description as an associative array
     * or as a stdClass. Every key sent in `$expected` must be present
     * in `$returned` with the same value ; extra keys on the returned
     * side are tolerated.
     *
     * @param mixed                $returned Description value returned by the API.
     * @param array<string,string> $expected Expected i18n map.
     */
    protected function descriptionMatches( mixed $returned , array $expected ) :bool
    {
        if( is_object( $returned ) )
        {
            $returned = (array) $returned ;
        }

        if( !is_array( $returned ) )
        {
            return false ;
        }

        return array_all( $expected , fn( $value , $lang ) => ( $returned[ $lang ] ?? null ) === $value );
    }

    /**
     * Drops a cleanup entry once it has already been executed
     * successfully — keeps the final cleanup log readable.
     *
     * @param array<int, array<int, string>> $cleanup The list of pending `[ method , path ]` tuples.
     * @param string                          $method  The HTTP method of the entry to drop.
     * @param string                          $path    The request path of the entry to drop.
     *
     * @return list<array<int, string>> The cleanup list with the matching entry removed.
     */
    protected function dropCleanup( array $cleanup , string $method , string $path ) :array
    {
        return array_values( array_filter
        (
            $cleanup ,
            fn( array $entry ) => !( $entry[ 0 ] === $method && $entry[ 1 ] === $path )
        )) ;
    }

    /**
     * Resolves a permission `_key` that the caller already owns and is
     * not excluded by `$excludedPerms`.
     *
     * Walks `/me/permissions/effective` (the Casbin implicit-permissions
     * endpoint) and cross-references `GET /permissions` to resolve a
     * `{ object , action }` pair to its `_key`. Wildcards (`*`) are
     * ignored — only fully-qualified permissions can be picked.
     *
     * Consumers can pass `$excludedPerms` to skip permissions already
     * attached to a role / policy under test (the typical use case in
     * `AuthTestRoles` where the test needs a DIFFERENT permission than
     * the one already granted to the role).
     *
     * @param Client $client         The Guzzle client used to hit the
     *                               API (typically the admin client).
     * @param mixed  $mePerms        Output of `GET /me/permissions/effective`
     *                               (array of `[ sub , dom , obj , act , eft ]`).
     * @param array<mixed> $excludedPerms Optional list of permission docs
     *                                   (each carrying a `_key`) to skip.
     *
     * @return string|null An owned permission `_key`, or `null` if none
     *                     could be resolved.
     */
    protected function pickOwnedPermissionKey( Client $client , mixed $mePerms , array $excludedPerms = [] ) :?string
    {
        if( !is_array( $mePerms ) )
        {
            return null ;
        }

        $permsList = $this->apiGet( $client , '/permissions?limit=500' ) ;

        if( !is_array( $permsList ) )
        {
            return null ;
        }

        $excludedKeys = [] ;

        foreach( $excludedPerms as $p )
        {
            $key = is_array( $p ) ? ( $p[ Schema::_KEY ] ?? null ) : ( is_object( $p ) ? ( $p->_key ?? null ) : null ) ;

            if( is_string( $key ) && $key !== '' )
            {
                $excludedKeys[ $key ] = true ;
            }
        }

        foreach( $mePerms as $entry )
        {
            if( !is_array( $entry ) )
            {
                continue ;
            }

            $object = $entry[ 2 ] ?? $entry[ Oihana::OBJECT ] ?? null ;
            $action = $entry[ 3 ] ?? $entry[ Oihana::ACTION ] ?? null ;

            if( !$object || !$action || $object === '*' || $action === '*' )
            {
                continue ;
            }

            foreach( $permsList as $p )
            {
                if( !is_array( $p ) )
                {
                    continue ;
                }

                if( ( $p[ Oihana::OBJECT ] ?? null ) === $object && ( $p[ Oihana::ACTION ] ?? null ) === $action )
                {
                    $key = $p[ Schema::_KEY ] ?? null ;

                    if( is_string( $key ) && !isset( $excludedKeys[ $key ] ) )
                    {
                        return $key ;
                    }
                }
            }
        }

        return null ;
    }
}
