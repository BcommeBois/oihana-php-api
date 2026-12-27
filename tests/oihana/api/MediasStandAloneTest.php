<?php

namespace tests\oihana\api ;

use FilesystemIterator ;
use RecursiveDirectoryIterator ;
use RecursiveIteratorIterator ;
use ReflectionClassConstant ;
use SplFileInfo ;

use oihana\api\auth\m2m\ServiceCall ;
use oihana\api\init\AfterResponse ;
use oihana\api\mail\enums\MailVariable ;
use oihana\api\mail\MailerService ;
use oihana\api\medias\controllers\traits\MediaFileTrait ;
use oihana\api\medias\enums\MediaMailVariable ;
use oihana\api\medias\interfaces\MediaCaller ;
use oihana\api\medias\interfaces\MediaDeferrer ;
use oihana\api\medias\interfaces\MediaMailer ;
use oihana\api\middlewares\ClientIp ;
use oihana\api\middlewares\ConditionalRequest ;
use oihana\enums\http\RequestAttribute ;

use PHPUnit\Framework\Attributes\CoversNothing ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

/**
 * The media library stands alone : the rest of the package uses it, it uses nothing of the rest. What it needs of the
 * application comes through its own interfaces.
 *
 * @package tests\oihana\api
 * @author  Marc Alcaraz
 */
#[CoversNothing]
final class MediasStandAloneTest extends TestCase
{
    /**
     * A name of the package, whatever its place : an import, a comment, a full name in the code.
     */
    private const string NAME = '/oihana\\\\{1,2}api\\\\{1,2}(?!(?:commands\\\\{1,2})?medias\b)[\w\\\\]+/' ;

    /**
     * The sources of the package.
     */
    private const string SOURCES = __DIR__ . '/../../../src/oihana/api/' ;

    /**
     * @return array<string, array{string}>
     */
    public static function folders() :array
    {
        return
        [
            'the media library' => [ 'medias'          ] ,
            'its commands'      => [ 'commands/medias' ] ,
        ] ;
    }

    #[DataProvider( 'folders' )]
    public function testItNamesNothingOfTheRestOfThePackage( string $folder ) :void
    {
        $read  = 0 ;
        $found = [] ;

        /** @var SplFileInfo $file */
        foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( self::SOURCES . $folder , FilesystemIterator::SKIP_DOTS ) ) as $file )
        {
            $read++ ;

            if ( preg_match_all( self::NAME , (string) file_get_contents( $file->getPathname() ) , $names ) > 0 )
            {
                $found[ $file->getFilename() ] = array_values( array_unique( $names[ 0 ] ) ) ;
            }
        }

        $this->assertGreaterThan( 0 , $read ) ;
        $this->assertSame( [] , $found ) ;
    }

    public function testThePackageGivesWhatTheMediaLibraryAsksFor() :void
    {
        $this->assertTrue( is_a( AfterResponse::class , MediaDeferrer::class , true ) ) ;
        $this->assertTrue( is_a( MailerService::class , MediaMailer::class   , true ) ) ;
        $this->assertTrue( is_a( ServiceCall::class   , MediaCaller::class   , true ) ) ;
    }

    public function testTheMediaLibraryAndThePackageSayTheSame() :void
    {
        $this->assertSame( RequestAttribute::CLIENT_IP , ClientIp::ATTRIBUTE ) ;

        $this->assertSame
        (
            ConditionalRequest::CACHE_CONTROL_READ ,
            new ReflectionClassConstant( MediaFileTrait::class , 'CACHE_CONTROL_READ' )->getValue()
        ) ;

        $shared = array_intersect_key( MailVariable::getAll() , MediaMailVariable::getAll() ) ;

        $this->assertNotSame( [] , $shared ) ;
        $this->assertSame( $shared , array_intersect_key( MediaMailVariable::getAll() , $shared ) ) ;
    }
}
