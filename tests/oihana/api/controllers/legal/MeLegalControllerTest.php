<?php

namespace tests\oihana\api\controllers\legal ;

use DateTimeImmutable ;
use InvalidArgumentException ;

use oihana\api\controllers\legal\LegalController ;
use oihana\api\controllers\legal\MeLegalController ;
use oihana\api\enums\ApiReason ;
use oihana\api\legal\LegalAgreements ;
use oihana\api\legal\LegalInput ;
use oihana\api\legal\LegalReader ;
use oihana\api\legal\LegalRegister ;
use oihana\api\middlewares\CheckJwtAuthentication ;
use oihana\arango\models\Documents ;
use oihana\enums\http\RequestAttribute ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use Slim\Psr7\Factory\ServerRequestFactory ;
use Slim\Psr7\Response ;

use tests\oihana\api\controllers\ControllerContainer ;
use tests\oihana\api\legal\LegalModel ;

use xyz\oihana\schema\constants\LegalStrategy ;
use xyz\oihana\schema\enumerations\LegalDocumentStatus ;

/**
 * The routes by which a person knows which texts wait for them, answers, and finds again what they read.
 *
 * Paul sells, Marie is a superadmin. The text closes the application until it is read.
 *
 * @package tests\oihana\api\controllers\legal
 * @author  Marc Alcaraz
 */
#[CoversClass( LegalController::class )]
#[CoversClass( MeLegalController::class )]
final class MeLegalControllerTest extends TestCase
{
    /**
     * What Paul sends when he read the first version.
     */
    private const array BODY = [ 'document' => 'personal-data' , 'version' => 1 , 'inLanguage' => 'en' ] ;

    /**
     * The identifier of the superadmin.
     */
    private const string MARIE = '600007' ;

    /**
     * The identifier of the person who sells.
     */
    private const string PAUL = '600012' ;

    protected function setUp() :void
    {
        $this->answers   = new LegalModel() ;
        $this->documents = new LegalModel() ;
        $this->versions  = new LegalModel() ;

        foreach( [ 'personal-data' => LegalStrategy::IMMEDIATE , 'cookies' => LegalStrategy::AVAILABLE ] as $name => $strategy )
        {
            $this->documents->rows[ $name ] =
            [
                '_key' => $name , 'name' => $name , 'agreementType' => 'read' , 'alternateName' => [ 'fr' => 'Titre' , 'en' => 'Title' ] ,
            ] ;

            $this->version( $name , 1 , '2030-01-05T00:00:00Z' , $strategy ) ;
        }
    }

    /**
     * The answers, in memory.
     */
    private LegalModel $answers ;

    /**
     * The texts, in memory.
     */
    private LegalModel $documents ;

    /**
     * The current date.
     */
    private string $now = '2030-01-06T08:12:00Z' ;

    /**
     * Their versions, in memory.
     */
    private LegalModel $versions ;

    // =========================================================================
    // What waits
    // =========================================================================

    public function testAPersonAnswersAndTheTextNoLongerWaits() :void
    {
        [ $code , $body ] = $this->call( 'list' , self::PAUL , query : 'pending=true&lang=en' ) ;

        $this->assertSame( [ 200 , 1 , 'personal-data' ] , [ $code , $body[ 'total' ] , $body[ 'result' ][ 0 ][ 'name' ] ] ) ;
        $this->assertSame( [ true , true ] , [ $body[ 'result' ][ 0 ][ 'pending' ] , $body[ 'result' ][ 0 ][ 'blocking' ] ] ) ;
        $this->assertSame( 'Title' , $body[ 'result' ][ 0 ][ 'alternateName' ] ) ;

        [ $code , $body ] = $this->call( 'postAgreement' , self::PAUL , body : self::BODY ) ;

        $this->assertSame( 201 , $code ) ;
        $this->assertSame( [ 'personal-data-1_k-600012' , 'app-1' , '2030-01-06T08:12:00Z' ] , [ $body[ 'result' ][ '_key' ] , $body[ 'result' ][ 'instrument' ] , $body[ 'result' ][ 'startTime' ] ] ) ;
        $this->assertSame( 'k-600012' , $this->answers->rows[ 'personal-data-1_k-600012' ][ 'agent' ] ) ;

        [ $code , $body ] = $this->call( 'list' , self::PAUL , query : 'pending=true' ) ;

        $this->assertSame( [ 200 , 0 , [] ] , [ $code , $body[ 'total' ] , $body[ 'result' ] ] ) ;
    }

    public function testWithoutFilterEveryTextOfThePersonIsGiven() :void
    {
        foreach( [ '' , 'pending=false' ] as $query )
        {
            [ $code , $body ] = $this->call( 'list' , self::PAUL , query : $query ) ;

            $this->assertSame( [ 200 , 2 ] , [ $code , $body[ 'total' ] ] ) ;
            $this->assertSame( [ false , true ] , array_column( $body[ 'result' ] , 'pending' ) ) ; // the cookies wait for nobody
        }
    }

    public function testNothingBlocksASuperadmin() :void
    {
        [ , $body ] = $this->call( 'list' , self::MARIE , query : 'pending=true' ) ;

        $this->assertSame( [ 1 , true , false ] , [ $body[ 'total' ] , $body[ 'result' ][ 0 ][ 'pending' ] , $body[ 'result' ][ 0 ][ 'blocking' ] ] ) ;

        [ , $body ] = $this->call( 'list' , self::MARIE ) ;

        $this->assertSame( [ false , false ] , array_column( $body[ 'result' ] , 'blocking' ) ) ;
    }

    public function testOnlyTheTextsOfTheirRolesAreGiven() :void
    {
        $this->documents->rows[ 'cookies' ][ 'roles' ]       = [ '12' ] ;
        $this->documents->rows[ 'personal-data' ][ 'roles' ] = [ '99' ] ;

        $this->assertSame( [ 'cookies' ] , array_column( $this->call( 'list' , self::PAUL )[ 1 ][ 'result' ] , 'name' ) ) ;
        $this->assertSame( 404 , $this->call( 'postAgreement' , self::PAUL , body : self::BODY )[ 0 ] ) ;
        $this->assertSame( 201 , $this->call( 'postAgreement' , self::PAUL , body : [ ...self::BODY , 'document' => 'cookies' ] )[ 0 ] ) ;
        $this->assertSame( [] , $this->call( 'list' , self::PAUL , query : 'manage=true&pending=true' )[ 1 ][ 'result' ] ) ;
    }

    // =========================================================================
    // The answers
    // =========================================================================

    public function testARequestSentTwiceReceivesTheFirstAnswer() :void
    {
        $first = $this->call( 'postAgreement' , self::PAUL , body : self::BODY ) ;

        $this->now = '2030-01-06T08:13:00Z' ;

        $second = $this->call( 'postAgreement' , self::PAUL , body : [ ...self::BODY , 'version' => '1' ] ) ;

        $this->assertSame( [ 201 , 200 ] , [ $first[ 0 ] , $second[ 0 ] ] ) ;
        $this->assertSame( $first[ 1 ][ 'result' ] , $second[ 1 ][ 'result' ] ) ;
    }

    public function testAPersonFindsAgainWhatTheyReadAndNobodyElseDoes() :void
    {
        $this->call( 'postAgreement' , self::PAUL , body : self::BODY ) ;

        $this->version( 'personal-data' , 2 , '2030-03-16T00:00:00Z' ) ;

        $this->now = '2030-03-17T09:00:00Z' ;

        $this->call( 'postAgreement' , self::PAUL , body : [ ...self::BODY , 'version' => 2 ] ) ;

        [ $code , $body ] = $this->call( 'listAgreements' , self::PAUL , query : 'lang=fr' ) ;

        $this->assertSame( [ 200 , 2 , [ 2 , 1 ] ] , [ $code , $body[ 'total' ] , array_column( $body[ 'result' ] , 'version' ) ] ) ;
        $this->assertSame( [ 'Titre' , 'Titre 2' ] , [ $body[ 'result' ][ 0 ][ 'document' ][ 'alternateName' ] , $body[ 'result' ][ 0 ][ 'object' ][ 'headline' ] ] ) ;
        $this->assertArrayNotHasKey( 'text' , $body[ 'result' ][ 0 ][ 'object' ] ) ;

        $first = [ 'id' => 'personal-data-1_k-600012' ] ;

        [ $code , $body ] = $this->call( 'getAgreement' , self::PAUL , $first , query : 'lang=fr' ) ;

        $this->assertSame( [ 200 , 'Content 1' ] , [ $code , $body[ 'result' ][ 'object' ][ 'text' ] ] ) ; // as it was shown, in English
        $this->assertSame( LegalDocumentStatus::REPLACED , $body[ 'result' ][ 'object' ][ 'creativeWorkStatus' ] ) ;

        $this->assertSame( 404 , $this->call( 'getAgreement' , self::MARIE , $first )[ 0 ] ) ;
        $this->assertSame( 404 , $this->call( 'getAgreement' , self::PAUL )[ 0 ] ) ;
        $this->assertSame( 0 , $this->call( 'listAgreements' , self::MARIE )[ 1 ][ 'total' ] ) ;
    }

    // =========================================================================
    // The refusals
    // =========================================================================

    /**
     * A machine has an identifier, and no account of a person.
     */
    #[DataProvider( 'strangers' )]
    public function testOnlyThePersonsAnswer( ?string $who ) :void
    {
        foreach( [ 'list' , 'listAgreements' , 'getAgreement' , 'postAgreement' ] as $method )
        {
            $this->assertSame( 403 , $this->call( $method , $who , [ 'id' => 'personal-data-1_k-600012' ] , self::BODY )[ 0 ] , $method ) ;
        }

        $this->assertSame( [] , $this->answers->rows ) ;
    }

    /**
     * @return array<string, array{0:string|null}>
     */
    public static function strangers() :array
    {
        return [ 'a machine' => [ 'service:88' ] , 'nobody' => [ null ] ] ;
    }

    public function testTheVersionThatWasShownMustBeInForce() :void
    {
        $this->version( 'personal-data' , 2 , '2030-01-06T08:12:00Z' ) ;

        [ $code , $body ] = $this->call( 'postAgreement' , self::PAUL , body : self::BODY ) ;

        $this->assertSame( [ 409 , ApiReason::LEGAL_VERSION_NOT_CURRENT ] , [ $code , $body[ 'reason' ] ] ) ;
        $this->assertSame( [] , $this->answers->rows ) ;
    }

    public function testABodyThatIsWrongIsToldByField() :void
    {
        [ $code , $body ] = $this->call( 'postAgreement' , self::PAUL , body : [ ...self::BODY , 'agent' => 'k-600007' ] ) ;

        $this->assertSame( [ 422 , [ 'agent' ] ] , [ $code , array_keys( $body[ 'errors' ] ) ] ) ;

        $this->versions->rows[ 'personal-data-1' ][ 'inLanguage' ] = [ 'fr' ] ;

        [ $code , $body ] = $this->call( 'postAgreement' , self::PAUL , body : self::BODY ) ;

        $this->assertSame( [ 422 , [ 'inLanguage' ] ] , [ $code , array_keys( $body[ 'errors' ] ) ] ) ;
        $this->assertSame( [] , $this->answers->rows ) ;
    }

    public function testTheControllerNeedsWhatKeepsTheAnswers() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        new MeLegalController( ControllerContainer::create() , [ ...$this->options() , MeLegalController::AGREEMENTS => 'missing' ] ) ;
    }

    /**
     * Calls a route.
     *
     * @param array<string, string>     $args
     * @param array<string, mixed>|null $body
     *
     * @return array{int, array<string, mixed>|null}
     */
    private function call( string $method , ?string $who , array $args = [] , ?array $body = null , string $query = '' ) :array
    {
        parse_str( $query , $params ) ;

        $request = new ServerRequestFactory()->createServerRequest( 'GET' , 'https://api.example.com/me/legal' )->withQueryParams( $params )->withParsedBody( $body ) ;

        if( $who !== null )
        {
            $request = $request->withAttribute( RequestAttribute::USER_ID , $who )
                               ->withAttribute( CheckJwtAuthentication::ATTR_JWT , (object) [ 'sub' => $who , 'azp' => 'app-1' ] ) ;
        }

        $response = new MeLegalController( ControllerContainer::create() , $this->options() )->{ $method }( $request , new Response() , $args ) ;

        return [ $response->getStatusCode() , json_decode( (string) $response->getBody() , true ) ] ;
    }

    /**
     * Returns the options of the controller.
     *
     * @return array<string, mixed>
     */
    private function options() :array
    {
        $clock     = fn() :DateTimeImmutable => new DateTimeImmutable( $this->now ) ;
        $languages = [ 'fr' , 'en' ] ;
        $reader    = new LegalReader( $this->documents , $this->versions , 'fr' , $clock ) ;

        return
        [
            LegalController::INPUT        => new LegalInput( $languages ) ,
            LegalController::LANGUAGES    => $languages ,
            LegalController::READER       => $reader ,
            LegalController::REGISTER     => new LegalRegister( $this->documents , $this->versions , $languages , $clock ) ,
            LegalController::USERS_MODEL  => $this->users() ,
            MeLegalController::AGREEMENTS => new LegalAgreements( $this->answers , $reader , clock : $clock ) ,
        ] ;
    }

    /**
     * Returns the accounts : each one has a key made from its identifier. A machine has none.
     */
    private function users() :Documents
    {
        $users = static::getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'get' ])->getStub() ;

        $users->method( 'get' )->willReturnCallback( static fn( array $init ) :?object => match( $init[ 'value' ] )
        {
            self::MARIE => (object) [ '_key' => 'k-600007' , 'roles' => [ (object) [ '_key' => '1'  , 'name' => 'superadmin' ] ] ] ,
            self::PAUL  => (object) [ '_key' => 'k-600012' , 'roles' => [ (object) [ '_key' => '12' , 'name' => 'seller'     ] ] ] ,
            default     => null ,
        }) ;

        return $users ;
    }

    /**
     * Adds a version of a text.
     */
    private function version( string $name , int $number , string $from , string $strategy = LegalStrategy::REMINDER ) :void
    {
        $key = $name . '-' . $number ;

        $this->versions->rows[ $key ] =
        [
            '_key' => $key , 'isPartOf' => $name , 'version' => $number , 'datePublished' => $from , 'validFrom' => $from ,
            'headline' => [ 'fr' => 'Titre ' . $number , 'en' => 'Title ' . $number ] , 'inLanguage' => [ 'fr' , 'en' ] ,
            'text' => [ 'fr' => 'Contenu ' . $number , 'en' => 'Content ' . $number ] , 'reviewRequired' => true ,
            'strategy' => $strategy , 'sha256' => 'sha-' . $number ,
        ] ;
    }
}
