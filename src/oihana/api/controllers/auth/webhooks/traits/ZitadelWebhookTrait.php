<?php

namespace oihana\api\controllers\auth\webhooks\traits ;

use Throwable ;

use DI\Container ;

use oihana\api\webhooks\enums\SignatureVerificationResult ;
use oihana\api\webhooks\WebhookIdempotency ;
use oihana\api\webhooks\ZitadelEvent ;
use oihana\api\webhooks\ZitadelSignatureVerifier ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;
use Psr\Http\Message\ServerRequestInterface as Request ;

use function oihana\core\container\resolveDependency ;

/**
 * What the receivers of the events of Zitadel share : the signature, the raw body, and an event handled only once.
 *
 * @package oihana\api\controllers\auth\webhooks\traits
 * @author  Marc Alcaraz
 */
trait ZitadelWebhookTrait
{
    /**
     * Init key for the {@see WebhookIdempotency} service.
     */
    public const string IDEMPOTENCY = 'idempotency' ;

    /**
     * Init key for the {@see ZitadelSignatureVerifier} service.
     */
    public const string SIGNATURE_VERIFIER = 'signatureVerifier' ;

    /**
     * What handles an event only once ; `null` : each delivery is handled.
     */
    protected ?WebhookIdempotency $idempotency = null ;

    /**
     * What checks that Zitadel sent the request ; `null` : every request is refused.
     */
    protected ?ZitadelSignatureVerifier $signatureVerifier = null ;

    /**
     * Sets the two services of a receiver.
     *
     * @param array<string, mixed> $init      The options : {@see self::IDEMPOTENCY} and {@see self::SIGNATURE_VERIFIER}.
     * @param Container|null       $container The container the services are read from.
     *
     * @return static
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    protected function initializeZitadelWebhook( array $init , ?Container $container ) :static
    {
        $this->idempotency       = resolveDependency( $init[ self::IDEMPOTENCY        ] ?? null , $container ) ;
        $this->signatureVerifier = resolveDependency( $init[ self::SIGNATURE_VERIFIER ] ?? null , $container ) ;

        return $this ;
    }

    /**
     * Reads the body as it was received, and puts the stream back at its beginning : the signature is made on these bytes.
     *
     * @param Request $request The request.
     *
     * @return string The body, empty when it cannot be read.
     */
    protected function readRawBody( Request $request ) :string
    {
        $body = $request->getBody() ;

        if( !$body->isReadable() )
        {
            return '' ;
        }

        $raw = (string) $body ;

        if( $body->isSeekable() )
        {
            $body->rewind() ;
        }

        return $raw ;
    }

    /**
     * Gives an event back after a failure, so that its next delivery is handled. A failure here is logged.
     *
     * @param ZitadelEvent $event The event.
     *
     * @return void
     */
    protected function releaseEvent( ZitadelEvent $event ) :void
    {
        if( $event->id === null )
        {
            return ;
        }

        try
        {
            $this->idempotency?->release( $event->id ) ;
        }
        catch( Throwable $exception )
        {
            $this->logger?->warning( 'A Zitadel event cannot be released : ' . $exception->getMessage() ) ;
        }
    }

    /**
     * Claims an event. One that nothing tells from another is always handled.
     *
     * @param ZitadelEvent $event The event.
     *
     * @return bool Whether the caller handles it ; `false` : it was already handled.
     */
    protected function reserveEvent( ZitadelEvent $event ) :bool
    {
        return $event->id === null || $this->idempotency === null || $this->idempotency->reserve( $event->id ) ;
    }

    /**
     * Checks the signature of a request.
     *
     * @param Request $request The request.
     * @param string  $rawBody Its body, as it was received.
     *
     * @return string One of the {@see SignatureVerificationResult} values.
     */
    protected function verifySignature( Request $request , string $rawBody ) :string
    {
        if( $this->signatureVerifier === null )
        {
            return SignatureVerificationResult::MISSING_HEADER ;
        }

        $header = $request->getHeaderLine( $this->signatureVerifier->getHeaderName() ) ;

        return $this->signatureVerifier->verify( $rawBody , $header === '' ? null : $header ) ;
    }
}
