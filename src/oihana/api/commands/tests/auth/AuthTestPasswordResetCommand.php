<?php

namespace oihana\api\commands\tests\auth ;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use oihana\api\commands\tests\auth\traits\ApiClientTrait;
use oihana\api\commands\tests\auth\traits\ApiAssertionsTrait;

use oihana\commands\enums\ExitCode;
use oihana\commands\Kernel;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

use Throwable;
use org\schema\constants\Schema;
use xyz\oihana\schema\constants\Oihana;

/**
 * Integration test for the password-reset workflow (Phase 5e).
 *
 * Performs real HTTP calls against a running API to exercise:
 *
 * - POST /me/password-reset          — self-service reset (authenticated)
 * - POST /users/{id}/password-reset  — admin-forced reset (authenticated)
 * - POST /password-reset             — public "forgot my password"
 *   (anonymous, always 204, validates the opaque invariant)
 *
 * The command also triggers the public endpoint with a **random, unknown
 * email** to assert that the 204 response is produced even when no user
 * exists — the anti-enumeration invariant.
 *
 * Requires:
 * - an admin-level access token (`--token`) for the authenticated routes;
 * - a target user `_key` (`--user-key`) whose `activated` flag is `true`, of a
 *   strictly lower level than the owner of the token, or that owner;
 * - a real email address (`--email`) reachable by that user for the
 *   public happy-path test.
 *
 * Side effects: every successful call triggers a real Zitadel `sendLink`
 * email and a custom MJML confirmation email. Running the command
 * blindly floods the test user's inbox — use it sparingly.
 *
 * Usage:
 * ```shell
 * bin/console.php command:auth:test:password-reset \
 *     --token     <access_token> \
 *     --user-key  42 \
 *     --email     alice@example.com \
 *     --url       https://my-api.localhost
 * ```
 *
 * @package oihana\api\commands\tests\auth
 * @author  Marc Alcaraz
 */
class AuthTestPasswordResetCommand extends Kernel
{
    /**
     * Creates a new AuthTestPasswordResetCommand instance.
     *
     * @throws DependencyException
     * @throws NotFoundException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function __construct( ?string $name , ?Container $container = null , array $init = [] )
    {
        parent::__construct( $name , $container , $init ) ;
        $this->initializeApiClient( $init ) ;
    }

    use ApiClientTrait     ,
        ApiAssertionsTrait ;

    /**
     * Name of the `--email` option carrying the email address of the
     * activated target user — used by the public route happy path.
     */
    public const string OPTION_EMAIL = 'email' ;

    /**
     * Name of the `--user-key` option carrying the ArangoDB `_key` of the
     * activated target user.
     */
    public const string OPTION_USER_KEY = 'user-key' ;

    /**
     * Configures the current command.
     */
    protected function configure() :void
    {
        $this->configureApiClientOptions() ;
        $this->addOption( self::OPTION_USER_KEY , 'k' , InputOption::VALUE_REQUIRED , 'ArangoDB _key of the activated target user, of a lower level than yours, or yourself' ) ;
        $this->addOption( self::OPTION_EMAIL    , 'e' , InputOption::VALUE_REQUIRED , 'Email of the activated target user (for the public route)' ) ;
    }

    /**
     * Executes the current command.
     */
    protected function execute( InputInterface $input , OutputInterface $output ) :int
    {
        [ $io , $timestamp ] = $this->startCommand( $input , $output ) ;

        $io->title( 'Password-reset workflow integration test (Phase 5e)' ) ;

        $authed = $this->buildApiClient( $input , $io ) ;

        if( $authed === null )
        {
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        $userKey = $input->getOption( self::OPTION_USER_KEY ) ;
        $email   = $input->getOption( self::OPTION_EMAIL    ) ;

        if( !is_string( $userKey ) || $userKey === '' || !is_string( $email ) || $email === '' )
        {
            $io->error( 'Missing required options: --user-key, --email.' ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        $anon = $this->buildAnonClient( (string) $this->resolvedBaseUrl ) ;

        $io->writeln( "  User _key: <comment>$userKey</comment>" ) ;
        $io->writeln( "  Email:     <comment>$email</comment>" ) ;
        $io->warning( 'This command triggers REAL reset emails — the target inbox will receive messages.' ) ;

        $errors = 0 ;
        $passed = 0 ;

        try
        {
            // ---------------------------------------------------------------
            // Step 0 — Confirm the target user is activated
            // ---------------------------------------------------------------

            $io->section( 'Step 0 — Verify target user' ) ;

            $user = $this->apiGet( $authed , "/users/$userKey" ) ;

            if( !$user )
            {
                $io->error( "User $userKey not found." ) ;
                return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
            }

            [ $passed , $errors ] = $this->check
            (
                $io ,
                ( $user[ Oihana::ACTIVATED ] ?? false ) === true ,
                'Target user has activated=true' ,
                $passed , $errors
            ) ;

            // ---------------------------------------------------------------
            // Step 1 — POST /me/password-reset
            // ---------------------------------------------------------------

            $io->section( 'Step 1 — Self-service (POST /me/password-reset)' ) ;

            $meStatus = $this->apiPostStatus( $authed , '/me/password-reset' , [] ) ;
            [ $passed , $errors ] = $this->check
            (
                $io ,
                $meStatus === 204 ,
                "POST /me/password-reset → expected 204, got $meStatus" ,
                $passed , $errors
            ) ;

            // ---------------------------------------------------------------
            // Step 2 — POST /users/{id}/password-reset
            // ---------------------------------------------------------------

            $io->section( 'Step 2 — Admin-triggered (POST /users/{id}/password-reset)' ) ;

            $adminStatus = $this->apiPostStatus( $authed , "/users/$userKey/password-reset" , [] ) ;
            [ $passed , $errors ] = $this->check
            (
                $io ,
                $adminStatus === 204 ,
                "POST /users/$userKey/password-reset → expected 204, got $adminStatus" ,
                $passed , $errors
            ) ;

            // ---------------------------------------------------------------
            // Step 3 — POST /password-reset (public, happy path)
            // ---------------------------------------------------------------

            $io->section( 'Step 3 — Public (POST /password-reset with known email)' ) ;

            $publicStatus = $this->apiPostStatus( $anon , '/password-reset' , [ Schema::EMAIL => $email ] ) ;
            [ $passed , $errors ] = $this->check
            (
                $io ,
                $publicStatus === 204 ,
                "POST /password-reset (known email) → expected 204, got $publicStatus" ,
                $passed , $errors
            ) ;

            // ---------------------------------------------------------------
            // Step 4 — POST /password-reset with unknown email (anti-enumeration)
            // ---------------------------------------------------------------

            $io->section( 'Step 4 — Public (POST /password-reset with unknown email)' ) ;

            $ghostEmail  = 'ghost_' . bin2hex( random_bytes( 4 ) ) . '@example.invalid' ;
            $ghostStatus = $this->apiPostStatus( $anon , '/password-reset' , [ Schema::EMAIL => $ghostEmail ] ) ;
            [ $passed , $errors ] = $this->check
            (
                $io ,
                $ghostStatus === 204 ,
                "POST /password-reset (unknown email) → expected 204 (opaque), got $ghostStatus" ,
                $passed , $errors
            ) ;

            // ---------------------------------------------------------------
            // Step 5 — POST /password-reset with no body at all
            // ---------------------------------------------------------------

            $io->section( 'Step 5 — Public (POST /password-reset with empty body)' ) ;

            $emptyStatus = $this->apiPostStatus( $anon , '/password-reset' , [] ) ;
            [ $passed , $errors ] = $this->check
            (
                $io ,
                $emptyStatus === 204 ,
                "POST /password-reset (empty body) → expected 204 (opaque), got $emptyStatus" ,
                $passed , $errors
            ) ;
        }
        catch( Throwable $e )
        {
            $io->error( 'Unexpected error: ' . $e->getMessage() ) ;
            $errors++ ;
        }

        $io->writeln( '' ) ;

        if( $errors === 0 )
        {
            $io->success( "All $passed assertions passed." ) ;
        }
        else
        {
            $io->warning( "$passed passed, $errors failed." ) ;
        }

        return $this->endCommand( $input , $output , $errors === 0 ? ExitCode::SUCCESS : ExitCode::FAILURE , $timestamp ) ;
    }

}
