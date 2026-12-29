<?php

namespace tests\oihana\api\controllers\legal ;

use DateTimeImmutable ;
use InvalidArgumentException ;

use oihana\api\controllers\legal\LegalAgreementsController ;
use oihana\api\controllers\legal\LegalController ;
use oihana\api\controllers\legal\UsersLegalController ;
use oihana\api\legal\LegalAgreements ;
use oihana\api\legal\LegalInput ;
use oihana\api\legal\LegalReader ;
use oihana\api\legal\LegalRegister ;
use oihana\arango\models\Documents ;
use oihana\controllers\enums\Skin ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Slim\Psr7\Factory\ServerRequestFactory ;
use Slim\Psr7\Response ;

use tests\oihana\api\controllers\ControllerContainer ;
use tests\oihana\api\legal\LegalModel ;

use xyz\oihana\schema\constants\LegalStrategy ;

/**
 * The routes by which who follows the texts reads those of one person.
 *
 * The account 1 sells and read `personal-data` ; the account 7 is a superadmin and read nothing. `terms` is for those who sell.
 *
 * @package tests\oihana\api\controllers\legal
 * @author  Marc Alcaraz
 */
#[CoversClass( LegalAgreementsController::class )]
#[CoversClass( UsersLegalController::class )]
final class UsersLegalControllerTest extends TestCase
{
    protected function setUp() :void
    {
        $this->answers   = new LegalModel() ;
        $this->documents = new LegalModel() ;
        $this->versions  = new LegalModel() ;

        foreach( [ 'personal-data' => [] , 'terms' => [ 'roles' => [ '12' ] ] ] as $name => $more )
        {
            $this->documents->rows[ $name ] =
            [
                '_key' => $name , 'name' => $name , 'agreementType' => 'read' , 'alternateName' => [ 'fr' => 'Titre' , 'en' => 'Title' ] , ...$more ,
            ] ;

            $this->versions->rows[ $name . '-1' ] =
            [
                '_key' => $name . '-1' , 'isPartOf' => $name , 'version' => 1 , 'strategy' => LegalStrategy::IMMEDIATE , 'inLanguage' => [ 'fr' ] ,
                'datePublished' => '2030-01-05T00:00:00Z' , 'validFrom' => '2030-01-05T00:00:00Z' , 'text' => [ 'fr' => 'Contenu' ] ,
            ] ;
        }

        $this->answers->rows[ 'personal-data-1_1' ] =
        [
            '_key' => 'personal-data-1_1' , 'agent' => '1' , 'document' => 'personal-data' , 'object' => 'personal-data-1' , 'version' => 1 ,
            'startTime' => '2030-01-06T08:12:00Z' ,
        ] ;
    }

    /**
     * The answers, in memory.
     */
    private LegalModel $answers ;

    /**
     * What was asked to the accounts.
     *
     * @var list<array<array-key, mixed>>
     */
    private array $asked = [] ;

    /**
     * The texts, in memory.
     */
    private LegalModel $documents ;

    /**
     * Their versions, in memory.
     */
    private LegalModel $versions ;

    public function testTheTextsOfAPersonAreThoseOfTheirRoles() :void
    {
        [ $code , $body ] = $this->call( 'list' , '1' , 'lang=en' ) ;

        $this->assertSame( [ 200 , 2 ] , [ $code , $body[ 'total' ] ] ) ;
        $this->assertSame( [ 'personal-data' => false , 'terms' => true ] , array_column( $body[ 'result' ] , 'pending' , 'name' ) ) ;
        $this->assertSame( 'Title' , $body[ 'result' ][ 0 ][ 'alternateName' ] ) ;

        [ $code , $body ] = $this->call( 'list' , '1' , 'pending=true' ) ;

        $this->assertSame( [ 200 , 1 , [ 'terms' ] , [ true ] ] , [ $code , $body[ 'total' ] , array_column( $body[ 'result' ] , 'name' ) , array_column( $body[ 'result' ] , 'blocking' ) ] ) ;
        $this->assertSame( [ [ 'value' => '1' , 'skin' => Skin::DEFAULT ] , [ 'value' => '1' , 'skin' => Skin::DEFAULT ] ] , $this->asked ) ;
    }

    /**
     * Nothing blocks them, and this is told of the person who is followed, not of the one who asks.
     */
    public function testNothingBlocksASuperadmin() :void
    {
        [ $code , $body ] = $this->call( 'list' , '7' ) ;

        $this->assertSame( [ 200 , [ 'personal-data' ] ] , [ $code , array_column( $body[ 'result' ] , 'name' ) ] ) ;
        $this->assertSame( [ true , false ] , [ $body[ 'result' ][ 0 ][ 'pending' ] , $body[ 'result' ][ 0 ][ 'blocking' ] ] ) ;
    }

    public function testAnAccountWithoutARoleHasTheTextsOfEverybody() :void
    {
        $this->assertSame( [ 'personal-data' ] , array_column( $this->call( 'list' , '8' )[ 1 ][ 'result' ] , 'name' ) ) ;
    }

    public function testWhatAPersonAnsweredIsGiven() :void
    {
        [ $code , $body ] = $this->call( 'listAgreements' , '1' , 'lang=fr' ) ;

        $this->assertSame( [ 200 , 1 , 'personal-data-1_1' ] , [ $code , $body[ 'total' ] , $body[ 'result' ][ 0 ][ '_key' ] ] ) ;
        $this->assertSame( 'Titre' , $body[ 'result' ][ 0 ][ 'document' ][ 'alternateName' ] ) ;
        $this->assertArrayNotHasKey( 'text' , $body[ 'result' ][ 0 ][ 'object' ] ) ;

        [ $code , $body ] = $this->call( 'listAgreements' , '7' ) ;

        $this->assertSame( [ 200 , 0 , [] ] , [ $code , $body[ 'total' ] , $body[ 'result' ] ] ) ;
    }

    public function testAnUnknownAccountIsNotFound() :void
    {
        foreach( [ 'list' , 'listAgreements' ] as $method )
        {
            $this->assertSame( 404 , $this->call( $method , '9'  )[ 0 ] , $method ) ;
            $this->assertSame( 404 , $this->call( $method , null )[ 0 ] , $method ) ;
        }
    }

    public function testTheControllerNeedsWhatKeepsTheAnswers() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        new UsersLegalController( ControllerContainer::create() , [ ...$this->options() , UsersLegalController::AGREEMENTS => 'missing' ] ) ;
    }

    /**
     * Calls a route.
     *
     * @return array{int, array<string, mixed>|null}
     */
    private function call( string $method , ?string $userKey , string $query = '' ) :array
    {
        parse_str( $query , $params ) ;

        $request  = new ServerRequestFactory()->createServerRequest( 'GET' , 'https://api.example.com/users/1/legal' )->withQueryParams( $params ) ;
        $response = new UsersLegalController( ControllerContainer::create() , $this->options() )
                  ->{ $method }( $request , new Response() , $userKey === null ? [] : [ 'id' => $userKey ] ) ;

        return [ $response->getStatusCode() , json_decode( (string) $response->getBody() , true ) ] ;
    }

    /**
     * Returns the options of the controller.
     *
     * @return array<string, mixed>
     */
    private function options() :array
    {
        $clock     = static fn() :DateTimeImmutable => new DateTimeImmutable( '2030-01-12T09:30:00Z' ) ;
        $languages = [ 'fr' , 'en' ] ;
        $reader    = new LegalReader( $this->documents , $this->versions , 'fr' , $clock ) ;
        $users     = static::getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'get' ])->getStub() ;

        $users->method( 'get' )->willReturnCallback( function( array $init ) :?object
        {
            $this->asked[] = $init ;

            return match( $init[ 'value' ] )
            {
                '1'     => (object) [ '_key' => '1' , 'roles' => [ (object) [ '_key' => '12' , 'name' => 'seller'     ] ] ] ,
                '7'     => (object) [ '_key' => '7' , 'roles' => [ (object) [ '_key' => '1'  , 'name' => 'superadmin' ] ] ] ,
                '8'     => (object) [ '_key' => '8' ] ,
                default => null ,
            } ;
        }) ;

        return
        [
            LegalController::INPUT           => new LegalInput( $languages ) ,
            LegalController::LANGUAGES       => $languages ,
            LegalController::READER          => $reader ,
            LegalController::REGISTER        => new LegalRegister( $this->documents , $this->versions , $languages , $clock ) ,
            LegalController::USERS_MODEL     => $users ,
            UsersLegalController::AGREEMENTS => new LegalAgreements( $this->answers , $reader , clock : $clock ) ,
        ] ;
    }
}
