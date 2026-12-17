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

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

use Slim\Psr7\Response as SlimResponse;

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

        foreach( [ 'answerPasswordOutcome' , 'mapZitadelOutcome' , 'isVerificationCodeError' ] as $method )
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
        $surface = $this->defaultSurface() ;
        $outcome = $surface->map
        (
            ZitadelOutput::failure( ZitadelError::HTTP_ERROR , HttpStatusCode::BAD_REQUEST )
        ) ;

        $this->assertSame( HttpStatusCode::BAD_REQUEST , $outcome[ ZitadelOutcome::CODE ] ) ;
        $this->assertSame( 'policy' , $outcome[ ZitadelOutcome::OUTCOME ] ) ;
        $this->assertSame( $surface::PASSWORD_REJECTED , $outcome[ ZitadelOutcome::MESSAGE ] ) ;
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

    /**
     * A recorded password is audited, then answered `204`.
     */
    public function testARecordedPasswordIsAuditedThenAnswered204() :void
    {
        $surface  = $this->answeringSurface() ;
        $response = $surface->answer
        (
            [ ZitadelOutcome::CODE => HttpStatusCode::NO_CONTENT , ZitadelOutcome::OUTCOME => 'success' , ZitadelOutcome::MESSAGE => null ] ,
            ZitadelOutput::success( HttpStatusCode::OK )
        ) ;

        $this->assertSame( HttpStatusCode::NO_CONTENT , $response?->getStatusCode() ) ;
        $this->assertSame( [ 'alice' , HttpStatusCode::NO_CONTENT , 'success' , HttpStatusCode::OK ] , array_slice( $surface->audits[ 0 ] , 0 , 4 ) ) ;
        $this->assertSame( [] , $surface->refusals ) ;
    }

    /**
     * A refusal is audited with the status of Zitadel, then answered with the message of the
     * outcome — or the generic one when the outcome carries none.
     */
    public function testARefusalIsAuditedThenAnsweredWithItsMessage() :void
    {
        $surface = $this->answeringSurface() ;
        $refused = ZitadelOutput::failure( ZitadelError::HTTP_ERROR , HttpStatusCode::BAD_REQUEST , (object) [ 'message' => 'too short' ] ) ;

        $surface->answer( [ ZitadelOutcome::CODE => HttpStatusCode::BAD_REQUEST , ZitadelOutcome::OUTCOME => 'policy' , ZitadelOutcome::MESSAGE => 'too short' ] , $refused ) ;
        $surface->answer( [ ZitadelOutcome::CODE => HttpStatusCode::BAD_GATEWAY , ZitadelOutcome::OUTCOME => 'other' ] , $refused ) ;

        $this->assertSame( [ HttpStatusCode::BAD_REQUEST , 'too short' , 'policy' ] , $surface->refusals[ 0 ] ) ;
        $this->assertSame( [ HttpStatusCode::BAD_GATEWAY , $surface::PASSWORD_REJECTED , 'other' ] , $surface->refusals[ 1 ] ) ;
        $this->assertSame( [ 'alice' , HttpStatusCode::BAD_REQUEST , 'policy' , HttpStatusCode::BAD_REQUEST , 'too short' ] , $surface->audits[ 0 ] ) ;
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

    /**
     * A surface that answers an outcome, recording what it audits and what it refuses.
     */
    private function answeringSurface() :object
    {
        return new class
        {
            use ZitadelOutcomeTrait ,
                ZitadelPasswordOutcomeTrait ;

            /**
             * The audits written : the user, the status, the outcome, the status and the message of Zitadel.
             *
             * @var array<int, array<int, mixed>>
             */
            public array $audits = [] ;

            /**
             * The refusals answered : the status, the details and the reason.
             *
             * @var array<int, array<int, mixed>>
             */
            public array $refusals = [] ;

            /**
             * Answers a translated outcome for the user `alice`.
             *
             * @param array<string, mixed> $mapped The translated outcome.
             * @param array<string, mixed> $result The answer of the client.
             */
            public function answer( array $mapped , array $result ) :?Response
            {
                return $this->answerPasswordOutcome( null , new SlimResponse() , 'alice' , $mapped , $result ) ;
            }

            /**
             * Records the refusal.
             */
            protected function failWithReason( ?Request $request , ?Response $response , int $code , string $details , string $reason ) :?Response
            {
                $this->refusals[] = [ $code , $details , $reason ] ;
                return $response?->withStatus( $code ) ;
            }

            /**
             * Records the audit.
             */
            protected function writeAudit( ?Request $request , string $userId , int $status , string $outcome , int $zitadelStatus = 0 , ?string $zitadelMessage = null ) :void
            {
                $this->audits[] = [ $userId , $status , $outcome , $zitadelStatus , $zitadelMessage ] ;
            }

            /**
             * No shared code is read here.
             *
             * @return array<string, string>
             */
            protected function zitadelOutcomes() :array
            {
                return [] ;
            }
        } ;
    }
}
