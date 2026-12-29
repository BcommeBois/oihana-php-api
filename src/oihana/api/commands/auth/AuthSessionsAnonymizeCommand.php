<?php

namespace oihana\api\commands\auth ;

use Throwable;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use oihana\api\commands\auth\traits\AnonymizeArangoDocumentsTrait;
use oihana\arango\auth\traits\models\SessionsModelTrait;
use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\Logic;
use oihana\commands\enums\ExitCode;
use oihana\commands\Kernel;
use oihana\enums\Boolean;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

use org\schema\constants\Schema;

use xyz\oihana\schema\auth\Session;

use function oihana\api\helpers\session\anonymizedSession;
use function oihana\arango\db\binds\aqlBind;
use function oihana\arango\db\functions\dates\dateDiff;
use function oihana\arango\db\functions\dates\dateNow;
use function oihana\arango\db\helpers\joinConditions;
use function oihana\arango\db\operators\equal;
use function oihana\arango\db\operators\greaterThanOrEqual;
use function oihana\arango\db\operators\notEqual;
use function oihana\core\date\now;
use function oihana\core\strings\key;

/**
 * Anonymizes revoked sessions older than the configured threshold.
 *
 * GDPR compliance : each session becomes what {@see anonymizedSession()}
 * says — nothing in it tells whose it was. Targets sessions revoked more
 * than `$anonymizeAfter` days ago.
 *
 * 🔑 A session is left alone, as already anonymized, when nothing of {@see self::PERSONAL_FIELDS} is left in it. One of them
 * alone does not tell : a client may send no user agent, and a session anonymized before the key of the account was cleared
 * still has it — it is taken again.
 *
 * Usage :
 * ```shell
 * bin/console.php command:auth:sessions:anonymize
 * bin/console.php command:auth:sessions:anonymize --dry-run
 * bin/console.php command:auth:sessions:anonymize --days=60
 * ```
 *
 * Recommended cron (daily at 3 AM) :
 * ```
 * 0 3 * * * /usr/bin/php /path/to/api/bin/console.php command:auth:sessions:anonymize
 * ```
 *
 * @package oihana\api\commands\auth
 * @author  Marc Alcaraz
 */
class AuthSessionsAnonymizeCommand extends Kernel
{
    /**
     * Creates a new AuthSessionsAnonymizeCommand instance.
     *
     * @param string|null          $name      The name of the command.
     * @param Container|null       $container The container the model is read from, when `$init` gives its name.
     * @param array<string, mixed> $init      Supports :
     *                                        - {@see self::ANONYMIZE_AFTER} : int (days)
     *                                        - {@see self::SESSIONS_MODEL} : the model of the sessions, or its name in the container
     *
     * @throws DependencyException
     * @throws NotFoundException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function __construct( ?string $name , ?Container $container = null , array $init = [] )
    {
        parent::__construct( $name , $container , $init ) ;

        $this->initializeSessionsModel( $init , $container ) ;

        $this->anonymizeAfter = (int) ( $init[ self::ANONYMIZE_AFTER ] ?? 30 ) ;
    }

    use AnonymizeArangoDocumentsTrait ,
        SessionsModelTrait            ;

    /**
     * `$init` key carrying the number of days after revocation before
     * anonymization. Defaults to 30.
     */
    public const string ANONYMIZE_AFTER = 'anonymizeAfter' ;

    /**
     * The `--days` option : the number of days before anonymization, for this run only. Takes over {@see self::ANONYMIZE_AFTER}.
     */
    public const string OPTION_DAYS = 'days' ;

    /**
     * The `--dry-run` option : tells how many sessions would be anonymized, and writes nothing.
     */
    public const string OPTION_DRY_RUN = 'dry-run' ;

    /**
     * AQL DATE_DIFF unit literal — days. Quoted because AQL expects the
     * unit as a string literal, not as a bind value.
     */
    private const string DATE_DIFF_UNIT_DAY = '"d"' ;

    /**
     * What tells whose session it was. A session that still has one of them is not anonymized yet.
     *
     * 🚨 {@see anonymizedSession()} clears every one of them : a session that kept one would be taken again, for ever.
     *
     * @var list<string>
     */
    private const array PERSONAL_FIELDS =
    [
        Schema::IDENTIFIER  ,
        Session::TOKEN_HASH ,
        Session::USER_AGENT ,
        Session::USER_ID    ,
    ] ;

    /**
     * Number of days after revocation before anonymization. Hydrated
     * from `$init[ self::ANONYMIZE_AFTER ]`, overridable per-call via
     * the `--days` CLI option.
     */
    public int $anonymizeAfter = 30 ;

    /**
     * Declares the options `--dry-run` and `--days`.
     *
     * @return void
     */
    protected function configure() :void
    {
        $this->addOption
        (
            name        : self::OPTION_DRY_RUN ,
            mode        : InputOption::VALUE_NONE ,
            description : 'Preview which sessions would be anonymized without modifying them.'
        ) ;

        $this->addOption
        (
            name        : self::OPTION_DAYS ,
            mode        : InputOption::VALUE_REQUIRED ,
            description : 'Override the number of days after revocation before anonymization.'
        ) ;
    }

    /**
     * Executes the current command.
     *
     * @param InputInterface  $input
     * @param OutputInterface $output
     *
     * @return int
     */
    protected function execute( InputInterface $input , OutputInterface $output ) :int
    {
        [ $io , $timestamp ] = $this->startCommand( $input , $output ) ;

        $io->title( 'Sessions Anonymization (GDPR)' ) ;

        $dryRun = (bool) $input->getOption( self::OPTION_DRY_RUN ) ;
        $days   = (int) ( $input->getOption( self::OPTION_DAYS ) ?? $this->anonymizeAfter ) ;

        $io->writeln( "  Anonymizing sessions revoked more than <comment>$days</comment> days ago." ) ;

        if( $dryRun )
        {
            $io->writeln( '  <comment>DRY RUN</comment> — no changes will be made.' ) ;
        }

        $io->newLine() ;

        if( !$this->sessionsModel )
        {
            $io->warning( 'No sessions model configured — pass it via the `' . self::SESSIONS_MODEL . '` init key.' ) ;
            return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
        }

        try
        {
            $binds    = [] ;
            $daysBind = aqlBind( $days , $binds , 'days' ) ;

            $anonymized = $this->anonymizeArangoDocuments
            (
                model       : $this->sessionsModel ,
                conditions  :
                [
                    equal             ( key( Schema::ACTIVE      , AQL::DOC ) , Boolean::FALSE ) ,
                    notEqual          ( key( Session::REVOKED_AT , AQL::DOC ) , AQL::NULL ) ,
                    greaterThanOrEqual
                    (
                        dateDiff( key( Session::REVOKED_AT , AQL::DOC ) , dateNow() , self::DATE_DIFF_UNIT_DAY ) ,
                        $daysBind
                    ) ,
                    joinConditions
                    (
                        array_map
                        (
                            static fn( string $field ) :string => notEqual( key( $field , AQL::DOC ) , AQL::NULL ) ,
                            self::PERSONAL_FIELDS
                        ) ,
                        Logic::OR
                    ) ,
                ] ,
                binds     : $binds ,
                transformer : static fn( object $row ) :array => [ ...anonymizedSession( $row ) , Schema::MODIFIED => now() ] ,
                dryRun : $dryRun ,
            ) ;

            // 🔑 In dry-run the walk answers how many documents are eligible ; otherwise it
            // answers how many the store confirmed written, which is the only figure worth
            // reporting as anonymized.
            if( $dryRun )
            {
                if( $anonymized === 0 )
                {
                    $io->writeln( '  <info>No sessions to anonymize.</info>' ) ;
                    return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
                }

                $io->writeln( "  Found <comment>$anonymized</comment> session(s) to anonymize." ) ;
                $io->newLine() ;
                $io->success( "Dry run complete. $anonymized session(s) would be anonymized." ) ;
                return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
            }

            if( $anonymized === 0 )
            {
                $io->writeln( '  <info>No session was anonymized.</info>' ) ;
                return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
            }

            $io->newLine() ;
            $io->success( "$anonymized session(s) anonymized." ) ;
        }
        catch( Throwable $e )
        {
            $io->error( 'Anonymization failed: ' . $e->getMessage() ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
    }
}
