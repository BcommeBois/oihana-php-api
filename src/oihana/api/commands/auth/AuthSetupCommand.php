<?php

namespace oihana\api\commands\auth ;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use oihana\commands\enums\ExitCode;
use oihana\commands\Kernel;
use oihana\memcached\traits\MemcachedInitTrait;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Symfony\Component\Console\Exception\ExceptionInterface;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use Throwable;

/**
 * Interactive orchestrator that initialises the auth system.
 *
 * Chains the sub-commands declared in the
 * `$init[ self::SUB_COMMANDS ]` map, in the order of their declaration.
 * Typical sequence :
 *
 *   1. collections             — create ArangoDB collections
 *   2. indexes                 — create indexes (TTL, persistent)
 *   3. import                  — load seed file (permissions + roles + edges)
 *   4. superadmin              — provision the bootstrap superadmin user
 *   5. syncPolicies            — rebuild Casbin policies
 *   6. zitadelSyncOAuthClients — mirror Zitadel project apps into `oauth_clients`
 *
 * Each step is identified by a semantic key constant exposed below.
 * The section header (`[i/N] …`) is computed from the size of the
 * map at runtime, so a project can add, remove, or reorder steps in
 * the DI definition without editing this class — only the
 * `self::STEP_LABELS` lookup needs an entry to display a friendly
 * label (unknown keys fall back to the key itself).
 *
 * The destructive `--reset` confirmation prompt re-uses the API
 * identifier, also injected via `$init`. `--reset` is forwarded only
 * to the `collections` step ; the other commands are idempotent.
 * After confirmation, the entire Memcached cache is flushed before
 * the first step runs so the truncated collections do not leave
 * stale entries behind in resolvers that cache database state
 * (Casbin subjects, JWKS, route cache).
 *
 * The setup stops at the first step whose sub-command fails, names it,
 * and exits with a failure : every later step builds on the ones before
 * (the superadmin on its imported role, the policies on the imported
 * roles), and running them on a broken base would only hide the first
 * error.
 * No step fails on a normal re-run — an existing superadmin, or a
 * Zitadel left unconfigured, are skipped with a success.
 *
 * The orchestrator itself owns no model dependency — every piece of
 * business logic lives in its own dedicated command, so this class
 * is a pure router.
 *
 * Usage :
 * ```shell
 * bin/console.php command:auth:setup
 * bin/console.php command:auth:setup --reset
 * ```
 *
 * @package oihana\api\commands\auth
 * @author  Marc Alcaraz
 */
class AuthSetupCommand extends Kernel
{
    /**
     * Creates a new AuthSetupCommand instance.
     *
     * @param string|null    $name
     * @param Container|null $container
     * @param array          $init
     *
     * @throws DependencyException
     * @throws NotFoundException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function __construct( ?string $name , ?Container $container = null , array $init = [] )
    {
        parent::__construct( $name , $container , $init ) ;

        $this->initializeMemcached( $init , $container ) ;

        $this->apiIdentifier = (string) ( $init[ self::API_IDENTIFIER ] ?? 'default-api' ) ;
        $this->subCommands   = (array)  ( $init[ self::SUB_COMMANDS   ] ?? []            ) ;
    }

    use MemcachedInitTrait ;

    /**
     * `$init` key carrying the API identifier used in the destructive
     * `--reset` confirmation prompt. Defaults to `'default-api'`.
     */
    public const string API_IDENTIFIER = 'apiIdentifier' ;

    /**
     * `$init` key carrying the `[ semantic step => sub-command name ]` map.
     */
    public const string SUB_COMMANDS = 'subCommands' ;

    // Semantic keys expected in the SUB_COMMANDS map. Only steps that
    // map to a configured command are executed.

    public const string STEP_COLLECTIONS                = 'collections'              ;
    public const string STEP_IMPORT                     = 'import'                   ;
    public const string STEP_INDEXES                    = 'indexes'                  ;
    public const string STEP_SUPERADMIN                 = 'superadmin'               ;
    public const string STEP_SYNC_POLICIES              = 'syncPolicies'             ;
    public const string STEP_ZITADEL_SYNC_OAUTH_CLIENTS = 'zitadelSyncOAuthClients'  ;

    /**
     * Human-readable label for each known semantic step. Used by the
     * section header printed before each sub-command. Unknown step keys
     * fall back to the key itself so a project can extend the map
     * without forking this class.
     */
    private const array STEP_LABELS =
    [
        self::STEP_COLLECTIONS                => 'Creating ArangoDB collections'        ,
        self::STEP_INDEXES                    => 'Creating indexes'                     ,
        self::STEP_IMPORT                     => 'Importing seed file'                  ,
        self::STEP_SUPERADMIN                 => 'Creating superadmin user'             ,
        self::STEP_SYNC_POLICIES              => 'Syncing Casbin policies'              ,
        self::STEP_ZITADEL_SYNC_OAUTH_CLIENTS => 'Syncing Zitadel OAuth clients'        ,
    ] ;

    public const string OPTION_FORCE = 'force' ;

    public const string OPTION_RESET = 'reset' ;

    /**
     * The API identifier used to confirm `--reset`. Hydrated from
     * `$init[ self::API_IDENTIFIER ]`.
     */
    public string $apiIdentifier = 'default-api' ;

    /**
     * Map of `[ semantic step => Symfony command name ]` populated from
     * the DI definition. Empty by default — every step short-circuits
     * silently when its key is missing.
     *
     * @var array<string, string>
     */
    public array $subCommands = [] ;

    /**
     * Configures the current command.
     */
    protected function configure() :void
    {
        $this->addOption
        (
            name        : self::OPTION_RESET ,
            mode        : InputOption::VALUE_NONE ,
            description : 'Reset all auth collections before setup (truncate existing data).'
        ) ;

        $this->addOption
        (
            name        : self::OPTION_FORCE ,
            mode        : InputOption::VALUE_NONE ,
            description : 'Forward --force to the superadmin step (provision even when the Zitadel account is disabled).'
        ) ;
    }

    /**
     * Executes the current command.
     *
     * @param InputInterface  $input
     * @param OutputInterface $output
     *
     * @return int
     *
     * @throws ExceptionInterface
     * @throws Throwable
     */
    protected function execute( InputInterface $input , OutputInterface $output ) :int
    {
        [ $io , $timestamp ] = $this->startCommand( $input , $output ) ;

        $io->title( 'Auth Setup' ) ;

        $reset = (bool) $input->getOption( self::OPTION_RESET ) ;
        $force = (bool) $input->getOption( self::OPTION_FORCE ) ;

        // ---- Confirm reset

        if( $reset && !$this->confirmReset( $io ) )
        {
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        // ---- Flush Memcached on reset

        if( $reset )
        {
            $this->flushMemcachedOnReset( $io ) ;
        }

        // ---- Steps

        $total = count( $this->subCommands ) ;
        $index = 0 ;

        foreach( $this->subCommands as $step => $commandName )
        {
            $index++ ;

            $label = self::STEP_LABELS[ $step ] ?? $step ;

            $io->section( "[$index/$total] $label" ) ;

            $args = [] ;

            if( $step === self::STEP_COLLECTIONS && $reset )
            {
                $args[ '--reset' ] = true ;
            }

            if( $step === self::STEP_SUPERADMIN && $force )
            {
                $args[ '--force' ] = true ;
            }

            $code = $this->runStep( $output , $step , $args ) ;

            if( $code !== ExitCode::SUCCESS )
            {
                $io->error
                ([
                    "[$index/$total] $label failed (exit code $code) — setup stopped." ,
                    match( true )
                    {
                        $index === $total     => 'It was the last step : fix it, then run the setup again.' ,
                        $index === $total - 1 => "Step $total did not run : fix this one, then run the setup again." ,
                        default               => 'Steps ' . ( $index + 1 ) . " to $total did not run : fix this one, then run the setup again." ,
                    } ,
                ]) ;

                return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
            }
        }

        $io->success( 'Auth setup complete!' ) ;

        return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
    }

    // =========================================================================
    // Protected
    // =========================================================================

    /**
     * Prompts the user to type the API identifier as a destructive-action
     * acknowledgement. Returns `true` when the entered value matches.
     *
     * @param SymfonyStyle $io
     *
     * @return bool
     */
    protected function confirmReset( SymfonyStyle $io ) :bool
    {
        $io->caution( 'This will DELETE all auth data (users, roles, permissions, policies).' ) ;
        $io->writeln( "  To confirm, type the API identifier: <comment>$this->apiIdentifier</comment>" ) ;
        $io->newLine() ;

        $confirmation = $io->ask( 'Confirm reset' ) ;

        if( $confirmation !== $this->apiIdentifier )
        {
            $io->error( 'Reset cancelled. Identifier does not match.' ) ;
            return false ;
        }

        $io->newLine() ;
        return true ;
    }

    /**
     * Flushes the entire Memcached cache. Called after a confirmed
     * `--reset` so the truncated collections do not leave stale entries
     * behind in resolvers that cache database state (Casbin subjects,
     * JWKS, route cache, etc.).
     *
     * Silent no-op when no Memcached client is injected — the caller
     * is then expected to run `bun flush` manually, hence the
     * fallback hint emitted on the IO stream.
     *
     * @param SymfonyStyle $io
     *
     * @return void
     */
    protected function flushMemcachedOnReset( SymfonyStyle $io ) :void
    {
        if( !$this->memcached )
        {
            $io->writeln( '  <comment>·</comment> Memcached client not available — remember to run <comment>bun flush</comment> manually.' ) ;
            return ;
        }

        $this->memcached->flush() ;

        $io->writeln( '  <info>✓</info> Memcached flushed.' ) ;
        $io->newLine() ;
    }

    /**
     * Runs the configured Symfony sub-command for the given semantic
     * step and returns its exit code. A step absent from the
     * `$subCommands` map is a no-op that succeeds — it lets a project
     * drop a phase without forking the orchestrator.
     *
     * A step that cannot run at all — the command is not attached to a
     * console application — fails : skipping it silently would let the
     * setup announce a success it never reached.
     *
     * @param OutputInterface      $output The output interface.
     * @param string               $step   The semantic step key (e.g. self::STEP_COLLECTIONS).
     * @param array<string, mixed> $args   Optional arguments forwarded to the sub-command.
     *
     * @return int The exit code of the sub-command, {@see ExitCode::SUCCESS} for an absent step.
     *
     * @throws ExceptionInterface
     */
    protected function runStep( OutputInterface $output , string $step , array $args = [] ) :int
    {
        $name = $this->subCommands[ $step ] ?? null ;

        if( !$name )
        {
            return ExitCode::SUCCESS ;
        }

        $application = $this->getApplication() ;

        if( $application === null )
        {
            return ExitCode::FAILURE ;
        }

        return $application->find( $name )->run( new ArrayInput( $args ) , $output ) ;
    }
}
