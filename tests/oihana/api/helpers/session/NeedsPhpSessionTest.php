<?php

namespace tests\oihana\api\helpers\session ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\TestCase ;

use function oihana\api\helpers\session\needsPhpSession ;

/**
 * Tests for {@see needsPhpSession()}.
 *
 * The rule matches a request path against the routes that use PHP's
 * native session. The patterns below are any list : the matching rule is
 * what is checked here, the project's own routes are checked by
 * `InitSessionTest`.
 */
#[CoversFunction( 'oihana\\api\\helpers\\session\\needsPhpSession' )]
class NeedsPhpSessionTest extends TestCase
{
    private const array PASSTHROUGH = [ '/' , '/version' , '/login' , '/callback' , '/logout' , '/invitations/accept-password' , '/public/**' ] ;

    public function testTheBrowserRoutesOpenTheSession() :void
    {
        foreach ( [ '/login' , '/callback' , '/logout' , '/invitations/accept-password' , '/' ] as $path )
        {
            $this->assertTrue( needsPhpSession( $path , self::PASSTHROUGH ) , $path ) ;
        }
    }

    public function testATokenRouteNeverOpensTheSession() :void
    {
        foreach ( [ '/me' , '/me/permissions/effective' , '/statistics/sellers/summary' , '/customers/42' , '/loginx' , '/login/google' ] as $path )
        {
            $this->assertFalse( needsPhpSession( $path , self::PASSTHROUGH ) , $path ) ;
        }
    }

    public function testATrailingSlashDoesNotChangeTheAnswer() :void
    {
        $this->assertTrue ( needsPhpSession( '/login/' , self::PASSTHROUGH ) ) ;
        $this->assertFalse( needsPhpSession( '/me/'    , self::PASSTHROUGH ) ) ;
    }

    public function testASubtreePatternOpensItsWholeSubtree() :void
    {
        $this->assertTrue ( needsPhpSession( '/public/img/logo.svg' , self::PASSTHROUGH ) ) ;
        $this->assertFalse( needsPhpSession( '/private/logo.svg'    , self::PASSTHROUGH ) ) ;
    }

    public function testNothingDeclaredNothingOpened() :void
    {
        $this->assertFalse( needsPhpSession( '/login' , [] ) ) ;
        $this->assertFalse( needsPhpSession( '/login' , [ null , 42 , '' ] ) , 'only strings are patterns' ) ;
    }
}
