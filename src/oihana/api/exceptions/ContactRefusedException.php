<?php

namespace oihana\api\exceptions ;

use RuntimeException ;
use Throwable ;

use oihana\api\enums\ApiReason ;
use oihana\enums\http\HttpStatusCode ;
use oihana\medias\enums\MediaRejection ;

/**
 * A message to the administrators that does not leave : its image is refused, nobody receives it, or the mail server says no. A
 * route answers {@see self::$status}, with the reason.
 *
 * An image is refused with the words of the media library ({@see MediaRejection}) : a client that sends files knows them.
 *
 * ```php
 * $exception = new ContactRefusedException( MediaRejection::INFECTED ) ;
 *
 * $exception->status ; // 422
 * ```
 *
 * @package oihana\api\exceptions
 * @author  Marc Alcaraz
 */
class ContactRefusedException extends RuntimeException
{
    /**
     * Creates the refusal.
     *
     * @param string         $reason   Why : a key of {@see self::STATUS}.
     * @param Throwable|null $previous The cause, if any. It is not told to the client.
     */
    public function __construct( public readonly string $reason , ?Throwable $previous = null )
    {
        $this->status = self::STATUS[ $reason ] ?? HttpStatusCode::INTERNAL_SERVER_ERROR ;

        parent::__construct( self::DETAILS[ $reason ] ?? $reason , previous : $previous ) ;
    }

    /**
     * The status of each reason.
     *
     * @var array<string, int>
     */
    public const array STATUS =
    [
        ApiReason::CONTACT_UNAVAILABLE      => HttpStatusCode::SERVICE_UNAVAILABLE    ,
        ApiReason::EMAIL_NOT_SENT           => HttpStatusCode::BAD_GATEWAY            ,
        ApiReason::MAILER_NOT_CONFIGURED    => HttpStatusCode::SERVICE_UNAVAILABLE    ,
        MediaRejection::EMPTY               => HttpStatusCode::UNPROCESSABLE_ENTITY   ,
        MediaRejection::INFECTED            => HttpStatusCode::UNPROCESSABLE_ENTITY   ,
        MediaRejection::SCANNER_UNAVAILABLE => HttpStatusCode::SERVICE_UNAVAILABLE    ,
        MediaRejection::TOO_LARGE           => HttpStatusCode::PAYLOAD_TOO_LARGE      ,
        MediaRejection::TOO_MANY_PIXELS     => HttpStatusCode::UNPROCESSABLE_ENTITY   ,
        MediaRejection::TYPE_NOT_ALLOWED    => HttpStatusCode::UNSUPPORTED_MEDIA_TYPE ,
        MediaRejection::UNREADABLE_IMAGE    => HttpStatusCode::UNPROCESSABLE_ENTITY   ,
    ] ;

    /**
     * The status a route answers.
     */
    public readonly int $status ;

    /**
     * The sentence of each reason.
     *
     * @var array<string, string>
     */
    private const array DETAILS =
    [
        ApiReason::CONTACT_UNAVAILABLE      => 'Nobody receives these messages on this instance' ,
        ApiReason::EMAIL_NOT_SENT           => 'The mail did not leave' ,
        ApiReason::MAILER_NOT_CONFIGURED    => 'This instance sends no mail' ,
        MediaRejection::EMPTY               => 'The image holds nothing' ,
        MediaRejection::INFECTED            => 'The antivirus found something harmful in the image' ,
        MediaRejection::SCANNER_UNAVAILABLE => 'The image cannot be examined by the antivirus for now : send it again later' ,
        MediaRejection::TOO_LARGE           => 'The image is too heavy' ,
        MediaRejection::TOO_MANY_PIXELS     => 'The image has too many pixels' ,
        MediaRejection::TYPE_NOT_ALLOWED    => 'The image must be a PNG, a JPEG or a WebP' ,
        MediaRejection::UNREADABLE_IMAGE    => 'The image cannot be read' ,
    ] ;
}
