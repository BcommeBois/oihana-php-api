<?php

namespace oihana\api\config;

/**
 * Declarative classification of configuration keys, in four lists.
 *
 * The manifest is the single source of truth shared by every `config:*`
 * command. It does NOT enumerate every key — only the ones needing special
 * handling. Everything else is implicitly "stable" and validated by
 * structural diff against the reference config (see {@see ConfigDiff}).
 *
 * - **redact** — leaf key names whose value `config:export` masks (secrets +
 *   semi-sensitive identifiers). Matched on the exact last path segment, so
 *   `token` matches `shop.token` but not `shop.token_secret`.
 * - **required** — paths / section prefixes that must be present and non-empty
 *   (otherwise the app breaks).
 * - **sensitive** — paths that must, in addition, differ from the default
 *   shipped in the reference config (don't keep the placeholder password /
 *   key / secret).
 * - **optional** — section prefixes whose absence is never flagged.
 * - **prompt** — ordered key paths the `config:init` wizard walks through.
 *   When empty, the wizard falls back to `required` ∪ `sensitive`.
 * - **hidden** — leaf key names whose keyboard input is masked while typing
 *   (true secrets). Matched on the exact last path segment, like `redact`.
 *
 * `redact` is a separate concern from `required`/`sensitive`: a secret managed
 * outside `config.toml` (e.g. `csrf.key`, sourced from `secrets.ini`) belongs
 * to `redact` but NOT to `required`, so it is masked on export yet never
 * demanded by the doctor.
 *
 * `hidden` is likewise narrower than `redact`: it carries only the values
 * worth masking at the keyboard (passwords, secrets), not the semi-sensitive
 * identifiers (`user`, `username`, `logonID`) that `redact` also covers for a
 * safe export.
 *
 * @package oihana\api\config
 * @author  Marc Alcaraz
 */
class ConfigManifest
{
    /**
     * @param list<string> $redact    Leaf key names masked on export.
     * @param list<string> $required  Paths / prefixes that must be present and non-empty.
     * @param list<string> $sensitive Paths that must also differ from the example default.
     * @param list<string> $optional  Section prefixes whose absence is never flagged.
     * @param list<string> $prompt    Ordered key paths the init wizard walks.
     * @param list<string> $hidden    Leaf key names masked at the keyboard.
     * @param string        $redacted Masking-token inner text (wrapped in quotes by the redactor).
     *                                Empty falls back to {@see self::DEFAULT_REDACTED}.
     */
    public function __construct
    (
        array  $redact    = [] ,
        array  $required  = [] ,
        array  $sensitive = [] ,
        array  $optional  = [] ,
        array  $prompt    = [] ,
        array  $hidden    = [] ,
        string $redacted  = ''
    )
    {
        $this->redact    = array_map( 'strtolower' , $redact ) ;
        $this->required  = $required ;
        $this->sensitive = $sensitive ;
        $this->optional  = $optional ;
        $this->prompt    = $prompt ;
        $this->hidden    = array_map( 'strtolower' , $hidden ) ;
        $this->redacted  = $redacted !== '' ? $redacted : self::DEFAULT_REDACTED ;
    }

    /**
     * Default masking-token inner text (wrapped in quotes on output).
     */
    public const string DEFAULT_REDACTED = '***REDACTED***' ;

    /**
     * @var list<string>
     */
    protected array $redact ;

    /**
     * @var list<string>
     */
    protected array $required ;

    /**
     * @var list<string>
     */
    protected array $sensitive ;

    /**
     * @var list<string>
     */
    protected array $optional ;

    /**
     * @var list<string>
     */
    protected array $prompt ;

    /**
     * @var list<string>
     */
    protected array $hidden ;

    protected string $redacted ;

    /**
     * Returns the ordered key paths the `config:init` wizard prompts for.
     *
     * @return list<string>
     */
    public function prompt() :array
    {
        return $this->prompt ;
    }

    /**
     * Returns the masking-token inner text used by the redactor.
     */
    public function redacted() :string
    {
        return $this->redacted ;
    }

    /**
     * Whether a value is blank (null, empty string, whitespace, empty array).
     * Numbers and booleans are never blank.
     */
    public function isBlank( mixed $value ) :bool
    {
        if( $value === null )
        {
            return true ;
        }

        if( is_array( $value ) )
        {
            return $value === [] ;
        }

        if( is_string( $value ) )
        {
            return trim( $value ) === '' ;
        }

        return false ;
    }

    /**
     * Whether the leaf segment of a key path must be masked at the keyboard
     * (true secret). Matched on the exact last path segment, case-insensitive.
     */
    public function isHidden( string $leaf ) :bool
    {
        return in_array( strtolower( $leaf ) , $this->hidden , true ) ;
    }

    /**
     * Whether a dotted key path falls under an optional section prefix.
     */
    public function isOptional( string $path ) :bool
    {
        return $this->matchesPrefix( $path , $this->optional ) ;
    }

    /**
     * Whether a dotted key path must be present and non-empty.
     */
    public function isRequired( string $path ) :bool
    {
        return $this->matchesPrefix( $path , $this->required ) ;
    }

    /**
     * Whether a dotted key path must differ from the example default.
     */
    public function isSensitive( string $path ) :bool
    {
        return $this->matchesPrefix( $path , $this->sensitive ) ;
    }

    /**
     * Returns the leaf (last dotted segment) of a key path.
     */
    public function leafOf( string $path ) :string
    {
        $pos = strrpos( $path , '.' ) ;

        return $pos === false ? $path : substr( $path , $pos + 1 ) ;
    }

    /**
     * Whether the leaf segment of a key path must be masked on export.
     */
    public function shouldRedactLeaf( string $leaf ) :bool
    {
        return in_array( strtolower( $leaf ) , $this->redact , true ) ;
    }


    /**
     * @param list<string> $prefixes
     */
    private function matchesPrefix( string $path , array $prefixes ) :bool
    {
        return array_any( $prefixes , fn( $prefix ) => $path === $prefix || str_starts_with( $path , $prefix . '.' ) );

    }
}
