<?php

namespace oihana\api\commands\auth ;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use oihana\api\commands\auth\traits\AnonymizeArangoDocumentsTrait;
use oihana\arango\auth\traits\models\AuditLogsModelTrait;
use oihana\arango\db\enums\AQL;
use oihana\commands\enums\ExitCode;
use oihana\commands\Kernel;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

use Throwable;

use xyz\oihana\schema\constants\Oihana;

use org\schema\constants\Schema;

use function oihana\arango\db\binds\aqlBind;
use function oihana\arango\db\functions\dates\dateDiff;
use function oihana\arango\db\functions\dates\dateNow;
use function oihana\arango\db\operators\equal;
use function oihana\arango\db\operators\greaterThanOrEqual;
use function oihana\core\date\now;
use function oihana\core\strings\key;
use function oihana\http\helpers\ips\anonymizeIp;

/**
 * Anonymizes audit logs older than the configured threshold.
 *
 * GDPR compliance : routes each row's IP through {@see anonymizeIp()}
 * (IPv4 → `/24`, IPv6 → `/48` per BfDI/BSI), removes the agent, hashes
 * the identifier, and clears {@see self::PERSONAL_FIELDS}. What was done,
 * on which resource, when and with which outcome stays. Targets audit
 * logs older than `$anonymizeAfter` days.
 *
 * 🔑 **Every old row is taken, with an agent or without.** The try of a
 * password, the refusal of an account the API does not know and the
 * trace of a command have no agent, but they do hold an IP, an identifier
 * or a name. A row already done is therefore told by the date it carries,
 * {@see self::ANONYMIZED}, and by nothing else : an IP that was truncated
 * is still an IP, so it would come back for ever.
 *
 * Usage :
 * ```shell
 * bin/console.php command:auth:audit:anonymize
 * bin/console.php command:auth:audit:anonymize --dry-run
 * bin/console.php command:auth:audit:anonymize --days=365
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

        $this->initializeAuditLogsModel( $init , $container ) ;

        $this->anonymizeAfter = (int) ( $init[ self::ANONYMIZE_AFTER ] ?? 1095 ) ;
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

    public const string OPTION_DAYS = 'days' ;

    public const string OPTION_DRY_RUN = 'dry-run' ;

    /**
     * AQL DATE_DIFF unit literal — days. Quoted because AQL expects the
     * unit as a string literal, not as a bind value.
     */
    private const string DATE_DIFF_UNIT_DAY = '"d"' ;

    /**
     * Stable prefix used to derive the anonymized identifier hash. Shared
     * with the surgical session anonymization performed by
     * {@see \oihana\api\controllers\auth\traits\SessionsRevokerTrait} so
     * the same source identifier produces the same MD5 across runs.
     */
    private const string IDENTIFIER_ANONYMIZATION_PREFIX = 'anonymized:' ;

    /**
     * What a trace may hold about a person, besides its agent, its identifier and its IP. Cleared when the trace has it.
     *
     * - `actor`, `target` : who ran a command and on whom, with their emails.
     * - `errorMessage`, `reason` : a free text.
     * - `object`, `result` : what was sent, and what came of it.
     *
     * @var list<string>
     */
    private const array PERSONAL_FIELDS =
    [
        Schema::ACTOR  ,
        AuthSuperadminDeleteCommand::AUDIT_FIELD_ERROR_MESSAGE ,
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
     * Configures the current command.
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

        $io->title( 'Audit Anonymization (GDPR)' ) ;

        $dryRun = (bool) $input->getOption( self::OPTION_DRY_RUN ) ;
        $days   = (int) ( $input->getOption( self::OPTION_DAYS ) ?? $this->anonymizeAfter ) ;

        $io->writeln( "  Anonymizing audit logs older than <comment>$days</comment> days." ) ;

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
            $binds    = [] ;
            $daysBind = aqlBind( $days , $binds , 'days' ) ;

            $anonymized = $this->anonymizeArangoDocuments
            (
                model       : $this->auditLogsModel ,
                conditions  :
                [
                    equal             ( key( self::ANONYMIZED , AQL::DOC ) , AQL::NULL ) ,
                    greaterThanOrEqual
                    (
                        dateDiff( key( Schema::CREATED , AQL::DOC ) , dateNow() , self::DATE_DIFF_UNIT_DAY ) ,
                        $daysBind
                    ) ,
                ] ,
                binds       : $binds ,
                transformer : $this->anonymizeAuditLog( ... ) ,
                dryRun      : $dryRun ,
            ) ;

            // 🔑 In dry-run the walk answers how many documents are eligible ; otherwise it
            // answers how many the store confirmed written, which is the only figure worth
            // reporting as anonymized.
            if( $dryRun )
            {
                if( $anonymized === 0 )
                {
                    $io->writeln( '  <info>No audit logs to anonymize.</info>' ) ;
                    return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
                }

                $io->writeln( "  Found <comment>$anonymized</comment> audit log(s) to anonymize." ) ;
                $io->newLine() ;
                $io->success( "Dry run complete. $anonymized audit log(s) would be anonymized." ) ;
                return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
            }

            if( $anonymized === 0 )
            {
                $io->writeln( '  <info>No audit log was anonymized.</info>' ) ;
                return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
            }

            $io->newLine() ;
            $io->success( "$anonymized audit log(s) anonymized." ) ;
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
            Schema::IDENTIFIER => isset( $row->identifier )
                               ? md5( self::IDENTIFIER_ANONYMIZATION_PREFIX . (string) $row->identifier )
                               : null ,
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

        return $patch ;
    }
}
