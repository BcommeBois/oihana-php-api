<?php

namespace tests\oihana\api\controllers\auth\traits;

use ReflectionClass;
use ReflectionException;

use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use oihana\api\controllers\auth\InvitationAcceptPasswordController;
use oihana\api\controllers\auth\MePasswordController;
use oihana\api\controllers\auth\PasswordResetConfirmController;
use oihana\api\controllers\auth\traits\ZitadelPasswordOutcomeTrait;
use oihana\enums\http\HttpStatusCode;
use oihana\zitadel\enums\ZitadelError;
use oihana\zitadel\enums\ZitadelOutcome;
use oihana\zitadel\enums\ZitadelOutput;
use oihana\zitadel\traits\ZitadelOutcomeTrait;

/**
 * The translation of a Zitadel answer is written once, and no surface takes it back.
 *
 * What each surface answers is pinned by its own test, end to end. What **cannot** be seen
 * from there is a surface quietly declaring a `mapZitadelOutcome()` of its own again : a
 * method written in a class wins over the one a trait brings, in silence, and the shared
 * translation would simply stop being used by that surface. Nothing would fail — the
 * surface would keep answering, with its own copy drifting away from the other two.
 *
 * So this reads the composition rather than the behaviour.
 *
 * @package tests\oihana\api\controllers\auth\traits
 * @author  Marc Alcaraz
 */
#[CoversTrait( ZitadelPasswordOutcomeTrait::class )]
final class ZitadelPasswordOutcomeTraitTest extends TestCase
{
    /**
     * The three surfaces that translate a Zitadel answer for a password.
     *
     * @return array<string, array{0:class-string}>
     */
    public static function passwordSurfaces() :array
    {
        return
        [
            'accepting an invitation' => [ InvitationAcceptPasswordController::class ] ,
            'confirming a reset'      => [ PasswordResetConfirmController::class ] ,
            '/me'                     => [ MePasswordController::class ] ,
        ] ;
    }

    /**
     * @param class-string $surface
     * @throws ReflectionException
     */
    #[DataProvider( 'passwordSurfaces' )]
    public function testTheTranslationIsTheSharedOne( string $surface ) :void
    {
        $reflection = new ReflectionClass( $surface ) ;
        $trait       = new ReflectionClass( ZitadelPasswordOutcomeTrait::class )->getFileName() ;

        foreach( [ 'mapZitadelOutcome' , 'isVerificationCodeError' ] as $method )
        {
            $this->assertTrue( $reflection->hasMethod( $method ) , sprintf( 'The surface does not compose %s().' , $method ) ) ;

            $this->assertSame
            (
                $trait ,
                $reflection->getMethod( $method )->getFileName() ,
                sprintf( 'The surface declares %s() of its own, which silently wins over the trait\'s.' , $method )
            ) ;
        }
    }

    /**
     * Every surface states the six shared outcome codes, and states them as its own.
     *
     * @param class-string $surface
     * @throws ReflectionException
     */
    #[DataProvider( 'passwordSurfaces' )]
    public function testEverySurfaceStatesItsOwnVocabulary( string $surface ) :void
    {
        $reflection = new ReflectionClass( $surface ) ;
        $method     = $reflection->getMethod( 'zitadelOutcomes' ) ;

        $this->assertSame
        (
            $surface ,
            $method->getDeclaringClass()->getName() ,
            'The vocabulary must be stated by the surface : it is the contract of its own callers.'
        ) ;

        $outcomes = $method->invoke( $reflection->newInstanceWithoutConstructor() ) ;

        $this->assertSame
        (
            [ 'success' , 'unreachable' , 'serverError' , 'unauthenticated' , 'passwordPolicy' , 'other' ] ,
            array_keys( $outcomes ) ,
            'The six shared branches each need their code, in the order the trait documents.'
        ) ;

        foreach( $outcomes as $branch => $code )
        {
            $this->assertNotSame( '' , $code , sprintf( 'The branch "%s" carries no code.' , $branch ) ) ;
        }
    }

    /**
     * 🚨 `/me` keeps the default of the 401/403 hook, and that is the whole reason the hook
     * has a default : there is no verification code on that surface, so a refusal from
     * Zitadel stays a 502. The two others override it.
     *
     * @throws ReflectionException
     */
    public function testOnlyTheTwoCodeSurfacesReadARefusalAsTheirOwn() :void
    {
        $trait = new ReflectionClass( ZitadelPasswordOutcomeTrait::class )->getFileName() ;

        foreach( [ InvitationAcceptPasswordController::class , PasswordResetConfirmController::class ] as $surface )
        {
            $this->assertNotSame
            (
                $trait ,
                new ReflectionClass( $surface )->getMethod( 'zitadelRefusalOutcome' )->getFileName() ,
                'A surface carrying a verification code must read a 401/403 as its own.'
            ) ;
        }

        $this->assertSame
        (
            $trait ,
            new ReflectionClass( MePasswordController::class )->getMethod( 'zitadelRefusalOutcome' )->getFileName() ,
            '/me must keep the default : a refusal from Zitadel is not something its caller can fix.'
        ) ;
    }

    /**
     * A surface that keeps both hooks at their default reads a bare 400 as a policy
     * violation, forwarding Zitadel's own message verbatim.
     */
    public function testWithoutItsOwnHookABadRequestIsAPolicyViolation() :void
    {
        $outcome = $this->defaultSurface()->map
        (
            ZitadelOutput::failure
            (
                ZitadelError::HTTP_ERROR ,
                HttpStatusCode::BAD_REQUEST ,
                (object) [ ZitadelOutcome::MESSAGE => 'Password is too short' ] ,
                '{"message":"Password is too short"}'
            )
        ) ;

        $this->assertSame
        (
            ZitadelOutcome::create( HttpStatusCode::BAD_REQUEST , 'policy' , 'Password is too short' ) ,
            $outcome
        ) ;
    }

    /**
     * Without any message in the body, the policy violation carries the generic one.
     */
    public function testABadRequestWithoutAMessageCarriesTheGenericOne() :void
    {
        $outcome = $this->defaultSurface()->map
        (
            ZitadelOutput::failure( ZitadelError::HTTP_ERROR , HttpStatusCode::BAD_REQUEST )
        ) ;

        $this->assertSame( HttpStatusCode::BAD_REQUEST , $outcome[ ZitadelOutcome::CODE ] ) ;
        $this->assertSame( 'policy' , $outcome[ ZitadelOutcome::OUTCOME ] ) ;
        $this->assertSame( 'Password rejected by identity provider.' , $outcome[ ZitadelOutcome::MESSAGE ] ) ;
    }

    /**
     * Without its own hook, a 401/403 stays the 502 of the service account.
     */
    public function testWithoutItsOwnHookARefusalStaysAGatewayError() :void
    {
        $outcome = $this->defaultSurface()->map
        (
            ZitadelOutput::failure( ZitadelError::HTTP_ERROR , HttpStatusCode::FORBIDDEN , null , '{"message":"denied"}' )
        ) ;

        $this->assertSame( HttpStatusCode::BAD_GATEWAY , $outcome[ ZitadelOutcome::CODE ] ) ;
        $this->assertSame( 'unauthenticated' , $outcome[ ZitadelOutcome::OUTCOME ] ) ;
    }

    // ----------------------------------------------------------------- helpers

    /**
     * A surface composing the trait and keeping the default of both hooks, its vocabulary
     * being the names of the branches.
     */
    private function defaultSurface() :object
    {
        return new class
        {
            use ZitadelOutcomeTrait ,
                ZitadelPasswordOutcomeTrait ;

            /**
             * Translates an answer of the client.
             *
             * @param array<array-key, mixed> $result The answer of the client.
             *
             * @return array{ code: int , message: ?string , outcome: string }
             */
            public function map( array $result ) :array
            {
                return $this->mapZitadelOutcome( $result ) ;
            }

            /**
             * The six shared codes, named after their branch.
             *
             * @return array<string, string>
             */
            protected function zitadelOutcomes() :array
            {
                return
                [
                    'success'         => 'success' ,
                    'unreachable'     => 'unreachable' ,
                    'serverError'     => 'serverError' ,
                    'unauthenticated' => 'unauthenticated' ,
                    'passwordPolicy'  => 'policy' ,
                    'other'           => 'other' ,
                ] ;
            }
        } ;
    }
}
