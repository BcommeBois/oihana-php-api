<?php

namespace oihana\api\medias\embeds ;

use InvalidArgumentException ;

use GuzzleHttp\Client ;
use GuzzleHttp\ClientInterface ;
use GuzzleHttp\Exception\GuzzleException ;
use GuzzleHttp\Psr7\DroppingStream ;
use GuzzleHttp\Psr7\Utils ;

use oihana\api\medias\exceptions\MediaEmbedNotFoundException ;
use oihana\enums\http\GuzzleOption ;
use oihana\enums\http\HttpHeader ;
use oihana\enums\http\HttpMethod ;
use oihana\enums\http\HttpStatusCode ;
use oihana\files\enums\FileMimeType ;

use Psr\Log\LoggerInterface ;

/**
 * Asks a site the title, the author and the length of one of its media, by oEmbed : one call, without a key or an account.
 *
 * ```php
 * $facts = new MediaEmbedReader()->read( $embed ) ;
 *
 * $facts->title ; // 'Me at the zoo' ; null when the site does not answer
 * ```
 *
 * | The site answers                            | Then                                                       |
 * | :--                                         | :--                                                        |
 * | `200` and a JSON                            | what it tells ({@see MediaEmbedFacts})                     |
 * | `400`, `401`, `403`, `404`                  | {@see MediaEmbedNotFoundException}, and a line in the log  |
 * | nothing in time, another status, no JSON    | nothing is known, a line is written in the log             |
 *
 * 🚨 The only address called is the one its class gives ({@see MediaEmbedService::$endpoint}), a constant ; the page of the
 * media is a parameter of it, encoded. No redirection is followed, the whole call is short, and the answer is cut at
 * {@see self::MAX_BYTES} as it comes.
 *
 * A site that keeps this server away answers as if it did not have the media : many lines of `403` in a row tell it.
 *
 * 🚨 The log names the site and the identifier of the media, never its page, that may hold its key ; so the message of the
 * HTTP client, that repeats the address called, is left out.
 *
 * @see https://oembed.com
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\embeds
 */
final readonly class MediaEmbedReader
{
    /**
     * Creates the reader.
     *
     * @param ClientInterface      $client         The HTTP client.
     * @param LoggerInterface|null $logger         Where a site that does not answer, or does not have a media, is told.
     * @param float                $timeout        The longest a call lasts, in seconds, the connection included.
     * @param float                $connectTimeout The longest the connection lasts, in seconds.
     *
     * @throws InvalidArgumentException If a time is not positive : the HTTP client would wait for ever.
     */
    public function __construct
    (
        private ClientInterface  $client         = new Client() ,
        private ?LoggerInterface $logger         = null ,
        private float            $timeout        = self::TIMEOUT ,
        private float            $connectTimeout = self::CONNECT_TIMEOUT
    )
    {
        if ( $timeout <= 0 || $connectTimeout <= 0 )
        {
            throw new InvalidArgumentException( 'The times a site is waited for are positive.' ) ;
        }
    }

    /**
     * The longest the connection lasts, by default, in seconds.
     */
    public const float CONNECT_TIMEOUT = 3.0 ;

    /**
     * The most bytes read of an answer : 256 KiB.
     */
    public const int MAX_BYTES = 256 * 1024 ;

    /**
     * The longest a call lasts, by default, in seconds.
     */
    public const float TIMEOUT = 5.0 ;

    /**
     * The parameter that asks for an answer in JSON.
     */
    private const string FORMAT = 'format' ;

    /**
     * An answer in JSON.
     */
    private const string JSON = 'json' ;

    /**
     * What a site answers for a media it does not have, or does not let another site play.
     */
    private const array NOT_FOUND =
    [
        HttpStatusCode::BAD_REQUEST  ,
        HttpStatusCode::UNAUTHORIZED ,
        HttpStatusCode::FORBIDDEN    ,
        HttpStatusCode::NOT_FOUND    ,
    ] ;

    /**
     * What the log says of an answer that is not the JSON expected.
     */
    private const string UNREADABLE = 'an answer that cannot be read' ;

    /**
     * The parameter that holds the page of the media.
     */
    private const string URL = 'url' ;

    /**
     * Asks the site of a media what it tells of it.
     *
     * @param MediaEmbed $embed The media.
     *
     * @return MediaEmbedFacts What the site tells ; nothing when it does not answer, or not in a way that can be read.
     *
     * @throws MediaEmbedNotFoundException When the site has no such media, or does not let another site play it.
     */
    public function read( MediaEmbed $embed ) :MediaEmbedFacts
    {
        $body = new DroppingStream( Utils::streamFor() , self::MAX_BYTES ) ;

        try
        {
            $status = $this->client->request( HttpMethod::GET , $embed->service->endpoint ,
            [
                GuzzleOption::ALLOW_REDIRECTS => false ,
                GuzzleOption::CONNECT_TIMEOUT => $this->connectTimeout ,
                GuzzleOption::HEADERS         => [ HttpHeader::ACCEPT => FileMimeType::JSON ] ,
                GuzzleOption::HTTP_ERRORS     => false ,
                GuzzleOption::QUERY           => [ self::URL => $embed->page , self::FORMAT => self::JSON ] ,
                GuzzleOption::SINK            => $body ,
                GuzzleOption::TIMEOUT         => $this->timeout ,
            ])->getStatusCode() ;
        }
        catch ( GuzzleException $exception )
        {
            return $this->silent( $embed , $exception::class ) ;
        }

        if ( in_array( $status , self::NOT_FOUND , true ) )
        {
            $message = sprintf( '%s has no media %s, or does not let it be played elsewhere : it answers %d.' , $embed->service->label , $embed->identifier , $status ) ;

            $this->logger?->notice( $message ) ;

            throw new MediaEmbedNotFoundException( $message ) ;
        }

        if ( $status !== HttpStatusCode::OK )
        {
            return $this->silent( $embed , (string) $status ) ;
        }

        $answer = json_decode( (string) $body , true ) ;

        return is_array( $answer ) ? MediaEmbedFacts::fromAnswer( $answer ) : $this->silent( $embed , self::UNREADABLE ) ;
    }

    /**
     * Writes in the log that a site told nothing.
     *
     * @param MediaEmbed $embed The media.
     * @param string     $cause What came instead of an answer.
     *
     * @return MediaEmbedFacts Nothing is known.
     */
    private function silent( MediaEmbed $embed , string $cause ) :MediaEmbedFacts
    {
        $this->logger?->warning( sprintf( '%s told nothing of the media %s : %s.' , $embed->service->label , $embed->identifier , $cause ) ) ;

        return new MediaEmbedFacts() ;
    }
}
