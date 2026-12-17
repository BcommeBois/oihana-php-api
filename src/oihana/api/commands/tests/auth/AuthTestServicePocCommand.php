<?php

namespace oihana\api\commands\tests\auth ;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use GuzzleHttp\Client;

use oihana\commands\enums\ExitCode;
use oihana\commands\Kernel;
use oihana\enums\http\AuthScheme;
use oihana\enums\http\GuzzleOption;
use oihana\enums\http\HttpHeader;
use oihana\enums\http\HttpMethod;
use oihana\enums\jwt\JwtClaim;
use oihana\files\enums\FileMimeType;
use oihana\m2m\exceptions\IdentityProviderUnavailableException;
use oihana\m2m\exceptions\M2MException;
use oihana\m2m\M2MApiClient;
use oihana\zitadel\enums\ZitadelScope;
use oihana\zitadel\traits\ZitadelClientTrait;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use Throwable;

use xyz\oihana\schema\auth\Keyfile;
use xyz\oihana\schema\constants\auth\KeyfileType;

use function oihana\auth\jwt\helpers\decodeJwtClaims;

/**
 * Phase 0 PoC for the M2M Service Account refactor (project
 * `services` chantier, validated 2026-05-06).
 *
 * Provisions an ephemeral Zitadel Service Account from scratch
 * and proves the full chain works end-to-end :
 *
 *  1. Creates a Machine User (`POST /v2/users/machine`).
 *  2. Creates an Application Key on it
 *     (`POST /management/v1/users/{userId}/keys`) → keyfile.
 *  3. Grants the Machine User on the project with empty
 *     `roleKeys` (`POST /management/v1/users/{userId}/grants`)
 *     so the eventual access token carries the project id in
 *     the `aud` claim.
 *  4. Builds a {@see M2MApiClient} from the enriched keyfile and
 *     acquires a real `client_credentials` access token via JWT
 *     bearer assertion at `/oauth/v2/token`.
 *  5. Decodes the access token and verifies that `iss`, `aud`
 *     and `sub` are well-formed for the API middleware
 *     ({@see CheckJwtAuthentication}).
 *  6. Hits the API once with the access token to confirm the
 *     middleware no longer rejects with `Invalid token issuer`
 *     or `Invalid token audience` — anything else (200, 401 with
 *     a different reason, 403, 404) is a positive PoC outcome :
 *     the JWT structurally passes upstream of any session /
 *     Casbin check.
 *
 * The command always runs a best-effort cleanup that deletes
 * the Machine User on Zitadel (cascades to keys + grants).
 *
 * Once this PoC is green, Phase 1 starts (clone of the
 * `applications` controllers / DI / routes into `services` with
 * the same Service Account flow wired up cleanly).
 *
 * Usage :
 *
 * ```bash
 * bun auth:test:service:poc
 * ```
 *
 * @package oihana\api\commands\tests\auth
 * @author  Marc Alcaraz
 */
class AuthTestServicePocCommand extends Kernel
{
    /**
     * @param ?string              $name      The command name.
     * @param ?Container           $container The DI container.
     * @param array<string, mixed> $init      Init array. Recognized
     *                                         keys : {@see self::API_BASE_URL},
     *                                         {@see self::ZITADEL_CLIENT},
     *                                         {@see self::ZITADEL_ISSUER},
     *                                         {@see self::ZITADEL_PROJECT_ID}.
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     */
    public function __construct( ?string $name , ?Container $container = null , array $init = [] )
    {
        parent::__construct( $name , $container , $init ) ;

        $this->initializeZitadelClient( $init , $container ) ;

        $issuer    = $init[ self::ZITADEL_ISSUER     ] ?? null ;
        $projectId = $init[ self::ZITADEL_PROJECT_ID ] ?? null ;
        $apiBase   = $init[ self::API_BASE_URL       ] ?? null ;

        $this->zitadelIssuer    = is_string( $issuer    ) && $issuer    !== '' ? rtrim( $issuer , '/' ) : null ;
        $this->zitadelProjectId = is_string( $projectId ) && $projectId !== '' ? $projectId             : null ;
        $this->apiBaseUrl       = is_string( $apiBase   ) && $apiBase   !== '' ? rtrim( $apiBase , '/' ) : null ;
    }

    use ZitadelClientTrait ;

    /**
     * Init key for the API base URL injected by the DI container.
     */
    public const string API_BASE_URL = 'apiBaseUrl' ;

    /**
     * Stable prefix for every Zitadel artefact created by the PoC.
     * Useful for manual sweeps in the Zitadel console after a hard
     * crash that escaped the in-command cleanup.
     */
    public const string TEST_PREFIX = '__poc_svc_' ;

    /**
     * Init key for the Zitadel issuer URL.
     */
    public const string ZITADEL_ISSUER = 'zitadelIssuer' ;

    /**
     * Init key for the Zitadel project id used as `aud` of the
     * eventual access token.
     */
    public const string ZITADEL_PROJECT_ID = 'zitadelProjectId' ;

    /**
     * Resolved API base URL (e.g. `https://api.example.com`).
     */
    protected ?string $apiBaseUrl = null ;

    /**
     * Resolved Zitadel issuer URL (e.g. `https://example.zitadel.cloud`).
     */
    protected ?string $zitadelIssuer = null ;

    /**
     * Resolved Zitadel project id used as the `aud` of the
     * eventual access token.
     */
    protected ?string $zitadelProjectId = null ;

    protected function execute( InputInterface $input , OutputInterface $output ) :int
    {
        [ $io , $timestamp ] = $this->startCommand( $input , $output ) ;

        $io->title( 'Phase 0 PoC — Zitadel Service Account ↔ M2M JWT bearer' ) ;

        if
        (
               !$this->zitadelClient
            || !$this->zitadelIssuer
            || !$this->zitadelProjectId
            || !$this->apiBaseUrl
        )
        {
            $io->error
            ([
                'PoC cannot run — at least one dependency is missing :' ,
                '  Zitadel client : ' . ( $this->zitadelClient    ? 'OK' : 'MISSING' ) ,
                '  Zitadel issuer : ' . ( $this->zitadelIssuer    ?? 'MISSING' ) ,
                '  Zitadel project id : ' . ( $this->zitadelProjectId ?? 'MISSING' ) ,
                '  API base URL : '  . ( $this->apiBaseUrl       ?? 'MISSING' ) ,
            ]) ;

            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        $io->writeln( '  Zitadel: <comment>' . $this->zitadelIssuer    . '</comment>' ) ;
        $io->writeln( '  Project: <comment>' . $this->zitadelProjectId . '</comment>' ) ;
        $io->writeln( '  API:     <comment>' . $this->apiBaseUrl       . '</comment>' ) ;
        $io->writeln( '' ) ;

        $userId = null ;
        $errors = 0 ;
        $passed = 0 ;

        try
        {
            // -------- Step 1 — Create Machine User
            $io->section( 'Step 1 — POST /v2/users/new (machine) → Service Account' ) ;
            $suffix   = bin2hex( random_bytes( 4 ) ) ;
            $userName = self::TEST_PREFIX . $suffix ;
            $machine  = $this->zitadelClient->createMachineUser( $userName , 'PoC Service ' . $suffix ) ;

            if( !$machine || empty( $machine->userId ) )
            {
                $this->reportZitadelFailure( $io , 'Step 1 — Machine User creation rejected by Zitadel.' ) ;
                return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
            }

            $userId = (string) $machine->userId ;
            $passed++ ;
            $io->writeln( "  <info>✓</info> Machine User created : userId=<comment>$userId</comment>" ) ;

            // -------- Step 2 — Create Application Key
            $io->section( 'Step 2 — POST /management/v1/users/{userId}/keys → keyfile' ) ;
            $keyResult = $this->zitadelClient->createUserKey( $userId ) ;

            if( !$keyResult || empty( $keyResult->keyfile ) )
            {
                $this->reportZitadelFailure( $io , 'Step 2 — Application Key creation rejected by Zitadel.' ) ;
                $errors++ ;
                return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
            }

            $keyfile = $keyResult->keyfile ;
            $passed++ ;
            $io->writeln( '  <info>✓</info> Keyfile native fields :' ) ;
            $io->writeln( '    type   = <comment>' . ( $keyfile[ Keyfile::TYPE    ] ?? '?' ) . '</comment>' ) ;
            $io->writeln( '    keyId  = <comment>' . ( $keyfile[ Keyfile::KEY_ID  ] ?? '?' ) . '</comment>' ) ;
            $io->writeln( '    userId = <comment>' . ( $keyfile[ Keyfile::USER_ID ] ?? '?' ) . '</comment>' ) ;

            if( ( $keyfile[ Keyfile::TYPE ] ?? null ) !== KeyfileType::SERVICE_ACCOUNT )
            {
                $io->warning
                (
                    'Unexpected keyfile type — expected `' . KeyfileType::SERVICE_ACCOUNT
                    . '`, got `' . ( $keyfile[ Keyfile::TYPE ] ?? 'null' ) . '`. '
                    . 'Continuing — the M2M flow may still work.'
                ) ;
            }

            // -------- Step 3 — Grant on project (audience-only)
            $io->section( 'Step 3 — POST /management/v1/users/{userId}/grants → project audience' ) ;
            $grant = $this->zitadelClient->grantUserOnProject( $userId , $this->zitadelProjectId ) ;

            if( !$grant || empty( $grant->userGrantId ) )
            {
                $this->reportZitadelFailure( $io , 'Step 3 — Project grant rejected by Zitadel.' ) ;
                $errors++ ;
                return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
            }

            $passed++ ;
            $io->writeln( "  <info>✓</info> Grant created : userGrantId=<comment>$grant->userGrantId</comment>" ) ;

            // -------- Step 4 — Build M2MApiClient + getToken
            $io->section( 'Step 4 — JWT bearer assertion → access token' ) ;

            $scope = ZitadelScope::compose
            (
                ZitadelScope::OPENID ,
                ZitadelScope::PROFILE ,
                ZitadelScope::projectAudience( $this->zitadelProjectId ) ,
            ) ;

            $enrichedKeyfile = array_merge( $keyfile ,
            [
                Keyfile::ISSUER       => $this->zitadelIssuer    ,
                Keyfile::API_BASE_URL => $this->apiBaseUrl       ,
                Keyfile::AUDIENCE     => $this->zitadelProjectId ,
                Keyfile::SCOPE        => $scope                  ,
            ]) ;

            // Local valet TLS certificates are typically not in
            // the cURL trust store — disable SSL verification for
            // the PoC. Production code must pass a properly
            // configured Guzzle client with `verify => true`.
            $insecureHttp = new Client
            ([
                GuzzleOption::HTTP_ERRORS => false ,
                GuzzleOption::VERIFY      => false ,
                GuzzleOption::TIMEOUT     => 15 ,
            ]) ;

            $m2m = new M2MApiClient( $enrichedKeyfile , http : $insecureHttp ) ;

            try
            {
                $token = $m2m->getToken() ;
            }
            catch( M2MException $e )
            {
                $io->error
                (
                    ( $e instanceof IdentityProviderUnavailableException ? 'Token endpoint could not be reached : ' : 'Token endpoint refused the JWT bearer assertion : ' )
                    . $e->getMessage()
                ) ;
                $errors++ ;
                return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
            }

            $passed++ ;
            $io->writeln( '  <info>✓</info> Access token acquired (' . strlen( $token ) . ' chars)' ) ;

            // -------- Step 5 — Decode token, inspect claims
            $io->section( 'Step 5 — decode token, inspect claims' ) ;
            $claims = decodeJwtClaims( $token ) ;

            if( !is_array( $claims ) )
            {
                $io->error( 'Access token is not a well-formed JWT (3 base64 segments expected).' ) ;
                $errors++ ;
            }
            else
            {
                $iss = is_string( $claims[ JwtClaim::ISS ] ?? null ) ? $claims[ JwtClaim::ISS ] : '' ;
                $aud = $claims[ JwtClaim::AUD ] ?? [] ;
                $sub = is_string( $claims[ JwtClaim::SUB ] ?? null ) ? $claims[ JwtClaim::SUB ] : '' ;

                $audList   = is_array( $aud ) ? $aud : [ $aud ] ;
                $audOk     = in_array( $this->zitadelProjectId , $audList , true ) ;
                $issOk     = $iss === $this->zitadelIssuer ;
                $subOk     = $sub === $userId ;

                $io->writeln( '  iss = <comment>' . $iss . '</comment> ' . ( $issOk ? '<info>✓</info>' : '<error>✗</error>' ) ) ;
                $io->writeln( '  aud = <comment>' . implode( ',' , array_map( 'strval' , $audList ) ) . '</comment> ' . ( $audOk ? '<info>✓</info>' : '<error>✗</error>' ) ) ;
                $io->writeln( '  sub = <comment>' . $sub . '</comment> ' . ( $subOk ? '<info>✓</info>' : '<error>✗</error>' ) ) ;

                if( $issOk && $audOk && $subOk )
                {
                    $passed++ ;
                }
                else
                {
                    $errors++ ;
                }
            }

            // -------- Step 6 — Hit the API
            $io->section( 'Step 6 — hit the API with the M2M Bearer' ) ;
            $apiPath  = '/permissions?limit=1' ;
            $response = $insecureHttp->request( HttpMethod::GET , $this->apiBaseUrl . $apiPath ,
            [
                GuzzleOption::HEADERS =>
                [
                    HttpHeader::AUTHORIZATION => AuthScheme::prefix( AuthScheme::BEARER ) . $token ,
                    HttpHeader::ACCEPT        => FileMimeType::JSON ,
                ] ,
            ]) ;

            $status = $response->getStatusCode() ;
            $body   = (string) $response->getBody() ;
            $bodyExcerpt = substr( $body , 0 , 240 ) ;

            $io->writeln( "  GET <comment>$apiPath</comment> → HTTP <comment>$status</comment>" ) ;
            $io->writeln( '  body : <comment>' . $bodyExcerpt . '</comment>' ) ;

            $jwtRejected = $status === 401
                && (
                       str_contains( $body , 'Invalid token issuer' )
                    || str_contains( $body , 'Invalid token audience' )
                ) ;

            if( $jwtRejected )
            {
                $io->error
                (
                    'JWT was rejected upstream by the API middleware (issuer / audience mismatch). '
                    . 'PoC FAILED — investigate config alignment between Zitadel and the API.'
                ) ;
                $errors++ ;
            }
            else
            {
                $passed++ ;
                $io->writeln( '  <info>✓</info> Middleware accepted the JWT (HTTP ' . $status . ' is not a JWT-level rejection).' ) ;
            }
        }
        catch( Throwable $e )
        {
            $io->error( 'Unexpected error : ' . $e->getMessage() ) ;
            $errors++ ;
        }
        finally
        {
            // Cleanup runs no matter what — we never want to leave a
            // Service Account behind on Zitadel.
            if( is_string( $userId ) )
            {
                $io->section( 'Cleanup — DELETE Machine User' ) ;
                $deleted = $this->zitadelClient->deleteServiceAccount( $userId ) ;

                if( $deleted )
                {
                    $io->writeln( "  <info>✓</info> Machine User <comment>$userId</comment> deleted." ) ;
                }
                else
                {
                    $io->warning( "Failed to delete Machine User $userId — sweep manually in the Zitadel console (filter on `" . self::TEST_PREFIX . "`)." ) ;
                }
            }
        }

        $io->writeln( '' ) ;

        if( $errors === 0 )
        {
            $io->success( "PoC PASSED — Service Account pattern is functional ($passed steps green)." ) ;
            return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
        }

        $io->warning( "PoC FAILED — $passed steps green, $errors error(s)." ) ;
        return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
    }

    /**
     * Surfaces the precise Zitadel-side error captured by the
     * service trait so the operator never has to grep logs to
     * understand why a step failed.
     */
    private function reportZitadelFailure( SymfonyStyle $io , string $headline ) :void
    {
        $status = $this->zitadelClient?->getLastServiceErrorStatus() ?? 0 ;
        $body   = $this->zitadelClient?->getLastServiceErrorBody() ;

        $io->error
        ([
            $headline ,
            'Zitadel HTTP status : ' . ( $status > 0 ? (string) $status : 'unknown (transport failure)' ) ,
            'Zitadel response : ' . ( is_string( $body ) && $body !== '' ? substr( $body , 0 , 600 ) : '<empty>' ) ,
        ]) ;
    }

}
