<?php

namespace oihana\api\medias\controllers\traits ;

use oihana\api\medias\enums\MediaQuery ;
use oihana\enums\http\Charset ;
use oihana\enums\http\HttpStatusCode ;
use oihana\enums\Output ;

use Psr\Http\Message\ResponseInterface as Response ;
use Psr\Http\Message\ServerRequestInterface as Request ;

/**
 * The bounds of what is searched in the media : `?search=`, on the lists of the library and on the page of a visitor.
 *
 * The class that uses it is a controller : a refusal is answered with its `fail()`.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\controllers\traits
 */
trait MediaSearchTrait
{
    /**
     * The most characters of a search : each word asks more of the database.
     */
    public const int SEARCH_MAX_LENGTH = 100 ;

    /**
     * Whether a search can be read : a text in UTF-8, of {@see self::SEARCH_MAX_LENGTH} characters at most.
     *
     * @param mixed $search What is searched.
     *
     * @return bool
     */
    private static function isSearch( mixed $search ) :bool
    {
        return is_string( $search ) && mb_check_encoding( $search , Charset::UTF_8 ) && mb_strlen( trim( $search ) , Charset::UTF_8 ) <= self::SEARCH_MAX_LENGTH ;
    }

    /**
     * Answers that the search cannot be read : `422`, with the reason `search`.
     *
     * @param Request|null  $request  The request.
     * @param Response|null $response The response.
     *
     * @return mixed
     */
    private function refuseSearch( ?Request $request , ?Response $response ) :mixed
    {
        return $this->fail
        (
            $request ,
            $response ,
            HttpStatusCode::UNPROCESSABLE_ENTITY ,
            sprintf( 'The search is a text of %d characters at most.' , self::SEARCH_MAX_LENGTH ) ,
            [ Output::REASON => MediaQuery::SEARCH ]
        ) ;
    }
}
