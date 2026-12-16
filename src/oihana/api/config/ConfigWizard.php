<?php

namespace oihana\api\config;

/**
 * Pure presentation / coercion helpers shared by the interactive
 * `config:init` and `config:set` commands.
 *
 * Kept free of any console dependency so the display, type-coercion and
 * grouping rules are unit-testable on their own; the commands own the actual
 * {@see \Symfony\Component\Console\Style\SymfonyStyle} prompts.
 *
 * @package oihana\api\config
 * @author  Marc Alcaraz
 */
class ConfigWizard
{
    public function __construct( protected ConfigManifest $manifest ) {}

    /**
     * Shown in place of an unset value.
     */
    public const string NOT_SET = '(not set)' ;

    /**
     * Shown in place of a set secret value (never the secret itself).
     */
    public const string MASK = '****' ;

    /**
     * Renders a value for display, masking hidden leaves so a secret never
     * reaches the screen. A blank value (null / empty / whitespace) shows as
     * {@see self::NOT_SET} whether hidden or not.
     *
     * @param string $path  Dotted key path (its leaf decides masking).
     * @param mixed  $value Current value.
     */
    public function display( string $path , mixed $value ) :string
    {
        if( $this->manifest->isBlank( $value ) )
        {
            return self::NOT_SET ;
        }

        if( $this->manifest->isHidden( $this->manifest->leafOf( $path ) ) )
        {
            return self::MASK ;
        }

        return $this->stringify( $value ) ;
    }

    /**
     * Coerces a typed string answer to the scalar type of a reference value
     * (the template default), so `true`/`false`, integers and floats are
     * stored with their TOML type instead of as strings. Anything whose
     * reference is a string (e.g. a port stored as `"30004"`) stays a string.
     *
     * When the reference is an ARRAY (e.g. `allowedHosts`, a CSP directive),
     * the answer is split on commas, each element trimmed, blanks dropped, and
     * every element coerced to the type of the reference's first element. Only
     * FLAT scalar arrays are supported — arrays of tables / nested maps stay
     * hand-edited in the overlay.
     *
     * @param string $answer    The raw keyboard input.
     * @param mixed  $reference The reference value whose type drives coercion.
     */
    public function coerce( string $answer , mixed $reference ) :mixed
    {
        if( is_array( $reference ) )
        {
            $elementRef = $reference === [] ? '' : $reference[ array_key_first( $reference ) ] ;

            $parts = array_filter( array_map( 'trim' , explode( ',' , $answer ) ) , fn( string $p ) => $p !== '' ) ;

            return array_map( fn( string $p ) => $this->coerce( $p , $elementRef ) , array_values( $parts ) ) ;
        }

        if( is_bool( $reference ) )
        {
            return in_array( strtolower( trim( $answer ) ) , [ '1' , 'true' , 'yes' , 'on' , 'y' ] , true ) ;
        }

        if( is_int( $reference ) )
        {
            $int = filter_var( $answer , FILTER_VALIDATE_INT ) ;

            return $int === false ? $answer : $int ;
        }

        if( is_float( $reference ) )
        {
            $float = filter_var( $answer , FILTER_VALIDATE_FLOAT ) ;

            return $float === false ? $answer : $float ;
        }

        return $answer ;
    }

    /**
     * Returns an example hint for a field, or an empty string when there is
     * nothing useful to show: a hidden leaf (never hint a secret), a non-scalar
     * reference, or a bare `xxxx` placeholder from the template.
     *
     * @param string $path      Dotted key path.
     * @param mixed  $reference The template default for that path.
     */
    public function exampleHint( string $path , mixed $reference ) :string
    {
        if( $this->manifest->isHidden( $this->manifest->leafOf( $path ) ) || !is_scalar( $reference ) )
        {
            return '' ;
        }

        $hint = $this->stringify( $reference ) ;

        if( $hint === '' || preg_match( '/^x{3,}$/i' , $hint ) === 1 )
        {
            return '' ;
        }

        return $hint ;
    }

    /**
     * Returns the distinct section prefixes (first dotted segment) of the
     * given paths, in first-seen order.
     *
     * @param list<string> $paths
     *
     * @return list<string>
     */
    public function sections( array $paths ) :array
    {
        $sections = [] ;

        foreach( $paths as $path )
        {
            $section = $this->sectionOf( $path ) ;

            if( !in_array( $section , $sections , true ) )
            {
                $sections[] = $section ;
            }
        }

        return $sections ;
    }

    /**
     * Returns the paths belonging to a section (matching first dotted segment),
     * preserving their order.
     *
     * @param list<string> $paths
     *
     * @return list<string>
     */
    public function pathsInSection( array $paths , string $section ) :array
    {
        return array_values( array_filter( $paths , fn( string $p ) => $this->sectionOf( $p ) === $section ) ) ;
    }

    /**
     * First dotted segment of a path (its section).
     */
    private function sectionOf( string $path ) :string
    {
        $pos = strpos( $path , '.' ) ;

        return $pos === false ? $path : substr( $path , 0 , $pos ) ;
    }

    /**
     * Flattens a scalar (or scalar list) to a display string.
     */
    private function stringify( mixed $value ) :string
    {
        if( is_bool( $value ) )
        {
            return $value ? 'true' : 'false' ;
        }

        if( is_array( $value ) )
        {
            return '[ ' . implode( ' , ' , array_map( fn( $v ) => $this->stringify( $v ) , $value ) ) . ' ]' ;
        }

        return is_scalar( $value ) ? (string) $value : '' ;
    }
}
