<?php

namespace tests\oihana\api\controllers ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Slim\Psr7\Response ;

use oihana\api\controllers\InfoController ;

/**
 * The `phpinfo()` page, written straight to the output.
 *
 * @package tests\oihana\api\controllers
 * @author  Marc Alcaraz
 */
#[CoversClass( InfoController::class )]
final class InfoControllerTest extends TestCase
{
    public function testThePhpInformationIsWrittenAndTheResponseReturned() :void
    {
        $response = new Response() ;

        $this->expectOutputRegex( '/PHP Version/' ) ;

        $this->assertSame( $response , new InfoController( ControllerContainer::create() )->get( null , $response ) ) ;
    }
}
