<?php

namespace oihana\api\config;

use oihana\api\config\enums\ConfigDiffKey;

/**
 * Structural diff between two parsed TOML configuration trees.
 *
 * Compares the **set of keys** of a reference configuration (the committed,
 * secret-free contract) against a candidate configuration (the active, merged
 * config). Values are deliberately ignored: only presence / absence of a key
 * path matters, so environment-specific values and `{{{…}}}` template
 * placeholders never produce false positives.
 *
 * A nested associative array is descended into; a list array (e.g.
 * `passthrough = [ … ]` or a `[[table]]` array-of-tables) is treated as a
 * single leaf — its internal order / cardinality is not part of the
 * "key structure" contract.
 *
 * @package oihana\api\config
 * @author  Marc Alcaraz
 */
class ConfigDiff
{
    /**
     * Compares the reference tree against the candidate tree.
     *
     * @param array<array-key,mixed> $reference The contract (the committed base config).
     * @param array<array-key,mixed> $candidate The config under test (the merged config).
     *
     * @return array{ missing: list<string>, extra: list<string> }
     *         `missing` : key paths present in `$reference` but absent from
     *                     `$candidate`. `extra` : the reverse. Both sorted.
     */
    public function compare( array $reference , array $candidate ) :array
    {
        $ref = $this->flatten( $reference ) ;
        $can = $this->flatten( $candidate ) ;

        $missing = array_values( array_diff( array_keys( $ref ) , array_keys( $can ) ) ) ;
        $extra   = array_values( array_diff( array_keys( $can ) , array_keys( $ref ) ) ) ;

        sort( $missing ) ;
        sort( $extra ) ;

        return [ ConfigDiffKey::MISSING => $missing , ConfigDiffKey::EXTRA => $extra ] ;
    }

    /**
     * Flattens a nested configuration tree into a map of dotted key paths.
     *
     * Only associative arrays are descended; list arrays and scalars become
     * leaves. The returned values are irrelevant (always `true`) — callers
     * compare on the keys.
     *
     * @param array<array-key,mixed> $tree
     * @param string              $prefix
     *
     * @return array<string,true>
     */
    public function flatten( array $tree , string $prefix = '' ) :array
    {
        $out = [] ;

        foreach( $tree as $key => $value )
        {
            $path = $prefix === '' ? (string) $key : $prefix . '.' . $key ;

            if( is_array( $value ) && $value !== [] && !array_is_list( $value ) )
            {
                foreach( $this->flatten( $value , $path ) as $childPath => $_ )
                {
                    $out[ $childPath ] = true ;
                }
            }
            else
            {
                $out[ $path ] = true ;
            }
        }

        return $out ;
    }

    /**
     * Flattens a nested configuration tree into a map of dotted key paths to
     * their leaf values. Same descent rules as {@see self::flatten()} — list
     * arrays and scalars are leaves — but the value is preserved, so callers
     * can inspect it (e.g. to detect an unset secret).
     *
     * @param array<array-key,mixed> $tree
     * @param string              $prefix
     *
     * @return array<string,mixed>
     */
    public function flattenValues( array $tree , string $prefix = '' ) :array
    {
        $out = [] ;

        foreach( $tree as $key => $value )
        {
            $path = $prefix === '' ? (string) $key : $prefix . '.' . $key ;

            if( is_array( $value ) && $value !== [] && !array_is_list( $value ) )
            {
                foreach( $this->flattenValues( $value , $path ) as $childPath => $childValue )
                {
                    $out[ $childPath ] = $childValue ;
                }
            }
            else
            {
                $out[ $path ] = $value ;
            }
        }

        return $out ;
    }
}
