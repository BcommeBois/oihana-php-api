<?php

namespace oihana\api\commands\auth ;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use oihana\api\commands\auth\traits\AnonymizeArangoDocumentsTrait;
use oihana\api\controllers\auth\PasswordResetConfirmController;
use oihana\api\enums\AuditResource;
use oihana\arango\auth\traits\models\AuditLogsModelTrait;
use oihana\arango\db\enums\AQL;
use oihana\arango\models\Documents;
use oihana\commands\enums\ExitCode;
use oihana\commands\Kernel;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use Throwable;

use xyz\oihana\schema\constants\Oihana;

use org\schema\constants\Schema;

use function oihana\api\helpers\routing\maskResourceKey;
use function oihana\arango\db\binds\aqlBind;
use function oihana\arango\db\functions\dates\dateDiff;
use function oihana\arango\db\functions\dates\dateNow;
use function oihana\arango\db\operators\equal;
use function oihana\arango\db\operators\greaterThanOrEqual;
use function oihana\arango\db\operators\notEqual;
use function oihana\core\date\now;
use function oihana\core\strings\key;
use function oihana\http\helpers\ips\anonymizeIp;

/**
 * Anonymizes audit logs older than the configured threshold.
 *
 * GDPR compliance : routes each row's IP through {@see anonymizeIp()}
 * (IPv4 → `/24`, IPv6 → `/48` per BfDI/BSI), removes the agent, the
 * identifier and {@see self::PERSONAL_FIELDS}. What was done, on which
 * resource, when and with which outcome stays. Targets audit logs older
 * than `$anonymizeAfter` days.
 *
 * 🔑 **An account is a person too.** Its key leaves the path of the request, `/users/42/roles/7`, and `resourceId` when the
 * audit log is about it : a role was given to an account, no longer to which one. The other resources keep theirs.
 *
 * 🔑 **The identifier is cleared, never replaced by a hash.** Whoever holds the list of the accounts computes the hash of each
 * one, and finds the name again.
 *
 * 🔑 **Every old row is taken, with an agent or without.** The try of a
 * password, the refusal of an account the API does not know and the
 * trace of a command have no agent, but they do hold an IP, an identifier
 * or a name. A row already done is therefore told by the date it carries,
 * {@see self::ANONYMIZED}, and by nothing else : an IP that was truncated
 * is still an IP, so it would come back for ever.
 *
 * 🔑 **What was sent may go sooner than the rest.** {@see self::OBJECT_AFTER} clears `object` alone, after its own number of
 * days : who did what, on which resource and when stays until the anonymization. The trace of a command keeps its own : it
 * tells a setting of the server, or a permission given to a role.
 *
 * Usage :
 * ```shell
 * bin/console.php command:auth:audit:anonymize
 * bin/console.php command:auth:audit:anonymize --dry-run
 * bin/console.php command:auth:audit:anonymize --days=365
 * bin/console.php command:auth:audit:anonymize --object-days=90
 * ```
 *
 * Recommended cron (daily at 4 AM) :
 * ```
 * 0 4 * * * /usr/bin/php /path/to/api/bin/console.php command:auth:audit:anonymize
 * ```
 *
 * @package oihana\api\commands\auth
 * @author  Marc Alcaraz
 */
class AuthAuditAnonymizeCommand extends Kernel
{
    /**
     * Creates a new AuthAuditAnonymizeCommand instance.
     *
     * @param string|null          $name      The name of the command.
     * @param Container|null       $container The container the model is read from, when `$init` gives its name.
     * @param array<string, mixed> $init      Supports :
     *                                        - {@see self::ANONYMIZE_AFTER} : int (days)
     *                                        - {@see self::AUDIT_LOGS_MODEL} : the model of the audit logs, or its name in the container
     *                                        - {@see self::OBJECT_AFTER} : int (days, 0 = never)
     *
     * @throws DependencyException
     * @throws NotFoundException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function __construct( ?string $name , ?Container $container = null , array $init = [] )
    {
        parent::__construct( $name , $container , $init ) ;

        $this->initializeAuditLogsModel( $init , $container ) ;

        $this->anonymizeAfter = (int) ( $init[ self::ANONYMIZE_AFTER ] ?? 1095 ) ;
        $this->objectAfter    = (int) ( $init[ self::OBJECT_AFTER    ] ?? 0    ) ;
    }

    use AnonymizeArangoDocumentsTrait ,
        AuditLogsModelTrait           ;

    /**
     * `$init` key carrying the number of days before anonymization.
     * Defaults to 1095 (3 years) — typical retention for audit logs.
     */
    public const string ANONYMIZE_AFTER = 'anonymizeAfter' ;

    /**
     * The attribute of an audit log that says when it was anonymized. A row without it was never anonymized.
     */
    public const string ANONYMIZED = 'anonymized' ;

    /**
     * `$init` key carrying the number of days before `object`, what was sent, is cleared.
     * Defaults to 0 : it stays until the anonymization.
     */
    public const string OBJECT_AFTER = 'objectAfter' ;

    /**
     * The `--days` option : the number of days before anonymization, for this run only. Takes over {@see self::ANONYMIZE_AFTER}.
     */
    public const string OPTION_DAYS = 'days' ;

    /**
     * The `--dry-run` option : tells how many audit logs would change, and writes nothing.
     */
    public const string OPTION_DRY_RUN = 'dry-run' ;

    /**
     * The `--object-days` option : the number of days before what was sent is cleared, for this run only. Takes over
     * {@see self::OBJECT_AFTER} ; `0` clears nothing.
     */
    public const string OPTION_OBJECT_DAYS = 'object-days' ;

    /**
     * AQL DATE_DIFF unit literal — days. Quoted because AQL expects the
     * unit as a string literal, not as a bind value.
     */
    private const string DATE_DIFF_UNIT_DAY = '"d"' ;

    /**
     * What a trace may hold about a person, besides its agent, its identifier and its IP. Cleared when the trace has it.
     *
     * - `actor`, `target` : who ran a command and on whom, with their emails.
     * - `errorMessage`, `reason`, `zitadelMessage` : a free text.
     * - `object`, `result` : what was sent, and what came of it.
     *
     * @var list<string>
     */
    private const array PERSONAL_FIELDS =
    [
        Schema::ACTOR  ,
        AuthSuperadminDeleteCommand::AUDIT_FIELD_ERROR_MESSAGE ,
        PasswordResetConfirmController::AUDIT_FIELD_ZITADEL_MESSAGE ,
        Schema::OBJECT ,
        Oihana::REASON ,
        Schema::RESULT ,
        Schema::TARGET ,
    ] ;

    /**
     * Number of days before anonymization. Hydrated from
     * `$init[ self::ANONYMIZE_AFTER ]`, overridable per-call via the
     * `--days` CLI option.
     */
    public int $anonymizeAfter = 1095 ;

    /**
     * Number of days before `object` is cleared, 0 for never. Hydrated from
     * `$init[ self::OBJECT_AFTER ]`, overridable per-call via the
     * `--object-days` CLI option.
     */
    public int $objectAfter = 0 ;

    /**
     * Declares the options `--dry-run`, `--days` and `--object-days`.
     *
     * @return void
     */
    protected function configure() :void
    {
        $this->addOption
        (
            name        : self::OPTION_DRY_RUN ,
            mode        : InputOption::VALUE_NONE ,
            description : 'Preview which audit logs would be anonymized without modifying them.'
        ) ;

        $this->addOption
        (
            name        : self::OPTION_DAYS ,
            mode        : InputOption::VALUE_REQUIRED ,
            description : 'Override the number of days before anonymization.'
        ) ;

        $this->addOption
        (
            name        : self::OPTION_OBJECT_DAYS ,
            mode        : InputOption::VALUE_REQUIRED ,
            description : 'Override the number of days before what was sent is cleared. 0 : never.'
        ) ;
    }

    /**
     * Anonymizes the audit logs that are old enough, then clears what was sent in those that are not yet. Without a model of
     * the audit logs, it warns and does nothing.
     *
     * @param InputInterface  $input  The options of the run.
     * @param OutputInterface $output Where the report is written.
     *
     * @return int {@see ExitCode::SUCCESS}, or {@see ExitCode::FAILURE} when the store refused.
     */
    protected function execute( InputInterface $input , OutputInterface $output ) :int
    {
        [ $io , $timestamp ] = $this->startCommand( $input , $output ) ;

        $io->title( 'Audit Anonymization (GDPR)' ) ;

        $dryRun     = (bool) $input->getOption( self::OPTION_DRY_RUN ) ;
        $days       = (int) ( $input->getOption( self::OPTION_DAYS        ) ?? $this->anonymizeAfter ) ;
        $objectDays = (int) ( $input->getOption( self::OPTION_OBJECT_DAYS ) ?? $this->objectAfter    ) ;

        $io->writeln( "  Anonymizing audit logs older than <comment>$days</comment> days." ) ;

        if( $objectDays > 0 )
        {
            $io->writeln( "  Clearing what was sent in those older than <comment>$objectDays</comment> days." ) ;
        }

        if( $dryRun )
        {
            $io->writeln( '  <comment>DRY RUN</comment> — no changes will be made.' ) ;
        }

        $io->newLine() ;

        if( !$this->auditLogsModel )
        {
            $io->warning
            (
                'No audit logs model configured — pass it via the `'
                . self::AUDIT_LOGS_MODEL . '` init key.'
            ) ;
            return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
        }

        try
        {
            $this->anonymizeOldLogs( $io , $this->auditLogsModel , $days , $dryRun ) ;

            if( $objectDays > 0 )
            {
                $this->clearOldBodies( $io , $this->auditLogsModel , $objectDays , $dryRun ) ;
            }
        }
        catch( Throwable $e )
        {
            $io->error( 'Anonymization failed: ' . $e->getMessage() ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
    }

    /**
     * Returns what an audit log becomes : the attributes to write over the ones it has.
     *
     * @param object $row The audit log, as it is stored.
     *
     * @return array<string, string|null>
     */
    private function anonymizeAuditLog( object $row ) :array
    {
        $now   = now() ;
        $patch =
        [
            Schema::AGENT      => null ,
            Schema::IDENTIFIER => null ,
            Oihana::IP         => anonymizeIp( isset( $row->ip ) ? (string) $row->ip : null ) ,
            Schema::MODIFIED   => $now ,
            self::ANONYMIZED   => $now ,
        ] ;

        foreach( self::PERSONAL_FIELDS as $field )
        {
            if( property_exists( $row , $field ) )
            {
                $patch[ $field ] = null ;
            }
        }

        if( isset( $row->path ) )
        {
            $patch[ Oihana::PATH ] = maskResourceKey( (string) $row->path , AuditResource::USERS ) ;
        }

        if( ( $row->resource ?? null ) === AuditResource::USERS )
        {
            $patch[ Oihana::RESOURCE_ID ] = null ;
        }

        return $patch ;
    }

    /**
     * Anonymizes the old audit logs, and tells how many.
     *
     * 🔑 In dry-run the walk answers how many documents are eligible ; otherwise it answers how many the store confirmed
     * written, which is the only figure worth reporting as anonymized.
     *
     * @param SymfonyStyle $io     Where the outcome is written.
     * @param Documents    $model  The model of the audit logs.
     * @param int          $days   The age an audit log is anonymized from.
     * @param bool         $dryRun Counts, and writes nothing.
     *
     * @return void
     *
     * @throws Throwable
     */
    private function anonymizeOldLogs( SymfonyStyle $io , Documents $model , int $days , bool $dryRun ) :void
    {
        $binds      = [] ;
        $conditions = $this->olderThan( $days , $binds ) ;
        $count      = $this->anonymizeArangoDocuments( $model , $conditions , $binds , $this->anonymizeAuditLog( ... ) , $dryRun ) ;

        if( $count === 0 )
        {
            $io->writeln( $dryRun ? '  <info>No audit logs to anonymize.</info>' : '  <info>No audit log was anonymized.</info>' ) ;
            return ;
        }

        $io->success( $dryRun ? "Dry run complete. $count audit log(s) would be anonymized." : "$count audit log(s) anonymized." ) ;
    }

    /**
     * Clears what was sent in the old audit logs, and tells how many. The rest of the audit log does not change, its date of
     * modification included.
     *
     * A dry run counts here an audit log old enough to be anonymized too.
     *
     * @param SymfonyStyle $io     Where the outcome is written.
     * @param Documents    $model  The model of the audit logs.
     * @param int          $days   The age an audit log loses what was sent from.
     * @param bool         $dryRun Counts, and writes nothing.
     *
     * @return void
     *
     * @throws Throwable
     */
    private function clearOldBodies( SymfonyStyle $io , Documents $model , int $days , bool $dryRun ) :void
    {
        $binds      = [] ;
        $conditions =
        [
            ...$this->olderThan( $days , $binds ) ,
            notEqual( key( Schema::OBJECT , AQL::DOC ) , AQL::NULL ) ,
            equal   ( key( Oihana::EVENT  , AQL::DOC ) , AQL::NULL ) ,
        ] ;

        $count = $this->anonymizeArangoDocuments( $model , $conditions , $binds , static fn() :array => [ Schema::OBJECT => null ] , $dryRun ) ;

        if( $count === 0 )
        {
            $io->writeln( '  <info>No audit log holds an old body.</info>' ) ;
            return ;
        }

        $io->success( $dryRun ? "Dry run complete. The body of $count audit log(s) would be cleared." : "The body of $count audit log(s) was cleared." ) ;
    }

    /**
     * Returns the conditions of the audit logs older than a number of days and never anonymized.
     *
     * @param int                  $days  The age an audit log is taken from.
     * @param array<string, mixed> $binds The bind variables of the query, which receive the number of days.
     *
     * @return list<string> The conditions, in AQL, to join with a logical AND.
     *
     * @throws Throwable
     */
    private function olderThan( int $days , array &$binds ) :array
    {
        return
        [
            equal             ( key( self::ANONYMIZED , AQL::DOC ) , AQL::NULL ) ,
            greaterThanOrEqual
            (
                dateDiff( key( Schema::CREATED , AQL::DOC ) , dateNow() , self::DATE_DIFF_UNIT_DAY ) ,
                aqlBind( $days , $binds , 'days' )
            ) ,
        ] ;
    }
}
