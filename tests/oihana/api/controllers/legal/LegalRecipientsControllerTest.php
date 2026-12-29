<?php

namespace tests\oihana\api\controllers\legal ;

use DateTimeImmutable ;
use InvalidArgumentException ;

use oihana\api\controllers\legal\LegalController ;
use oihana\api\controllers\legal\LegalRecipientsController ;
use oihana\api\enums\ApiReason ;
use oihana\api\legal\LegalAgreements ;
use oihana\api\legal\LegalInput ;
use oihana\api\legal\LegalReader ;
use oihana\api\legal\LegalRecipients ;
use oihana\api\legal\LegalRegister ;
use oihana\api\legal\LegalReminderLog ;
use oihana\api\legal\LegalReminderMailer ;
use oihana\api\legal\LegalReminders ;
use oihana\api\middlewares\CheckJwtAuthentication ;
use oihana\arango\enums\Arango ;
use oihana\arango\models\Documents ;
use oihana\arango\models\Edges ;
use oihana\enums\http\RequestAttribute ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use Slim\Psr7\Factory\ServerRequestFactory ;
use Slim\Psr7\Response ;

use tests\oihana\api\controllers\ControllerContainer ;
use tests\oihana\api\legal\LegalMailbox ;
use tests\oihana\api\legal\LegalModel ;
use tests\oihana\api\legal\LegalPersonsModel ;

use xyz\oihana\schema\constants\LegalStrategy ;

/**
 * The routes by which who follows a text knows who has not answered, and reminds them.
 *
 * `personal-data` is for everybody. The account 1 waits, the account 3 never came.
 *
 * @package tests\oihana\api\controllers\legal
 * @author  Marc Alcaraz
 */
#[CoversClass( LegalController::class )]
#[CoversClass( LegalRecipientsController::class )]
final class LegalRecipientsControllerTest extends TestCase
{
    /**
     * The identifier of the person who follows the texts.
     */
    private const string MARIE = '600007' ;

    protected function setUp() :void
    {
        $this->documents = new LegalModel() ;
        $this->mailbox   = new LegalMailbox() ;
        $this->persons   = new LegalPersonsModel( 'users' ) ;
        $this->reminders = new LegalModel() ;
        $this->versions  = new LegalModel() ;

        $this->documents->rows[ 'personal-data' ] = [ '_key' => 'personal-data' , 'name' => 'personal-data' , 'alternateName' => [ 'fr' => 'Vos données' ] ] ;

        $this->versions->rows[ 'personal-data-1' ] =
        [
            '_key' => 'personal-data-1' , 'isPartOf' => 'personal-data' , 'version' => 1 , 'strategy' => LegalStrategy::REMINDER ,
            'inLanguage' => [ 'fr' ] , 'datePublished' => '2030-01-05T00:00:00Z' , 'validFrom' => '2030-01-05T00:00:00Z' ,
        ] ;

        $this->persons->rows =
        [
            (object) [ '_key' => '1' , 'givenName' => 'Ada'   , 'email' => 'ada@example.org'   , 'status' => 'active' , 'activated' => true  ] ,
            (object) [ '_key' => '3' , 'givenName' => 'Grace' , 'email' => 'grace@example.org' , 'status' => 'active' , 'activated' => false ] ,
        ] ;
    }

    /**
     * The texts, in memory.
     */
    private LegalModel $documents ;

    /**
     * What leaves.
     */
    private LegalMailbox $mailbox ;

    /**
     * The accounts a text is for.
     */
    private LegalPersonsModel $persons ;

    /**
     * The last reminder of each person, in memory.
     */
    private LegalModel $reminders ;

    /**
     * The versions of the texts, in memory.
     */
    private LegalModel $versions ;

    // =========================================================================
    // Who the text is for
    // =========================================================================

    public function testAPageOfThePersonsIsGivenWithHowManyThereAre() :void
    {
        $this->persons->counts = [ 45 ] ;

        [ $code , $body ] = $this->call( 'list' , query : 'pending=true&search=a&limit=2&offset=20' ) ;

        $this->assertSame( [ 200 , 2 , 2 , 20 , 45 ] , [ $code , $body[ 'count' ] , $body[ 'limit' ] , $body[ 'offset' ] , $body[ 'total' ] ] ) ;
        $this->assertSame( [ '1' => true , '3' => true ] , array_column( $body[ 'result' ] , 'pending' , '_key' ) ) ;
        $this->assertSame( [ true , false ] , array_column( $body[ 'result' ] , 'remindable' ) ) ;

        $asked = $this->persons->listed[ 0 ] ;

        $this->assertSame( [ 'a' , 2 , 20 ] , [ $asked[ Arango::SEARCH ] , $asked[ Arango::LIMIT ] , $asked[ Arango::OFFSET ] ] ) ;

        foreach( [ Arango::BINDS , Arango::CONDITIONS , Arango::SEARCH ] as $option )
        {
            $this->assertSame( $asked[ $option ] , $this->persons->counted[ 0 ][ $option ] , $option ) ; // the same persons are counted
        }
    }

    /**
     * 🔑 A filter that is left out keeps everybody, which is not what `false` asks.
     */
    #[DataProvider( 'choices' )]
    public function testAFilterIsTrueFalseOrLeftOut( string $query , ?bool $pending , ?bool $activated ) :void
    {
        $this->assertSame( 200 , $this->call( 'list' , query : $query )[ 0 ] ) ;

        $asked = $this->persons->listed[ 0 ] ;

        $this->persons->listed = [] ;

        $this->recipients()->list( 'personal-data' , $pending , $activated ) ;

        $this->assertSame( $this->persons->listed[ 0 ][ Arango::CONDITIONS ] , $asked[ Arango::CONDITIONS ] ) ;
        $this->assertSame( $this->persons->listed[ 0 ][ Arango::BINDS      ] , $asked[ Arango::BINDS      ] ) ;
    }

    /**
     * @return iterable<string, array{string, bool|null, bool|null}>
     */
    public static function choices() :iterable
    {
        yield 'nothing'             => [ ''                              , null  , null  ] ;
        yield 'an empty choice'     => [ 'pending=&activated='           , null  , null  ] ;
        yield 'who has not read'    => [ 'pending=true'                  , true  , null  ] ;
        yield 'who has read'        => [ 'pending=false'                 , false , null  ] ;
        yield 'who came'            => [ 'activated=1'                   , null  , true  ] ;
        yield 'who never came'      => [ 'activated=0'                   , null  , false ] ;
        yield 'who may be reminded' => [ 'pending=true&activated=true'   , true  , true  ] ;
    }

    /**
     * Everybody would be given in place of some, and nothing would tell it.
     */
    #[DataProvider( 'unreadable' )]
    public function testAParameterThatCannotBeReadIsRefused( string $query , string $says ) :void
    {
        [ $code , $body ] = $this->call( 'list' , query : $query ) ;

        $this->assertSame( 400 , $code ) ;
        $this->assertStringContainsString( $says , json_encode( $body ) ) ;
        $this->assertSame( [] , $this->persons->listed ) ;
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function unreadable() :iterable
    {
        yield 'a wrong pending'    => [ 'pending=maybe'     , 'pending'   ] ;
        yield 'a wrong activated'  => [ 'activated=never'   , 'activated' ] ;
        yield 'several pending'    => [ 'pending[]=true'    , 'pending'   ] ;
        yield 'several searches'   => [ 'search[]=a'        , 'search'    ] ;
    }

    /**
     * Zero would ask for everybody.
     */
    #[DataProvider( 'sizes' )]
    public function testAPageIsAlwaysBounded( string $query , int $limit ) :void
    {
        $this->assertSame( $limit , $this->call( 'list' , query : $query )[ 1 ][ 'limit' ] ) ;
        $this->assertSame( $limit , $this->persons->listed[ 0 ][ Arango::LIMIT ] ) ;
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function sizes() :iterable
    {
        yield 'left out' => [ ''           , LegalRecipients::LIMIT ] ;
        yield 'zero'     => [ 'limit=0'    , 1 ] ;
        yield 'too many' => [ 'limit=5000' , LegalRecipients::LIMIT ] ;
        yield 'a word'   => [ 'limit=all'  , LegalRecipients::LIMIT ] ;
    }

    public function testTheRouteGivesWhatTheRequestDoesNot() :void
    {
        $this->call( 'list' , init : [ 'pending' => true ] ) ;

        $asked = $this->persons->listed ;

        $this->call( 'list' , query : 'pending=true' ) ;

        $this->assertSame( $asked[ 0 ][ Arango::CONDITIONS ] , $this->persons->listed[ 1 ][ Arango::CONDITIONS ] ) ;
        $this->assertNotSame( [] , $asked[ 0 ][ Arango::CONDITIONS ] ) ;
    }

    public function testASummaryIsGiven() :void
    {
        [ $code , $body ] = $this->call( 'summary' ) ;

        $this->assertSame( 200 , $code ) ;
        $this->assertEqualsCanonicalizing( [ 'notActivated' , 'pending' , 'total' , 'upToDate' ] , array_keys( $body[ 'result' ] ) ) ;
    }

    // =========================================================================
    // Reminding them
    // =========================================================================

    public function testTheAnswerTellsWhoIsRemindedAndWhoIsNot() :void
    {
        [ $code , $body ] = $this->call( 'postReminder' , body : [ 'recipients' => [ '1' , '3' ] ] ) ;

        $this->assertSame( 200 , $code ) ;
        $this->assertSame( [ '1' ] , $body[ 'result' ][ 'sending' ] ) ;
        $this->assertSame( [ [ '_key' => '3' , 'reason' => 'not_activated' ] ] , $body[ 'result' ][ 'skipped' ] ) ;
        $this->assertSame( [ 'ada@example.org' ] , array_column( $this->mailbox->mails , 'to' ) ) ;
        $this->assertSame( 'k-600007' , $this->reminders->rows[ '1' ][ 'agent' ] ) ;
    }

    /**
     * Empty lists are given, not left out.
     */
    public function testNobodyRemindedIsToldToo() :void
    {
        [ $code , $body ] = $this->call( 'postReminder' , body : [ 'recipients' => [ '3' ] ] ) ;

        $this->assertSame( [ 200 , [] ] , [ $code , $body[ 'result' ][ 'sending' ] ] ) ;

        [ $code , $body ] = $this->call( 'postReminder' , body : [ 'recipients' => [ '1' ] ] ) ;

        $this->assertSame( [ 200 , [] ] , [ $code , $body[ 'result' ][ 'skipped' ] ] ) ;
    }

    public function testABodyThatIsWrongRemindsNobody() :void
    {
        [ $code , $body ] = $this->call( 'postReminder' , body : [ 'recipients' => [ '1' ] , 'message' => 'x' ] ) ;

        $this->assertSame( [ 422 , [ 'message' ] ] , [ $code , array_keys( $body[ 'errors' ] ) ] ) ;
        $this->assertSame( 422 , $this->call( 'postReminder' )[ 0 ] ) ;
        $this->assertSame( [] , $this->mailbox->mails ) ;
    }

    public function testARetiredTextRemindsNobody() :void
    {
        $this->documents->rows[ 'personal-data' ][ 'retiredAt' ] = '2030-01-10T00:00:00Z' ;

        [ $code , $body ] = $this->call( 'postReminder' , body : [ 'recipients' => [ '1' ] ] ) ;

        $this->assertSame( [ 409 , ApiReason::LEGAL_DOCUMENT_RETIRED ] , [ $code , $body[ 'reason' ] ] ) ;
        $this->assertSame( [] , $this->mailbox->mails ) ;
    }

    /**
     * A machine has an identifier, and no account of a person : nobody would answer for the mails.
     */
    #[DataProvider( 'strangers' )]
    public function testOnlyAPersonSendsAReminder( ?string $who ) :void
    {
        $this->assertSame( 403 , $this->call( 'postReminder' , $who , body : [ 'recipients' => [ '1' ] ] )[ 0 ] ) ;
        $this->assertSame( [] , $this->mailbox->mails   ) ;
        $this->assertSame( [] , $this->reminders->rows ) ;
    }

    /**
     * @return array<string, array{0:string|null}>
     */
    public static function strangers() :array
    {
        return [ 'a machine' => [ 'service:88' ] , 'nobody' => [ null ] ] ;
    }

    // =========================================================================
    // The refusals
    // =========================================================================

    public function testAnUnknownTextIsNotFound() :void
    {
        foreach( [ 'list' , 'summary' , 'postReminder' ] as $method )
        {
            $this->assertSame( 404 , $this->call( $method , body : [ 'recipients' => [ '1' ] ] , name : 'cookies' )[ 0 ] , $method ) ;
        }
    }

    #[DataProvider( 'needs' )]
    public function testTheControllerNeedsWhatItUses( string $option ) :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        new LegalRecipientsController( ControllerContainer::create() , [ ...$this->options() , $option => 'missing' ] ) ;
    }

    /**
     * @return array<string, array{string}>
     */
    public static function needs() :array
    {
        return
        [
            'who the text is for' => [ LegalRecipientsController::RECIPIENTS ] ,
            'what reminds them'   => [ LegalRecipientsController::REMINDERS  ] ,
        ] ;
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    /**
     * Calls a route.
     *
     * @param array<string, mixed>|null $body
     * @param array<string, mixed>      $init
     *
     * @return array{int, array<string, mixed>|null}
     */
    private function call
    (
        string  $method ,
        ?string $who   = self::MARIE ,
        ?array  $body  = null ,
        string  $query = '' ,
        string  $name  = 'personal-data' ,
        array   $init  = []
    )
    :array
    {
        parse_str( $query , $params ) ;

        $request = new ServerRequestFactory()->createServerRequest( 'GET' , 'https://api.example.com/legal' )->withQueryParams( $params )->withParsedBody( $body ) ;

        if( $who !== null )
        {
            $request = $request->withAttribute( RequestAttribute::USER_ID , $who )
                               ->withAttribute( CheckJwtAuthentication::ATTR_JWT , (object) [ 'sub' => $who , 'azp' => 'app-1' ] ) ;
        }

        $response = new LegalRecipientsController( ControllerContainer::create() , $this->options() )
                  ->{ $method }( $request , new Response() , [ 'id' => $name ] , $init ) ;

        return [ $response->getStatusCode() , json_decode( (string) $response->getBody() , true ) ] ;
    }

    /**
     * Returns the current date.
     */
    private function clock() :DateTimeImmutable
    {
        return new DateTimeImmutable( '2030-01-12T09:30:00Z' ) ;
    }

    /**
     * Returns the options of the controller.
     *
     * @return array<string, mixed>
     */
    private function options() :array
    {
        $languages  = [ 'fr' , 'en' ] ;
        $reader     = $this->reader() ;
        $recipients = $this->recipients() ;
        $agreements = new LegalAgreements( new LegalModel() , $reader , null , $this->clock( ... ) ) ;
        $log        = new LegalReminderLog( $this->reminders , clock : $this->clock( ... ) ) ;
        $mailer     = new LegalReminderMailer( $this->mailbox , 'https://app.example.org' ) ;
        $users      = static::getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'get' ])->getStub() ;

        $users->method( 'get' )->willReturnCallback
        (
            static fn( array $init ) :?object => $init[ 'value' ] === self::MARIE ? (object) [ '_key' => 'k-600007' , 'roles' => [] ] : null
        ) ;

        return
        [
            LegalController::INPUT                => new LegalInput( $languages ) ,
            LegalController::LANGUAGES            => $languages ,
            LegalController::READER               => $reader ,
            LegalController::REGISTER             => new LegalRegister( $this->documents , $this->versions , $languages , $this->clock( ... ) ) ,
            LegalController::USERS_MODEL          => $users ,
            LegalRecipientsController::RECIPIENTS => $recipients ,
            LegalRecipientsController::REMINDERS  => new LegalReminders( $this->persons , $reader , $recipients , $agreements , $log , $mailer , 'fr' ) ,
        ] ;
    }

    /**
     * Returns what reads the texts.
     */
    private function reader() :LegalReader
    {
        return new LegalReader( $this->documents , $this->versions , 'fr' , $this->clock( ... ) ) ;
    }

    /**
     * Returns what lists the persons.
     */
    private function recipients() :LegalRecipients
    {
        $bonds = static::getStubBuilder( Edges::class )->disableOriginalConstructor()->onlyMethods([ 'list' ])->getStub() ;

        $bonds->collection = 'user_has_roles' ;
        $bonds->to         = new LegalPersonsModel( 'roles' ) ;
        $bonds->method( 'list' )->willReturn( [] ) ;

        $agreements = new LegalPersonsModel( 'legal_agreements' ) ;
        $log        = new LegalReminderLog( $this->reminders , clock : $this->clock( ... ) ) ;

        return new LegalRecipients( $this->persons , $bonds , $agreements , $this->reader() , $log ) ;
    }
}
