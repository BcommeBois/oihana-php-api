<?php

namespace oihana\api\controllers\auth\traits;

use oihana\enums\http\HttpHeader;
use oihana\enums\http\HttpStatusCode;
use oihana\files\enums\FileMimeType;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Refuses a creation the client asks to be answered in CBOR.
 *
 * Some creations finish after `parent::post()` by reading the created
 * document back from the response it wrote — its `_key`, to assign roles,
 * pin a Casbin subject or create a Zitadel account — and they decode that
 * response as JSON. A client sending `Accept: application/cbor` gets a
 * CBOR response, the decode fails, and every following step would be
 * skipped while the creation answers a success.
 *
 * Such a route answers in JSON only : a CBOR request is refused with a 406
 * before anything is written, and the refusal itself is written in JSON.
 * The test is the one `StatusTrait::response()` makes to pick its encoder.
 *
 * Relies on the host class exposing the inherited `fail()` responder.
 *
 * @package oihana\api\controllers\auth\traits
 * @author  Marc Alcaraz
 */
trait JsonCreationTrait
{
    /**
     * The 406 answered when the client asks for CBOR.
     *
     * @param Request|null  $request  The PSR-7 request.
     * @param Response|null $response The PSR-7 response.
     *
     * @return Response|null The 406 response, or `null` when the client accepts JSON.
     */
    protected function failWhenCborIsRequested( ?Request $request , ?Response $response ) :?Response
    {
        $accept = $request?->getHeaderLine( HttpHeader::ACCEPT ) ;

        if( $accept !== FileMimeType::CBOR && $accept !== FileMimeType::CBOR_SEQ )
        {
            return null ;
        }

        return $this->fail
        (
            request  : $request ,
            response : $response ,
            code     : HttpStatusCode::NOT_ACCEPTABLE ,
            details  : 'This route answers in JSON only' ,
            accept   : FileMimeType::JSON
        ) ;
    }
}
