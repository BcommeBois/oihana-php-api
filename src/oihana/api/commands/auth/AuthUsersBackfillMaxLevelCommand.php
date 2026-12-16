<?php

namespace oihana\api\commands\auth ;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use oihana\arango\auth\traits\UserMaxLevelResolverTrait;
use oihana\arango\models\traits\ArangoTrait;
use oihana\commands\enums\ExitCode;
use oihana\commands\Kernel;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

use Throwable;

use xyz\oihana\schema\auth\User;

/**
 * Recomputes `users.maxLevel` from the current `OUTBOUND user_has_roles`
 * graph for every user document.
 *
 * Required as a one-shot safety net :
 *
 * - **First deployment** of the persistent `maxLevel` (legacy users carry
 *   no value and would read `null` until they next change roles).
 * - **After a bulk CLI operation** that bypasses the live signal layer
 *   (e.g. `auth:setup`, `auth:materialize`, raw seed reload).
 * - **Whenever an inconsistency is suspected** between the persisted
 *   value and the truth implied by the edges.
 *
 * The recompute runs as a single AQL `UPDATE` per user document, but
 * the whole operation goes through a single round-trip — every user is
 * walked, the max of their `OUTBOUND user_has_roles[*].level` is
 * computed, and the field is written back. Users with no role land at
 * `0`.
 *
 * Typical use at deploy time :
 *
 * ```shell
 * bin/console.php command:auth:users:backfill-max-level --dry-run
 * bin/console.php command:auth:users:backfill-max-level --yes
 * ```
 *
 * @package oihana\api\commands\auth
 * @author  Marc Alcaraz
 */
class AuthUsersBackfillMaxLevelCommand extends Kernel
{
    /**
     * @param string|null         $name
     * @param Container|null      $container
     * @param array<string,mixed> $init
     *
     * @throws DependencyException
     * @throws NotFoundException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function __construct( ?string $name , ?Container $container = null , array $init = [] )
    {
        parent::__construct( $name , $container , $init ) ;

        $this->initializeDatabase             ( $init , $container ) ;
        $this->initializeUserMaxLevelResolver ( $init , $container ) ;

        $this->collection = $init[ self::COLLECTION ] ?? null ;
    }

    use ArangoTrait                ,
        UserMaxLevelResolverTrait  ;

    /**
     * `$init` key carrying the Arango collection holding the users.
     */
    public const string COLLECTION = 'collection' ;

    public const string OPTION_DRY_RUN = 'dry-run' ;
    public const string OPTION_YES     = 'yes'     ;

    protected function configure() :void
    {
        $this->addOption
        (
            name        : self::OPTION_DRY_RUN ,
            mode        : InputOption::VALUE_NONE ,
            description : 'Preview how many users would be updated without writing.'
        ) ;

        $this->addOption
        (
            name        : self::OPTION_YES ,
            shortcut    : 'y' ,
            mode        : InputOption::VALUE_NONE ,
            description : 'Skip the interactive confirmation prompt.'
        ) ;
    }

    protected function execute( InputInterface $input , OutputInterface $output ) :int
    {
        [ $io , $timestamp ] = $this->startCommand( $input , $output ) ;

        $io->title( 'Backfill users.maxLevel from the user_has_roles graph' ) ;

        $dryRun = (bool) $input->getOption( self::OPTION_DRY_RUN ) ;
        $yes    = (bool) $input->getOption( self::OPTION_YES ) ;

        if( $dryRun )
        {
            $io->writeln( '  <comment>DRY RUN</comment> — no changes will be made.' ) ;
        }

        $io->newLine() ;

        if( !$this->userMaxLevelResolver )
        {
            $io->error( 'UserMaxLevelResolver is not available — is the auth feature enabled?' ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        if( !$this->collection )
        {
            $io->warning( 'No users collection configured — pass it via the `' . self::COLLECTION . '` init key.' ) ;
            return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
        }

        try
        {
            $usersCollection = $this->collection ;

            // Eligible = either no value yet, or stored value disagrees
            // with the live MAX(level) over OUTBOUND user_has_roles. The
            // disagreement branch covers users created before the field
            // was persisted plus drift introduced by past bulk seeds.
            $countQuery = '
                FOR u IN @@collection
                    LET levels  = (FOR r IN OUTBOUND u user_has_roles RETURN r.level)
                    LET current = LENGTH(levels) > 0 ? MAX(levels) : 0
                    FILTER u.' . User::MAX_LEVEL . ' == null OR u.' . User::MAX_LEVEL . ' != current
                    COLLECT WITH COUNT INTO total
                    RETURN total
            ' ;

            $countBinds = [ '@collection' => $usersCollection ] ;

            $results = $this->getDocuments( $countQuery , $countBinds , [] , true ) ;
            $count   = (int) ( $results[ 0 ] ?? 0 ) ;

            if( $count === 0 )
            {
                $io->success( 'No users require backfill — every maxLevel matches the user_has_roles graph.' ) ;
                return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
            }

            $io->writeln( "  Found <comment>$count</comment> user(s) with a stale or missing maxLevel." ) ;

            if( $dryRun )
            {
                $io->newLine() ;
                $io->success( "Dry run complete. $count user(s) would be backfilled." ) ;
                return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
            }

            if( !$yes && !$io->confirm( "Recompute maxLevel for $count user(s)?" , false ) )
            {
                $io->writeln( '  <comment>Aborted.</comment>' ) ;
                return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
            }

            // The recompute walks every user document — on a small auth
            // graph the disagreement set and the full set are equivalent
            // and one batch is simpler and safer than splitting.
            $updated = $this->userMaxLevelResolver->backfillAll() ;

            $io->newLine() ;
            $io->success( "$updated user(s) backfilled." ) ;
        }
        catch( Throwable $e )
        {
            $io->error( 'Backfill failed: ' . $e->getMessage() ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
    }
}
