<?php

namespace tests\oihana\api\controllers\help ;

use DateTimeImmutable ;
use InvalidArgumentException ;

use DI\Container ;

use oihana\api\controllers\help\HelpController ;
use oihana\api\controllers\help\HelpGuidesController ;
use oihana\api\controllers\help\HelpRevisionsController ;
use oihana\api\controllers\traits\IconWriteTrait ;
use oihana\api\controllers\traits\ManageTrait ;
use oihana\api\enums\ApiReason ;
use oihana\api\help\HelpInput ;
use oihana\api\help\HelpReader ;
use oihana\api\help\HelpRegister ;
use oihana\api\help\HelpSearch ;
use oihana\arango\exceptions\RequestValidationException ;
use oihana\arango\models\Documents ;
use oihana\auth\CapabilityEnforcerInterface ;
use oihana\auth\PermissionSubjectResolverInterface ;
use oihana\enums\http\RequestAttribute ;
use oihana\medias\Catalogue ;
use oihana\medias\Catalogues ;
use oihana\medias\enums\MediaRejection ;
use oihana\medias\enums\MediaRelation ;
use oihana\medias\MediaAttacher ;
use oihana\medias\MediaHeldReader ;
use oihana\medias\MediaProperties ;
use oihana\medias\MediaResource ;
use oihana\medias\MediaResources ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\CoversTrait ;
use PHPUnit\Framework\TestCase ;

use Slim\Psr7\Factory\ServerRequestFactory ;
use Slim\Psr7\Response ;

use tests\oihana\api\controllers\ControllerContainer ;
use tests\oihana\api\help\HelpModel ;
use tests\oihana\api\help\HelpSearchTest ;
use tests\oihana\api\legal\LegalIconsModel ;
use tests\oihana\api\medias\MediaLinksModel ;
use tests\oihana\api\medias\MediaPropertiesModel ;
use tests\oihana\api\medias\MediaRecordsModel ;

use xyz\oihana\schema\enumerations\HelpGuideStatus ;

/**
 * The routes of the help guides : what they answer, and to whom.
 *
 * Marie writes the guides, Paul reads them. The media 1 is an icon, 2 is too heavy to be one.
 *
 * @package tests\oihana\api\controllers\help
 * @author  Marc Alcaraz
 */
#[CoversClass( HelpController::class )]
#[CoversClass( HelpGuidesController::class )]
#[CoversClass( HelpRevisionsController::class )]
#[CoversTrait( IconWriteTrait::class )]
#[CoversTrait( ManageTrait::class )]
final class HelpControllersTest extends TestCase
{
    /**
     * The guide, in the address of a route.
     */
    private const array GUIDE = [ 'id' => 'from-basket-to-quote' ] ;

    /**
     * The identifier of the person who writes.
     */
    private const string MARIE = '600007' ;

    /**
     * What a new guide tells.
     */
    private const array NEW = [ 'name' => 'from-basket-to-quote' , 'about' => 'selling' ] ;

    /**
     * The identifier of the person who reads.
     */
    private const string PAUL = '600012' ;

    /**
     * What a guide says.
     */
    private const array SAYS =
    [
        'alternateName' => [ 'fr' => 'Du panier au devis' ] ,
        'description'   => [ 'fr' => 'Transformer un panier' ] ,
        'text'          => [ 'fr' => 'Ouvrez le panier' ] ,
    ] ;

    protected function setUp() :void
    {
        $this->guides    = new HelpModel() ;
        $this->links     = new MediaLinksModel() ;
        $this->medias    = new MediaRecordsModel() ;
        $this->revisions = new HelpModel() ;

        foreach( [ '1' => 1024 , '2' => 900_000 ] as $key => $size )
        {
            $this->medias->records[] =
            [
                '_key' => (string) $key , 'catalogue' => 'icons' , 'encodingFormat' => 'image/webp' , 'contentSize' => $size , 'nature' => 'hosted' , 'trashed' => null ,
            ] ;
        }

        $this->options = $this->options() ;
    }

    /**
     * The guides, in memory.
     */
    private HelpModel $guides ;

    /**
     * The links between the guides and the media.
     */
    private MediaLinksModel $links ;

    /**
     * The media.
     */
    private MediaRecordsModel $medias ;

    /**
     * The options of both controllers.
     *
     * @var array<string, mixed>
     */
    private array $options ;

    /**
     * The contents published, in memory.
     */
    private HelpModel $revisions ;

    // =========================================================================
    // The life of a guide
    // =========================================================================

    public function testAGuideIsWrittenPublishedThenRead() :void
    {
        $created = $this->guides( 'post' , self::MARIE , body : self::NEW ) ;

        $this->assertSame( [ 201 , HelpGuideStatus::DRAFT , 'k-' . self::MARIE ] , [ $created[ 0 ] , $created[ 1 ][ 'status' ] , $created[ 1 ][ 'modifiedBy' ] ] ) ;
        $this->assertSame( [ 200 , [] ] , $this->guides( 'list' , self::PAUL ) ) ;
        $this->assertSame( 404 , $this->guides( 'get' , self::PAUL , self::GUIDE )[ 0 ] ) ;

        $draft = $this->revisions( 'patchDraft' , self::GUIDE , self::SAYS ) ;

        $this->assertSame( [ 200 , self::SAYS[ 'text' ] , 'k-' . self::MARIE ] , [ $draft[ 0 ] , $draft[ 1 ][ 'text' ] , $draft[ 1 ][ 'author' ] ] ) ;
        $this->assertSame( $draft , $this->revisions( 'getDraft' , self::GUIDE ) ) ;

        $published = $this->guides( 'publish' , self::MARIE , self::GUIDE , [ 'modified' => $draft[ 1 ][ 'modified' ] ] ) ;

        $this->assertSame( [ 200 , HelpGuideStatus::PUBLISHED , false ] , [ $published[ 0 ] , $published[ 1 ][ 'status' ] , $published[ 1 ][ 'pending' ] ] ) ;

        $this->assertSame( [ 'from-basket-to-quote' ] , array_column( $this->guides( 'list' , self::PAUL )[ 1 ] , 'name' ) ) ;
        $this->assertSame( self::SAYS[ 'text' ] , $this->guides( 'get' , self::PAUL , self::GUIDE )[ 1 ][ 'text' ] ) ;
        $this->assertSame( 'Ouvrez le panier' , $this->guides( 'get' , self::PAUL , self::GUIDE , query : 'lang=en' )[ 1 ][ 'text' ] ) ;

        $revisions = $this->revisions( 'list' , self::GUIDE ) ;
        $revision  = $this->revisions( 'get' , [ ...self::GUIDE , 'revision' => $revisions[ 1 ][ 0 ][ '_key' ] ] ) ;

        $this->assertSame( [ 200 , 1 ] , [ $revisions[ 0 ] , count( $revisions[ 1 ] ) ] ) ;
        $this->assertSame( [ 200 , self::SAYS[ 'text' ] ] , [ $revision[ 0 ] , $revision[ 1 ][ 'text' ] ] ) ;
        $this->assertSame( 404 , $this->revisions( 'get' , self::GUIDE )[ 0 ] ) ;
    }

    public function testAGuideIsTakenOfflineAndRemoved() :void
    {
        $this->published() ;

        $offline = $this->guides( 'unpublish' , self::MARIE , self::GUIDE ) ;

        $this->assertSame( [ 200 , HelpGuideStatus::UNPUBLISHED ] , [ $offline[ 0 ] , $offline[ 1 ][ 'status' ] ] ) ;
        $this->assertSame( 404 , $this->guides( 'get' , self::PAUL , self::GUIDE )[ 0 ] ) ;
        $this->assertSame( 200 , $this->guides( 'publish' , self::MARIE , self::GUIDE )[ 0 ] ) ;
        $this->assertSame( 200 , $this->guides( 'get' , self::PAUL , self::GUIDE )[ 0 ] ) ;

        $this->assertSame( [ 204 , null ] , $this->guides( 'delete' , self::MARIE , self::GUIDE ) ) ;
        $this->assertSame( [ [] , [] ] , [ $this->guides->rows , $this->revisions->rows ] ) ;
    }

    public function testADraftIsGivenUp() :void
    {
        $this->published() ;

        $this->assertSame( 404 , $this->revisions( 'deleteDraft' , self::GUIDE )[ 0 ] ) ;
        $this->assertSame( 200 , $this->revisions( 'patchDraft' , self::GUIDE , [ 'text' => [ 'fr' => 'Corrigé' ] ] )[ 0 ] ) ;
        $this->assertTrue( $this->guides( 'get' , self::MARIE , self::GUIDE , query : 'manage=true' )[ 1 ][ 'pending' ] ) ;

        $date = $this->revisions( 'getDraft' , self::GUIDE )[ 1 ][ 'modified' ] ;

        foreach( [ '' , 'modified=x' , 'modified[]=' . urlencode( $date ) ] as $query )
        {
            $refused = $this->answer( new HelpRevisionsController( $this->container() , $this->options ) , 'deleteDraft' , self::MARIE , self::GUIDE , null , $query ) ;

            $this->assertSame( [ 409 , ApiReason::HELP_DRAFT_CHANGED ] , [ $refused[ 0 ] , $refused[ 1 ][ 'reason' ] ] , $query ) ;
        }

        $this->assertSame( [ 204 , null ] , $this->revisions( 'deleteDraft' , self::GUIDE , query : 'modified=' . urlencode( $date ) ) ) ;
        $this->assertSame( 404 , $this->revisions( 'getDraft' , self::GUIDE )[ 0 ] ) ;
    }

    public function testATranslationThatIsBehindIsToldToWhoWritesOnly() :void
    {
        $both = array_map( static fn( array $text ) :array => [ ...$text , 'en' => 'English' ] , self::SAYS ) ;

        $this->published( $both ) ;

        $draft = $this->revisions( 'patchDraft' , self::GUIDE , [ 'text' => [ 'fr' => 'Corrigé' , 'en' => 'English' ] ] ) ;

        $this->assertSame( [ 'en' ] , $this->guides( 'publish' , self::MARIE , self::GUIDE , [ 'modified' => $draft[ 1 ][ 'modified' ] ] )[ 1 ][ 'outdated' ] ) ;
        $this->assertSame( [ 'en' ] , $this->guides( 'list' , self::MARIE , query : 'manage=true' )[ 1 ][ 0 ][ 'outdated' ] ) ;
        $this->assertArrayNotHasKey( 'outdated' , $this->guides( 'get' , self::PAUL , self::GUIDE )[ 1 ] ) ;

        $right = $this->guides( 'patch' , self::MARIE , self::GUIDE , [ 'outdated' => [] ] ) ;

        $this->assertSame( [ 200 , [] ] , [ $right[ 0 ] , $right[ 1 ][ 'outdated' ] ] ) ;
        $this->assertSame( 422 , $this->guides( 'patch' , self::MARIE , self::GUIDE , [ 'outdated' => [ 'fr' ] ] )[ 0 ] ) ;
    }

    public function testTheGuidesOfASubjectAreSorted() :void
    {
        $this->guides( 'post' , self::MARIE , body : [ ...self::NEW , 'name' => 'a' ] ) ;
        $this->guides( 'post' , self::MARIE , body : [ ...self::NEW , 'name' => 'b' ] ) ;

        $sorted = $this->guides( 'order' , self::MARIE , body : [ 'about' => 'selling' , 'guides' => [ 'b' , 'a' ] ] ) ;

        $this->assertSame( [ 200 , [ 'b' => 1 , 'a' => 2 ] ] , [ $sorted[ 0 ] , array_column( $sorted[ 1 ] , 'position' , 'name' ) ] ) ;
    }

    // =========================================================================
    // The search
    // =========================================================================

    public function testTheGuidesAreSearchedFilteredCountedAndGivenByPages() :void
    {
        $this->published() ;

        $search   = new HelpSearch( HelpSearchTest::ANALYZERS , 'parts' ) ;
        $readers  = new HelpModel( $this->guides->rows ) ;

        $readers->found = [ self::GUIDE[ 'id' ] ] ;

        $this->options[ HelpController::READER ] = new HelpReader( $this->guides , $this->revisions , 'users.model' , 'fr' , search : $search , online : $readers ) ;

        $list  = fn( string $query ) :array => $this->answer( new HelpGuidesController( $this->container() , $this->options ) , 'list' , self::PAUL , [] , null , $query ) ;
        $found = $list( 'lang=fr&search=' . urlencode( 'Où est le panier ?' ) . '&facetCounts=about&filter=' . urlencode( '{"key":"about","val":"selling"}' ) ) ;

        $this->assertSame( [ 200 , 1 , 1 , [ 'about' => [] ] ] , [ $found[ 0 ] , $found[ 1 ][ 'count' ] , $found[ 1 ][ 'total' ] , $found[ 1 ][ 'facets' ] ] ) ;
        $this->assertSame( [ 'Ouvrez le panier' , [ [ 10 , 16 ] ] ] , array_map( static fn( string $field ) :mixed => $found[ 1 ][ 'result' ][ 0 ][ 'match' ][ $field ] , [ 'text' , 'marks' ] ) ) ;
        $this->assertArrayNotHasKey( 'heading' , $found[ 1 ][ 'result' ][ 0 ][ 'match' ] ) ; // before the first one
        $this->assertSame( [ 'key' => 'about' , 'val' => 'selling' ] , $readers->asked[ 'filter' ] ) ;

        $this->assertArrayNotHasKey( 'closest' , $found[ 1 ] ) ;

        [ $readers->found , $readers->closest ] = [ [] , [ 1 => [ self::GUIDE[ 'id' ] ] ] ] ;

        $offered = $list( 'lang=fr&search=' . urlencode( 'imprimer le panier ?' ) . '&facetCounts=about' ) ;

        $this->assertSame( [ 200 , true , 1 , 1 , [ 'about' => [] ] ] , [ $offered[ 0 ] , ...array_map( static fn( string $field ) :mixed => $offered[ 1 ][ $field ] , [ 'closest' , 'count' , 'total' , 'facets' ] ) ] ) ;
        $this->assertSame( [ [ 10 , 16 ] ] , $offered[ 1 ][ 'result' ][ 0 ][ 'match' ][ 'marks' ] ) ;

        $page = $list( 'limit=1&offset=1' ) ;

        $this->assertSame( [ 200 , 0 , 1 ] , [ $page[ 0 ] , $page[ 1 ][ 'count' ] , $page[ 1 ][ 'total' ] ] ) ;
        $this->assertArrayNotHasKey( 'facets' , $page[ 1 ] ) ;

        foreach( [ 'search=' . str_repeat( 'x' , 101 ) , 'sort=modified' , 'filter=x' , 'search[]=a' , 'facetCounts=about&facetCountsLimit=0' ] as $query )
        {
            $this->assertSame( 400 , $list( $query )[ 0 ] , $query ) ;
        }

        $readers->before = static fn() => throw new RequestValidationException( 'The filter key "status" is not filterable.' ) ;

        $refused = $list( 'filter=' . urlencode( '{"key":"status","val":"x"}' ) ) ;

        $this->assertSame( 400 , $refused[ 0 ] ) ;
        $this->assertStringContainsString( 'status' , json_encode( $refused[ 1 ] ) ) ;
    }

    // =========================================================================
    // Who sees what, and what is refused
    // =========================================================================

    public function testSeeingEveryGuideNeedsThePermission() :void
    {
        $this->guides( 'post' , self::MARIE , body : self::NEW ) ;

        foreach( [ 'list' => [] , 'get' => self::GUIDE ] as $method => $args )
        {
            $this->assertSame( 200 , $this->guides( $method , self::MARIE , $args , query : 'manage=true' )[ 0 ] ) ;
            $this->assertSame( 403 , $this->guides( $method , self::PAUL  , $args , query : 'manage=true' )[ 0 ] ) ;
            $this->assertNotSame( 403 , $this->guides( $method , self::PAUL , $args , query : 'manage=false' )[ 0 ] ) ;
        }

        $this->options[ HelpController::PERMISSION ] = null ;

        $this->assertSame( 403 , $this->guides( 'list' , self::MARIE , query : 'manage=true' )[ 0 ] ) ;
    }

    public function testARefusalTellsWhy() :void
    {
        $this->published() ;

        $changed  = $this->answer( new HelpRevisionsController( $this->container() , $this->options ) , 'patchDraft' , self::MARIE , self::GUIDE , [ 'modified' => 'x' ] ) ;
        $mismatch = $this->answer( new HelpGuidesController( $this->container() , $this->options ) , 'order' , self::MARIE , [] , [ 'about' => 'selling' , 'guides' => [ 'x' ] ] ) ;
        $unknown  = $this->answer( new HelpGuidesController( $this->container() , $this->options ) , 'post' , self::MARIE , [] , [ 'name' => 'x' , 'about' => 'unknown' ] ) ;

        $this->assertSame( [ 409 , ApiReason::HELP_DRAFT_CHANGED  ] , [ $changed[ 0 ]  , $changed[ 1 ][ 'reason' ]  ] ) ;
        $this->assertSame( [ 409 , ApiReason::HELP_ORDER_MISMATCH ] , [ $mismatch[ 0 ] , $mismatch[ 1 ][ 'reason' ] ] ) ;
        $this->assertSame( [ 422 , [ 'about' ] ] , [ $unknown[ 0 ] , array_keys( $unknown[ 1 ][ 'errors' ] ) ] ) ;
    }

    // =========================================================================
    // The icon
    // =========================================================================

    public function testAnIconIsWrittenWithTheOtherFieldsAndShown() :void
    {
        $this->published( [ 'icon' => 1 , 'color' => '#22C55E' ] ) ;

        $this->assertSame( '1' , $this->guides( 'get'  , self::PAUL , self::GUIDE )[ 1 ][ 'icon' ][ '_key' ] ) ;
        $this->assertSame( '1' , $this->guides( 'list' , self::PAUL )[ 1 ][ 0 ][ 'icon' ][ '_key' ] ) ;

        $this->guides->rows[ self::GUIDE[ 'id' ] ][ 'modifiedBy' ] = 'somebody' ;

        $removed = $this->guides( 'patch' , self::MARIE , self::GUIDE , [ 'icon' => null ] ) ;

        $this->assertSame( [ 200 , 'k-' . self::MARIE ] , [ $removed[ 0 ] , $removed[ 1 ][ 'modifiedBy' ] ] ) ;
        $this->assertSame( [] , $this->icons() ) ;
    }

    public function testARefusedIconLeavesTheGuideAsItWas() :void
    {
        $this->published( [ 'icon' => '1' , 'color' => '#22C55E' ] ) ;

        $before  = $this->guides->rows ;
        $refused = $this->answer( new HelpGuidesController( $this->container() , $this->options ) , 'patch' , self::MARIE , self::GUIDE , [ 'icon' => '2' , 'color' => '#000000' ] ) ;

        $this->assertSame( [ 422 , MediaRejection::NOT_ADMITTED , 'icon' ] , [ $refused[ 0 ] , $refused[ 1 ][ 'reason' ] , $refused[ 1 ][ 'property' ] ] ) ;
        $this->assertSame( 422 , $this->guides( 'patch' , self::MARIE , self::GUIDE , [ 'icon' => [ '1' ] ] )[ 0 ] ) ;
        $this->assertSame( 422 , $this->guides( 'post' , self::MARIE , body : [ ...self::NEW , 'name' => 'x' , 'icon' => '2' ] )[ 0 ] ) ;
        $this->assertSame( $before , $this->guides->rows ) ;
        $this->assertSame( [ '0:medias/1' ] , $this->icons() ) ;
    }

    public function testWithoutItsOptionsAnIconIsUnknown() :void
    {
        $this->options = array_diff_key( $this->options , array_flip( [ MediaRelation::RESOURCE , MediaRelation::HELD , MediaRelation::HELD_READER ] ) ) ;

        $this->assertSame( 422 , $this->guides( 'post' , self::MARIE , body : [ ...self::NEW , 'icon' => '1' ] )[ 0 ] ) ;
        $this->assertSame( 201 , $this->guides( 'post' , self::MARIE , body : self::NEW )[ 0 ] ) ;
    }

    // =========================================================================
    // The options
    // =========================================================================

    public function testTheChecksTheReaderAndTheRegisterAreNeeded() :void
    {
        foreach( [ HelpController::INPUT , HelpController::READER , HelpController::REGISTER ] as $option )
        {
            try
            {
                new HelpGuidesController( $this->container() , [ ...$this->options , $option => null ] ) ;
            }
            catch( InvalidArgumentException $exception )
            {
                $this->assertStringContainsString( HelpGuidesController::class , $exception->getMessage() ) ;
                continue ;
            }

            $this->fail( $option . ' was not asked.' ) ;
        }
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
     * @return array{int, array<string, mixed>|null} The status, and the whole answer.
     */
    private function answer( HelpController $controller , string $method , string $who , array $args , ?array $body , string $query = '' ) :array
    {
        parse_str( $query , $params ) ;

        $request  = new ServerRequestFactory()->createServerRequest( 'GET' , 'https://api.example.com/help' ) ;
        $request  = $request->withAttribute( RequestAttribute::USER_ID , $who )->withQueryParams( $params )->withParsedBody( $body ) ;
        $response = $controller->{ $method }( $request , new Response() , $args ) ;

        return [ $response->getStatusCode() , json_decode( (string) $response->getBody() , true ) ] ;
    }

    /**
     * Returns a container in which Marie alone holds the permission.
     */
    private function container() :Container
    {
        $resolver = $this->createStub( PermissionSubjectResolverInterface::class ) ;

        $resolver->method( 'resolve' )->willReturnCallback( static fn( string $subject ) :?array => $subject === 'help.draft:get' ? [ 'object' => '/help/:id/draft' , 'action' => 'GET' ] : null ) ;

        return ControllerContainer::create
        ([
            CapabilityEnforcerInterface::class        => $this->enforcer() ,
            PermissionSubjectResolverInterface::class => $resolver ,
        ]) ;
    }

    /**
     * Returns what tells the permissions and the capabilities : everybody reads the catalogue of the icons.
     */
    private function enforcer() :CapabilityEnforcerInterface
    {
        $enforcer = $this->createStub( CapabilityEnforcerInterface::class ) ;

        $enforcer->method( 'enforceObjectAction' )->willReturnCallback( static fn( string $who , string $object , string $action ) :bool => [ $who , $object , $action ] === [ self::MARIE , '/help/:id/draft' , 'GET' ] ) ;
        $enforcer->method( 'has' )->willReturnCallback( static fn( string $who , string $object , string $capability ) :bool => [ $object , $capability ] === [ '/medias' , 'catalogue.icons' ] ) ;

        return $enforcer ;
    }

    /**
     * Calls a route of the guides.
     *
     * @param array<string, string>     $args
     * @param array<string, mixed>|null $body
     *
     * @return array{int, mixed} The status, and the result.
     */
    private function guides( string $method , string $who , array $args = [] , ?array $body = null , string $query = '' ) :array
    {
        $answer = $this->answer( new HelpGuidesController( $this->container() , $this->options ) , $method , $who , $args , $body , $query ) ;

        return [ $answer[ 0 ] , $answer[ 1 ][ 'result' ] ?? null ] ;
    }

    /**
     * Returns the media linked to the guide.
     *
     * @return list<string>
     */
    private function icons() :array
    {
        return $this->links->order( 'help_guides/' . self::GUIDE[ 'id' ] , 'icon' ) ;
    }

    /**
     * Returns the options of both controllers.
     *
     * @return array<string, mixed>
     */
    private function options() :array
    {
        $catalogues = new Catalogues( [ new Catalogue( 'icons' , 'Icons' , [ 'image/*' ] , 2_097_152 , maxPixels : 4_000_000 ) ] ) ;
        $languages  = [ 'fr' , 'en' ] ;
        $resources  = new MediaResources( [ new MediaResource( 'help_guides' , 'help_guides' , 'models:help' , '/help' ) ] ) ;
        $properties = new MediaProperties( new MediaPropertiesModel() , $resources , $catalogues ) ;
        $clock      = static fn() :DateTimeImmutable => new DateTimeImmutable( '2030-01-05T09:00:00Z' ) ;
        $subjects   = new HelpModel( [ 'selling' => [ '_key' => 'selling' ] ] ) ;

        $properties->create( [ 'resource' => 'help_guides' , 'name' => 'icon' , 'catalogues' => [ 'icons' ] , 'maxBytes' => 500_000 ] ) ;

        return
        [
            HelpController::INPUT       => new HelpInput( $languages ) ,
            HelpController::LANGUAGES   => $languages ,
            HelpController::PERMISSION  => 'help.draft:get' ,
            HelpController::READER      => new HelpReader( $this->guides , $this->revisions , 'users.model' , 'fr' ) ,
            HelpController::REGISTER    => new HelpRegister( $this->guides , $this->revisions , $subjects , $languages , $clock ) ,
            HelpController::USERS_MODEL => $this->users() ,
            MediaRelation::ATTACHER     => new MediaAttacher( $this->links , $this->medias , $properties , 'medias' ) ,
            MediaRelation::CATALOGUES   => $catalogues ,
            MediaRelation::HELD         => [ 'icon' => [ MediaRelation::ITSELF => new LegalIconsModel( $this->links , $this->medias , 'help_guides' ) ] ] ,
            MediaRelation::HELD_READER  => new MediaHeldReader( $catalogues , '/medias' , $this->enforcer() ) ,
            MediaRelation::OBJECT       => '/medias' ,
            MediaRelation::RESOURCE     => 'help_guides' ,
            MediaRelation::RESOURCES    => $resources ,
        ] ;
    }

    /**
     * Creates the guide, and publishes it.
     *
     * @param array<string, mixed> $settings
     */
    private function published( array $settings = [] ) :void
    {
        $guide = $this->guides( 'post' , self::MARIE , body : [ ...self::NEW , ...self::SAYS , ...$settings ] ) ;

        $this->assertSame( 201 , $guide[ 0 ] ) ;
        $this->assertSame( 200 , $this->guides( 'publish' , self::MARIE , self::GUIDE , [ 'modified' => $guide[ 1 ][ 'draft' ][ 'modified' ] ] )[ 0 ] ) ;
    }

    /**
     * Calls a route of the draft or of the contents published, as Marie.
     *
     * @param array<string, string>     $args
     * @param array<string, mixed>|null $body
     *
     * @return array{int, mixed} The status, and the result.
     */
    private function revisions( string $method , array $args , ?array $body = null , string $query = '' ) :array
    {
        $answer = $this->answer( new HelpRevisionsController( $this->container() , $this->options ) , $method , self::MARIE , $args , $body , $query ) ;

        return [ $answer[ 0 ] , $answer[ 1 ][ 'result' ] ?? null ] ;
    }

    /**
     * Returns the accounts : each one has a key made from its identifier.
     */
    private function users() :Documents
    {
        $users = static::getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'get' ])->getStub() ;

        $users->method( 'get' )->willReturnCallback( static fn( array $init ) :object => (object) [ '_key' => 'k-' . $init[ 'value' ] , 'roles' => [] ] ) ;

        return $users ;
    }
}
