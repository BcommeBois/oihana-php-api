<?php

namespace oihana\api\commands\auth ;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use oihana\arango\auth\traits\models\SessionsModelTrait;
use oihana\arango\db\enums\AQL;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\commands\enums\ExitCode;
use oihana\commands\Kernel;

use oihana\zitadel\ZitadelClient;

use oihana\zitadel\exceptions\ZitadelRequestException;
use oihana\zitadel\OAuthClientResolver;
use oihana\zitadel\traits\ZitadelClientTrait;

use org\iso\Iso8601Format;
use org\schema\constants\Schema;

use xyz\oihana\schema\auth\OAuthClient;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

use function oihana\core\container\resolveDependency;

/**
 * Synchronizes the local `oauth_clients` collection with the Zitadel project apps.
 *
 * Reads every application registered in the Zitadel project, upserts the corresponding
 * row in `oauth_clients` (clientId, name, description, active, appId) and — optionally —
 * backfills `Session.name` for every session whose clientId is now resolvable.
 *
 * The backfill pass is useful right after deploying the `Session.name` feature, since
 * sessions created before that change have no `name`. It can also be re-run safely
 * whenever an app is renamed on the Zitadel side, to propagate the new label to the
 * already-stored sessions without waiting for their next refresh.
 *
 * A listing Zitadel refuses ends the command in failure before any write : the local
 * rows are neither synchronized nor deactivated. A failed deactivation or backfill pass
 * is reported and the command still succeeds, so it can close `auth:materialize`.
 *
 * Usage:
 * ```shell
 * bin/console.php command:auth:zitadel:sync:oauth-clients
 * bin/console.php command:auth:zitadel:sync:oauth-clients --backfill-sessions
 * ```
 *
 * @package oihana\api\commands\auth
 * @author  Marc Alcaraz
 */
class AuthZitadelSyncOAuthClientsCommand extends Kernel
{
    use SessionsModelTrait ,
        ZitadelClientTrait ;

    /**
     * Creates a new AuthZitadelSyncOAuthClientsCommand instance.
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

        $this->oauthClientsModel = resolveDependency( $init[ self::MODEL_OAUTH_CLIENTS ] ?? null , $container ) ;
        $this->resolver          = resolveDependency( $init[ self::RESOLVER            ] ?? null , $container ) ;

        $this->initializeSessionsModel ( $init , $container )
             ->initializeZitadelClient ( $init , $container ) ;
    }

    public const string MODEL_OAUTH_CLIENTS = 'oauthClientsModel' ;
    public const string OPTION_BACKFILL     = 'backfill-sessions' ;
    public const string RESOLVER            = 'resolver' ;

    protected ?Documents            $oauthClientsModel = null ;
    protected ?OAuthClientResolver  $resolver          = null ;

    /**
     * Configures the current command.
     */
    protected function configure() :void
    {
        $this->addOption
        (
            name        : self::OPTION_BACKFILL ,
            mode        : InputOption::VALUE_NONE ,
            description : 'Also update Session.name for every existing session whose clientId is now resolvable.'
        ) ;
    }

    /**
     * Executes the current command.
     */
    protected function execute( InputInterface $input , OutputInterface $output ) :int
    {
        [ $io , $timestamp ] = $this->startCommand( $input , $output ) ;

        $io->title( 'Auth Zitadel Sync Apps' ) ;

        if( !$this->zitadelClient )
        {
            // Not a hard failure: allows the command to stay in a bun auth:materialize
            // chain even on setups where Zitadel is not configured yet.
            $io->writeln( '  <comment>·</comment> ZitadelClient is not configured — skipping sync.' ) ;
            return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
        }

        if( !$this->oauthClientsModel || !$this->resolver )
        {
            $io->error( 'OAuth clients model or resolver is not available.' ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        try
        {
            [ $nameByClientId , $seenClientIds ] = $this->syncApps( $io ) ;
        }
        catch( ZitadelRequestException $e )
        {
            $io->error( 'Zitadel refused the listing of the applications — nothing synchronized, nothing deactivated : ' . $e->getMessage() ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        $this->deactivateMissing( $io , $seenClientIds ) ;

        if( $input->getOption( self::OPTION_BACKFILL ) )
        {
            $this->backfillSessions( $io , $nameByClientId ) ;
        }

        $io->success( 'Zitadel apps synchronized!' ) ;

        return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
    }

    // =========================================================================
    // Protected
    // =========================================================================

    /**
     * Updates `Session.name` on every active session whose clientId maps to
     * a known `oauth_clients` document with a non-empty name.
     *
     * @param SymfonyStyle $io
     * @param array<string, string>                         $nameByClientId Map resolved during syncApps().
     *
     * @return void
     */
    protected function backfillSessions( SymfonyStyle $io , array $nameByClientId ) :void
    {
        $io->section( 'Backfilling Session.name' ) ;

        if( !$this->sessionsModel )
        {
            $io->writeln( '  <comment>·</comment> Sessions model unavailable, skipping backfill' ) ;
            return ;
        }

        if( empty( $nameByClientId ) )
        {
            $io->writeln( '  <comment>·</comment> No resolvable app name, skipping backfill' ) ;
            return ;
        }

        $updated = 0 ;
        $skipped = 0 ;

        try
        {
            $sessions = $this->sessionsModel->list([ AQL::LIMIT => 0 ]) ?? [] ;

            foreach( $sessions as $session )
            {
                $clientId = $session->clientId ?? null ;

                if( !$clientId || !isset( $nameByClientId[ $clientId ] ) )
                {
                    $skipped++ ;
                    continue ;
                }

                $expected = $nameByClientId[ $clientId ] ;
                $current  = $session->name ?? null ;

                if( $current === $expected )
                {
                    $skipped++ ;
                    continue ;
                }

                $this->sessionsModel->update
                ([
                    Arango::KEY   => Schema::_KEY ,
                    Arango::VALUE => $session->_key ,
                    Arango::DOC   =>
                    [
                        Schema::NAME     => $expected ,
                        Schema::MODIFIED => gmdate( Iso8601Format::DATE_TIME_ZULU ) ,
                    ] ,
                ]) ;

                $updated++ ;
            }
        }
        catch( Throwable $e )
        {
            $io->writeln( "  <error>✗</error> Backfill failed: " . $e->getMessage() ) ;
            return ;
        }

        $io->writeln( "  <info>✓</info> Updated <comment>$updated</comment> session(s), skipped <comment>$skipped</comment>" ) ;
    }

    /**
     * Fetches the Zitadel project apps and upserts each row into `oauth_clients`.
     *
     * @param SymfonyStyle $io
     *
     * @return array{0: array<string, string>, 1: array<string, true>}
     *         Tuple `[ nameByClientId , seenClientIds ]`. The first map feeds
     *         the session backfill step; the second is used to deactivate
     *         local rows whose clientId is no longer returned by Zitadel.
     *
     * @throws ZitadelRequestException When Zitadel refuses the listing.
     */
    protected function syncApps( SymfonyStyle $io ) :array
    {
        $io->section( 'Syncing oauth_clients from Zitadel' ) ;

        $apps  = $this->zitadelClient->searchApplications() ;
        $count = 0 ;
        $names = [] ;
        $seen  = [] ;

        if( empty( $apps ) )
        {
            $io->writeln( '  <comment>·</comment> No application returned by Zitadel' ) ;
            return [ $names , $seen ] ;
        }

        foreach( $apps as $app )
        {
            $oidcClientId = $app->oidcConfig->clientId ?? null ;
            $apiClientId  = $app->apiConfig->clientId  ?? null ;
            $clientId     = $oidcClientId ?? $apiClientId ;

            if( !$clientId )
            {
                continue ;
            }

            $normalized = (object)
            [
                OAuthClient::APP_ID    => $app->id   ?? null ,
                OAuthClient::CLIENT_ID => $clientId ,
                Schema::NAME           => $app->name ?? null ,
                Schema::DESCRIPTION    => null ,
                Schema::ACTIVE         => ( $app->state ?? null ) === ZitadelClient::APP_STATE_ACTIVE ,
            ] ;

            $this->resolver->upsertLocal( $normalized ) ;
            $this->resolver->forget( $clientId ) ;

            $seen[ $clientId ] = true ;

            if( !empty( $normalized->name ) )
            {
                $names[ $clientId ] = $normalized->name ;
            }

            $io->writeln( "  <info>✓</info> Synced <comment>$normalized->name</comment> ($clientId)" ) ;

            $count++ ;
        }

        $io->writeln( "  <info>✓</info> <comment>$count</comment> app(s) synced" ) ;

        return [ $names , $seen ] ;
    }

    /**
     * Marks local `oauth_clients` rows whose clientId is no longer returned
     * by the Zitadel `_search` endpoint as `active=false`.
     *
     * Runs as a soft-delete: the row is kept so historical sessions still
     * resolve to a human-readable name, but the UI can filter it out and
     * `OAuthClientResolver` skips its negative-cache path. A listing Zitadel
     * refuses never reaches this pass ; when Zitadel returns an empty app
     * list, deactivation is still **skipped** — an empty project is far
     * likelier a misconfiguration than every client gone, and flipping every
     * local flag would be the costlier mistake.
     *
     * @param SymfonyStyle          $io
     * @param array<string, true>   $seenClientIds Map of clientIds returned by Zitadel during {@see self::syncApps()}.
     *
     * @return void
     */
    protected function deactivateMissing( SymfonyStyle $io , array $seenClientIds ) :void
    {
        $io->section( 'Deactivating stale oauth_clients' ) ;

        if( empty( $seenClientIds ) )
        {
            $io->writeln( '  <comment>·</comment> Zitadel returned no app, skipping deactivation to avoid mass flip' ) ;
            return ;
        }

        $deactivated = 0 ;

        try
        {
            $rows = $this->oauthClientsModel->list([ AQL::LIMIT => 0 ]) ?? [] ;

            foreach( $rows as $row )
            {
                $clientId = $row->clientId ?? null ;

                if( !$clientId || isset( $seenClientIds[ $clientId ] ) )
                {
                    continue ;
                }

                if( ( $row->active ?? false ) === false )
                {
                    continue ;
                }

                $this->oauthClientsModel->update
                ([
                    Arango::KEY   => Schema::_KEY ,
                    Arango::VALUE => $row->_key ,
                    Arango::DOC   =>
                    [
                        Schema::ACTIVE   => false ,
                        Schema::MODIFIED => gmdate( Iso8601Format::DATE_TIME_ZULU ) ,
                    ] ,
                ]) ;

                $this->resolver->forget( $clientId ) ;

                $io->writeln( "  <info>✓</info> Deactivated <comment>$row->name</comment> ($clientId)" ) ;

                $deactivated++ ;
            }
        }
        catch( Throwable $e )
        {
            $io->writeln( "  <error>✗</error> Deactivation pass failed: " . $e->getMessage() ) ;
            return ;
        }

        $io->writeln( "  <info>✓</info> <comment>$deactivated</comment> row(s) deactivated" ) ;
    }
}
