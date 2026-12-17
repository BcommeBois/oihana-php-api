<?php

namespace oihana\api\mail;

use Twig\Environment;
use Twig\Error\LoaderError;
use Twig\Error\RuntimeError;
use Twig\Error\SyntaxError;
use Twig\Loader\FilesystemLoader;

/**
 * Renders email templates using Twig.
 *
 * Emails are designed with MJML, compiled into static HTML with inline CSS,
 * then post-processed here with Twig to inject runtime variables (first name,
 * activation URL, company name, etc.).
 *
 * Two rendering modes are supported:
 * - render()       : load a named template file from the templates folder
 * - renderString() : render an inline Twig string (useful for subjects and
 *                    short fragments that do not deserve a dedicated file)
 *
 * @package oihana\api\mail
 * @author  Marc Alcaraz
 */
class EmailTemplateRenderer
{
    /**
     * Creates a new renderer bound to a Twig environment.
     *
     * Typical usage wires the environment to a FilesystemLoader pointing at
     * the MJML `build` output directory.
     *
     * @param Environment $twig The Twig environment used to render templates.
     */
    public function __construct( protected Environment $twig ) {}

    /**
     * The options of the Twig environment {@see self::fromPath()} builds — Twig names them, it has no constants.
     */
    private const string TWIG_AUTOESCAPE_HTML    = 'html'             ;
    private const string TWIG_OPTION_AUTOESCAPE  = 'autoescape'       ;
    private const string TWIG_OPTION_CACHE       = 'cache'            ;
    private const string TWIG_OPTION_DEBUG       = 'debug'            ;
    private const string TWIG_OPTION_STRICT_VARS = 'strict_variables' ;

    /**
     * Creates a ready-to-use renderer from a templates directory path.
     *
     * @param string   $templatesPath Absolute path to the compiled templates folder.
     * @param bool     $debug         Enable Twig debug mode (strict, no cache).
     * @param string|false $cache     Cache directory, or false to disable.
     *
     * @return self
     */
    public static function fromPath( string $templatesPath , bool $debug = false , string|false $cache = false ) :self
    {
        $loader = new FilesystemLoader( $templatesPath ) ;
        $twig   = new Environment
        (
            $loader ,
            [
                self::TWIG_OPTION_DEBUG       => $debug ,
                self::TWIG_OPTION_CACHE       => $cache ,
                self::TWIG_OPTION_AUTOESCAPE  => self::TWIG_AUTOESCAPE_HTML ,
                self::TWIG_OPTION_STRICT_VARS => true ,
            ]
        ) ;
        return new self( $twig ) ;
    }

    /**
     * Renders a named template file from the templates folder.
     *
     * The template name is resolved as `{name}.html` inside the loader path.
     *
     * @param string               $template  The template base name (without extension).
     * @param array<string, mixed> $variables Variables injected into the template.
     *
     * @return string The rendered HTML content.
     *
     * @throws LoaderError  If the template cannot be found.
     * @throws RuntimeError If an error occurs during rendering.
     * @throws SyntaxError  If the template contains invalid syntax.
     */
    public function render( string $template , array $variables = [] ) :string
    {
        return $this->twig->render( "$template.html" , $variables ) ;
    }

    /**
     * Renders an inline Twig source string.
     *
     * Intended for short fragments such as email subjects. The source is not
     * cached on disk; avoid this method for large bodies.
     *
     * @param string               $source    The Twig template source.
     * @param array<string, mixed> $variables Variables injected into the template.
     *
     * @return string The rendered string.
     *
     * @throws LoaderError
     * @throws RuntimeError
     * @throws SyntaxError
     */
    public function renderString( string $source , array $variables = [] ) :string
    {
        return $this->twig->createTemplate( $source )->render( $variables ) ;
    }

    /**
     * Returns the underlying Twig environment.
     *
     * Escape hatch for advanced use cases. Prefer render()/renderString()
     * for typical usage.
     *
     * @return Environment
     */
    public function getTwig() :Environment
    {
        return $this->twig ;
    }
}
