<?php

namespace tests\oihana\api\middlewares ;

use oihana\api\middlewares\SecurityHeaders ;

use oihana\enums\http\HttpHeader ;

use oihana\middleware\enums\CrossOriginOpenerPolicy ;
use oihana\middleware\enums\CrossOriginResourcePolicy ;
use oihana\middleware\enums\FrameOptions ;
use oihana\middleware\enums\ReferrerPolicy ;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations ;
use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Psr\Http\Message\ServerRequestInterface ;
use Psr\Http\Server\RequestHandlerInterface ;

use ReflectionClass ;

use ReflectionException;
use Slim\Psr7\Factory\ServerRequestFactory ;
use Slim\Psr7\Response ;

use tests\oihana\api\controllers\ControllerContainer ;

/**
 * Tests for the SecurityHeaders middleware.
 *
 * Uses reflection to bypass the DI-heavy parent constructor and inject
 * the configuration directly on the middleware properties, so every test
 * exercises a deterministic, isolated configuration.
 */
#[CoversClass( SecurityHeaders::class )]
#[AllowMockObjectsWithoutExpectations]
class SecurityHeadersTest extends TestCase
{
    public function testTheConstructorReadsItsSettings() :void
    {
        $middleware = new SecurityHeaders
        (
            ControllerContainer::create() ,
            [
                SecurityHeaders::ENABLED                   => false ,
                SecurityHeaders::COOP_POLICY               => 'unsafe-none' ,
                SecurityHeaders::CORP_PATHS                => [ '/files/' => 'cross-origin' , '/files/private/' => 'same-origin' , 'files' => 'cross-origin' , '/media/' => 'everyone' , '/cache/' => 3 ] ,
                SecurityHeaders::CORP_POLICY               => 'cross-origin' ,
                SecurityHeaders::CSP_DIRECTIVES            => [ 'default-src' => "'none'" ] ,
                SecurityHeaders::CSP_DIRECTIVES_HTML       => [ 'default-src' => "'self'" ] ,
                SecurityHeaders::CSP_MODE                  => SecurityHeaders::CSP_MODE_REPORT_ONLY ,
                SecurityHeaders::FRAME_OPTIONS_POLICY      => 'SAMEORIGIN' ,
                SecurityHeaders::PERMISSIONS_POLICY_DENIED => [ 'camera' , 3 ] ,
                SecurityHeaders::REFERRER_POLICY_VALUE     => 'no-referrer' ,
            ]
        ) ;
        $read = fn( string $property ) :mixed => new ReflectionClass( $middleware )->getProperty( $property )->getValue( $middleware ) ;

        $this->assertFalse( $read( 'enabled' ) ) ;
        $this->assertSame( 'unsafe-none' , $read( 'coopPolicy' ) ) ;
        $this->assertSame( [ '/files/private/' => 'same-origin' , '/files/' => 'cross-origin' ] , $read( 'corpPaths' ) , 'a path and a known value only, the longest first' ) ;
        $this->assertSame( 'cross-origin' , $read( 'corpPolicy' ) ) ;
        $this->assertSame( [ 'default-src' => "'none'" ] , $read( 'cspDirectives' ) ) ;
        $this->assertSame( [ 'default-src' => "'self'" ] , $read( 'cspDirectivesHtml' ) ) ;
        $this->assertSame( SecurityHeaders::CSP_MODE_REPORT_ONLY , $read( 'cspMode' ) ) ;
        $this->assertSame( 'SAMEORIGIN' , $read( 'frameOptionsPolicy' ) ) ;
        $this->assertSame( [ 'camera' ] , $read( 'permissionsPolicyDenied' ) ) ;
        $this->assertSame( 'no-referrer' , $read( 'referrerPolicyValue' ) ) ;
    }

    public function testMistypedSettingsFallBackOnTheDefaults() :void
    {
        $init = [] ;

        foreach
        (
            [
                SecurityHeaders::ENABLED , SecurityHeaders::COOP_POLICY , SecurityHeaders::CORP_PATHS , SecurityHeaders::CORP_POLICY , SecurityHeaders::CSP_DIRECTIVES ,
                SecurityHeaders::CSP_DIRECTIVES_HTML , SecurityHeaders::CSP_MODE , SecurityHeaders::FRAME_OPTIONS_POLICY ,
                SecurityHeaders::PERMISSIONS_POLICY_DENIED , SecurityHeaders::REFERRER_POLICY_VALUE ,
            ]
            as $key
        )
        {
            $init[ $key ] = 42 ;
        }

        $middleware = new SecurityHeaders( ControllerContainer::create() , $init ) ;
        $read = fn( string $property ) :mixed => new ReflectionClass( $middleware )->getProperty( $property )->getValue( $middleware ) ;

        $this->assertTrue( $read( 'enabled' ) ) ;
        $this->assertSame( CrossOriginOpenerPolicy::SAME_ORIGIN , $read( 'coopPolicy' ) ) ;
        $this->assertSame( [] , $read( 'corpPaths' ) ) ;
        $this->assertSame( CrossOriginResourcePolicy::SAME_SITE , $read( 'corpPolicy' ) ) ;
        $this->assertSame( [] , $read( 'cspDirectives' ) ) ;
        $this->assertSame( [] , $read( 'cspDirectivesHtml' ) ) ;
        $this->assertSame( SecurityHeaders::CSP_MODE_ENFORCED , $read( 'cspMode' ) ) ;
        $this->assertSame( FrameOptions::DENY , $read( 'frameOptionsPolicy' ) ) ;
        $this->assertSame( [] , $read( 'permissionsPolicyDenied' ) ) ;
        $this->assertSame( ReferrerPolicy::STRICT_ORIGIN_WHEN_CROSS_ORIGIN , $read( 'referrerPolicyValue' ) ) ;
    }

    /**
     * Creates a SecurityHeaders middleware with the given configuration.
     * Bypasses the DI-heavy parent constructor.
     *
     * @param bool                    $enabled                 Kill switch state.
     * @param string                  $coopPolicy              {@see CrossOriginOpenerPolicy} value.
     * @param string                  $corpPolicy              {@see CrossOriginResourcePolicy} value.
     * @param array<string, string>   $corpPaths               {@see CrossOriginResourcePolicy} values by the beginning of a path, as the constructor keeps them.
     * @param array<array-key, mixed> $cspDirectives           CSP directive map keyed by directive name.
     * @param array<array-key, mixed> $cspDirectivesHtml       HTML-specific CSP directive map (applied to `text/html` responses).
     * @param string                  $cspMode                 `enforced` or `report-only`.
     * @param string                  $frameOptionsPolicy      {@see FrameOptions} value.
     * @param list<string>            $permissionsPolicyDenied Denied Permissions-Policy features.
     * @param string                  $referrerPolicyValue     {@see ReferrerPolicy} value.
     *
     * @throws ReflectionException
     */
    private function createMiddleware
    (
        bool   $enabled                 = true ,
        string $coopPolicy              = CrossOriginOpenerPolicy::SAME_ORIGIN ,
        string $corpPolicy              = CrossOriginResourcePolicy::SAME_SITE ,
        array  $cspDirectives           = [] ,
        array  $cspDirectivesHtml       = [] ,
        string $cspMode                 = SecurityHeaders::CSP_MODE_ENFORCED ,
        string $frameOptionsPolicy      = FrameOptions::DENY ,
        array  $permissionsPolicyDenied = [] ,
        string $referrerPolicyValue     = ReferrerPolicy::STRICT_ORIGIN_WHEN_CROSS_ORIGIN ,
        array  $corpPaths               = []
    )
    :SecurityHeaders
    {
        $ref        = new ReflectionClass( SecurityHeaders::class ) ;
        $middleware = $ref->newInstanceWithoutConstructor() ;

        $ref->getProperty( 'coopPolicy'              )->setValue( $middleware , $coopPolicy              ) ;
        $ref->getProperty( 'corpPaths'               )->setValue( $middleware , $corpPaths               ) ;
        $ref->getProperty( 'corpPolicy'              )->setValue( $middleware , $corpPolicy              ) ;
        $ref->getProperty( 'cspDirectives'           )->setValue( $middleware , $cspDirectives           ) ;
        $ref->getProperty( 'cspDirectivesHtml'       )->setValue( $middleware , $cspDirectivesHtml       ) ;
        $ref->getProperty( 'cspMode'                 )->setValue( $middleware , $cspMode                 ) ;
        $ref->getProperty( 'enabled'                 )->setValue( $middleware , $enabled                 ) ;
        $ref->getProperty( 'frameOptionsPolicy'      )->setValue( $middleware , $frameOptionsPolicy      ) ;
        $ref->getProperty( 'permissionsPolicyDenied' )->setValue( $middleware , $permissionsPolicyDenied ) ;
        $ref->getProperty( 'referrerPolicyValue'     )->setValue( $middleware , $referrerPolicyValue     ) ;

        return $middleware ;
    }

    /**
     * Creates a mock request handler that returns a response with the
     * given status code (and optional body).
     */
    private function createHandler( int $status = 200 , string $body = '' ) :RequestHandlerInterface
    {
        $response = new Response( $status ) ;

        if ( $body !== '' )
        {
            $response->getBody()->write( $body ) ;
            $response->getBody()->rewind() ;
        }

        $handler = $this->createMock( RequestHandlerInterface::class ) ;
        $handler->method( 'handle' )->willReturn( $response ) ;

        return $handler ;
    }

    /**
     * Creates a mock request handler that returns a response carrying the
     * given `Content-Type` header — used to exercise the content-type-aware
     * CSP resolution.
     */
    private function createHandlerWithContentType( string $contentType ) :RequestHandlerInterface
    {
        $response = new Response( 200 ) ;
        $response = $response->withHeader( HttpHeader::CONTENT_TYPE , $contentType ) ;

        $handler = $this->createMock( RequestHandlerInterface::class ) ;
        $handler->method( 'handle' )->willReturn( $response ) ;

        return $handler ;
    }

    /**
     * Creates a bare GET request, on `/test` by default.
     */
    private function createRequest( string $path = '/test' ) :ServerRequestInterface
    {
        return new ServerRequestFactory()->createServerRequest( 'GET' , $path ) ;
    }

    // =========================================================================
    // Kill switch — enabled = false
    // =========================================================================

    /**
     * @return void
     * @throws ReflectionException
     */
    public function testDisabledMiddlewarePassesResponseThroughUntouched() :void
    {
        $middleware = $this->createMiddleware( enabled: false ) ;

        $response = $middleware->process( $this->createRequest() , $this->createHandler() ) ;

        $this->assertEquals( 200 , $response->getStatusCode() ) ;
        $this->assertFalse( $response->hasHeader( HttpHeader::X_FRAME_OPTIONS               ) ) ;
        $this->assertFalse( $response->hasHeader( HttpHeader::X_CONTENT_TYPE_OPTIONS        ) ) ;
        $this->assertFalse( $response->hasHeader( HttpHeader::REFERRER_POLICY               ) ) ;
        $this->assertFalse( $response->hasHeader( HttpHeader::CROSS_ORIGIN_OPENER_POLICY    ) ) ;
        $this->assertFalse( $response->hasHeader( HttpHeader::CROSS_ORIGIN_RESOURCE_POLICY  ) ) ;
        $this->assertFalse( $response->hasHeader( HttpHeader::CONTENT_SECURITY_POLICY       ) ) ;
        $this->assertFalse( $response->hasHeader( HttpHeader::PERMISSIONS_POLICY            ) ) ;
        $this->assertFalse( $response->hasHeader( HttpHeader::STRICT_TRANSPORT_SECURITY     ) ) ;
    }

    // =========================================================================
    // Default headers — enabled = true, baseline values
    // =========================================================================

    /**
     * @return void
     * @throws ReflectionException
     */
    public function testEmitsXFrameOptionsHeader() :void
    {
        $middleware = $this->createMiddleware() ;

        $response = $middleware->process( $this->createRequest() , $this->createHandler() ) ;

        $this->assertSame( FrameOptions::DENY , $response->getHeaderLine( HttpHeader::X_FRAME_OPTIONS ) ) ;
    }

    /**
     * @return void
     * @throws ReflectionException
     */
    public function testEmitsXContentTypeOptionsHeader() :void
    {
        $middleware = $this->createMiddleware() ;

        $response = $middleware->process( $this->createRequest() , $this->createHandler() ) ;

        $this->assertSame( 'nosniff' , $response->getHeaderLine( HttpHeader::X_CONTENT_TYPE_OPTIONS ) ) ;
    }

    /**
     * @return void
     * @throws ReflectionException
     */
    public function testEmitsReferrerPolicyHeader() :void
    {
        $middleware = $this->createMiddleware() ;

        $response = $middleware->process( $this->createRequest() , $this->createHandler() ) ;

        $this->assertSame
        (
            ReferrerPolicy::STRICT_ORIGIN_WHEN_CROSS_ORIGIN ,
            $response->getHeaderLine( HttpHeader::REFERRER_POLICY ) ,
        ) ;
    }

    /**
     * @return void
     * @throws ReflectionException
     */
    public function testEmitsCrossOriginOpenerPolicyHeader() :void
    {
        $middleware = $this->createMiddleware() ;

        $response = $middleware->process( $this->createRequest() , $this->createHandler() ) ;

        $this->assertSame
        (
            CrossOriginOpenerPolicy::SAME_ORIGIN ,
            $response->getHeaderLine( HttpHeader::CROSS_ORIGIN_OPENER_POLICY ) ,
        ) ;
    }

    /**
     * @return void
     * @throws ReflectionException
     */
    public function testEmitsCrossOriginResourcePolicyHeader() :void
    {
        $middleware = $this->createMiddleware() ;

        $response = $middleware->process( $this->createRequest() , $this->createHandler() ) ;

        $this->assertSame
        (
            CrossOriginResourcePolicy::SAME_SITE ,
            $response->getHeaderLine( HttpHeader::CROSS_ORIGIN_RESOURCE_POLICY ) ,
        ) ;
    }

    // =========================================================================
    // Hardened invariants — HSTS and COEP never emitted by this middleware
    // =========================================================================

    /**
     * @return void
     * @throws ReflectionException
     */
    public function testDoesNotEmitHstsHeader() :void
    {
        // HSTS is the nginx layer's responsibility (single source of truth) —
        // the middleware must never set Strict-Transport-Security, even when
        // every other security header is enabled.
        $middleware = $this->createMiddleware() ;

        $response = $middleware->process( $this->createRequest() , $this->createHandler() ) ;

        $this->assertFalse( $response->hasHeader( HttpHeader::STRICT_TRANSPORT_SECURITY ) ) ;
    }

    /**
     * @return void
     * @throws ReflectionException
     */
    public function testDoesNotEmitCrossOriginEmbedderPolicyHeader() :void
    {
        // COEP is deliberately omitted from the default baseline — it can
        // break legitimate cross-origin subresources that do not ship their
        // own CORP header. Has to be opted-in explicitly per route.
        $middleware = $this->createMiddleware() ;

        $response = $middleware->process( $this->createRequest() , $this->createHandler() ) ;

        $this->assertFalse( $response->hasHeader( HttpHeader::CROSS_ORIGIN_EMBEDDER_POLICY ) ) ;
    }

    // =========================================================================
    // Conditional headers — CSP and Permissions-Policy
    // =========================================================================

    /**
     * @return void
     * @throws ReflectionException
     */
    public function testDoesNotEmitCspWhenNoDirectives() :void
    {
        $middleware = $this->createMiddleware() ;

        $response = $middleware->process( $this->createRequest() , $this->createHandler() ) ;

        $this->assertFalse( $response->hasHeader( HttpHeader::CONTENT_SECURITY_POLICY             ) ) ;
        $this->assertFalse( $response->hasHeader( HttpHeader::CONTENT_SECURITY_POLICY_REPORT_ONLY ) ) ;
    }

    /**
     * @return void
     * @throws ReflectionException
     */
    public function testDoesNotEmitPermissionsPolicyWhenNoFeatures() :void
    {
        $middleware = $this->createMiddleware() ;

        $response = $middleware->process( $this->createRequest() , $this->createHandler() ) ;

        $this->assertFalse( $response->hasHeader( HttpHeader::PERMISSIONS_POLICY ) ) ;
    }

    /**
     * @return void
     * @throws ReflectionException
     */
    public function testEmitsCspInEnforcedMode() :void
    {
        $middleware = $this->createMiddleware
        (
            cspDirectives : [ 'default-src' => [ "'none'" ] ] ,
        ) ;

        $response = $middleware->process( $this->createRequest() , $this->createHandler() ) ;

        $this->assertTrue ( $response->hasHeader( HttpHeader::CONTENT_SECURITY_POLICY             ) ) ;
        $this->assertFalse( $response->hasHeader( HttpHeader::CONTENT_SECURITY_POLICY_REPORT_ONLY ) ) ;
        $this->assertStringContainsString
        (
            "default-src 'none'" ,
            $response->getHeaderLine( HttpHeader::CONTENT_SECURITY_POLICY ) ,
        ) ;
    }

    /**
     * @return void
     * @throws ReflectionException
     */
    public function testEmitsCspInReportOnlyMode() :void
    {
        $middleware = $this->createMiddleware
        (
            cspDirectives : [ 'default-src' => [ "'none'" ] ] ,
            cspMode       : SecurityHeaders::CSP_MODE_REPORT_ONLY ,
        ) ;

        $response = $middleware->process( $this->createRequest() , $this->createHandler() ) ;

        $this->assertFalse( $response->hasHeader( HttpHeader::CONTENT_SECURITY_POLICY             ) ) ;
        $this->assertTrue ( $response->hasHeader( HttpHeader::CONTENT_SECURITY_POLICY_REPORT_ONLY ) ) ;
    }

    /**
     * @return void
     * @throws ReflectionException
     */
    public function testCspDirectiveNamesUseKebabCase() :void
    {
        // Regression guard against the W3C-spec violation : CSP directive
        // names MUST be kebab-case (`default-src`, not `defaultSrc`).
        $middleware = $this->createMiddleware
        (
            cspDirectives : [ 'default-src' => [ "'none'" ] , 'frame-ancestors' => [ "'none'" ] ] ,
        ) ;

        $response = $middleware->process( $this->createRequest() , $this->createHandler() ) ;

        $csp = $response->getHeaderLine( HttpHeader::CONTENT_SECURITY_POLICY ) ;
        $this->assertStringContainsString( 'default-src '     , $csp ) ;
        $this->assertStringContainsString( 'frame-ancestors ' , $csp ) ;
        $this->assertStringNotContainsString( 'defaultSrc'     , $csp ) ;
        $this->assertStringNotContainsString( 'frameAncestors' , $csp ) ;
    }

    // =========================================================================
    // Content-type-aware CSP — strict for JSON, relaxed for HTML
    // =========================================================================

    /**
     * An HTML response receives the HTML-specific CSP when it is configured.
     *
     * @return void
     * @throws ReflectionException
     */
    public function testHtmlResponseUsesHtmlCspWhenConfigured() :void
    {
        $middleware = $this->createMiddleware
        (
            cspDirectives     : [ 'default-src' => [ "'none'" ] ] ,
            cspDirectivesHtml : [ 'default-src' => [ "'none'" ] , 'script-src' => [ "'self'" ] ] ,
        ) ;

        $response = $middleware->process
        (
            $this->createRequest() ,
            $this->createHandlerWithContentType( 'text/html; charset=utf-8' )
        ) ;

        $csp = $response->getHeaderLine( HttpHeader::CONTENT_SECURITY_POLICY ) ;
        $this->assertStringContainsString( "script-src 'self'" , $csp ) ;
    }

    /**
     * A non-HTML response (JSON) keeps the strict CSP even when an HTML map
     * is configured.
     *
     * @return void
     * @throws ReflectionException
     */
    public function testJsonResponseKeepsStrictCspWhenHtmlConfigured() :void
    {
        $middleware = $this->createMiddleware
        (
            cspDirectives     : [ 'default-src' => [ "'none'" ] ] ,
            cspDirectivesHtml : [ 'default-src' => [ "'none'" ] , 'script-src' => [ "'self'" ] ] ,
        ) ;

        $response = $middleware->process
        (
            $this->createRequest() ,
            $this->createHandlerWithContentType( 'application/json' )
        ) ;

        $csp = $response->getHeaderLine( HttpHeader::CONTENT_SECURITY_POLICY ) ;
        $this->assertStringContainsString( "default-src 'none'"   , $csp ) ;
        $this->assertStringNotContainsString( 'script-src'        , $csp ) ;
    }

    /**
     * An HTML response falls back to the strict CSP when no HTML map is set.
     *
     * @return void
     * @throws ReflectionException
     */
    public function testHtmlResponseFallsBackToStrictCspWhenNoHtmlMap() :void
    {
        $middleware = $this->createMiddleware
        (
            cspDirectives     : [ 'default-src' => [ "'none'" ] ] ,
            cspDirectivesHtml : [] ,
        ) ;

        $response = $middleware->process
        (
            $this->createRequest() ,
            $this->createHandlerWithContentType( 'text/html; charset=utf-8' )
        ) ;

        $csp = $response->getHeaderLine( HttpHeader::CONTENT_SECURITY_POLICY ) ;
        $this->assertStringContainsString( "default-src 'none'" , $csp ) ;
        $this->assertStringNotContainsString( 'script-src'      , $csp ) ;
    }

    // =========================================================================
    // Configuration overrides
    // =========================================================================

    /**
     * @return void
     * @throws ReflectionException
     */
    public function testCorpPolicyOverrideTakesEffect() :void
    {
        $middleware = $this->createMiddleware( corpPolicy: CrossOriginResourcePolicy::CROSS_ORIGIN ) ;

        $response = $middleware->process( $this->createRequest() , $this->createHandler() ) ;

        $this->assertSame
        (
            CrossOriginResourcePolicy::CROSS_ORIGIN ,
            $response->getHeaderLine( HttpHeader::CROSS_ORIGIN_RESOURCE_POLICY ) ,
        ) ;
    }

    /**
     * @return void
     * @throws ReflectionException
     */
    public function testAPathTakesTheCorpPolicyOfItsBeginning() :void
    {
        $middleware = $this->createMiddleware
        (
            corpPolicy : CrossOriginResourcePolicy::SAME_SITE ,
            corpPaths  : [ '/files/private/' => CrossOriginResourcePolicy::SAME_ORIGIN , '/files/' => CrossOriginResourcePolicy::CROSS_ORIGIN ] ,
        ) ;

        $corp = fn( string $path ) :string => $middleware->process( $this->createRequest( $path ) , $this->createHandler() )->getHeaderLine( HttpHeader::CROSS_ORIGIN_RESOURCE_POLICY ) ;

        $this->assertSame( CrossOriginResourcePolicy::CROSS_ORIGIN , $corp( '/files/100042' ) , 'a public file' ) ;
        $this->assertSame( CrossOriginResourcePolicy::SAME_ORIGIN  , $corp( '/files/private/7' ) , 'the longest beginning wins' ) ;
        $this->assertSame( CrossOriginResourcePolicy::SAME_SITE    , $corp( '/medias/100042/content' ) , 'any other path' ) ;
        $this->assertSame( CrossOriginResourcePolicy::SAME_SITE    , $corp( '/medias/files/100042' ) , 'a path is read from its beginning' ) ;
        $this->assertSame( CrossOriginResourcePolicy::SAME_SITE    , $corp( '/files' ) , 'the beginning is read as it is written' ) ;
    }

    /**
     * @return void
     * @throws ReflectionException
     */
    public function testAPathTakesItsCorpPolicyOnAnErrorToo() :void
    {
        $middleware = $this->createMiddleware( corpPaths : [ '/files/' => CrossOriginResourcePolicy::CROSS_ORIGIN ] ) ;

        $response = $middleware->process( $this->createRequest( '/files/404' ) , $this->createHandler( 404 ) ) ;

        $this->assertSame( CrossOriginResourcePolicy::CROSS_ORIGIN , $response->getHeaderLine( HttpHeader::CROSS_ORIGIN_RESOURCE_POLICY ) ) ;
    }

    /**
     * @return void
     * @throws ReflectionException
     */
    public function testFrameOptionsOverrideTakesEffect() :void
    {
        $middleware = $this->createMiddleware( frameOptionsPolicy: FrameOptions::SAME_ORIGIN ) ;

        $response = $middleware->process( $this->createRequest() , $this->createHandler() ) ;

        $this->assertSame( FrameOptions::SAME_ORIGIN , $response->getHeaderLine( HttpHeader::X_FRAME_OPTIONS ) ) ;
    }

    /**
     * @return void
     * @throws ReflectionException
     */
    public function testCoopPolicyOverrideTakesEffect() :void
    {
        $middleware = $this->createMiddleware( coopPolicy: CrossOriginOpenerPolicy::UNSAFE_NONE ) ;

        $response = $middleware->process( $this->createRequest() , $this->createHandler() ) ;

        $this->assertSame
        (
            CrossOriginOpenerPolicy::UNSAFE_NONE ,
            $response->getHeaderLine( HttpHeader::CROSS_ORIGIN_OPENER_POLICY ) ,
        ) ;
    }

    /**
     * @return void
     * @throws ReflectionException
     */
    public function testReferrerPolicyOverrideTakesEffect() :void
    {
        $middleware = $this->createMiddleware( referrerPolicyValue: ReferrerPolicy::NO_REFERRER ) ;

        $response = $middleware->process( $this->createRequest() , $this->createHandler() ) ;

        $this->assertSame
        (
            ReferrerPolicy::NO_REFERRER ,
            $response->getHeaderLine( HttpHeader::REFERRER_POLICY ) ,
        ) ;
    }

    /**
     * A response that already says what its address may tell others keeps it ; the other headers stay those of the
     * middleware.
     *
     * @return void
     * @throws ReflectionException
     */
    public function testAResponseKeepsTheReferrerPolicyItHolds() :void
    {
        $handler = $this->createMock( RequestHandlerInterface::class ) ;
        $handler->method( 'handle' )->willReturn
        (
            new Response( 404 )->withHeader( HttpHeader::REFERRER_POLICY , ReferrerPolicy::NO_REFERRER )
                               ->withHeader( HttpHeader::X_FRAME_OPTIONS , FrameOptions::SAME_ORIGIN    )
        ) ;

        $response = $this->createMiddleware()->process( $this->createRequest() , $handler ) ;

        $this->assertSame( [ ReferrerPolicy::NO_REFERRER ] , $response->getHeader( HttpHeader::REFERRER_POLICY ) ) ;
        $this->assertSame( [ FrameOptions::DENY ] , $response->getHeader( HttpHeader::X_FRAME_OPTIONS ) ) ;
    }

    // =========================================================================
    // Permissions-Policy — denied features composition
    // =========================================================================

    /**
     * @return void
     * @throws ReflectionException
     */
    public function testEmitsPermissionsPolicyWithDeniedFeatures() :void
    {
        $middleware = $this->createMiddleware
        (
            permissionsPolicyDenied : [ 'camera' , 'microphone' , 'geolocation' ] ,
        ) ;

        $response = $middleware->process( $this->createRequest() , $this->createHandler() ) ;

        $value = $response->getHeaderLine( HttpHeader::PERMISSIONS_POLICY ) ;
        $this->assertStringContainsString( 'camera=()'      , $value ) ;
        $this->assertStringContainsString( 'microphone=()'  , $value ) ;
        $this->assertStringContainsString( 'geolocation=()' , $value ) ;
    }

    // =========================================================================
    // Outermost invariant — headers reach error responses too
    // =========================================================================

    /**
     * @return void
     * @throws ReflectionException
     */
    public function testHeadersStampedOnNotFoundResponse() :void
    {
        $middleware = $this->createMiddleware() ;

        $response = $middleware->process( $this->createRequest() , $this->createHandler( 404 ) ) ;

        $this->assertEquals( 404 , $response->getStatusCode() ) ;
        $this->assertTrue( $response->hasHeader( HttpHeader::X_FRAME_OPTIONS        ) ) ;
        $this->assertTrue( $response->hasHeader( HttpHeader::X_CONTENT_TYPE_OPTIONS ) ) ;
    }

    /**
     * @return void
     * @throws ReflectionException
     */
    public function testHeadersStampedOnServerErrorResponse() :void
    {
        $middleware = $this->createMiddleware() ;

        $response = $middleware->process( $this->createRequest() , $this->createHandler( 500 ) ) ;

        $this->assertEquals( 500 , $response->getStatusCode() ) ;
        $this->assertTrue( $response->hasHeader( HttpHeader::X_FRAME_OPTIONS        ) ) ;
        $this->assertTrue( $response->hasHeader( HttpHeader::X_CONTENT_TYPE_OPTIONS ) ) ;
        $this->assertTrue( $response->hasHeader( HttpHeader::REFERRER_POLICY        ) ) ;
    }

    // =========================================================================
    // Body integrity — middleware must not touch the response body
    // =========================================================================

    /**
     * @return void
     * @throws ReflectionException
     */
    public function testResponseBodyUntouched() :void
    {
        $middleware = $this->createMiddleware() ;

        $response = $middleware->process( $this->createRequest() , $this->createHandler( 200 , 'hello world' ) ) ;

        $this->assertEquals( 'hello world' , (string) $response->getBody() ) ;
    }
}
