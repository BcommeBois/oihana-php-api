<?php

namespace tests\oihana\api\twig ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Slim\Csrf\Guard ;
use Slim\Psr7\Factory\ResponseFactory ;

use oihana\api\twig\CsrfExtension ;

/**
 * The CSRF token a Twig form carries : the names of its two fields, and their values.
 *
 * @package tests\oihana\api\twig
 * @author  Marc Alcaraz
 */
#[CoversClass( CsrfExtension::class )]
final class CsrfExtensionTest extends TestCase
{
    public function testTheGlobalsCarryTheKeysAndTheTokenOfTheGuard() :void
    {
        $storage = [] ;
        $guard   = new Guard( new ResponseFactory() , 'csrf' , $storage ) ;
        $token   = $guard->generateToken() ;

        $this->assertSame
        (
            [
                CsrfExtension::CSRF =>
                [
                    CsrfExtension::KEYS =>
                    [
                        CsrfExtension::NAME  => 'csrf_name'  ,
                        CsrfExtension::VALUE => 'csrf_value' ,
                    ] ,
                    CsrfExtension::NAME  => $token[ 'csrf_name'  ] ,
                    CsrfExtension::VALUE => $token[ 'csrf_value' ] ,
                ] ,
            ] ,
            new CsrfExtension( $guard )->getGlobals()
        ) ;
    }
}
