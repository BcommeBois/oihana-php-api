<?php

namespace tests\oihana\api\mail\helpers;

use oihana\api\mail\MailerService;

use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\TestCase;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;

use function oihana\api\mail\helpers\getMailer;

#[CoversFunction( 'oihana\api\mail\helpers\getMailer' )]
class GetMailerTest extends TestCase
{
    private function makeMailer() :MailerService
    {
        return $this->createStub( MailerService::class ) ;
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function testReturnsInstanceWhenPassedDirectly() :void
    {
        $mailer = $this->makeMailer() ;

        $this->assertSame( $mailer , getMailer( $mailer ) ) ;
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function testReturnsDefaultWhenDefinitionIsNull() :void
    {
        $default = $this->makeMailer() ;

        $this->assertSame( $default , getMailer( null , null , 'mailer' , $default ) ) ;
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function testReturnsNullWhenDefinitionIsNullAndNoDefault() :void
    {
        $this->assertNull( getMailer() ) ;
    }

    public function testResolvesFromArrayUsingDefaultKey() :void
    {
        $mailer = $this->makeMailer() ;

        $this->assertSame( $mailer , getMailer( [ 'mailer' => $mailer ] ) ) ;
    }

    public function testResolvesFromArrayUsingCustomKey() :void
    {
        $mailer = $this->makeMailer() ;

        $this->assertSame( $mailer , getMailer( [ 'notifier' => $mailer ] , null , 'notifier' ) ) ;
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function testReturnsDefaultWhenArrayKeyIsMissing() :void
    {
        $default = $this->makeMailer() ;

        $this->assertSame( $default , getMailer( [ 'other' => 'foo' ] , null , 'mailer' , $default ) ) ;
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function testResolvesFromContainerUsingStringServiceId() :void
    {
        $mailer = $this->makeMailer() ;

        $container = $this->createMock( ContainerInterface::class ) ;
        $container->expects( $this->once() )->method( 'has' )->with( 'mail.service' )->willReturn( true ) ;
        $container->expects( $this->once() )->method( 'get' )->with( 'mail.service' )->willReturn( $mailer ) ;

        $this->assertSame( $mailer , getMailer( 'mail.service' , $container ) ) ;
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function testReturnsDefaultWhenContainerHasReturnsFalse() :void
    {
        $default = $this->makeMailer() ;

        $container = $this->createStub( ContainerInterface::class ) ;
        $container->method( 'has' )->willReturn( false ) ;

        $this->assertSame( $default , getMailer( 'mail.service' , $container , 'mailer' , $default ) ) ;
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function testReturnsDefaultWhenContainerReturnsNonMailer() :void
    {
        $default = $this->makeMailer() ;

        $container = $this->createStub( ContainerInterface::class ) ;
        $container->method( 'has' )->willReturn( true ) ;
        $container->method( 'get' )->willReturn( 'not a MailerService' ) ;

        $this->assertSame( $default , getMailer( 'mail.service' , $container , 'mailer' , $default ) ) ;
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function testReturnsDefaultWhenStringDefinitionIsEmpty() :void
    {
        $default = $this->makeMailer() ;

        $this->assertSame( $default , getMailer( '' , null , 'mailer' , $default ) ) ;
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function testArrayResolvesNestedStringServiceId() :void
    {
        $mailer = $this->makeMailer() ;

        $container = $this->createMock( ContainerInterface::class ) ;
        $container->expects( $this->once() )->method( 'has' )->with( 'mail.service' )->willReturn( true ) ;
        $container->expects( $this->once() )->method( 'get' )->with( 'mail.service' )->willReturn( $mailer ) ;

        $this->assertSame( $mailer , getMailer( [ 'mailer' => 'mail.service' ] , $container ) ) ;
    }
}
