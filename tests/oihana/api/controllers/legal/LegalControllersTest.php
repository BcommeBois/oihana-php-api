<?php

namespace tests\oihana\api\controllers\legal ;

use Closure ;
use DateTimeImmutable ;
use InvalidArgumentException ;
use RuntimeException ;

use DI\Container ;

use oihana\api\audience\AudienceRegister ;
use oihana\api\controllers\legal\LegalController ;
use oihana\api\controllers\legal\LegalDocumentsController ;
use oihana\api\controllers\legal\LegalVersionsController ;
use oihana\api\enums\ApiReason ;
use oihana\api\legal\LegalInput ;
use oihana\api\legal\LegalReader ;
use oihana\api\legal\LegalRegister ;
use oihana\arango\models\Documents ;
use oihana\auth\CapabilityEnforcerInterface ;
use oihana\auth\enums\Capability ;
use oihana\auth\enums\CapabilityMode ;
use oihana\auth\PermissionSubjectResolverInterface ;
use oihana\controllers\enums\ControllerParam ;
use oihana\enums\http\RequestAttribute ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use Psr\Http\Message\ServerRequestInterface ;

use Slim\Psr7\Factory\ServerRequestFactory ;
use Slim\Psr7\Response ;

use tests\oihana\api\controllers\ControllerContainer ;
use tests\oihana\api\help\HelpModel ;
use tests\oihana\api\legal\LegalModel ;

use xyz\oihana\schema\enumerations\LegalDocumentStatus ;

/**
 * The routes of the texts people read or accept : what they answer, and to whom.
 *
 * Marie writes the texts, Paul reads them.
 *
 * @package tests\oihana\api\controllers\legal
 * @author  Marc Alcaraz
 */
#[CoversClass( LegalController::class )]
#[CoversClass( LegalDocumentsController::class )]
#[CoversClass( LegalVersionsController::class )]
final class LegalControllersTest extends TestCase
{
    /**
     * The identifier of the person who writes.
     */
    private const string MARIE = '600007' ;

    /**
     * The text.
     */
    private const array NAME = [ 'id' => 'personal-data' ] ;

    /**
     * The identifier of the person who reads.
     */
    private const string PAUL = '600012' ;

    /**
     * The permission `?manage=true` needs.
     */
    private const string PERMISSION = 'legal.draft:get' ;

    protected function setUp() :void
    {
        $this->documents = new LegalModel() ;
        $this->versions  = new LegalModel() ;
        $this->options   = $this->options() ;
        $this->container = $this->container() ;
    }

    /**
     * The container.
     */
    private Container $container ;

    /**
     * The texts, in memory.
     */
    private LegalModel $documents ;

    /**
     * The current date.
     */
    private string $now = '2030-01-05T09:00:00Z' ;

    /**
     * The options of both controllers.
     *
     * @var array<string, mixed>
     */
    private array $options ;

    /**
     * How many times the roles were read.
     */
    private int $rolesRead = 0 ;

    /**
     * Their versions, in memory.
     */
    private LegalModel $versions ;

    // =========================================================================
    // The life of a text
    // =========================================================================

    public function testATextIsWrittenPublishedThenRead() :void
    {
        $this->assertSame( [ 201 , 'personal-data' ] , $this->pick( $this->create() , 'name' ) ) ;
        $this->assertSame( [ 200 , [] , 0 ] , [ ...$this->pick( $list = $this->texts( 'list' , self::PAUL ) ) , $list[ 1 ][ 'total' ] ] ) ;
        $this->assertSame( 404 , $this->texts( 'get' , self::PAUL , self::NAME )[ 0 ] ) ;

        $draft = $this->write() ;

        $this->assertSame( [ 200 , [ 'fr' => 'Contenu' ] ] , $this->pick( $draft , 'text' ) ) ;
        $this->assertSame( 'k-' . self::MARIE , $draft[ 1 ][ 'result' ][ 'author' ] ) ;
        $this->assertSame( $draft[ 1 ][ 'result' ] , $this->versions( 'getDraft' , self::MARIE , self::NAME )[ 1 ][ 'result' ] ) ;

        $version = $this->publish( [ 'validThrough' => '2030-12-31T00:00:00+01:00' ] ) ;

        $this->assertSame( [ 200 , 1 ] , $this->pick( $version , 'version' ) ) ;
        $this->assertSame( 'k-' . self::MARIE , $version[ 1 ][ 'result' ][ 'publishedBy' ] ) ;
        $this->assertSame( '2030-12-30T23:00:00Z' , $version[ 1 ][ 'result' ][ 'validThrough' ] ) ;

        $list = $this->texts( 'list' , self::PAUL ) ;
        $text = $this->texts( 'get' , self::PAUL , self::NAME ) ;

        $this->assertSame( [ 1 , 'personal-data' ] , [ $list[ 1 ][ 'total' ] , $list[ 1 ][ 'result' ][ 0 ][ 'name' ] ] ) ;
        $this->assertSame( [ 'fr' => 'Contenu' ] , $text[ 1 ][ 'result' ][ 'currentVersion' ][ 'text' ] ) ;

        $versions = $this->versions( 'list' , self::PAUL , self::NAME ) ;
        $version  = $this->versions( 'get'  , self::PAUL , [ ...self::NAME , 'version' => '1' ] ) ;

        $this->assertSame( [ 200 , 1 , 1 ] , [ $versions[ 0 ] , $versions[ 1 ][ 'total' ] , $versions[ 1 ][ 'result' ][ 0 ][ 'version' ] ] ) ;
        $this->assertSame( [ 200 , [ 'fr' => 'Contenu' ] ] , $this->pick( $version , 'text' ) ) ;
        $this->assertArrayNotHasKey( 'author' , $version[ 1 ][ 'result' ] ) ;
    }

    public function testAVersionWaitsForItsDateThenIsCancelled() :void
    {
        $this->create() ;
        $this->write() ;

        $version = $this->publish( [ 'validFrom' => '2030-03-16T00:00:00+01:00' ] ) ;

        $this->assertSame( [ 200 , '2030-03-15T23:00:00Z' ] , $this->pick( $version , 'validFrom' ) ) ;

        $first = [ ...self::NAME , 'version' => '1' ] ;

        $this->assertSame( 422 , $this->versions( 'cancel' , self::MARIE , $first )[ 0 ] ) ;

        $cancelled = $this->versions( 'cancel' , self::MARIE , $first , [ 'cancelledReason' => 'La durée est fausse' ] ) ;

        $this->assertSame( [ 200 , LegalDocumentStatus::CANCELLED ] , $this->pick( $cancelled , 'creativeWorkStatus' ) ) ;
        $this->assertSame( [ 'k-' . self::MARIE , 'La durée est fausse' ] , [ $cancelled[ 1 ][ 'result' ][ 'cancelledBy' ] , $cancelled[ 1 ][ 'result' ][ 'cancelledReason' ] ] ) ;
    }

    /**
     * Marie may choose who a text is for, Paul may not : what he sends is refused whole, and he changes the rest.
     */
    public function testWhoATextIsForNeedsItsPermission() :void
    {
        $audience = new AudienceRegister( $this->documents , new HelpModel( [ '13' => [ '_key' => '13' ] ] ) , new HelpModel( [ 'k-' . self::PAUL => [ '_key' => 'k-' . self::PAUL ] ] ) ) ;
        $people   = [ 'roles' => [ '13' ] , 'users' => [ 'k-' . self::PAUL ] ] ;

        $this->options[ LegalController::REGISTER ]     = new LegalRegister( $this->documents , $this->versions , [ 'fr' , 'en' ] , fn() :DateTimeImmutable => new DateTimeImmutable( $this->now ) , $audience ) ;
        $this->options[ ControllerParam::CAPABILITIES ] =
        [
            Capability::OBJECT => '/legal' ,
            Capability::FIELDS => [ Capability::VALUES => [ 'legal:audience.update' => LegalRegister::AUDIENCE_FIELDS ] ] ,
        ] ;

        $this->create() ;
        $this->write() ;
        $this->publish() ;

        $this->assertSame( 403 , $this->texts( 'patch' , self::PAUL , self::NAME , $people )[ 0 ] ) ;
        $this->assertSame( 403 , $this->texts( 'patch' , self::PAUL , self::NAME , [ 'roles' => [] ] )[ 0 ] ) ;
        $this->assertSame( 403 , $this->texts( 'post'  , self::PAUL , body : [ 'name' => 'terms' , 'agreementType' => 'read' , 'alternateName' => [ 'fr' => 'Règles' ] , ...$people ] )[ 0 ] ) ;
        $this->assertSame( 200 , $this->texts( 'patch' , self::PAUL , self::NAME , [ 'color' => '#22C55E' ] )[ 0 ] ) ;

        $changed = $this->texts( 'patch' , self::MARIE , self::NAME , $people ) ;

        $this->assertSame( [ 200 , true ] , $this->pick( $changed , 'restricted' ) ) ;
        $this->assertSame( $people , array_intersect_key( $changed[ 1 ][ 'result' ] , $people ) ) ;
        $this->assertSame( [ 200 , null ] , $this->pick( $this->texts( 'get' , self::PAUL , self::NAME ) , 'users' ) ) ;
        $this->assertSame( 404 , $this->texts( 'get' , self::MARIE , self::NAME )[ 0 ] ) ; // it is not for her
        $this->assertSame( 422 , $this->texts( 'patch' , self::MARIE , self::NAME , [ 'roles' => [ '13' ] ] )[ 0 ] ) ;
        $this->assertSame( 422 , $this->texts( 'patch' , self::MARIE , self::NAME , [ 'roles' => [ '999' ] , 'users' => [] ] )[ 0 ] ) ;
    }

    public function testATextIsChangedRetiredAndPutBack() :void
    {
        $this->create() ;

        $changed = $this->texts( 'patch' , self::MARIE , self::NAME , [ 'roles' => [ '12' ] ] ) ;

        $this->assertSame( [ 200 , [ '12' ] ] , $this->pick( $changed , 'roles' ) ) ;

        $retired = $this->texts( 'retire' , self::MARIE , self::NAME ) ;

        $this->assertSame( [ 200 , 'k-' . self::MARIE ] , $this->pick( $retired , 'retiredBy' ) ) ;
        $this->assertSame( LegalDocumentStatus::RETIRED , $retired[ 1 ][ 'result' ][ 'creativeWorkStatus' ] ) ;

        $restored = $this->texts( 'restore' , self::MARIE , self::NAME ) ;

        $this->assertSame( [ 200 , null ] , $this->pick( $restored , 'retiredAt' ) ) ;
    }

    public function testWhatWasNeverPublishedIsRemoved() :void
    {
        $this->create() ;
        $this->write() ;

        $date = $this->modified() ;

        foreach( [ '' , 'modified=x' , 'modified[]=' . urlencode( $date ) ] as $query )
        {
            $refused = $this->versions( 'deleteDraft' , self::MARIE , self::NAME , query : $query ) ;

            $this->assertSame( [ 409 , ApiReason::LEGAL_DRAFT_CHANGED ] , [ $refused[ 0 ] , $refused[ 1 ][ 'reason' ] ] , $query ) ;
        }

        $this->assertSame( [ 204 , null ] , $this->versions( 'deleteDraft' , self::MARIE , self::NAME , query : 'modified=' . urlencode( $date ) ) ) ;
        $this->assertSame( [] , $this->versions->rows ) ;
        $this->assertSame( [ 204 , null ] , $this->texts( 'delete' , self::MARIE , self::NAME ) ) ;
        $this->assertSame( [] , $this->documents->rows ) ;
    }

    /**
     * Marie and Paul read the same draft. What Marie saved stays, and Paul is told.
     */
    public function testADraftIsWrittenByWhoReadIt() :void
    {
        $this->create() ;

        $read  = $this->write()[ 1 ][ 'result' ][ 'modified' ] ;
        $write = fn( string $who , array $body ) :array => $this->versions( 'patchDraft' , $who , self::NAME , $body ) ;

        $this->assertSame( 200 , $write( self::MARIE , [ 'modified' => $read , 'text' => [ 'fr' => 'Corrigé' ] ] )[ 0 ] ) ;

        foreach( [ [ 'modified' => $read ] , [] ] as $told )
        {
            $refused = $write( self::PAUL , [ ...$told , 'text' => [ 'fr' => 'Contenu' , 'en' => 'Content' ] ] ) ;

            $this->assertSame( [ 409 , ApiReason::LEGAL_DRAFT_CHANGED ] , [ $refused[ 0 ] , $refused[ 1 ][ 'reason' ] ] ) ;
        }

        $draft = $this->versions( 'getDraft' , self::MARIE , self::NAME ) ;

        $this->assertSame( [ 200 , [ 'fr' => 'Corrigé' ] ] , $this->pick( $draft , 'text' ) ) ;
        $this->assertSame( 200 , $write( self::PAUL , [ 'modified' => $draft[ 1 ][ 'result' ][ 'modified' ] , 'text' => [ 'fr' => 'Corrigé' , 'en' => 'Content' ] ] )[ 0 ] ) ;
    }

    // =========================================================================
    // Who sees what
    // =========================================================================

    public function testSeeingEveryTextNeedsThePermission() :void
    {
        $this->create() ;

        $reads =
        [
            fn( string $who , string $query ) :array => $this->texts   ( 'list' , $who , query : $query ) ,
            fn( string $who , string $query ) :array => $this->texts   ( 'get'  , $who , self::NAME , query : $query ) ,
            fn( string $who , string $query ) :array => $this->versions( 'list' , $who , self::NAME , query : $query ) ,
        ] ;

        foreach( $reads as $read )
        {
            $this->assertSame( 200 , $read( self::MARIE , 'manage=true' )[ 0 ] ) ;
            $this->assertSame( 403 , $read( self::PAUL  , 'manage=true' )[ 0 ] ) ;
            $this->assertNotSame( 403 , $read( self::PAUL  , 'manage=false' )[ 0 ] ) ;
        }

        $this->assertSame( 403 , $this->versions( 'get' , self::PAUL , [ ...self::NAME , 'version' => '1' ] , query : 'manage=true' )[ 0 ] ) ;
        $this->assertSame( 0 , $this->texts( 'list' , self::MARIE )[ 1 ][ 'total' ] ) ; // she did not ask
        $this->assertSame( 1 , $this->texts( 'list' , self::MARIE , query : 'manage=true' )[ 1 ][ 'total' ] ) ;
    }

    /**
     * When nothing can tell whether the caller holds the permission, they do not.
     */
    public function testWithoutAnswerNobodySeesEveryText() :void
    {
        $this->options[ LegalController::PERMISSION ] = null ;

        $this->assertSame( 403 , $this->texts( 'list' , self::MARIE , query : 'manage=true' )[ 0 ] ) ;

        $this->options[ LegalController::PERMISSION ] = 'legal:unknown' ;

        $this->assertSame( 403 , $this->texts( 'list' , self::MARIE , query : 'manage=true' )[ 0 ] ) ;

        $this->options[ LegalController::PERMISSION ] = self::PERMISSION ;

        $this->assertSame( 403 , $this->texts( 'list' , null , query : 'manage=true' )[ 0 ] ) ;

        $this->container = ControllerContainer::create() ;

        $this->assertSame( 403 , $this->texts( 'list' , self::MARIE , query : 'manage=true' )[ 0 ] ) ;
    }

    public function testTheRolesOfTheCallerAreReadOnce() :void
    {
        foreach( [ 'cookies' , 'personal-data' , 'terms' ] as $name )
        {
            $this->documents->rows[ $name ]       = [ '_key' => $name , 'name' => $name , 'roles' => [ $name === 'terms' ? '13' : '12' ] ] ;
            $this->versions->rows[ $name . '-1' ] = [ '_key' => $name . '-1' , 'isPartOf' => $name , 'version' => 1 , 'datePublished' => '2030-01-01T00:00:00Z' , 'validFrom' => '2030-01-01T00:00:00Z' ] ;
        }

        $this->assertSame( [ 'cookies' , 'personal-data' ] , array_column( $this->texts( 'list' , self::PAUL )[ 1 ][ 'result' ] , 'name' ) ) ;
        $this->assertSame( 1 , $this->rolesRead ) ;
        $this->assertSame( 0 , $this->texts( 'list' , null )[ 1 ][ 'total' ] ) ; // nobody asks
    }

    public function testATextIsReadInOneLanguage() :void
    {
        $this->create() ;
        $this->write() ;
        $this->publish() ;

        $first = [ ...self::NAME , 'version' => '1' ] ;

        $this->assertSame( 'Your data' , $this->texts   ( 'list' , self::PAUL , query : 'lang=en' )[ 1 ][ 'result' ][ 0 ][ 'alternateName' ] ) ;
        $this->assertSame( 'Your data' , $this->texts   ( 'get'  , self::PAUL , self::NAME , query : 'lang=en' )[ 1 ][ 'result' ][ 'alternateName' ] ) ;
        $this->assertSame( 'Contenu'   , $this->versions( 'get'  , self::PAUL , $first     , query : 'lang=en' )[ 1 ][ 'result' ][ 'text' ] ) ;
        $this->assertSame( 'Titre'     , $this->versions( 'list' , self::PAUL , self::NAME , query : 'lang=en' )[ 1 ][ 'result' ][ 0 ][ 'headline' ] ) ;

        $this->write() ;

        $this->assertSame( 'Contenu' , $this->versions( 'getDraft' , self::MARIE , self::NAME , query : 'lang=en' )[ 1 ][ 'result' ][ 'text' ] ) ;
    }

    public function testTheTextsAreSearchedAsTheCallerSeesThem() :void
    {
        $this->documents->searchable = [ 'name' ] ;
        $this->versions->searchable  = [ 'text.fr' ] ;

        $this->create() ;
        $this->write() ;

        $total = fn( string $who , string $query ) :int => $this->texts( 'list' , $who , query : $query )[ 1 ][ 'total' ] ;

        $this->assertSame( 0 , $total( self::PAUL  , 'search=Contenu' ) ) ; // a draft
        $this->assertSame( 0 , $total( self::MARIE , 'search=Contenu' ) ) ; // she did not ask for it
        $this->assertSame( 1 , $total( self::MARIE , 'search=Contenu&manage=true' ) ) ;

        $this->publish() ;

        $this->assertSame( 1 , $total( self::PAUL , 'search=Contenu' ) ) ;
        $this->assertSame( 1 , $total( self::PAUL , 'search=personal' ) ) ;
        $this->assertSame( 0 , $total( self::PAUL , 'search=nowhere' ) ) ;
        $this->assertSame( 1 , $total( self::PAUL , 'search=' ) ) ;

        $answer = $this->texts( 'list' , self::PAUL , query : 'search=Contenu' )[ 1 ] ;

        $this->assertStringContainsString( 'search=Contenu' , $answer[ 'url' ] ) ;
        $this->assertArrayNotHasKey( 'text' , $answer[ 'result' ][ 0 ][ 'currentVersion' ] ) ;
    }

    public function testALongSearchIsRefused() :void
    {
        $this->documents->searchable = [ 'name' ] ;

        $longest = str_repeat( 'é' , LegalInput::MAX_SEARCH ) ;

        $this->assertSame( 200 , $this->texts( 'list' , self::PAUL , query : 'search=' . rawurlencode( $longest ) )[ 0 ] ) ;
        $this->assertSame( 400 , $this->texts( 'list' , self::PAUL , query : 'search=' . rawurlencode( $longest . 'a' ) )[ 0 ] ) ;
        $this->assertSame( 400 , $this->texts( 'list' , self::PAUL , query : 'search[]=a' )[ 0 ] ) ;
    }

    // =========================================================================
    // The refusals
    // =========================================================================

    public function testARefusalTellsWhy() :void
    {
        $this->create() ;

        $again = $this->create() ;

        $this->assertSame( [ 409 , ApiReason::LEGAL_DOCUMENT_EXISTS ] , [ $again[ 0 ] , $again[ 1 ][ 'reason' ] ] ) ;

        $this->write() ;

        $changed = $this->versions( 'publish' , self::MARIE , self::NAME , [ 'modified' => 'another' ] ) ;

        $this->assertSame( [ 409 , ApiReason::LEGAL_DRAFT_CHANGED ] , [ $changed[ 0 ] , $changed[ 1 ][ 'reason' ] ] ) ;
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider( 'bodies' )]
    public function testABodyThatIsWrongIsToldByField( string $where , string $method , array $body , string $field ) :void
    {
        $this->create() ;
        $this->write() ;

        $answer = $this->{ $where }( $method , self::MARIE , [ ...self::NAME , 'version' => '1' ] , $body ) ;

        $this->assertSame( [ 422 , [ $field ] ] , [ $answer[ 0 ] , array_keys( $answer[ 1 ][ 'errors' ] ) ] ) ;
    }

    /**
     * @return iterable<string, array{string, string, array<string, mixed>, string}>
     */
    public static function bodies() :iterable
    {
        yield 'a text without its act' => [ 'texts'    , 'post'       , [ 'name' => 'terms' , 'alternateName' => [ 'fr' => 'x' ] ] , 'agreementType' ] ;
        yield 'a change'               => [ 'texts'    , 'patch'      , [ 'name' => 'terms' ]                                      , 'name' ] ;
        yield 'a draft'                => [ 'versions' , 'patchDraft' , [ 'text' => [ 'fr' => '<b>x</b>' ] ]                       , 'text.fr' ] ;
        yield 'a publication'          => [ 'versions' , 'publish'    , [ 'modified' => 'x' , 'validFrom' => '2030-03-16' ]        , 'validFrom' ] ;
        yield 'a cancellation'         => [ 'versions' , 'cancel'     , [ 'cancelledReason' => '' ]                                , 'cancelledReason' ] ;
    }

    public function testWhatDoesNotExistIsNotFound() :void
    {
        $this->assertSame( 404 , $this->texts( 'patch' , self::MARIE , self::NAME , [ 'roles' => [] ] )[ 0 ] ) ;
        $this->assertSame( 404 , $this->texts( 'get' , self::PAUL )[ 0 ] ) ;
        $this->assertSame( 404 , $this->versions( 'getDraft' , self::MARIE , self::NAME )[ 0 ] ) ;

        $this->create() ;
        $this->write() ;
        $this->publish() ;

        foreach( [ '2' , '0' , '-1' , '1.0' , 'draft' , '' ] as $number )
        {
            $this->assertSame( 404 , $this->versions( 'get' , self::PAUL , [ ...self::NAME , 'version' => $number ] )[ 0 ] , $number ) ;
        }

        $this->assertSame( 404 , $this->versions( 'get' , self::PAUL , self::NAME )[ 0 ] ) ;
    }

    public function testAFailureOfTheBaseIsNotARefusal() :void
    {
        $this->documents->before = static fn() => throw new RuntimeException( 'down' ) ;

        $this->expectExceptionObject( new RuntimeException( 'down' ) ) ;

        $this->create() ;
    }

    // =========================================================================
    // The controller
    // =========================================================================

    public function testAControllerNeedsWhatItWorksWith() :void
    {
        foreach( [ LegalController::INPUT , LegalController::READER , LegalController::REGISTER ] as $option )
        {
            try
            {
                new LegalDocumentsController( $this->container , [ ...$this->options , $option => 'missing' ] ) ;
            }
            catch( InvalidArgumentException )
            {
                $this->addToAssertionCount( 1 ) ;
                continue ;
            }

            $this->fail( $option . ' was not asked.' ) ;
        }
    }

    public function testAControllerAnswersWithoutARequest() :void
    {
        $controller = new LegalDocumentsController( $this->container , $this->options ) ;

        $this->assertSame( [] , $controller->list() ) ;
        $this->assertNull( $controller->get() ) ;
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    /**
     * Calls a route.
     *
     * @param array<string, string>     $args
     * @param array<string, mixed>|null $body
     *
     * @return array{int, array<string, mixed>|null}
     */
    private function call( LegalController $controller , string $method , ?string $who , array $args , ?array $body , string $query ) :array
    {
        parse_str( $query , $params ) ;

        $request  = $this->request( $who )->withQueryParams( $params )->withParsedBody( $body ) ;
        $response = $controller->{ $method }( $request , new Response() , $args ) ;

        return [ $response->getStatusCode() , json_decode( (string) $response->getBody() , true ) ] ;
    }

    /**
     * Returns a container in which Marie alone holds the permission.
     */
    private function container() :Container
    {
        $enforcer = $this->createStub( CapabilityEnforcerInterface::class ) ;
        $resolver = $this->createStub( PermissionSubjectResolverInterface::class ) ;

        $enforcer->method( 'enforceObjectAction' )->willReturnCallback( static fn( string $who , string $object , string $action ) :bool => [ $who , $object , $action ] === [ self::MARIE , '/legal/:id/draft' , 'GET' ] ) ;
        $enforcer->method( 'check' )->willReturnCallback( static fn( string ...$asked ) :bool => $asked === [ self::MARIE , '/legal' , 'audience.update' , CapabilityMode::REQUIRE , 'FIELDS' ] ) ;
        $resolver->method( 'resolve' )->willReturnCallback( static fn( string $subject ) :?array => $subject === self::PERMISSION ? [ 'object' => '/legal/:id/draft' , 'action' => 'GET' ] : null ) ;

        return ControllerContainer::create
        ([
            CapabilityEnforcerInterface::class        => $enforcer ,
            PermissionSubjectResolverInterface::class => $resolver ,
        ]) ;
    }

    /**
     * Creates the text.
     *
     * @return array{int, array<string, mixed>|null}
     */
    private function create() :array
    {
        return $this->texts( 'post' , self::MARIE , body : [ 'name' => 'personal-data' , 'agreementType' => 'read' , 'alternateName' => [ 'fr' => 'Vos données' , 'en' => 'Your data' ] ] ) ;
    }

    /**
     * The date of the draft, as the person who writes or publishes it was shown.
     */
    private function modified() :string
    {
        return $this->versions->rows[ 'personal-data-draft' ][ 'modified' ] ;
    }

    /**
     * Returns the options of both controllers.
     *
     * @return array<string, mixed>
     */
    private function options() :array
    {
        $clock     = fn() :DateTimeImmutable => new DateTimeImmutable( $this->now ) ;
        $languages = [ 'fr' , 'en' ] ;

        return
        [
            LegalController::INPUT       => new LegalInput( $languages ) ,
            LegalController::LANGUAGES   => $languages ,
            LegalController::PERMISSION  => self::PERMISSION ,
            LegalController::READER      => new LegalReader( $this->documents , $this->versions , 'fr' , $clock ) ,
            LegalController::REGISTER    => new LegalRegister( $this->documents , $this->versions , $languages , $clock ) ,
            LegalController::USERS_MODEL => $this->users() ,
        ] ;
    }

    /**
     * Returns the status of an answer, and its result or one field of it.
     *
     * @param array{int, array<string, mixed>|null} $answer
     *
     * @return array{int, mixed}
     */
    private function pick( array $answer , ?string $field = null ) :array
    {
        $result = $answer[ 1 ][ 'result' ] ?? null ;

        return [ $answer[ 0 ] , $field === null ? $result : ( $result[ $field ] ?? null ) ] ;
    }

    /**
     * Publishes the draft as it is.
     *
     * @param array<string, mixed> $body
     *
     * @return array{int, array<string, mixed>|null}
     */
    private function publish( array $body = [] ) :array
    {
        return $this->versions( 'publish' , self::MARIE , self::NAME , [ 'modified' => $this->modified() , ...$body ] ) ;
    }

    /**
     * Returns the request of somebody, or of nobody.
     */
    private function request( ?string $who ) :ServerRequestInterface
    {
        $request = new ServerRequestFactory()->createServerRequest( 'GET' , 'https://api.example.com/legal' ) ;

        return $who === null ? $request : $request->withAttribute( RequestAttribute::USER_ID , $who ) ;
    }

    /**
     * Calls a route of the texts.
     *
     * @param array<string, string>     $args
     * @param array<string, mixed>|null $body
     *
     * @return array{int, array<string, mixed>|null}
     */
    private function texts( string $method , ?string $who , array $args = [] , ?array $body = null , string $query = '' ) :array
    {
        return $this->call( new LegalDocumentsController( $this->container , $this->options ) , $method , $who , $args , $body , $query ) ;
    }

    /**
     * Returns the accounts : each one has a key made from its identifier, and the role 12.
     */
    private function users() :Documents
    {
        $users = static::getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'get' ])->getStub() ;

        $users->method( 'get' )->willReturnCallback( function( array $init ) :object
        {
            if( isset( $init[ 'skin' ] ) )
            {
                $this->rolesRead++ ;
            }

            return (object) [ '_key' => 'k-' . $init[ 'value' ] , 'roles' => [ (object) [ '_key' => '12' ] ] ] ;
        }) ;

        return $users ;
    }

    /**
     * Calls a route of the versions.
     *
     * @param array<string, string>     $args
     * @param array<string, mixed>|null $body
     *
     * @return array{int, array<string, mixed>|null}
     */
    private function versions( string $method , ?string $who , array $args = [] , ?array $body = null , string $query = '' ) :array
    {
        return $this->call( new LegalVersionsController( $this->container , $this->options ) , $method , $who , $args , $body , $query ) ;
    }

    /**
     * Writes a draft that can be published.
     *
     * @return array{int, array<string, mixed>|null}
     */
    private function write() :array
    {
        return $this->versions( 'patchDraft' , self::MARIE , self::NAME , [ 'headline' => [ 'fr' => 'Titre' ] , 'text' => [ 'fr' => 'Contenu' ] , 'strategy' => 'reminder' ] ) ;
    }
}
