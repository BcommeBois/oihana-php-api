<?php

namespace oihana\api\config\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * Top-level list names of a `config.manifest.toml` file.
 *
 * Each list classifies configuration keys for the `config:*` commands.
 * Anything not listed is implicitly "stable" — its presence is validated by
 * structural diff against the reference config.
 *
 * @package oihana\api\config\enums
 * @author  Marc Alcaraz
 */
class ConfigManifestKey
{
    use ConstantsTrait ;

    /**
     * Leaf key names whose value is masked by `config:export` (secrets and
     * semi-sensitive identifiers). Matched on the exact last path segment.
     */
    public const string REDACT = 'redact' ;

    /**
     * Paths / section prefixes that must be present and non-empty, otherwise
     * the application breaks. Checked by `config:doctor`.
     */
    public const string REQUIRED = 'required' ;

    /**
     * Paths that must, in addition to being present, differ from the default
     * value shipped in the reference config (passwords, keys, secrets that
     * must not keep their placeholder/default). Checked by `config:doctor`.
     */
    public const string SENSITIVE = 'sensitive' ;

    /**
     * Section prefixes whose absence is never reported as missing.
     */
    public const string OPTIONAL = 'optional' ;

    /**
     * Ordered list of key paths the `config:init` wizard prompts for. When
     * absent, the wizard falls back to {@see self::REQUIRED} ∪
     * {@see self::SENSITIVE}.
     */
    public const string PROMPT = 'prompt' ;

    /**
     * Leaf key names whose keyboard input is masked while typing (true
     * secrets: password, passphrase, secret, …). Distinct from
     * {@see self::REDACT}, which also masks non-secret identifiers on export.
     */
    public const string HIDDEN = 'hidden' ;

    /**
     * Scalar override for the masking token used by `config:export`
     * (inner text; the redactor wraps it in quotes). Optional.
     */
    public const string REDACTED = 'redacted' ;
}
