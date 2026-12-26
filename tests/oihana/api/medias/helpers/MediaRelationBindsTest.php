<?php

namespace tests\oihana\api\medias\helpers ;

use DI\Container ;

use oihana\api\medias\enums\MediaRelation ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Arango ;
use oihana\arango\models\Documents ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\TestCase ;

use Psr\Log\LoggerInterface ;
use Psr\Log\NullLogger ;

use function oihana\api\medias\helpers\mediaRelationBinds ;

/**
 * The default binds of a model whose records show media : no catalogue is readable, until a controller names some.
 *
 * @package tests\oihana\api\medias\helpers
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\api\medias\helpers\mediaRelationBinds' )]
final class MediaRelationBindsTest extends TestCase
{
    public function testNoCatalogueIsReadable() :void
    {
        $this->assertSame( [ MediaRelation::BIND => [] ] , mediaRelationBinds() ) ;
    }

    public function testAModelReadOnItsOwnHasTheDefault() :void
    {
        $this->assertSame( [] , $this->bound() ) ;
    }

    public function testTheCataloguesOfTheCallerTakeItsPlace() :void
    {
        $this->assertSame( [ 'posters' ] , $this->bound( [ Arango::BINDS => [ MediaRelation::BIND => [ 'posters' ] ] ] ) ) ;
    }

    /**
     * Returns the catalogues a model with the default binds for a query.
     *
     * @param array<string, mixed> $init
     */
    private function bound( array $init = [] ) :mixed
    {
        $container = new Container() ;
        $container->set( LoggerInterface::class , new NullLogger() ) ;

        $model = new Documents( $container , [ AQL::COLLECTION => 'shops' , AQL::LAZY => false , AQL::BINDS => mediaRelationBinds() ] ) ;

        return $model->prepareBindVars( $init )[ MediaRelation::BIND ] ?? null ;
    }
}
