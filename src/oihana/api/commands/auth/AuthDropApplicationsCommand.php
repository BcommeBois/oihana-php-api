<?php

namespace oihana\api\commands\auth ;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use oihana\arango\enums\Arango;
use oihana\arango\models\traits\ArangoTrait;
use oihana\commands\enums\ExitCode;
use oihana\commands\Kernel;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use Throwable;
use org\schema\constants\Schema;
use xyz\oihana\schema\constants\Oihana;

/**
 * Drops every Arango residue of the legacy `applications/*` surface
 * (removed during Phase 6 of the services chantier, May 2026).
 *
 * Self-contained: relies only on raw AQL + collection helpers, so it
 * keeps working after the related PHP code (controllers, models,
 * Casbin sync branches) has been deleted.
 *
 * Three layers are cleaned, in this order so each step keeps the
 * database consistent:
 *
 * 1. **rbac sweep on objects** — every `rbac` policy whose `v2`
 *    references a legacy applications route is removed
 *    (`/applications`, `/applications/*`, `/me/applications`,
 *    `/me/applications/*`, `/users/{id}/applications`,
 *    `/policies/{id}/applications`).
 *
 * 2. **rbac sweep on subjects** — every `rbac` policy whose `v0`
 *    matches a Zitadel `identifier` still living in the
 *    `applications` collection (M2M materialisations) is removed.
 *    Skipped when the `applications` collection is already gone.
 *
 * 3. **Collections drop** — the four collections are dropped in
 *    dependency order: edges first
 *    (`application_has_permissions`, `application_has_policies`,
 *    `api_has_applications`), document last (`applications`).
 *
 * Dry-run by default. Pass `--force` to actually issue the cleanup.
 *
 * Usage:
 * ```shell
 * bin/console.php command:auth:drop:applications           # dry-run
 * bin/console.php command:auth:drop:applications --force   # actually drop
 * ```
 *
 * Idempotent: rbac rows and collections that no longer exist are
 * silently skipped. Run once per environment after the Phase 6 code
 * is deployed; subsequent runs become no-ops.
 *
 * @package oihana\api\commands\auth
 * @author  Marc Alcaraz
 */
class AuthDropApplicationsCommand extends Kernel
{
    use ArangoTrait ;

    public const string OPTION_FORCE = 'force' ;

    /**
     * The collections of the former applications the command drops — the edges first, the
     * documents last —, and the collection of the Casbin rules it sweeps.
     */
    private const string COLLECTION_API_HAS_APPLICATIONS        = 'api_has_applications'        ;
    private const string COLLECTION_APPLICATION_HAS_PERMISSIONS = 'application_has_permissions' ;
    private const string COLLECTION_APPLICATION_HAS_POLICIES    = 'application_has_policies'    ;
    private const string COLLECTION_APPLICATIONS                = 'applications'                ;
    private const string COLLECTION_RBAC                        = 'rbac'                        ;

    /**
     * Creates a new AuthDropApplicationsCommand instance.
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

        $this->initializeDatabase( $init , $container ) ;
    }

    /**
     * Configures the current command.
     */
    protected function configure() :void
    {
        $this->addOption
        (
            name        : self::OPTION_FORCE ,
            mode        : InputOption::VALUE_NONE ,
            description : 'Actually purge rbac rows + drop applications collections (without this flag the command runs in dry mode).'
        ) ;
    }

    /**
     * Executes the current command.
     */
    protected function execute( InputInterface $input , OutputInterface $output ) :int
    {
        [ $io , $timestamp ] = $this->startCommand( $input , $output ) ;

        $io->title( 'Drop legacy applications residue' ) ;

        $force = (bool) $input->getOption( self::OPTION_FORCE ) ;

        if( !$force )
        {
            $io->warning( 'Dry-run mode — nothing will actually be dropped. Re-run with --force to proceed.' ) ;
        }

        $errors = 0 ;

        // -------------------------------------------------------------
        // Step 1 — rbac sweep on objects
        // -------------------------------------------------------------

        $errors += $this->purgeRbacByObject( $io , $force ) ;

        // -------------------------------------------------------------
        // Step 2 — rbac sweep on subjects
        // -------------------------------------------------------------

        $errors += $this->purgeRbacBySubject( $io , $force ) ;

        // -------------------------------------------------------------
        // Step 3 — Collections drop
        // -------------------------------------------------------------

        $errors += $this->dropApplicationCollections( $io , $force ) ;

        if( $errors > 0 )
        {
            $io->error( 'One or more steps failed.' ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        if( !$force )
        {
            $io->note( 'Re-run with --force to actually perform the cleanup.' ) ;
        }
        else
        {
            $io->success( 'Legacy applications residue dropped.' ) ;
        }

        return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
    }

    /**
     * Drops the four applications collections in dependency order
     * (edges first, document last). Returns the number of errors.
     */
    private function dropApplicationCollections( SymfonyStyle $io , bool $force ) :int
    {
        $io->section( 'Step 3 — Applications collections drop' ) ;

        // Edge collections must go before the document collection they
        // reference to keep ArangoDB consistent at every intermediate state.
        $collections =
        [
            self::COLLECTION_APPLICATION_HAS_PERMISSIONS => Arango::EDGE     ,
            self::COLLECTION_APPLICATION_HAS_POLICIES    => Arango::EDGE     ,
            self::COLLECTION_API_HAS_APPLICATIONS        => Arango::EDGE     ,
            self::COLLECTION_APPLICATIONS                => Arango::DOCUMENT ,
        ] ;

        $errors = 0 ;

        foreach( $collections as $name => $kind )
        {
            try
            {
                if( !$this->collectionExists( $name ) )
                {
                    $io->writeln( "  <comment>·</comment> Skipped <comment>$name</comment> (not present)" ) ;
                    continue ;
                }

                if( !$force )
                {
                    $io->writeln( "  <comment>•</comment> Would drop <comment>$name</comment>" . ( $kind === Arango::EDGE ? ' (edge)' : '' ) ) ;
                    continue ;
                }

                if( $this->collectionDrop( $name ) )
                {
                    $io->writeln( "  <info>✓</info> Dropped <comment>$name</comment>" . ( $kind === Arango::EDGE ? ' (edge)' : '' ) ) ;
                }
                else
                {
                    $io->writeln( "  <error>✗</error> Drop returned false for <comment>$name</comment>" ) ;
                    $errors++ ;
                }
            }
            catch( Throwable $e )
            {
                $io->writeln( "  <error>✗</error> Error dropping <comment>$name</comment>: " . $e->getMessage() ) ;
                $errors++ ;
            }
        }

        return $errors ;
    }

    /**
     * Sweeps `rbac` for every policy row (`ptype == "p"`) whose `v2`
     * (object column) targets one of the legacy applications routes.
     * Removes the rows when --force is set, otherwise just lists them.
     * Returns the number of errors.
     */
    private function purgeRbacByObject( SymfonyStyle $io , bool $force ) :int
    {
        $io->section( 'Step 1 — rbac sweep on objects' ) ;

        if( !$this->collectionExists( self::COLLECTION_RBAC ) )
        {
            $io->writeln( '  <comment>·</comment> rbac collection missing — skipping.' ) ;
            return 0 ;
        }

        $aql = <<<'AQL'
FOR p IN rbac
  FILTER p.ptype == "p"
  FILTER p.v2 == "/applications"
      OR STARTS_WITH( p.v2 , "/applications/" )
      OR p.v2 == "/me/applications"
      OR STARTS_WITH( p.v2 , "/me/applications/" )
      OR REGEX_TEST( p.v2 , "^/users/[^/]+/applications$" )
      OR REGEX_TEST( p.v2 , "^/policies/[^/]+/applications$" )
  RETURN { _key: p._key , subject: p.v0 , object: p.v2 , action: p.v3 }
AQL;

        try
        {
            $rows = $this->getDocuments( query : $aql , raw : true ) ;
        }
        catch( Throwable $e )
        {
            $io->writeln( '  <error>✗</error> Failed to scan rbac: ' . $e->getMessage() ) ;
            return 1 ;
        }

        return $this->removeRbacRows( $io , $force , $rows , 'object-match' ) ;
    }

    /**
     * Sweeps `rbac` for every policy row whose `v0` (subject) matches
     * a Zitadel `identifier` still present in the `applications`
     * collection. Skipped when the collection is already gone.
     * Returns the number of errors.
     */
    private function purgeRbacBySubject( SymfonyStyle $io , bool $force ) :int
    {
        $io->section( 'Step 2 — rbac sweep on subjects' ) ;

        if( !$this->collectionExists( self::COLLECTION_APPLICATIONS ) )
        {
            $io->writeln( '  <comment>·</comment> applications collection missing — skipping subject sweep.' ) ;
            return 0 ;
        }

        if( !$this->collectionExists( self::COLLECTION_RBAC ) )
        {
            $io->writeln( '  <comment>·</comment> rbac collection missing — skipping.' ) ;
            return 0 ;
        }

        $aql = <<<'AQL'
LET identifiers = (
  FOR a IN applications
    FILTER a.identifier != null
    RETURN a.identifier
)
FOR p IN rbac
  FILTER p.ptype == "p"
  FILTER p.v0 IN identifiers
  RETURN { _key: p._key , subject: p.v0 , object: p.v2 , action: p.v3 }
AQL;

        try
        {
            $rows = $this->getDocuments( query : $aql , raw : true ) ;
        }
        catch( Throwable $e )
        {
            $io->writeln( '  <error>✗</error> Failed to scan rbac: ' . $e->getMessage() ) ;
            return 1 ;
        }

        return $this->removeRbacRows( $io , $force , $rows , 'subject-match' ) ;
    }

    /**
     * Removes (or just lists, in dry-run mode) every rbac row in the
     * given iterable. Each row must expose `_key`, `subject`, `object`
     * fields. Returns the number of errors.
     *
     * @param iterable<int, array|object> $rows
     */
    private function removeRbacRows( SymfonyStyle $io , bool $force , iterable $rows , string $reason ) :int
    {
        $count  = 0 ;
        $errors = 0 ;

        foreach( $rows as $row )
        {
            $key     = is_array( $row ) ? ( $row[ Schema::_KEY    ] ?? null ) : ( $row->_key    ?? null ) ;
            $subject = is_array( $row ) ? ( $row[ Oihana::SUBJECT ] ?? null ) : ( $row->subject ?? null ) ;
            $object  = is_array( $row ) ? ( $row[ Oihana::OBJECT  ] ?? null ) : ( $row->object  ?? null ) ;

            if( !is_string( $key ) )
            {
                continue ;
            }

            $count++ ;

            if( !$force )
            {
                $io->writeln( "    <comment>•</comment> Would purge <comment>$subject</comment> on <comment>$object</comment> (_key=$key, $reason)" ) ;
                continue ;
            }

            try
            {
                $this->prepareAndExecute
                (
                    'REMOVE @key IN rbac OPTIONS { ignoreErrors: true }' ,
                    [ 'key' => $key ]
                ) ;

                $io->writeln( "    <info>✓</info> Purged <comment>$subject</comment> on <comment>$object</comment> (_key=$key)" ) ;
            }
            catch( Throwable $e )
            {
                $io->writeln( "    <error>✗</error> Error purging <comment>$key</comment>: " . $e->getMessage() ) ;
                $errors++ ;
            }
        }

        if( $count === 0 )
        {
            $io->writeln( '  <comment>·</comment> No rbac rows matched.' ) ;
        }
        else
        {
            $io->writeln( sprintf( '  <info>%d</info> rbac row(s) %s.' , $count , $force ? 'purged' : 'would be purged' ) ) ;
        }

        return $errors ;
    }
}
