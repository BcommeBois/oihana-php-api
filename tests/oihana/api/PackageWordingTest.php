<?php

namespace tests\oihana\api ;

use RecursiveDirectoryIterator ;
use RecursiveIteratorIterator ;
use SplFileInfo ;

use PHPUnit\Framework\Attributes\CoversNothing ;
use PHPUnit\Framework\TestCase ;

/**
 * The package never names the tooling of the application that calls it.
 *
 * `bun` and the names of the console commands belong to the calling project, which names
 * each command when it builds it : a message of the package that says `bun auth:…` sends
 * an API client, or an operator of another project, to a tool they do not have. A message
 * says what to do — « compile the configuration again » — never which script does it.
 *
 * Only the strings the code writes are read : the comments are left out.
 *
 * @package tests\oihana\api
 * @author  Marc Alcaraz
 */
#[CoversNothing]
final class PackageWordingTest extends TestCase
{
    public function testNoStringOfThePackageNamesBun() :void
    {
        $found = [] ;

        $files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( dirname( __DIR__ , 3 ) . '/src' ) ) ;

        foreach( $files as $file )
        {
            if( !$file instanceof SplFileInfo || $file->getExtension() !== 'php' )
            {
                continue ;
            }

            foreach( token_get_all( (string) file_get_contents( $file->getPathname() ) ) as $token )
            {
                if
                (
                    is_array( $token )
                    && in_array( $token[ 0 ] , [ T_CONSTANT_ENCAPSED_STRING , T_ENCAPSED_AND_WHITESPACE ] , true )
                    && preg_match( '/\bbun\s+[a-z]/' , $token[ 1 ] ) === 1
                )
                {
                    $found[] = $file->getFilename() . ':' . $token[ 2 ] ;
                }
            }
        }

        $this->assertSame( [] , $found ) ;
    }
}
