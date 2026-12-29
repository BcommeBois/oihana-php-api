<?php

namespace tests\oihana\api\controllers\legal ;

use DateTimeImmutable ;
use InvalidArgumentException ;

use DI\Container ;

use oihana\api\controllers\legal\LegalAgreementsController ;
use oihana\api\controllers\legal\LegalController ;
use oihana\api\controllers\legal\LegalDocumentsController ;
use oihana\api\controllers\legal\MeLegalController ;
use oihana\api\controllers\legal\UsersLegalController ;
use oihana\api\enums\ApiReason ;
use oihana\api\legal\LegalAgreements ;
use oihana\api\legal\LegalInput ;
use oihana\api\legal\LegalReader ;
use oihana\api\legal\LegalRegister ;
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
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use Psr\Http\Message\ServerRequestInterface ;

use Slim\Psr7\Factory\ServerRequestFactory ;
use Slim\Psr7\Response ;

use tests\oihana\api\controllers\ControllerContainer ;
use tests\oihana\api\legal\LegalIconsModel ;
use tests\oihana\api\legal\LegalModel ;
use tests\oihana\api\medias\MediaLinksModel ;
use tests\oihana\api\medias\MediaPropertiesModel ;
use tests\oihana\api\medias\MediaRecordsModel ;

use xyz\oihana\schema\constants\LegalStrategy ;

/**
 * The color and the icon of a text : who writes chooses them, and whoever reads the text sees them.
 *
 * The media 1 and 2 are icons ; 3 is too heavy to be one ; 4 lies in a catalogue nobody reads here.
 *
 * @package tests\oihana\api\controllers\legal
 * @author  Marc Alcaraz
 */
#[CoversClass( LegalAgreementsController::class )]
#[CoversClass( LegalController::class )]
#[CoversClass( LegalDocumentsController::class )]
#[CoversClass( MeLegalController::class )]
#[CoversClass( UsersLegalController::class )]
final class LegalDisplayTest extends TestCase
{
    /**
     * The text, in the address of a route.
     */
    private const array NAME = [ 'id' => 'personal-data' ] ;

    /**
     * What a new text tells.
     */
    private const array TEXT = [ 'name' => 'personal-data' , 'agreementType' => 'read' , 'alternateName' => [ 'fr' => 'Vos données' ] ] ;

    /**
     * The identifier of the person who writes, who reads the catalogue of the icons.
     */
    private const string WRITER = '600007' ;

    protected function setUp() :void
    {
        $this->answers   = new LegalModel() ;
        $this->documents = new LegalModel() ;
        $this->links     = new MediaLinksModel() ;
        $this->medias    = new MediaRecordsModel() ;
        $this->shown     = new LegalIconsModel( $this->links , $this->medias ) ;
        $this->versions  = new LegalModel() ;

        foreach( [ '1' => [ 1024 , 'icons' ] , '2' => [ 1024 , 'icons' ] , '3' => [ 900_000 , 'icons' ] , '4' => [ 1024 , 'secret' ] ] as $key => [ $size , $catalogue ] )
        {
            $this->medias->records[] =
            [
                '_key' => (string) $key , 'catalogue' => $catalogue , 'encodingFormat' => 'image/webp' , 'contentSize' => $size , 'nature' => 'hosted' , 'trashed' => null ,
            ] ;
        }

        $this->options = $this->options() ;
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
     * The links between the texts and the media.
     */
    private MediaLinksModel $links ;

    /**
     * The media.
     */
    private MediaRecordsModel $medias ;

    /**
     * The options of the controllers.
     *
     * @var array<string, mixed>
     */
    private array $options ;

    /**
     * The icon of each text, as it is read.
     */
    private LegalIconsModel $shown ;

    /**
     * The versions of the texts, in memory.
     */
    private LegalModel $versions ;

    // =========================================================================
    // Writing them
    // =========================================================================

    public function testATextIsCreatedWithItsColorAndItsIcon() :void
    {
        [ $code , $body ] = $this->write( 'post' , [ ...self::TEXT , 'color' => '#22C55E' , 'icon' => '1' ] ) ;

        $this->assertSame( [ 201 , '#22C55E' ] , [ $code , $body[ 'result' ][ 'color' ] ] ) ;
        $this->assertSame( [ '_key' => '1' , 'encodingFormat' => 'image/webp' ] , $body[ 'result' ][ 'icon' ] ) ;
        $this->assertSame( [ '0:medias/1' ] , $this->icons() ) ;
        $this->assertArrayNotHasKey( 'icon' , $this->documents->rows[ 'personal-data' ] ) ; // it is a link, not a field
        $this->assertSame( [ 'k-600007' ] , array_column( $this->links->edges , 'author' ) ) ;
    }

    /**
     * What a request leaves out stays ; `null` takes it out.
     */
    public function testTheyAreChangedAndTakenOutApart() :void
    {
        $this->write( 'post' , [ ...self::TEXT , 'color' => '#22C55E' , 'icon' => '1' ] ) ;

        $this->assertSame( [ '#22C55E' , '2' ] , $this->shown( $this->write( 'patch' , [ 'icon' => 2 ] ) ) ) ;
        $this->assertSame( [ '0:medias/2' ] , $this->icons() ) ;
        $this->assertSame( [ '#000000' , '2' ] , $this->shown( $this->write( 'patch' , [ 'color' => '#000000' ] ) ) ) ;
        $this->assertSame( [ '#000000' , null ] , $this->shown( $this->write( 'patch' , [ 'icon' => null ] ) ) ) ;
        $this->assertSame( [] , $this->icons() ) ;
        $this->assertSame( [ null , null ] , $this->shown( $this->write( 'patch' , [ 'color' => null ] ) ) ) ;
    }

    /**
     * 🔑 Nothing of the text is written when its icon is refused.
     */
    #[DataProvider( 'refused' )]
    public function testARefusedIconChangesNothing( string $icon , string $reason ) :void
    {
        [ $code , $body ] = $this->write( 'post' , [ ...self::TEXT , 'icon' => $icon ] ) ;

        $this->assertSame( [ 422 , $reason , 'icon' ] , [ $code , $body[ 'reason' ] , $body[ 'property' ] ] ) ;
        $this->assertSame( [] , $this->documents->rows ) ;

        $this->write( 'post' , [ ...self::TEXT , 'color' => '#22C55E' , 'icon' => '1' ] ) ;

        [ $code , $body ] = $this->write( 'patch' , [ 'color' => '#000000' , 'icon' => $icon ] ) ;

        $this->assertSame( [ 422 , $reason ] , [ $code , $body[ 'reason' ] ] ) ;
        $this->assertSame( '#22C55E' , $this->documents->rows[ 'personal-data' ][ 'color' ] ) ;
        $this->assertSame( [ '0:medias/1' ] , $this->icons() ) ;
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function refused() :array
    {
        return
        [
            'too heavy'                    => [ '3' , MediaRejection::NOT_ADMITTED  ] ,
            'of a catalogue nobody reads'  => [ '4' , MediaRejection::UNKNOWN_MEDIA ] ,
            'unknown'                      => [ '9' , MediaRejection::UNKNOWN_MEDIA ] ,
        ] ;
    }

    /**
     * The media is thrown away between its check and its link : the rest of the text is written, and the answer tells it.
     */
    public function testAnIconThrownAwayMeanwhileIsTold() :void
    {
        $this->write( 'post' , self::TEXT ) ;

        $this->documents->before = function() :void
        {
            $this->medias->records[ 0 ][ 'trashed' ] = '2030-01-05T09:00:00Z' ;
        } ;

        [ $code , $body ] = $this->write( 'patch' , [ 'color' => '#22C55E' , 'icon' => '1' ] ) ;

        $this->assertSame( [ 422 , 'icon' ] , [ $code , $body[ 'property' ] ] ) ;
        $this->assertSame( '#22C55E' , $this->documents->rows[ 'personal-data' ][ 'color' ] ) ;
        $this->assertSame( [] , $this->icons() ) ;
    }

    public function testAnIconThatIsNotAKeyIsToldAsAField() :void
    {
        $this->write( 'post' , self::TEXT ) ;

        foreach( [ '' , true , 1.5 , [ '1' ] ] as $icon )
        {
            [ $code , $body ] = $this->write( 'patch' , [ 'icon' => $icon ] ) ;

            $this->assertSame( [ 422 , [ 'icon' ] ] , [ $code , array_keys( $body[ 'errors' ] ) ] ) ;
        }

        $this->assertSame( [] , $this->icons() ) ;
    }

    public function testATextThatIsNotWrittenReceivesNoIcon() :void
    {
        $this->assertSame( 404 , $this->write( 'patch' , [ 'icon' => '1' ] )[ 0 ] ) ;

        $this->write( 'post' , self::TEXT ) ;

        $this->assertSame( 409 , $this->write( 'post' , [ ...self::TEXT , 'icon' => '1' ] )[ 0 ] ) ;

        $this->documents->rows[ 'personal-data' ][ 'retiredAt' ] = '2030-01-04T00:00:00Z' ;

        [ $code , $body ] = $this->write( 'patch' , [ 'icon' => '1' ] ) ;

        $this->assertSame( [ 409 , ApiReason::LEGAL_DOCUMENT_RETIRED ] , [ $code , $body[ 'reason' ] ] ) ;
        $this->assertSame( [] , $this->icons() ) ;
    }

    // =========================================================================
    // Showing them
    // =========================================================================

    public function testWhoeverReadsATextSeesThem() :void
    {
        $this->published() ;

        $list = $this->read( LegalDocumentsController::class , 'list' )[ 'result' ][ 0 ] ;
        $text = $this->read( LegalDocumentsController::class , 'get' , self::NAME )[ 'result' ] ;
        $mine = $this->read( MeLegalController::class , 'list' )[ 'result' ][ 0 ] ;
        $them = $this->read( UsersLegalController::class , 'list' , [ 'id' => self::WRITER ] )[ 'result' ][ 0 ] ;

        foreach( [ $list , $text , $mine , $them ] as $shown )
        {
            $this->assertSame( [ '#22C55E' , '1' ] , [ $shown[ 'color' ] , $shown[ 'icon' ][ '_key' ] ] ) ;
        }
    }

    /**
     * What a person answered shows the text the same way.
     */
    public function testWhatAPersonAnsweredShowsThem() :void
    {
        $this->published() ;

        $this->answers->rows[ 'personal-data-1_k-600007' ] =
        [
            '_key' => 'personal-data-1_k-600007' , 'agent' => 'k-600007' , 'document' => 'personal-data' , 'object' => 'personal-data-1' , 'version' => 1 ,
            'startTime' => '2030-01-04T09:00:00Z' , 'inLanguage' => 'fr' ,
        ] ;

        $mine = $this->read( MeLegalController::class , 'listAgreements' )[ 'result' ][ 0 ] ;
        $one  = $this->read( MeLegalController::class , 'getAgreement' , [ 'id' => 'personal-data-1_k-600007' ] )[ 'result' ] ;
        $them = $this->read( UsersLegalController::class , 'listAgreements' , [ 'id' => self::WRITER ] )[ 'result' ][ 0 ] ;

        foreach( [ $mine , $one , $them ] as $shown )
        {
            $this->assertSame( [ '#22C55E' , '1' ] , [ $shown[ 'document' ][ 'color' ] , $shown[ 'document' ][ 'icon' ][ '_key' ] ] ) ;
            $this->assertArrayNotHasKey( 'icon' , $shown ) ;
        }
    }

    /**
     * A person who does not read the catalogue of the icons, or a media library that does not answer, hides the icon only.
     */
    public function testAnIconThatCannotBeReadHidesNoText() :void
    {
        $this->published() ;

        $text = $this->read( MeLegalController::class , 'list' , who : '600012' )[ 'result' ][ 0 ] ;

        $this->assertSame( [ 'personal-data' , '#22C55E' ] , [ $text[ 'name' ] , $text[ 'color' ] ] ) ;
        $this->assertNull( $text[ 'icon' ] ?? null ) ;

        $this->shown->down = true ;

        $text = $this->read( MeLegalController::class , 'list' )[ 'result' ][ 0 ] ;

        $this->assertSame( 'personal-data' , $text[ 'name' ] ) ;
        $this->assertNull( $text[ 'icon' ] ?? null ) ;
    }

    // =========================================================================
    // An application without a media library
    // =========================================================================

    public function testWithoutAMediaLibraryATextHasAColorOnly() :void
    {
        $this->options = array_diff_key( $this->options , array_flip
        ([
            MediaRelation::ATTACHER , MediaRelation::CATALOGUES , MediaRelation::HELD , MediaRelation::HELD_READER ,
            MediaRelation::OBJECT   , MediaRelation::RESOURCE   , MediaRelation::RESOURCES ,
        ])) ;

        [ $code , $body ] = $this->write( 'post' , [ ...self::TEXT , 'icon' => '1' ] ) ;

        $this->assertSame( [ 422 , [ 'icon' => 'icon is not expected here' ] ] , [ $code , $body[ 'errors' ] ] ) ;

        [ $code , $body ] = $this->write( 'post' , [ ...self::TEXT , 'color' => '#22C55E' ] ) ;

        $this->assertSame( [ 201 , '#22C55E' ] , [ $code , $body[ 'result' ][ 'color' ] ] ) ;
        $this->assertArrayNotHasKey( 'icon' , $body[ 'result' ] ) ;
        $this->assertSame( 0 , $this->shown->calls ) ;
    }

    public function testAnIconHalfSetIsToldAtOnce() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        new LegalDocumentsController( $this->container() , [ ...$this->options , MediaRelation::ATTACHER => null ] ) ;
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    /**
     * Returns the container : the person who writes reads the catalogue of the icons.
     */
    private function container() :Container
    {
        return ControllerContainer::create
        ([
            CapabilityEnforcerInterface::class        => $this->enforcer() ,
            PermissionSubjectResolverInterface::class => $this->createStub( PermissionSubjectResolverInterface::class ) ,
        ]) ;
    }

    /**
     * Returns what tells the capabilities.
     */
    private function enforcer() :CapabilityEnforcerInterface
    {
        $enforcer = $this->createStub( CapabilityEnforcerInterface::class ) ;

        $enforcer->method( 'has' )->willReturnCallback
        (
            static fn( string $userId , string $object , string $capability ) :bool => [ $userId , $object , $capability ] === [ self::WRITER , '/medias' , 'catalogue.icons' ]
        ) ;

        return $enforcer ;
    }

    /**
     * Returns the media linked to the text.
     *
     * @return list<string>
     */
    private function icons() :array
    {
        return $this->links->order( 'legal_documents/personal-data' , 'icon' ) ;
    }

    /**
     * Returns the options of the controllers.
     *
     * @return array<string, mixed>
     */
    private function options() :array
    {
        $catalogues = new Catalogues
        ([
            new Catalogue( 'icons'  , 'Icons'  , [ 'image/*' ] , 2_097_152 , maxPixels : 4_000_000 ) ,
            new Catalogue( 'secret' , 'Secret' , [ 'image/*' ] , 2_097_152 , maxPixels : 4_000_000 ) ,
        ]) ;

        $clock      = static fn() :DateTimeImmutable => new DateTimeImmutable( '2030-01-05T09:00:00Z' ) ;
        $languages  = [ 'fr' , 'en' ] ;
        $reader     = new LegalReader( $this->documents , $this->versions , 'fr' , $clock ) ;
        $resources  = new MediaResources( [ new MediaResource( 'legal_documents' , 'legal_documents' , 'models:legal' , '/legal' ) ] ) ;
        $properties = new MediaProperties( new MediaPropertiesModel() , $resources , $catalogues ) ;

        $properties->create( [ 'resource' => 'legal_documents' , 'name' => 'icon' , 'catalogues' => [ 'icons' , 'secret' ] , 'maxBytes' => 500_000 ] ) ;

        return
        [
            LegalAgreementsController::AGREEMENTS => new LegalAgreements( $this->answers , $reader , clock : $clock ) ,
            LegalController::INPUT                => new LegalInput( $languages ) ,
            LegalController::LANGUAGES            => $languages ,
            LegalController::READER               => $reader ,
            LegalController::REGISTER             => new LegalRegister( $this->documents , $this->versions , $languages , $clock ) ,
            LegalController::USERS_MODEL          => $this->users() ,
            MediaRelation::ATTACHER               => new MediaAttacher( $this->links , $this->medias , $properties , 'medias' ) ,
            MediaRelation::CATALOGUES             => $catalogues ,
            MediaRelation::HELD                   => [ 'icon' => [ MediaRelation::ITSELF => $this->shown ] ] ,
            MediaRelation::HELD_READER            => new MediaHeldReader( $catalogues , '/medias' , $this->enforcer() ) ,
            MediaRelation::OBJECT                 => '/medias' ,
            MediaRelation::RESOURCE               => 'legal_documents' ,
            MediaRelation::RESOURCES              => $resources ,
        ] ;
    }

    /**
     * Creates the text, with its color and its icon, and puts its first version in force.
     */
    private function published() :void
    {
        $this->write( 'post' , [ ...self::TEXT , 'color' => '#22C55E' , 'icon' => '1' ] ) ;

        $this->versions->rows[ 'personal-data-1' ] =
        [
            '_key' => 'personal-data-1' , 'isPartOf' => 'personal-data' , 'version' => 1 , 'strategy' => LegalStrategy::REMINDER , 'inLanguage' => [ 'fr' ] ,
            'datePublished' => '2030-01-01T00:00:00Z' , 'validFrom' => '2030-01-01T00:00:00Z' , 'headline' => [ 'fr' => 'Titre' ] , 'text' => [ 'fr' => 'Contenu' ] ,
        ] ;
    }

    /**
     * Calls a route that reads, and returns what it answers.
     *
     * @param class-string<LegalController> $controller
     * @param array<string, string>         $args
     *
     * @return array<string, mixed>
     */
    private function read( string $controller , string $method , array $args = [] , string $who = self::WRITER ) :array
    {
        $response = new $controller( $this->container() , $this->options )->{ $method }( $this->request( $who ) , new Response() , $args ) ;

        $this->assertSame( 200 , $response->getStatusCode() ) ;

        return json_decode( (string) $response->getBody() , true ) ;
    }

    /**
     * Returns the request of somebody.
     */
    private function request( string $who = self::WRITER ) :ServerRequestInterface
    {
        return new ServerRequestFactory()->createServerRequest( 'GET' , 'https://api.example.com/legal' )->withAttribute( RequestAttribute::USER_ID , $who ) ;
    }

    /**
     * Returns the color and the key of the icon an answer shows.
     *
     * @param array{int, array<string, mixed>|null} $answer
     *
     * @return array{string|null, string|null}
     */
    private function shown( array $answer ) :array
    {
        $this->assertSame( 200 , $answer[ 0 ] ) ;

        return [ $answer[ 1 ][ 'result' ][ 'color' ] ?? null , $answer[ 1 ][ 'result' ][ 'icon' ][ '_key' ] ?? null ] ;
    }

    /**
     * Returns the accounts : each one has a key made from its identifier, and is found by one or the other.
     */
    private function users() :Documents
    {
        $users = static::getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'get' ])->getStub() ;

        $users->method( 'get' )->willReturnCallback( static fn( array $init ) :object => (object) [ '_key' => 'k-' . $init[ 'value' ] , 'roles' => [] ] ) ;

        return $users ;
    }

    /**
     * Calls a route that writes the text.
     *
     * @param array<string, mixed> $body
     *
     * @return array{int, array<string, mixed>|null}
     */
    private function write( string $method , array $body ) :array
    {
        $request  = $this->request()->withParsedBody( $body ) ;
        $response = new LegalDocumentsController( $this->container() , $this->options )->{ $method }( $request , new Response() , $method === 'post' ? [] : self::NAME ) ;

        return [ $response->getStatusCode() , json_decode( (string) $response->getBody() , true ) ] ;
    }
}
