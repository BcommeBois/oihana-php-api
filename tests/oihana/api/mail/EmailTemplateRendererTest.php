<?php

namespace tests\oihana\api\mail ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Twig\Environment ;
use Twig\Error\LoaderError ;
use Twig\Error\RuntimeError ;
use Twig\Error\SyntaxError ;
use Twig\Loader\ArrayLoader ;

use oihana\api\mail\EmailTemplateRenderer ;

/**
 * The Twig renderer of the emails : a template of the folder, or a short inline source.
 *
 * @package tests\oihana\api\mail
 * @author  Marc Alcaraz
 */
#[CoversClass( EmailTemplateRenderer::class )]
final class EmailTemplateRendererTest extends TestCase
{
    private string $dir ;

    protected function setUp() :void
    {
        $this->dir = sys_get_temp_dir() . '/oihana-email-templates-' . bin2hex( random_bytes( 4 ) ) ;
        mkdir( $this->dir ) ;

        file_put_contents( $this->dir . '/welcome.html' , '<p>Welcome {{ firstName }}</p>' ) ;
    }

    protected function tearDown() :void
    {
        foreach ( glob( $this->dir . '/*' ) ?: [] as $file )
        {
            unlink( $file ) ;
        }

        rmdir( $this->dir ) ;
    }

    /**
     * @throws LoaderError
     * @throws RuntimeError
     * @throws SyntaxError
     */
    public function testATemplateOfTheFolderIsRenderedByItsBaseName() :void
    {
        $this->assertSame( '<p>Welcome Alice</p>' , EmailTemplateRenderer::fromPath( $this->dir )->render( 'welcome' , [ 'firstName' => 'Alice' ] ) ) ;
    }

    /**
     * @throws LoaderError
     * @throws RuntimeError
     * @throws SyntaxError
     */
    public function testTheVariablesAreEscapedAsHtml() :void
    {
        $this->assertSame( '<p>Welcome &lt;b&gt;</p>' , EmailTemplateRenderer::fromPath( $this->dir )->render( 'welcome' , [ 'firstName' => '<b>' ] ) ) ;
    }

    /**
     * @throws LoaderError
     * @throws RuntimeError
     * @throws SyntaxError
     */
    public function testAVariableMissingIsRefused() :void
    {
        $this->expectException( RuntimeError::class ) ;

        EmailTemplateRenderer::fromPath( $this->dir )->render( 'welcome' ) ;
    }

    public function testTheEnvironmentIsBuiltWithTheGivenOptions() :void
    {
        $twig = EmailTemplateRenderer::fromPath( $this->dir , true )->getTwig() ;

        $this->assertTrue ( $twig->isDebug() ) ;
        $this->assertTrue ( $twig->isStrictVariables() ) ;
        $this->assertFalse( $twig->getCache() ) ;
    }

    /**
     * @throws LoaderError
     * @throws SyntaxError
     */
    public function testAnInlineSourceIsRendered() :void
    {
        $renderer = new EmailTemplateRenderer( new Environment( new ArrayLoader() ) ) ;

        $this->assertSame( 'Hello Alice' , $renderer->renderString( 'Hello {{ name }}' , [ 'name' => 'Alice' ] ) ) ;
    }

    public function testTheEnvironmentGivenIsTheOneReturned() :void
    {
        $twig = new Environment( new ArrayLoader() ) ;

        $this->assertSame( $twig , new EmailTemplateRenderer( $twig )->getTwig() ) ;
    }
}
