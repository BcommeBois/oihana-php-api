<?php

namespace tests\oihana\api\medias\controllers ;

use oihana\api\medias\controllers\MediasController ;
use oihana\arango\enums\Arango ;
use oihana\arango\models\Documents ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;

use Psr\Http\Message\ResponseInterface as Response ;

use ReflectionObject ;

/**
 * Tests of the names of the people a list of {@see MediasController} counts : `?facetCounts=author,owner`.
 *
 * @package tests\oihana\api\medias\controllers
 * @author  Marc Alcaraz
 */
#[CoversClass( MediasController::class )]
final class MediasControllerPeopleTest extends MediasControllerTestCase
{
    /**
     * The options of every reading of the accounts.
     *
     * @var list<array<mixed>>
     */
    private array $reads = [] ;

    /**
     * Lists the media, and returns the body of the answer.
     *
     * @param array<string, mixed>|null $counts The facets the model counts ; null when none is asked.
     * @param list<object>              $users  The accounts the users model finds.
     * @param string                    $method The method of the controller, `list` or `trash`.
     * @param bool                      $known  Whether the controller holds the users model.
     *
     * @return array<mixed>
     */
    private function answer( ?array $counts , array $users = [] , string $method = 'list' , bool $known = true ) :array
    {
        $controller = $this->controller( [ 'catalogue.posters' ] ) ;
        $reflection = new ReflectionObject( $controller ) ;

        $medias = $this->createStub( Documents::class ) ;

        $medias->mock = false ;
        $medias->method( 'list' )->willReturn( [] ) ;
        $medias->method( 'foundRows' )->willReturn( 14 ) ;
        $medias->method( 'facetCounts' )->willReturn( $counts ?? [] ) ;

        $accounts = $this->createStub( Documents::class ) ;

        $accounts->method( 'list' )->willReturnCallback
        (
            function ( array $init = [] ) use ( $users ) :array
            {
                $this->reads[] = $init ;

                return $users ;
            }
        ) ;

        $reflection->getProperty( 'model'      )->setValue( $controller , $medias ) ;
        $reflection->getProperty( 'usersModel' )->setValue( $controller , $known ? $accounts : null ) ;

        $query    = [ 'limit' => '10' , ...( $counts === null ? [] : [ 'facetCounts' => implode( ',' , array_keys( $counts ) ) ] ) ] ;
        $response = $controller->{ $method }( $this->request( 'GET' , '/medias' )->withQueryParams( $query ) , $this->response() ) ;

        $this->assertInstanceOf( Response::class , $response ) ;
        $this->assertSame( 200 , $response->getStatusCode() , (string) $response->getBody() ) ;

        return self::json( $response ) ;
    }

    /**
     * An account, as the users model reads it.
     *
     * @param array<string, mixed> $more
     */
    private static function user( string $key , ?string $given , ?string $family , array $more = [] ) :object
    {
        return (object) [ Schema::_KEY => $key , Schema::GIVEN_NAME => $given , Schema::FAMILY_NAME => $family , ...$more ] ;
    }

    /**
     * A value of a facet, as the model counts it.
     */
    private static function counted( ?string $value , int $count ) :object
    {
        return (object) [ 'value' => $value , 'count' => $count ] ;
    }

    public function testThePeopleCountedAreNamed() :void
    {
        $answer = $this->answer
        (
            [
                'author'    => [ self::counted( '100042' , 9 ) , self::counted( '100043' , 3 ) ] ,
                'catalogue' => [ self::counted( '100042' , 12 ) ] ,
                'owner'     => [ self::counted( '100043' , 12 ) ] ,
            ] ,
            [ self::user( '100043' , 'Alan' , 'Petit' ) , self::user( '100042' , 'Ada' , 'Martin' ) ]
        ) ;

        $this->assertSame
        (
            [
                'author'    =>
                [
                    [ 'value' => '100042' , 'count' => 9 , 'givenName' => 'Ada'  , 'familyName' => 'Martin' ] ,
                    [ 'value' => '100043' , 'count' => 3 , 'givenName' => 'Alan' , 'familyName' => 'Petit'  ] ,
                ] ,
                'catalogue' => [ [ 'value' => '100042' , 'count' => 12 ] ] ,
                'owner'     => [ [ 'value' => '100043' , 'count' => 12 , 'givenName' => 'Alan' , 'familyName' => 'Petit' ] ] ,
            ] ,
            $answer[ 'facets' ] ?? null ,
            'the values keep their order, and another facet is left as it is'
        ) ;

        $this->assertSame( 14 , $answer[ 'total' ] ?? null ) ;
    }

    public function testTheAccountsAreReadOnceEachOne() :void
    {
        $this->answer
        ([
            'author' => [ self::counted( '100042' , 9 ) , self::counted( null , 4 ) , self::counted( '100043' , 3 ) ] ,
            'owner'  => [ self::counted( '100043' , 12 ) ] ,
        ]) ;

        $this->assertCount( 1 , $this->reads ) ;
        $this->assertSame( [ MediasController::BIND_PEOPLE => [ '100042' , '100043' ] ] , $this->reads[ 0 ][ Arango::BINDS ] ?? null ) ;
        $this->assertSame( [ 'doc._key IN @' . MediasController::BIND_PEOPLE ] , $this->reads[ 0 ][ Arango::CONDITIONS ] ?? null ) ;
        $this->assertSame( 2 , $this->reads[ 0 ][ Arango::LIMIT ] ?? null ) ;
        $this->assertSame( [ '_key' , 'givenName' , 'familyName' ] , array_keys( (array) ( $this->reads[ 0 ][ Arango::QUERY_FIELDS ] ?? [] ) ) ) ;
    }

    public function testAValueThatNamesNoOneHasNoName() :void
    {
        $answer = $this->answer
        (
            [ 'author' => [ self::counted( '100042' , 9 ) , self::counted( null , 4 ) , self::counted( '100099' , 1 ) ] ] ,
            [ self::user( '100042' , 'Ada' , null ) ]
        ) ;

        $this->assertSame
        (
            [ 'author' =>
            [
                [ 'value' => '100042' , 'count' => 9 , 'givenName' => 'Ada' , 'familyName' => null ] ,
                [ 'value' => null     , 'count' => 4 , 'givenName' => null  , 'familyName' => null ] ,
                [ 'value' => '100099' , 'count' => 1 , 'givenName' => null  , 'familyName' => null ] ,
            ] ] ,
            $answer[ 'facets' ] ?? null ,
            'a name missing, a service, an account that is no longer'
        ) ;
    }

    public function testNothingButTheNamesIsServed() :void
    {
        $answer = $this->answer
        (
            [ 'owner' => [ self::counted( '100042' , 9 ) ] ] ,
            [ self::user( '100042' , 'Ada' , 'Martin' , [ 'email' => 'ada@example.org' ] ) ]
        ) ;

        $this->assertStringNotContainsString( 'ada@example.org' , (string) json_encode( $answer ) ) ;
    }

    public function testNoAccountIsReadWhenNoOneIsCounted() :void
    {
        $this->assertArrayNotHasKey( 'facets' , $this->answer( null ) ) ;
        $this->assertSame( [ 'author' => [] ] , $this->answer( [ 'author' => [] ] )[ 'facets' ] ?? null ) ;
        $this->assertSame( [ 'catalogue' => [ [ 'value' => 'posters' , 'count' => 2 ] ] ] , $this->answer( [ 'catalogue' => [ self::counted( 'posters' , 2 ) ] ] )[ 'facets' ] ?? null ) ;

        $this->answer( [ 'author' => [ self::counted( null , 4 ) ] ] ) ;

        $this->assertSame( [] , $this->reads ) ;
    }

    public function testTheTrashNamesThePeopleToo() :void
    {
        $answer = $this->answer( [ 'author' => [ self::counted( '100042' , 9 ) ] ] , [ self::user( '100042' , 'Ada' , 'Martin' ) ] , 'trash' ) ;

        $this->assertSame( [ 'author' => [ [ 'value' => '100042' , 'count' => 9 , 'givenName' => 'Ada' , 'familyName' => 'Martin' ] ] ] , $answer[ 'facets' ] ?? null ) ;
    }

    public function testWithoutTheUsersModelTheFacetsAreServedAsCounted() :void
    {
        $answer = $this->answer( [ 'author' => [ self::counted( '100042' , 9 ) ] ] , known : false ) ;

        $this->assertSame( [ 'author' => [ [ 'value' => '100042' , 'count' => 9 ] ] ] , $answer[ 'facets' ] ?? null ) ;
    }
}
