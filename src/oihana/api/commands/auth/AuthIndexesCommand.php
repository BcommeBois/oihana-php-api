<?php

namespace oihana\api\commands\auth ;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use oihana\api\middlewares\AuditLog;
use oihana\arango\clients\collection\indexes\enums\IndexField;
use oihana\arango\clients\exceptions\ArangoException;
use oihana\arango\db\enums\IndexType;
use oihana\arango\db\options\indexes\PersistentIndexOptions;
use oihana\arango\db\options\indexes\TTLIndexOptions;
use oihana\arango\models\traits\ArangoTrait;
use oihana\commands\enums\ExitCode;
use oihana\commands\Kernel;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use ReflectionException;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use org\schema\constants\Schema;

use xyz\oihana\schema\auth\Invitation;
use xyz\oihana\schema\auth\OAuthClient;
use xyz\oihana\schema\auth\PasswordReset;
use xyz\oihana\schema\auth\Service;
use xyz\oihana\schema\auth\Session;

/**
 * Creates or updates indexes on authentication ArangoDB collections.
 *
 * The collection names to operate on are injected via the
 * `$init[ self::COLLECTIONS ]` map, keyed by the semantic constants
 * exposed below (e.g. `self::USERS => 'users'`). Only collections
 * actually present in the map are processed — a project that does not
 * use `oauth_clients`, for example, can omit the entry and the command
 * silently skips it. Index specifications themselves stay in the
 * command because they encode auth-domain knowledge (TTL on session
 * expiration, unique sparse on user.email, etc.).
 *
 * Idempotent : ArangoDB answers an existing index as is, so a re-run prints the same `✓` lines.
 *
 * An invitation and a password reset hold an email address. {@see self::PURGE_AFTER} says how many days they are kept once
 * they have ended ; ArangoDB removes them, through an index this command creates, replaces when the number of days changes,
 * and removes when nothing is to be purged.
 *
 * An index ArangoDB refuses — a unique index over duplicated values, a definition clashing with an
 * existing one — is marked `✗`, its reason written to the API log, and the command exits with a
 * failure. `bun auth:materialize` chains its steps with `&&`, so it stops there too, before the seeds
 * are imported : a missing index is never announced as ready.
 *
 * Usage:
 * ```shell
 * bin/console.php command:auth:indexes
 * ```
 *
 * @package oihana\api\commands\auth
 * @author  Marc Alcaraz
 */
class AuthIndexesCommand extends Kernel
{
    /**
     * Creates a new AuthIndexesCommand instance.
     *
     * @param string|null          $name      The name of the command.
     * @param Container|null       $container The DI container, which gives the database.
     * @param array<string, mixed> $init      The options of the command :
     *                                        - {@see self::COLLECTIONS} the collections to index, by semantic key
     *                                        - {@see self::PURGE_AFTER} the days an ended invitation or password reset is
     *                                          kept, by semantic key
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

        $this->collections = $init[ self::COLLECTIONS ] ?? [] ;
        $this->purgeAfter  = $init[ self::PURGE_AFTER ] ?? [] ;
    }

    use ArangoTrait ;

    /**
     * `$init` key carrying the `[ semantic key => Arango collection name ]` map.
     */
    public const string COLLECTIONS = 'collections' ;

    /**
     * `$init` key carrying the `[ semantic key => number of days ]` map : how long a document is kept once it has ended.
     * Read for {@see self::INVITATIONS} and {@see self::PASSWORD_RESETS}. `0`, or no entry : never removed.
     */
    public const string PURGE_AFTER = 'purgeAfter' ;

    // Semantic keys expected in the COLLECTIONS map. The command
    // processes only the entries actually present, so a project can
    // pick the subset it cares about.

    /**
     * The key of the audit logs in the {@see self::COLLECTIONS} map.
     */
    public const string AUDIT_LOGS = 'auditLogs' ;

    /**
     * The key of the invitations.
     */
    public const string INVITATIONS = 'invitations' ;

    /**
     * The key of the OAuth clients.
     */
    public const string OAUTH_CLIENTS = 'oauthClients' ;

    /**
     * The key of the password resets.
     */
    public const string PASSWORD_RESETS = 'passwordResets' ;

    /**
     * The key of the roles.
     */
    public const string ROLES = 'roles' ;

    /**
     * The key of the machine-to-machine services.
     */
    public const string SERVICES = 'services' ;

    /**
     * The key of the sessions.
     */
    public const string SESSIONS = 'sessions' ;

    /**
     * The key of the users.
     */
    public const string USERS = 'users' ;

    /**
     * The seconds of a day : the days of {@see self::PURGE_AFTER} are given to ArangoDB in seconds.
     */
    private const int SECONDS_PER_DAY = 86400 ;

    /**
     * Map of `[ semantic key => Arango collection name ]` populated from
     * the DI definition. Empty by default — every method below short-
     * circuits when its key is missing.
     *
     * @var array<string, string>
     */
    public array $collections = [] ;

    /**
     * The days an ended document is kept, by semantic key, populated from the DI definition. Empty by default : nothing is
     * removed.
     *
     * @var array<string, int>
     */
    public array $purgeAfter = [] ;

    /**
     * How many indexes failed during the current run.
     *
     * @var int
     */
    private int $failedIndexes = 0 ;

    /**
     * Executes the current command.
     *
     * An index that cannot be created is marked `✗` and the command exits with a failure — which
     * also stops a chain such as `bun auth:materialize` before it imports the seeds.
     *
     * @param InputInterface  $input  The input of the command, which reads no argument.
     * @param OutputInterface $output Where each index is told.
     *
     * @return int The exit code : a failure as soon as one index is refused.
     *
     * @throws ReflectionException
     */
    protected function execute( InputInterface $input , OutputInterface $output ) :int
    {
        [ $io , $timestamp ] = $this->startCommand( $input , $output ) ;

        $io->title( 'Auth Indexes' ) ;

        $this->failedIndexes = 0 ;

        $this->createAuditIndexes          ( $io ) ;
        $this->createInvitationsIndexes    ( $io ) ;
        $this->createOAuthClientsIndexes   ( $io ) ;
        $this->createPasswordResetsIndexes ( $io ) ;
        $this->createRolesIndexes          ( $io ) ;
        $this->createServicesIndexes       ( $io ) ;
        $this->createSessionsIndexes       ( $io ) ;
        $this->createUsersIndexes          ( $io ) ;

        if( $this->failedIndexes > 0 )
        {
            $io->error( "$this->failedIndexes index(es) failed — the reason of each is in the API log." ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        $io->success( 'Indexes ready.' ) ;

        return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
    }

    // =========================================================================
    // Protected
    // =========================================================================

    /**
     * Creates the required indexes for the audit_logs collection.
     *
     * - TTL index on purgeAt: auto-delete old audit logs after configured delay
     * - Persistent index on [agent, created]: fast user activity listing
     * - Persistent index on created: the listing of every account, the most recent first, and of a period. Without it
     *   the whole collection is read and sorted for each page
     *
     * @param SymfonyStyle $io Where each index is told.
     *
     * @return void
     *
     * @throws ReflectionException
     */
    protected function createAuditIndexes( SymfonyStyle $io ) :void
    {
        $collection = $this->collections[ self::AUDIT_LOGS ] ?? null ;

        if( !$collection )
        {
            return ;
        }

        $io->section( 'Audit indexes' ) ;

        // TTL index: auto-purge old audit logs (purgeAt set by AuditLog middleware)
        $this->tryCreateIndex
        (
            $io ,
            $collection ,
            $this->ttlIndex( AuditLog::PURGE_AT ) ,
            "TTL index on <comment>$collection.purgeAt</comment>"
        ) ;

        // Persistent index: fast user activity listing
        $this->tryCreateIndex
        (
            $io ,
            $collection ,
            $this->persistentIndex( [ Schema::AGENT , Schema::CREATED ] ) ,
            "Persistent index on <comment>$collection.[agent, created]</comment>"
        ) ;

        // Persistent index: the listing of every account, the most recent first
        $this->tryCreateIndex
        (
            $io ,
            $collection ,
            $this->persistentIndex( [ Schema::CREATED ] ) ,
            "Persistent index on <comment>$collection.created</comment>"
        ) ;
    }

    /**
     * Creates the required indexes for the invitations collection.
     *
     * - Persistent unique sparse index on token: fast lookup on /invitations/accept,
     *   enforces uniqueness of active invitation tokens. Sparse so null tokens
     *   (SMTP retry state, sentCount=0) do not collide.
     * - Persistent index on [object, actionStatus]: fast listing of a user's
     *   pending invitations and admin/history views.
     * - TTL index on endTime: removes an invitation, whatever became of it, once
     *   it has ended for the days of {@see self::PURGE_AFTER}. Without them, none.
     *
     * `endTime` is when the link stops working, written at the creation : the
     * invitations stored before the index are removed too.
     *
     * @param SymfonyStyle $io Where each index is told.
     *
     * @return void
     *
     * @throws ReflectionException
     */
    protected function createInvitationsIndexes( SymfonyStyle $io ) :void
    {
        $collection = $this->collections[ self::INVITATIONS ] ?? null ;

        if( !$collection )
        {
            return ;
        }

        $io->section( 'Invitations indexes' ) ;

        $this->tryCreateIndex
        (
            $io ,
            $collection ,
            $this->persistentIndex( [ Invitation::TOKEN ] , unique: true , sparse: true ) ,
            "Persistent index on <comment>$collection.token</comment>"
        ) ;

        $this->tryCreateIndex
        (
            $io ,
            $collection ,
            $this->persistentIndex( [ Schema::OBJECT , Schema::ACTION_STATUS ] ) ,
            "Persistent index on <comment>$collection.[object, actionStatus]</comment>"
        ) ;

        $this->purgeEnded( $io , self::INVITATIONS , $collection ) ;
    }

    /**
     * Creates the required indexes for the oauth_clients collection.
     *
     * - Persistent unique index on clientId: fast resolution at session creation time,
     *   enforces the 1-to-1 mapping between Zitadel OIDC client ID and local document.
     *
     * @param SymfonyStyle $io Where each index is told.
     *
     * @return void
     *
     * @throws ReflectionException
     */
    protected function createOAuthClientsIndexes( SymfonyStyle $io ) :void
    {
        $collection = $this->collections[ self::OAUTH_CLIENTS ] ?? null ;

        if( !$collection )
        {
            return ;
        }

        $io->section( 'OAuth clients indexes' ) ;

        $this->tryCreateIndex
        (
            $io ,
            $collection ,
            $this->persistentIndex( [ OAuthClient::CLIENT_ID ] , unique: true ) ,
            "Persistent unique index on <comment>$collection.clientId</comment>"
        ) ;
    }

    /**
     * Creates the required indexes for the password_resets collection.
     *
     * - Persistent unique sparse index on token: fast lookup on /password-reset/accept,
     *   enforces uniqueness of active reset tokens. Sparse so null tokens
     *   (rows persisted before the Zitadel call returned the code) do not collide.
     * - Persistent index on [object, actionStatus]: fast listing of a user's
     *   pending reset requests, admin/history views, and lazy expiration scans.
     * - TTL index on endTime: removes a request once it has ended for the days
     *   of {@see self::PURGE_AFTER}, same convention as the invitations collection.
     *
     * @param SymfonyStyle $io Where each index is told.
     *
     * @return void
     *
     * @throws ReflectionException
     */
    protected function createPasswordResetsIndexes( SymfonyStyle $io ) :void
    {
        $collection = $this->collections[ self::PASSWORD_RESETS ] ?? null ;

        if( !$collection )
        {
            return ;
        }

        $io->section( 'Password resets indexes' ) ;

        $this->tryCreateIndex
        (
            $io ,
            $collection ,
            $this->persistentIndex( [ PasswordReset::TOKEN ] , unique: true , sparse: true ) ,
            "Persistent index on <comment>$collection.token</comment>"
        ) ;

        $this->tryCreateIndex
        (
            $io ,
            $collection ,
            $this->persistentIndex( [ Schema::OBJECT , Schema::ACTION_STATUS ] ) ,
            "Persistent index on <comment>$collection.[object, actionStatus]</comment>"
        ) ;

        $this->purgeEnded( $io , self::PASSWORD_RESETS , $collection ) ;
    }

    /**
     * Creates the required indexes for the roles collection.
     *
     * - Persistent unique index on `name`: race-condition guardrail against
     *   concurrent POST/PATCH operations submitting the same canonical name.
     *   The application-level check in {@see RolesController::assertUniqueName}
     *   delivers a clean 409 first; this index ensures the database itself
     *   refuses a duplicate even if the check is somehow bypassed.
     *
     *   Names are stored canonical (trim + lowercase, ASCII regex enforced
     *   by RoleNameRule), so a plain unique index on the raw value already
     *   covers case-insensitive uniqueness — no `LOWER()` projection needed.
     *
     * @param SymfonyStyle $io Where each index is told.
     *
     * @return void
     *
     * @throws ReflectionException
     */
    protected function createRolesIndexes( SymfonyStyle $io ) :void
    {
        $collection = $this->collections[ self::ROLES ] ?? null ;

        if( !$collection )
        {
            return ;
        }

        $io->section( 'Roles indexes' ) ;

        $this->tryCreateIndex
        (
            $io ,
            $collection ,
            $this->persistentIndex( [ Schema::NAME ] , unique: true ) ,
            "Persistent unique index on <comment>$collection.name</comment>"
        ) ;
    }

    /**
     * Creates the required indexes for the services collection.
     *
     * - Persistent unique sparse index on clientId : enforces the
     *   1-to-1 mapping between the Zitadel M2M Service-User and the
     *   local document. Without this, two concurrent POST /services
     *   bound to the same OIDC client could land in Arango, with
     *   downstream resolvers (token introspection, M2M routing)
     *   picking the wrong row. Sparse so service rows created before
     *   their Zitadel app is provisioned (clientId=null) do not
     *   collide with each other.
     *
     * @param SymfonyStyle $io Where each index is told.
     *
     * @return void
     *
     * @throws ReflectionException
     */
    protected function createServicesIndexes( SymfonyStyle $io ) :void
    {
        $collection = $this->collections[ self::SERVICES ] ?? null ;

        if( !$collection )
        {
            return ;
        }

        $io->section( 'Services indexes' ) ;

        $this->tryCreateIndex
        (
            $io ,
            $collection ,
            $this->persistentIndex( [ Service::CLIENT_ID ] , unique: true , sparse: true ) ,
            "Persistent unique index on <comment>$collection.clientId</comment>"
        ) ;
    }

    /**
     * Creates the required indexes for the sessions collection.
     *
     * - TTL index on expiresAt: auto-delete expired sessions never revoked (zombies)
     * - Persistent index on tokenHash: fast session lookup by token
     * - Persistent index on [userId, clientId, active]: fast listing of user sessions
     *   per OIDC client (also covers [userId, active] prefix lookups)
     * - Persistent sparse index on id (Zitadel sid): fast lookup at the
     *   `isSidRevoked` guardrail in {@see \oihana\api\middlewares\CheckJwtAuthentication::lazyCreateSession()}.
     *   Sparse so legacy rows missing a sid do not bloat the index ; not
     *   declared unique to stay tolerant of historical duplicates from
     *   the Lot 6 backfill (a future audit + migration can promote it to
     *   unique once duplicates are reconciled).
     *
     * @param SymfonyStyle $io Where each index is told.
     *
     * @return void
     *
     * @throws ReflectionException
     */
    protected function createSessionsIndexes( SymfonyStyle $io ) :void
    {
        $collection = $this->collections[ self::SESSIONS ] ?? null ;

        if( !$collection )
        {
            return ;
        }

        $io->section( 'Sessions indexes' ) ;

        $this->tryCreateIndex
        (
            $io ,
            $collection ,
            $this->ttlIndex( Session::EXPIRES_AT ) ,
            "TTL index on <comment>$collection.expiresAt</comment>"
        ) ;

        $this->tryCreateIndex
        (
            $io ,
            $collection ,
            $this->persistentIndex( [ Session::TOKEN_HASH ] , unique: true , sparse: true ) ,
            "Persistent index on <comment>$collection.tokenHash</comment>"
        ) ;

        $this->tryCreateIndex
        (
            $io ,
            $collection ,
            $this->persistentIndex( [ Session::USER_ID , Session::CLIENT_ID , Schema::ACTIVE ] ) ,
            "Persistent index on <comment>$collection.[userId, clientId, active]</comment>"
        ) ;

        $this->tryCreateIndex
        (
            $io ,
            $collection ,
            $this->persistentIndex( [ Schema::ID ] , sparse: true ) ,
            "Persistent sparse index on <comment>$collection.id</comment> (Zitadel sid revocation lookup)"
        ) ;
    }

    /**
     * Creates the required indexes for the users collection.
     *
     * - Persistent unique sparse index on email : enforces "one user per
     *   email address" at the database level. Without this, two POST /users
     *   with the same email would yield two distinct Arango docs sharing
     *   one Zitadel identifier (Zitadel deduplicates via findUserByEmail
     *   but Arango does not), leading to silent state corruption on login
     *   (SessionCreatorTrait upserts on the first match, the other doc
     *   becomes a ghost). Sparse so anonymised users (email=null) do not
     *   collide with each other.
     *
     * - Persistent unique sparse index on identifier : enforces the
     *   1-to-1 mapping between Zitadel user id and local document. Sparse
     *   for the same anonymisation reason and so legacy users imported
     *   without an identifier (test fixtures, edge cases) do not collide.
     *
     * Idempotent : if the collection already has duplicate values when
     * the index is first created, ArangoDB returns an error pinpointing
     * the duplicates — clean them up manually then re-run the command.
     *
     * @param SymfonyStyle $io Where each index is told.
     *
     * @return void
     *
     * @throws ReflectionException
     */
    protected function createUsersIndexes( SymfonyStyle $io ) :void
    {
        $collection = $this->collections[ self::USERS ] ?? null ;

        if( !$collection )
        {
            return ;
        }

        $io->section( 'Users indexes' ) ;

        $this->tryCreateIndex
        (
            $io ,
            $collection ,
            $this->persistentIndex( [ Schema::EMAIL ] , unique: true , sparse: true ) ,
            "Persistent unique index on <comment>$collection.email</comment>"
        ) ;

        $this->tryCreateIndex
        (
            $io ,
            $collection ,
            $this->persistentIndex( [ Schema::IDENTIFIER ] , unique: true , sparse: true ) ,
            "Persistent unique index on <comment>$collection.identifier</comment>"
        ) ;
    }

    /**
     * Drops an index of a collection.
     *
     * @param string $id The identifier of the index, with the name of its collection : `invitations/1234`.
     *
     * @return bool Whether the index is dropped. The reason of a refusal is in the API log.
     */
    protected function dropTtlIndex( string $id ) :bool
    {
        return $this->getDatabase()->dropIndex( $id ) ;
    }

    /**
     * Reads the TTL indexes of a collection.
     *
     * @param string $collection The name of the collection.
     *
     * @return array<string, int> The seconds each one waits before it removes a document, by identifier of index.
     *
     * @throws ArangoException When the indexes cannot be read.
     */
    protected function ttlIndexes( string $collection ) :array
    {
        $indexes = [] ;

        foreach( $this->getDatabase()->getIndexes( $collection ) as $index )
        {
            if( ( $index[ IndexField::TYPE ] ?? null ) === IndexType::TTL )
            {
                $indexes[ (string) $index[ IndexField::ID ] ] = (int) ( $index[ IndexField::EXPIRE_AFTER ] ?? 0 ) ;
            }
        }

        return $indexes ;
    }

    // =========================================================================
    // Private
    // =========================================================================

    /**
     * Builds a persistent index definition with optional unique / sparse flags.
     *
     * @param list<string> $fields Index fields, in order.
     * @param bool         $unique Whether the index should reject duplicates.
     * @param bool         $sparse Whether the index should ignore null values.
     *
     * @return PersistentIndexOptions The definition, ready for {@see self::tryCreateIndex()}.
     */
    private function persistentIndex( array $fields , bool $unique = false , bool $sparse = false ) :PersistentIndexOptions
    {
        $index         = new PersistentIndexOptions() ;
        $index->fields = $fields ;
        $index->unique = $unique ;
        $index->sparse = $sparse ;
        return $index ;
    }

    /**
     * Builds a TTL index definition that removes a document at the date held
     * in the given field, or some time after it.
     *
     * No delay when the field carries the date of removal itself (purgeAt,
     * expiresAt) ; a delay when it carries another date, such as the end of
     * an invitation.
     *
     * @param string $field       The field that carries the date.
     * @param int    $expireAfter The seconds between that date and the removal.
     *
     * @return TTLIndexOptions The definition, ready for {@see self::tryCreateIndex()}.
     */
    private function ttlIndex( string $field , int $expireAfter = 0 ) :TTLIndexOptions
    {
        $index              = new TTLIndexOptions() ;
        $index->fields      = [ $field ] ;
        $index->expireAfter = $expireAfter ;
        return $index ;
    }

    /**
     * Has the documents of a collection removed once they have ended for the days of {@see self::PURGE_AFTER}, or never.
     *
     * 🔑 **An index is never changed, only replaced.** ArangoDB refuses a second TTL index on a collection : when the number of
     * days changes, the former one is dropped first. It is dropped too when nothing is to be removed any more — left there, it
     * would go on removing what the configuration says to keep.
     *
     * @param SymfonyStyle $io         Where the result is told.
     * @param string       $key        The semantic key of the collection.
     * @param string       $collection The name of the collection.
     *
     * @return void
     *
     * @throws ReflectionException
     */
    private function purgeEnded( SymfonyStyle $io , string $key , string $collection ) :void
    {
        $days        = max( 0 , (int) ( $this->purgeAfter[ $key ] ?? 0 ) ) ;
        $expireAfter = $days * self::SECONDS_PER_DAY ;
        $label       = "TTL index on <comment>$collection.endTime</comment>" ;

        try
        {
            foreach( $this->ttlIndexes( $collection ) as $id => $current )
            {
                if( $days > 0 && $current === $expireAfter )
                {
                    continue ;
                }

                if( !$this->dropTtlIndex( $id ) )
                {
                    $this->failedIndexes++ ;
                    $io->writeln( "  <error>✗</error> $label, the former one cannot be dropped — see the API log for the reason" ) ;
                    return ;
                }
            }
        }
        catch( ArangoException $exception )
        {
            $this->failedIndexes++ ;
            $io->writeln( "  <error>✗</error> $label, the indexes cannot be read : " . $exception->getMessage() ) ;
            return ;
        }

        if( $days === 0 )
        {
            $io->writeln( "  <comment>·</comment> No $label : an ended document is never removed" ) ;
            return ;
        }

        $this->tryCreateIndex( $io , $collection , $this->ttlIndex( Schema::END_TIME , $expireAfter ) , "$label, $days day(s) after" ) ;
    }

    /**
     * Creates an index on the given collection and says how it went : `✓` when ArangoDB answers the
     * index, `✗` when it does not.
     *
     * An index that already exists with the same definition is answered as is by ArangoDB, so a
     * re-run prints `✓` again. The library catches a refusal — a unique index over duplicated values,
     * an index clashing with another definition — writes it to the API log as a warning and answers
     * `null` : that is the `✗`, counted in {@see self::$failedIndexes}.
     *
     * @param SymfonyStyle                           $io         Where the result is told.
     * @param string                                 $collection The name of the collection.
     * @param PersistentIndexOptions|TTLIndexOptions $index      The definition of the index.
     * @param string                                 $label      How the index is told.
     *
     * @return bool Whether the index exists after the call.
     *
     * @throws ReflectionException
     */
    private function tryCreateIndex( SymfonyStyle $io , string $collection , PersistentIndexOptions|TTLIndexOptions $index , string $label ) :bool
    {
        if( $this->createIndex( $collection , $index ) )
        {
            $io->writeln( "  <info>✓</info> $label" ) ;
            return true ;
        }

        $this->failedIndexes++ ;
        $io->writeln( "  <error>✗</error> $label — see the API log for the reason" ) ;
        return false ;
    }
}
