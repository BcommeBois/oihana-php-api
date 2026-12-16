<?php

namespace tests\oihana\api\mail\traits ;

use DI\Container ;

use PHPUnit\Framework\Attributes\CoversTrait ;
use PHPUnit\Framework\TestCase ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;

use oihana\api\mail\MailerService ;
use oihana\api\mail\traits\MailerTrait ;

/**
 * A consumer of the trait, which shows the mailer it was given.
 */
final class MailerConsumer
{
    use MailerTrait ;

    /**
     * @param array<string, mixed> $init
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function __construct( array $init , ?Container $container )
    {
        $this->initializeMailer( $init , $container ) ;
    }

    public function mailer() :?MailerService
    {
        return $this->mailer ;
    }
}

/**
 * The mailer of a consumer, read from its init or from the container.
 *
 * @package tests\oihana\api\mail\traits
 * @author  Marc Alcaraz
 */
#[CoversTrait( MailerTrait::class )]
final class MailerTraitTest extends TestCase
{
    /**
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function testTheMailerGivenInTheInitIsKept() :void
    {
        $mailer = $this->createStub( MailerService::class ) ;

        $this->assertSame( $mailer , $this->consumer( [ MailerConsumer::MAILER => $mailer ] , null )->mailer() ) ;
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function testAServiceIdIsResolvedFromTheContainer() :void
    {
        $mailer = $this->createStub( MailerService::class ) ;

        $this->assertSame( $mailer , $this->consumer( [ MailerConsumer::MAILER => 'mailer:service' ] , new Container( [ 'mailer:service' => $mailer ] ) )->mailer() ) ;
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function testNoMailerLeavesNone() :void
    {
        $this->assertNull( $this->consumer( [] , null )->mailer() ) ;
    }

    /**
     * @param array<string, mixed> $init
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    private function consumer( array $init , ?Container $container ) :MailerConsumer
    {
        return new MailerConsumer( $init , $container ) ;
    }
}
