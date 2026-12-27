<?php

namespace tests\oihana\api ;

use ReflectionClassConstant ;

use oihana\api\auth\m2m\ServiceCall ;
use oihana\api\init\AfterResponse ;
use oihana\api\mail\enums\MailVariable ;
use oihana\api\mail\MailerService ;
use oihana\api\middlewares\ClientIp ;
use oihana\api\middlewares\ConditionalRequest ;
use oihana\enums\http\RequestAttribute ;
use oihana\medias\controllers\traits\MediaFileTrait ;
use oihana\medias\enums\MediaMailVariable ;
use oihana\medias\interfaces\MediaCaller ;
use oihana\medias\interfaces\MediaDeferrer ;
use oihana\medias\interfaces\MediaMailer ;

use PHPUnit\Framework\Attributes\CoversNothing ;
use PHPUnit\Framework\TestCase ;

/**
 * What `oihana/php-medias` asks of the application, this package gives ; and what both name, they name the same way.
 *
 * @package tests\oihana\api
 * @author  Marc Alcaraz
 */
#[CoversNothing]
final class MediasContractTest extends TestCase
{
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
