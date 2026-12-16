<?php

namespace tests\oihana\api\helpers\routing ;

use PHPUnit\Framework\TestCase ;

use function oihana\api\helpers\routing\normalizeUrlPath ;

/**
 * Unit coverage for {@see \oihana\api\helpers\routing\normalizeUrlPath()}.
 */
class NormalizeUrlPathTest extends TestCase
{
    public function testAnEmptyPathBecomesTheRoot() :void
    {
        $this->assertSame( '/' , normalizeUrlPath( ''    ) ) ;
        $this->assertSame( '/' , normalizeUrlPath( '/'   ) ) ;
        $this->assertSame( '/' , normalizeUrlPath( '///' ) ) ;
    }

    public function testATrailingSlashIsTrimmed() :void
    {
        $this->assertSame( '/login'          , normalizeUrlPath( '/login/'         ) ) ;
        $this->assertSame( '/users/42'       , normalizeUrlPath( '/users/42//'     ) ) ;
        $this->assertSame( '/password-reset' , normalizeUrlPath( '/password-reset' ) ) ;
    }
}
