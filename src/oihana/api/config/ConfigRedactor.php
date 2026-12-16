<?php

namespace oihana\api\config;

/**
 * Masks sensitive values in a raw TOML document, line by line.
 *
 * Operates on the raw text rather than a parsed tree so key alignment and
 * section order are preserved verbatim. A line `key = <value>` whose leaf key
 * is flagged by the {@see ConfigManifest} has its value replaced by
 * {@see self::REDACTED}.
 *
 * Comments are **stripped by default** (the export targets external review,
 * not documentation) — pass `keepComments: true` to preserve them. Stripping
 * removes whole-line comments, trailing inline comments (`#` outside quotes
 * only, so a `#` inside a string is safe) and collapses the resulting blank
 * runs.
 *
 * @package oihana\api\config
 * @author  Marc Alcaraz
 */
class ConfigRedactor
{
    public function __construct( protected ConfigManifest $manifest ) {}

    /**
     * Matches a simple `key = value` assignment, capturing indentation, the
     * bare key, the ` = ` separator and the value. Quoted keys (CSP
     * directives) and array-of-tables headers don't match and pass through.
     */
    private const string ASSIGNMENT_PATTERN = '/^(\s*)([A-Za-z0-9_-]+)(\s*=\s*)(.+)$/' ;

    /**
     * Returns a copy of the raw TOML with every sensitive value masked.
     *
     * @param string $rawToml      The raw TOML source.
     * @param bool   $keepComments Keep comments (default: strip them).
     */
    public function redact( string $rawToml , bool $keepComments = false ) :string
    {
        $lines       = preg_split( '/\R/' , $rawToml ) ?: [] ;
        $out         = [] ;
        $replacement = '"' . $this->manifest->redacted() . '"' ;

        foreach( $lines as $line )
        {
            $trimmed = ltrim( $line ) ;

            // Whole-line comment.
            if( $trimmed !== '' && $trimmed[ 0 ] === '#' )
            {
                if( $keepComments )
                {
                    $out[] = $line ;
                }
                continue ;
            }

            // Blank line or section header: pass through untouched.
            if( $trimmed === '' || $trimmed[ 0 ] === '[' )
            {
                $out[] = $line ;
                continue ;
            }

            // Assignment: mask the value when its leaf is flagged.
            if( preg_match( self::ASSIGNMENT_PATTERN , $line , $m ) && $this->manifest->shouldRedactLeaf( $m[ 2 ] ) )
            {
                $line = $m[ 1 ] . $m[ 2 ] . $m[ 3 ] . $replacement ;
            }

            if( !$keepComments )
            {
                $line = $this->stripInlineComment( $line ) ;
            }

            $out[] = $line ;
        }

        $result = implode( "\n" , $out ) ;

        if( $keepComments )
        {
            return $result ;
        }

        // Collapse blank runs left by removed comment blocks, and trim leading
        // / trailing blank LINES (not the first line's indentation).
        $result = (string) preg_replace( '/\n{3,}/' , "\n\n" , $result ) ;

        return trim( $result , "\n" ) . "\n" ;
    }

    /**
     * Removes a trailing inline comment, ignoring any `#` that sits inside a
     * single- or double-quoted string.
     */
    private function stripInlineComment( string $line ) :string
    {
        $quote  = '' ;
        $length = strlen( $line ) ;

        for( $i = 0 ; $i < $length ; $i++ )
        {
            $char = $line[ $i ] ;

            if( $quote !== '' )
            {
                if( $char === $quote )
                {
                    $quote = '' ;
                }
                continue ;
            }

            if( $char === '"' || $char === "'" )
            {
                $quote = $char ;
            }
            else if( $char === '#' )
            {
                return rtrim( substr( $line , 0 , $i ) ) ;
            }
        }

        return $line ;
    }
}
