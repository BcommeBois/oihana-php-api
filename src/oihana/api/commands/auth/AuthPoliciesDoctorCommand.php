<?php

namespace oihana\api\commands\auth ;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use oihana\api\enums\Config;

use oihana\arango\casbin\ArangoCasbinAdapter;
use oihana\arango\enums\Arango;
use oihana\commands\enums\ExitCode;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Log\LoggerInterface;

use RuntimeException;

use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

use Throwable;

use function oihana\api\helpers\alerts\alertOrigin;
use function oihana\core\container\resolveDependency;

/**
 * Compares the Casbin copy of the rights (`rbac`) with the authorization graph,
 * and repairs it when they differ.
 *
 * The graph — the `*_has_*` edges an administrator writes — is the truth ;
 * `rbac` is the copy the API reads to decide. The live sync keeps the copy up to
 * date, but a sync that fails can leave it wrong, and nothing puts it right
 * until a full rebuild. This command finds out, and repairs :
 *
 * ```shell
 * bun auth:policies:doctor            # compares and reports, writes nothing
 * bun auth:policies:doctor --apply    # compares, and rewrites rbac when it is wrong
 * ```
 *
 * 1. The expected rows come from {@see AuthSyncPoliciesCommand::buildPolicies()} :
 *    the same reading of the graph as the rebuild, never a second one.
 * 2. The rows of `rbac` are read as stored.
 * 3. Both are compared row by row, on `ptype` and `v0` to `v5`, as sets : the order
 *    does not count, and a duplicated row of `rbac` counts as one row too many.
 * 4. Equal : nothing is written, the decision cache is kept, exit 0.
 *    Different : the rows missing and too many are counted and a few of each are
 *    shown. Without `--apply` nothing is written, exit 1. With `--apply`, `rbac`
 *    is rewritten as by the rebuild, the policy version goes up, a warning goes to
 *    the log and an email to the recipients of `[harvest.alerts]`, exit 0.
 *
 * 🚨 An administrator who changes a right while the doctor compares would make
 * the doctor see a drift that is not one, and "repair" a right just given. When a
 * drift is seen, the expected rows are therefore built a second time : if the
 * graph moved in between, nothing is repaired, and the next pass decides.
 *
 * The doctor and the rebuild share one lock ({@see AuthSyncPoliciesCommand::LOCK}) :
 * they never write `rbac` together. A doctor that finds the lock taken stops in
 * success. Each pass prints its duration and its peak memory.
 *
 * @package oihana\api\commands\auth
 * @author  Marc Alcaraz
 */
class AuthPoliciesDoctorCommand extends AuthSyncPoliciesCommand
{
    /**
     * Creates a new AuthPoliciesDoctorCommand instance.
     *
     * @param string|null    $name      The name of the command.
     * @param Container|null $container The DI container.
     * @param array<string, mixed> $init Supports, besides the keys of {@see AuthSyncPoliciesCommand} :
     *                           - {@see self::ALERTS}  : `[harvest.alerts]` — `enabled`, `emails`, `environment`
     *                           - {@see self::INSTANCE}: the directory of the instance, printed in the email
     *                           - {@see self::JOURNAL} : the logger the repair is reported to, or its container key
     *                           - {@see self::MAILER}  : the mailer, or its container key
     *                           - {@see self::SENDER}  : `[smtp]` — `from`, `fromName`
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     */
    public function __construct( ?string $name , ?Container $container = null , array $init = [] )
    {
        parent::__construct( $name , $container , $init ) ;

        $alerts   = $init[ self::ALERTS   ] ?? null ;
        $sender   = $init[ self::SENDER   ] ?? null ;
        $instance = $init[ self::INSTANCE ] ?? null ;
        $journal  = $init[ self::JOURNAL  ] ?? null ;
        $mailer   = $init[ self::MAILER   ] ?? null ;

        $journal = is_string( $journal ) ? resolveDependency( $journal , $container ) : $journal ;
        $mailer  = is_string( $mailer  ) ? resolveDependency( $mailer  , $container ) : $mailer  ;

        $this->alerts   = is_array( $alerts ) ? $alerts : [] ;
        $this->sender   = is_array( $sender ) ? $sender : [] ;
        $this->instance = is_string( $instance ) ? $instance : '' ;
        $this->journal  = $journal instanceof LoggerInterface ? $journal : null ;
        $this->mailer   = $mailer  instanceof MailerInterface ? $mailer  : null ;
    }

    /**
     * The init key of `[harvest.alerts]` : who is emailed when a drift is repaired.
     */
    public const string ALERTS = 'alerts' ;

    /**
     * How many rows missing, and how many too many, the report and the email show.
     */
    public const int EXAMPLES = 10 ;

    /**
     * The init key of the directory of the instance.
     */
    public const string INSTANCE = 'instance' ;

    /**
     * The init key of the logger a repair is reported to.
     */
    public const string JOURNAL = 'journal' ;

    /**
     * The init key of the mailer.
     */
    public const string MAILER = 'mailer' ;

    /**
     * The option that repairs `rbac` when it differs from the graph.
     */
    public const string OPTION_APPLY = 'apply' ;

    /**
     * The fields of a Casbin row two rows are compared on.
     */
    public const array RULE_FIELDS = ArangoCasbinAdapter::KEYS ;

    /**
     * The two sides of the comparison : the rules the graph asks for and `rbac` lacks, and the rules
     * `rbac` holds and the graph does not ask for.
     */
    private const string DIFF_EXTRA   = 'extra'   ;
    private const string DIFF_MISSING = 'missing' ;

    /**
     * The init key of the sender, `[smtp]`.
     */
    public const string SENDER = 'sender' ;

    /**
     * The head of the subject when `[harvest.alerts].environment` is empty.
     */
    public const string UNKNOWN_ENVIRONMENT = 'ENVIRONNEMENT INCONNU' ;

    /**
     * `[harvest.alerts]` : `enabled`, `emails`, `environment`.
     *
     * @var array<mixed>
     */
    protected array $alerts = [] ;

    /**
     * The directory of the instance, printed in the email.
     */
    protected string $instance = '' ;

    /**
     * The logger a repair is reported to.
     */
    protected ?LoggerInterface $journal = null ;

    /**
     * The mailer of the alert.
     */
    protected ?MailerInterface $mailer = null ;

    /**
     * `[smtp]` : `from`, `fromName`.
     *
     * @var array<mixed>
     */
    protected array $sender = [] ;

    /**
     * Compares the expected rows with the rows of `rbac`.
     *
     * @param array<int, array<string, mixed>> $expected The rows the graph gives.
     * @param array<mixed>                     $actual   The rows of `rbac`.
     *
     * @return array{missing:list<string>,extra:list<string>} The keys of the rows missing from `rbac`, and of the rows too many in it — a duplicate is one row too many.
     */
    protected function compare( array $expected , array $actual ) :array
    {
        $wanted = [] ;

        foreach( $expected as $row )
        {
            $wanted[ $this->ruleKey( $row ) ] = true ;
        }

        $seen  = [] ;
        $extra = [] ;

        foreach( $actual as $row )
        {
            $key = $this->ruleKey( $row ) ;

            if( !isset( $wanted[ $key ] ) || isset( $seen[ $key ] ) )
            {
                $extra[] = $key ;
            }

            $seen[ $key ] = true ;
        }

        $missing = [] ;

        foreach( array_keys( $wanted ) as $key )
        {
            if( !isset( $seen[ $key ] ) )
            {
                $missing[] = (string) $key ;
            }
        }

        return [ self::DIFF_MISSING => $missing , self::DIFF_EXTRA => $extra ] ;
    }

    /**
     * Declares the `--apply` option.
     *
     * @return void
     */
    protected function configure() :void
    {
        parent::configure() ;

        $this->addOption
        (
            name        : self::OPTION_APPLY ,
            mode        : InputOption::VALUE_NONE ,
            description : 'Rewrite rbac from the authorization graph when they differ (omit to report only).'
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
     * @throws Throwable
     */
    protected function execute( InputInterface $input , OutputInterface $output ) :int
    {
        [ $io , $timestamp ] = $this->startCommand( $input , $output ) ;

        $io->title( 'Auth Policies Doctor' ) ;

        $started = hrtime( true ) ;
        $apply   = $input->hasOption( self::OPTION_APPLY ) && (bool) $input->getOption( self::OPTION_APPLY ) ;

        if( !$this->acquireLock( $input , $output , self::LOCK , env : $this->lockScope ) )
        {
            $io->note( 'A rebuild or another doctor of the Casbin rules is running : nothing checked.' ) ;
            return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
        }

        try
        {
            $status = $this->check( $io , $apply ) ;
        }
        finally
        {
            $this->unlock() ;
        }

        $io->writeln( sprintf
        (
            '  ⏱  %d ms, %.1f MiB at most' ,
            intdiv( hrtime( true ) - $started , 1_000_000 ) ,
            memory_get_peak_usage( true ) / 1_048_576
        )) ;

        return $this->endCommand( $input , $output , $status , $timestamp ) ;
    }

    /**
     * Reads the rows of `rbac`, as stored.
     *
     * @return array<mixed>
     *
     * @throws Throwable When the collection cannot be read.
     */
    protected function readRbac() :array
    {
        if( $this->rbacModel === null )
        {
            throw new RuntimeException( 'The rbac model is not set.' ) ;
        }

        return $this->rbacModel->list([ Arango::LIMIT => 0 , Arango::RAW => true ]) ;
    }

    /**
     * Builds the key of one Casbin row : `ptype` and `v0` to `v5`, the empty ones kept, so
     * two rows are equal exactly when Casbin reads them alike.
     *
     * @param mixed $row A row, as an array or an object.
     *
     * @return string The key.
     */
    protected function ruleKey( mixed $row ) :string
    {
        $parts = [] ;

        foreach( self::RULE_FIELDS as $field )
        {
            $value   = is_object( $row ) ? ( $row->{ $field } ?? '' ) : ( is_array( $row ) ? ( $row[ $field ] ?? '' ) : '' ) ;
            $parts[] = is_scalar( $value ) ? (string) $value : '' ;
        }

        return implode( "\t" , $parts ) ;
    }

    /**
     * Compares, reports and, with `$apply`, repairs.
     *
     * @param SymfonyStyle $io    The output.
     * @param bool         $apply Whether a drift is repaired.
     *
     * @return int The exit code.
     */
    private function check( SymfonyStyle $io , bool $apply ) :int
    {
        $quiet = new SymfonyStyle( new ArrayInput( [] ) , new NullOutput() ) ;

        try
        {
            $expected = $this->buildPolicies( $quiet ) ;
            $actual   = $this->readRbac() ;
        }
        catch( Throwable $exception )
        {
            $io->error( 'The graph or rbac could not be read, nothing checked : ' . $exception->getMessage() ) ;
            return ExitCode::FAILURE ;
        }

        [ self::DIFF_MISSING => $missing , self::DIFF_EXTRA => $extra ] = $this->compare( $expected , $actual ) ;

        if( $missing === [] && $extra === [] )
        {
            $io->success( 'The Casbin copy is right : ' . count( $expected ) . ' rows, as the graph gives them.' ) ;
            return ExitCode::SUCCESS ;
        }

        // A drift is seen : the graph is read again, so that a right changed during the comparison is never "repaired".
        try
        {
            $again = $this->buildPolicies( $quiet ) ;
        }
        catch( Throwable $exception )
        {
            $io->error( 'The graph could not be read a second time, nothing repaired : ' . $exception->getMessage() ) ;
            return ExitCode::FAILURE ;
        }

        if( $this->compare( $expected , $again ) !== [ self::DIFF_MISSING => [] , self::DIFF_EXTRA => [] ] )
        {
            $io->note( 'The graph changed during the comparison : nothing is repaired, the next pass decides.' ) ;
            return ExitCode::SUCCESS ;
        }

        $this->report( $io , $missing , $extra ) ;

        if( !$apply )
        {
            $io->warning( 'The Casbin copy differs from the graph. Run again with --apply to repair it.' ) ;
            return ExitCode::FAILURE ;
        }

        try
        {
            $this->writePolicies( $expected ) ;
        }
        catch( Throwable $exception )
        {
            $io->error( 'rbac could not be rewritten, it keeps its rows : ' . $exception->getMessage() ) ;
            return ExitCode::FAILURE ;
        }

        $this->raisePolicyVersion( $io ) ;

        $this->journal?->warning( 'CasbinDoctor: rbac differed from the authorization graph and was rewritten — ' . count( $missing ) . ' row(s) put back, ' . count( $extra ) . ' taken out.' ) ;

        $io->success( 'The Casbin copy is repaired : ' . count( $missing ) . ' row(s) put back, ' . count( $extra ) . ' taken out.' ) ;

        $this->sendAlert( $io , $missing , $extra ) ;

        return ExitCode::SUCCESS ;
    }

    /**
     * Prints how many rows are missing and too many, and a few of each.
     *
     * @param SymfonyStyle $io      The output.
     * @param list<string> $missing The keys of the rows missing from `rbac`.
     * @param list<string> $extra   The keys of the rows too many in `rbac`.
     *
     * @return void
     */
    private function report( SymfonyStyle $io , array $missing , array $extra ) :void
    {
        $io->section( count( $missing ) . ' row(s) missing from rbac' ) ;

        foreach( array_slice( $missing , 0 , self::EXAMPLES ) as $key )
        {
            $io->writeln( '  + ' . $this->ruleText( $key ) ) ;
        }

        $io->section( count( $extra ) . ' row(s) too many in rbac' ) ;

        foreach( array_slice( $extra , 0 , self::EXAMPLES ) as $key )
        {
            $io->writeln( '  - ' . $this->ruleText( $key ) ) ;
        }
    }

    /**
     * Turns a row key into what a reader expects : `p, sales, my-api, /things, GET, allow`.
     *
     * @param string $key The key built by {@see self::ruleKey()}.
     *
     * @return string
     */
    private function ruleText( string $key ) :string
    {
        return implode( ', ' , array_filter( explode( "\t" , $key ) , fn( string $part ) => $part !== '' ) ) ;
    }

    /**
     * Emails the recipients of `[harvest.alerts]` that a drift was repaired.
     *
     * @param SymfonyStyle   $io      Where the outcome is said.
     * @param list<string>   $missing The keys of the rows put back.
     * @param list<string>   $extra   The keys of the rows taken out.
     *
     * @return void
     */
    private function sendAlert( SymfonyStyle $io , array $missing , array $extra ) :void
    {
        $emails     = $this->alerts[ Config::EMAILS ] ?? [] ;
        $recipients = array_values( array_filter( is_array( $emails ) ? $emails : [] , fn( $email ) => is_string( $email ) && trim( $email ) !== '' ) ) ;
        $from       = $this->sender[ Config::FROM ] ?? null ;

        if( !boolval( $this->alerts[ Config::ENABLED ] ?? false ) || $recipients === [] || $this->mailer === null || !is_string( $from ) || trim( $from ) === '' )
        {
            $io->writeln( '🔕 No alert sent : [harvest.alerts] is disabled, has no recipient, or [smtp] has no sender.' ) ;
            return ;
        }

        $environment = $this->alerts[ Config::ENVIRONMENT ] ?? null ;
        $environment = is_string( $environment ) && trim( $environment ) !== '' ? strtoupper( trim( $environment ) ) : self::UNKNOWN_ENVIRONMENT ;

        $subject = "[$environment] Droits Casbin réparés : " . count( $missing ) . ' remise(s), ' . count( $extra ) . ' retirée(s)' ;

        $lines =
        [
            alertOrigin( $environment , $this->alerts[ Config::MACHINE ] ?? null , $this->instance ) ,
            '' ,
            "La copie des droits (rbac) ne correspondait plus aux liaisons de l'administration. Elle a été réécrite à partir des liaisons." ,
            '' ,
            'Règles remises : ' . count( $missing ) ,
            ...array_map( fn( string $key ) => '  + ' . $this->ruleText( $key ) , array_slice( $missing , 0 , self::EXAMPLES ) ) ,
            '' ,
            'Règles retirées : ' . count( $extra ) ,
            ...array_map( fn( string $key ) => '  - ' . $this->ruleText( $key ) , array_slice( $extra , 0 , self::EXAMPLES ) ) ,
            '' ,
            "Une dérive veut dire qu'une synchronisation en direct a échoué : chercher « CasbinSync » dans le journal de l'API." ,
        ] ;

        try
        {
            $fromName = $this->sender[ Config::FROM_NAME ] ?? '' ;

            $this->mailer->send
            (
                new Email()
                    ->from    ( new Address( trim( $from ) , is_string( $fromName ) ? $fromName : '' ) )
                    ->to      ( ...array_map( fn( string $recipient ) => new Address( trim( $recipient ) ) , $recipients ) )
                    ->subject ( $subject )
                    ->text    ( implode( "\n" , $lines ) )
            ) ;
        }
        catch( Throwable $exception )
        {
            $io->error( 'The alert was not sent : ' . $exception->getMessage() ) ;
            return ;
        }

        $io->writeln( '📧 Alert sent to ' . implode( ', ' , $recipients ) ) ;
    }
}
