<?php

namespace tests\oihana\api\medias\helpers ;

use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaShareLinkField ;
use oihana\api\medias\MediaShareLinks ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Field ;
use oihana\arango\enums\Filter ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\TestCase ;

use function oihana\api\medias\helpers\mediaAccountJoins ;
use function oihana\api\medias\helpers\mediaFields ;
use function oihana\api\medias\helpers\mediaFolderFields ;
use function oihana\api\medias\helpers\mediaFolderJoins ;
use function oihana\api\medias\helpers\mediaPropertyFields ;

/**
 * Tests of {@see mediaAccountJoins()}.
 *
 * @package tests\oihana\api\medias\helpers
 * @author  Marc Alcaraz
 */
final class MediaAccountJoinsTest extends TestCase
{
    public function testAUserIsJoinedByItsKeyWithItsNamesOnly() :void
    {
        $joins = mediaAccountJoins( 'users.model' , 'services.model' ) ;

        foreach ( [ Schema::OWNER , Schema::AUTHOR , Schema::CONTRIBUTOR , MediaProp::PUBLISHED_BY , MediaProp::TRASHED_BY , MediaShareLinkField::VOUCHED_BY ] as $field )
        {
            $this->assertSame( Schema::_KEY  , $joins[ $field ][ AQL::KEY   ] , $field ) ;
            $this->assertSame( 'users.model' , $joins[ $field ][ AQL::MODEL ] , $field ) ;
            $this->assertSame
            (
                [ Schema::_KEY => Filter::DEFAULT , Schema::GIVEN_NAME => Filter::DEFAULT , Schema::FAMILY_NAME => Filter::DEFAULT ] ,
                $joins[ $field ][ AQL::FIELDS ] ,
                'never the email : ' . $field
            ) ;
        }
    }

    public function testAServiceIsJoinedByItsKeyWithItsName() :void
    {
        $service = mediaAccountJoins( 'users.model' , 'services.model' )[ MediaProp::SERVICE ] ;

        $this->assertSame( Schema::_KEY     , $service[ AQL::KEY   ] ) ;
        $this->assertSame( 'services.model' , $service[ AQL::MODEL ] ) ;
        $this->assertSame( [ Schema::_KEY => Filter::DEFAULT , Schema::NAME => Filter::DEFAULT ] , $service[ AQL::FIELDS ] ) ;
    }

    public function testEveryJoinOfTheFieldsHasItsDefinition() :void
    {
        $joins = [ ...mediaAccountJoins( 'users.model' , 'services.model' ) , ...mediaFolderJoins( 'folders.model' ) ] ;

        $fields =
        [
            ...mediaFields( '/medias' ) ,
            ...mediaFolderFields( '/medias/folders' ) ,
            ...mediaPropertyFields( '/medias/properties' ) ,
            ...MediaShareLinks::FIELDS ,
        ] ;

        foreach ( $fields as $name => $field )
        {
            $filter = is_array( $field ) ? ( $field[ Field::FILTER ] ?? null ) : $field ;

            if ( $filter === Filter::JOIN || $filter === Filter::JOINS )
            {
                $this->assertArrayHasKey( $name , $joins , 'a join without its definition breaks the query' ) ;
            }
        }
    }
}
