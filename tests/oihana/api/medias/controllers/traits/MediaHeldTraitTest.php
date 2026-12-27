<?php

namespace tests\oihana\api\medias\controllers\traits ;

use InvalidArgumentException ;

use DI\Container ;

use oihana\api\medias\MediaHeldReader ;
use oihana\api\medias\controllers\traits\MediaHeldTrait ;
use oihana\api\medias\enums\MediaRelation ;
use oihana\enums\http\RequestAttribute ;

use PHPUnit\Framework\Attributes\CoversTrait ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use Psr\Http\Message\ServerRequestInterface as Request ;

use Slim\Psr7\Factory\ServerRequestFactory ;

use tests\oihana\api\medias\MediaHeldFixtureTrait ;

/**
 * The options of a controller that gives the records it holds their media, and who the reader is told.
 *
 * @package tests\oihana\api\medias\controllers\traits
 * @author  Marc Alcaraz
 */
#[CoversTrait( MediaHeldTrait::class )]
final class MediaHeldTraitTest extends TestCase
{
    use MediaHeldFixtureTrait ;

    /**
     * Builds what uses the trait, and gives what it shows of a record.
     *
     * @param array<string, mixed> $init
     * @param array<string, mixed> $entries
     */
    private function shown( array $init , ?Request $request , array $entries = [] ) :object
    {
        $host = new class( new Container( $entries ) , $init )
        {
            /**
             * @param array<string, mixed> $init
             */
            public function __construct( Container $container , array $init )
            {
                $this->initializeMediaHeld( $container , $init ) ;
            }

            use MediaHeldTrait ;

            public function show( ?Request $request , mixed &$result ) :void
            {
                $this->showMediaHeld( $request , $result ) ;
            }
        } ;

        $record = (object) [ 'roles' => [ (object) [ '_key' => '7' , 'policies' => [ (object) [ '_key' => '21' ] ] ] ] ] ;

        $host->show( $request , $record ) ;

        return $record ;
    }

    private static function request( ?string $userId = 'u42' ) :Request
    {
        return new ServerRequestFactory()->createServerRequest( 'GET' , '/users' )->withAttribute( RequestAttribute::USER_ID , $userId ) ;
    }

    public function testTheRecordsHeldReceiveTheirIcon() :void
    {
        $record = $this->shown
        (
            [
                MediaRelation::HELD        => [ 'icon' => [ 'roles' => 'models:roles' , 'roles.policies' => $this->heldPolicies() ] ] ,
                MediaRelation::HELD_READER => MediaHeldReader::class ,
            ] ,
            self::request() ,
            [ 'models:roles' => $this->heldRoles() , MediaHeldReader::class => $this->heldReader() ]
        ) ;

        $this->assertEquals( self::heldShown( '42' ) , $record->roles[ 0 ]->icon ) ;
        $this->assertEquals( self::heldShown( '45' ) , $record->roles[ 0 ]->policies[ 0 ]->icon ) ;
    }

    /**
     * The person is the one of the request : another one, or nobody, reads no icon.
     */
    public function testWhoReadsIsTheOneOfTheRequest() :void
    {
        $init = [ MediaRelation::HELD => [ 'icon' => [ 'roles' => $this->heldRoles() ] ] , MediaRelation::HELD_READER => $this->heldReader() ] ;

        foreach ( [ self::request( 'u7' ) , self::request( null ) , null ] as $request )
        {
            $role = $this->shown( $init , $request )->roles[ 0 ] ;

            $this->assertObjectHasProperty( 'icon' , $role ) ;
            $this->assertNull( $role->icon ) ;
        }
    }

    public function testWithoutTheOptionNothingChanges() :void
    {
        $this->assertObjectNotHasProperty( 'icon' , $this->shown( [] , self::request() )->roles[ 0 ] ) ;
    }

    public function testTheReaderIsNeeded() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;
        $this->expectExceptionMessage( 'it needs their reader' ) ;

        $this->shown( [ MediaRelation::HELD => [ 'icon' => [ 'roles' => $this->heldRoles() ] ] ] , null ) ;
    }

    /**
     * @return array<string, array{ mixed }>
     */
    public static function unreadable() :array
    {
        return
        [
            'not a map'                 => [ 'roles' ] ,
            'a property without a name' => [ [ [ 'roles' => 'models:roles' ] ] ] ,
            'an empty property'         => [ [ '' => [ 'roles' => 'models:roles' ] ] ] ,
            'a model without a path'    => [ [ 'icon' => 'models:roles' ] ] ,
            'an empty path'             => [ [ 'icon' => [ '' => 'models:roles' ] ] ] ,
            'an unknown model'          => [ [ 'icon' => [ 'roles' => 'models:nothing' ] ] ] ,
            'not a model'               => [ [ 'icon' => [ 'roles' => 'other' ] ] ] ,
        ] ;
    }

    #[DataProvider( 'unreadable' )]
    public function testAnOptionThatCannotBeReadIsRefused( mixed $held ) :void
    {
        $this->expectException( InvalidArgumentException::class ) ;
        $this->expectExceptionMessage( 'each property takes the model of these records, by path' ) ;

        $this->shown
        (
            [ MediaRelation::HELD => $held , MediaRelation::HELD_READER => $this->heldReader() ] ,
            null ,
            [ 'models:roles' => $this->heldRoles() , 'other' => (object) [] ]
        ) ;
    }
}
