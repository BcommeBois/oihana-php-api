<?php

namespace oihana\api\commands\auth ;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use oihana\arango\models\traits\ArangoTrait;
use oihana\commands\enums\ExitCode;
use oihana\commands\Kernel;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

use Throwable;
use org\schema\constants\Schema;

/**
 * Backfills the `identifier` field on legacy roles.
 *
 * The `identifier` field on a role vertex carries the stable Zitadel role
 * key — immutable once the role exists in Zitadel. It was introduced
 * alongside the PATCH rename fix so that a role renamed in the API could
 * still be located in Zitadel regardless of how its `name` had drifted.
 *
 * Roles created **before** the pin convention landed (typically the three
 * seeded ones: `admin`, `guest`, `superadmin`) were created in Zitadel
 * with `key = displayName = name`, but the identifier field was never
 * persisted on the Arango vertex. Without backfill:
 *
 * - A PATCH rename on one of these falls back to `$oldName` to address
 *   Zitadel — which works once, but after the rename the Arango `name`
 *   has changed and the next PATCH would target a Zitadel key that no
 *   longer matches any role name Arango-side.
 * - The upcoming Casbin refactor (subject switches from `name` to
 *   `identifier`) needs every role to carry an identifier or its policies
 *   would be keyed on `null` and get dropped at rebuild time.
 *
 * This command walks every role where `identifier` is missing or empty
 * and writes `identifier = name`. Safe for the 3 seeded roles because
 * their current Zitadel key **is** their name.
 *
 * Typical one-shot use at deploy time:
 *
 * ```shell
 * bin/console.php command:auth:roles:backfill-identifiers --dry-run
 * bin/console.php command:auth:roles:backfill-identifiers --yes
 * ```
 *
 * @package oihana\api\commands\auth
 * @author  Marc Alcaraz
 */
class AuthRolesBackfillIdentifiersCommand extends Kernel
{
    /**
     * @throws DependencyException
     * @throws NotFoundException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function __construct( ?string $name , ?Container $container = null , array $init = [] )
    {
        parent::__construct( $name , $container , $init ) ;

        $this->initializeDatabase( $init , $container ) ;

        $this->collection = $init[ self::COLLECTION ] ?? null ;
    }

    use ArangoTrait ;

    /**
     * `$init` key carrying the Arango collection holding the roles.
     */
    public const string COLLECTION = 'collection' ;

    public const string OPTION_DRY_RUN = 'dry-run' ;
    public const string OPTION_YES     = 'yes'     ;

    // Note : `$collection` is not redeclared here — the inherited
    // `public ?string $collection` from ArangoTrait is hydrated in the
    // constructor from `$init[ self::COLLECTION ]`. Redeclaring with a
    // different type signature would conflict with the trait property.

    protected function configure() :void
    {
        $this->addOption
        (
            name        : self::OPTION_DRY_RUN ,
            mode        : InputOption::VALUE_NONE ,
            description : 'Preview how many roles would be updated without writing.'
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

        $io->title( 'Backfill identifier on legacy roles' ) ;

        $dryRun = (bool) $input->getOption( self::OPTION_DRY_RUN ) ;
        $yes    = (bool) $input->getOption( self::OPTION_YES ) ;

        if( $dryRun )
        {
            $io->writeln( '  <comment>DRY RUN</comment> — no changes will be made.' ) ;
        }

        $io->newLine() ;

        if( !$this->collection )
        {
            $io->warning( 'No roles collection configured — pass it via the `' . self::COLLECTION . '` init key.' ) ;
            return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
        }

        try
        {
            $collection = $this->collection ;

            // List eligible roles (identifier is missing or empty).
            $listQuery = '
                FOR r IN @@collection
                    FILTER r.identifier == null OR r.identifier == ""
                    RETURN { _key: r._key , name: r.name }
            ' ;
            $binds = [ '@collection' => $collection ] ;

            $rows  = $this->getDocuments( $listQuery , $binds , [] , true ) ;
            $count = count( $rows ) ;

            if( $count === 0 )
            {
                $io->success( 'No roles require backfill. Every role already carries an identifier.' ) ;
                return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
            }

            $io->writeln( "  Found <comment>$count</comment> role(s) without identifier :" ) ;

            foreach( $rows as $row )
            {
                $key  = is_array( $row ) ? ( $row[ Schema::_KEY ] ?? '?' ) : ( $row->_key ?? '?' ) ;
                $name = is_array( $row ) ? ( $row[ Schema::NAME ] ?? '?' ) : ( $row->name  ?? '?' ) ;
                $io->writeln( "    · <info>$name</info> (_key=$key) → identifier will be set to \"$name\"" ) ;
            }

            if( $dryRun )
            {
                $io->newLine() ;
                $io->success( "Dry run complete. $count role(s) would be updated." ) ;
                return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
            }

            if( !$yes && !$io->confirm( "Update $count role(s) with identifier=name?" , false ) )
            {
                $io->writeln( '  <comment>Aborted.</comment>' ) ;
                return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
            }

            // Backfill: identifier = name for every role without an identifier.
            $backfillQuery = '
                FOR r IN @@collection
                    FILTER r.identifier == null OR r.identifier == ""
                    UPDATE r WITH {
                        identifier : r.name ,
                        modified   : DATE_ISO8601( DATE_NOW() )
                    } IN @@collection
            ' ;

            $this->prepareAndExecute( $backfillQuery , $binds ) ;

            $io->newLine() ;
            $io->success( "$count role(s) backfilled." ) ;
        }
        catch( Throwable $e )
        {
            $io->error( 'Backfill failed: ' . $e->getMessage() ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
    }
}
