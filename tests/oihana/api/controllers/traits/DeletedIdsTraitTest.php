<?php

namespace tests\oihana\api\controllers\traits ;

use PHPUnit\Framework\Attributes\CoversTrait ;
use PHPUnit\Framework\TestCase ;

use Psr\Http\Message\ServerRequestInterface ;

use Slim\Psr7\Factory\ServerRequestFactory ;

use oihana\api\controllers\traits\DeletedIdsTrait ;
use oihana\arango\enums\Arango ;

/**
 * A host of the trait, its reading made public.
 */
final class DeletedIdsHost
{
    use DeletedIdsTrait { deletedIds as public ; }
}

#[CoversTrait( DeletedIdsTrait::class )]
final class DeletedIdsTraitTest extends TestCase
{
    public function testTheIdOfTheRouteComesFirst() :void
    {
        $this->assertSame( [ '3' ] , new DeletedIdsHost()->deletedIds( $this->request( '1,2' ) , [ Arango::ID => '3' ] ) ) ;
        $this->assertSame( [ '3' , '4' ] , new DeletedIdsHost()->deletedIds( null , [ Arango::ID => [ '3' , '4' ] ] ) ) ;
    }

    /**
     * Without a route id, the query string lists the ids : empty values dropped, each
     * id once, in the order given.
     */
    public function testWithoutARouteIdTheQueryStringListsTheIds() :void
    {
        $this->assertSame( [ '2' , '1' ] , new DeletedIdsHost()->deletedIds( $this->request( '2,,1,2' ) , [] ) ) ;
    }

    /**
     * No request, no query parameter, an empty one or a list sent as an array name no id.
     */
    public function testARequestThatNamesNoIdGivesNone() :void
    {
        $host = new DeletedIdsHost() ;

        $this->assertSame( [] , $host->deletedIds( null , [] ) ) ;
        $this->assertSame( [] , $host->deletedIds( new ServerRequestFactory()->createServerRequest( 'DELETE' , '/roles' ) , [] ) ) ;
        $this->assertSame( [] , $host->deletedIds( $this->request( '' ) , [] ) ) ;
        $this->assertSame( [] , $host->deletedIds( $this->request( [ '1' , '2' ] ) , [] ) ) ;
    }

    /**
     * A `DELETE` request carrying the given `id` query parameter.
     */
    private function request( mixed $id ) :ServerRequestInterface
    {
        return new ServerRequestFactory()->createServerRequest( 'DELETE' , '/roles' )->withQueryParams( [ Arango::ID => $id ] ) ;
    }
}
