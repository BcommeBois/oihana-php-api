<?php

namespace tests\oihana\api\http ;

use oihana\api\enums\ApiReason ;
use oihana\api\enums\ApiRefusalField ;
use oihana\api\http\Refusal ;
use oihana\enums\Output ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

/**
 * Tests of {@see Refusal} : what a refused request adds to its status and its sentence.
 *
 * @package tests\oihana\api\http
 * @author  Marc Alcaraz
 */
#[CoversClass( Refusal::class )]
final class RefusalTest extends TestCase
{
    public function testTheReasonComesFirstThenTheValues() :void
    {
        $refusal = new Refusal( ApiReason::ROLE_LEVEL_TOO_HIGH , 'Too high' , [ ApiRefusalField::ACTOR_LEVEL => 50 , ApiRefusalField::ROLE_LEVEL => 100 ] ) ;

        $this->assertSame( 'Too high' , $refusal->details ) ;
        $this->assertSame
        (
            [ Output::REASON => 'role_level_too_high' , 'actor_level' => 50 , 'role_level' => 100 ] ,
            $refusal->options()
        ) ;
    }

    public function testTheValuesAreOptional() :void
    {
        $this->assertSame( [ Output::REASON => 'role_system' ] , new Refusal( ApiReason::ROLE_SYSTEM , 'No' )->options() ) ;
    }

    /**
     * No value takes the place of what every failed response holds.
     */
    public function testNoValueHidesAFieldOfTheResponse() :void
    {
        foreach ( [ Output::STATUS , Output::CODE , Output::MESSAGE , Output::DETAILS , Output::REASON ] as $field )
        {
            $this->assertFalse( ApiRefusalField::includes( $field ) , $field ) ;
        }
    }

    /**
     * A reason is written like its constant, in lower case, and two reasons never share a code.
     */
    public function testEveryReasonIsNamedAfterItsConstant() :void
    {
        $constants = ApiReason::getAll() ;

        $this->assertNotEmpty( $constants ) ;
        $this->assertSame( array_map( strtolower( ... ) , array_keys( $constants ) ) , array_values( $constants ) ) ;
    }
}
