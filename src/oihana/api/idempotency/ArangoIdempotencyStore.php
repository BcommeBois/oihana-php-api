<?php

namespace oihana\api\idempotency ;

use RuntimeException ;
use Throwable ;

use oihana\arango\clients\exceptions\ArangoException ;
use oihana\arango\clients\exceptions\ConflictException ;
use oihana\arango\clients\exceptions\enums\ErrorCode ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\db\enums\Clause ;
use oihana\arango\db\enums\Operation ;
use oihana\arango\enums\Arango ;
use oihana\arango\models\Documents ;
use oihana\enums\Char ;
use oihana\middleware\idempotency\IdempotencyRecord ;
use oihana\middleware\idempotency\IdempotencyStore ;

use org\schema\constants\Schema ;

use function oihana\arango\db\operations\aqlFilter ;
use function oihana\arango\db\operations\aqlFor ;
use function oihana\arango\db\operations\aqlReturn ;
use function oihana\arango\db\operations\aqlUpdate ;
use function oihana\arango\db\operators\equal ;
use function oihana\arango\db\operators\lessThanOrEqual ;
use function oihana\core\objects\toAssociativeArray ;
use function oihana\core\strings\compile ;
use function oihana\core\strings\key ;

/**
 * The {@see IdempotencyStore} of the API : one document per idempotency key in an ArangoDB
 * collection, first the claim of the running request, then the response kept for a replay.
 *
 * - **Claim** — the atomic insert of a document whose `_key` is the store key. A second
 *   request carrying the same key gets ArangoDB's unique-key error (1210) and reads the
 *   document instead. 🚨 Only that error means « the key exists » : any other failure is
 *   raised, never read as a held key.
 * - **Expiry** — every document carries `expires` (Unix seconds) : the end of the lease while
 *   the request runs, the end of the TTL once the response is kept. The TTL index on `expires`
 *   removes it — but its sweeper only passes every thirty seconds or so, so a document past
 *   its `expires` may still be there. It is read as absent, and a lapsed claim is taken over
 *   by a **conditional** replace (`expires <= now`), never by a blind delete that could erase
 *   the fresh claim of another process.
 *
 * @package oihana\api\idempotency
 * @author  Marc Alcaraz
 */
class ArangoIdempotencyStore implements IdempotencyStore
{
    /**
     * @param Documents $model The model of the idempotency collection.
     * @param ?callable $clock Optional `fn(): int` returning the current Unix timestamp. Defaults to `time()`.
     */
    public function __construct( Documents $model , ?callable $clock = null )
    {
        $this->model = $model ;
        $this->clock = $clock ;
    }

    /**
     * The bind name of the claim written by a takeover.
     */
    private const string BIND_CLAIM = 'idempotencyClaim' ;

    /**
     * The bind name of the store key a takeover targets.
     */
    private const string BIND_KEY = 'idempotencyKey' ;

    /**
     * The bind name of the current time a takeover compares `expires` to.
     */
    private const string BIND_NOW = 'idempotencyNow' ;

    /**
     * The optional injected clock.
     *
     * @var ?callable(): int
     */
    private $clock ;

    /**
     * The model of the idempotency collection.
     */
    private Documents $model ;

    /**
     * {@inheritdoc}
     *
     * @throws RuntimeException When the key can neither be claimed nor read.
     * @throws Throwable        When ArangoDB fails for another reason than an existing key.
     */
    public function begin( string $key , string $fingerprint , int $lease ) :?IdempotencyRecord
    {
        $now   = $this->now() ;
        $claim = new IdempotencyRecord( $fingerprint , $now + $lease ) ;

        for ( $attempt = 0 ; $attempt < 2 ; $attempt++ )
        {
            if ( $this->insertDocument( $key , $claim ) )
            {
                return null ;
            }

            $held = $this->read( $key ) ;

            if ( $held === null )
            {
                continue ; // removed by the TTL sweeper between the insert and the read
            }

            if ( ( $held[ Schema::EXPIRES ] ?? 0 ) > $now )
            {
                return IdempotencyRecord::fromArray( $held ) ;
            }

            if ( $this->takeOver( $key , $claim , $now ) )
            {
                return null ;
            }
        }

        throw new RuntimeException( 'The idempotency key could neither be claimed nor read.' ) ;
    }

    /**
     * {@inheritdoc}
     *
     * @throws RuntimeException When the claim lapsed and another request claimed the key meanwhile.
     * @throws Throwable        When ArangoDB fails.
     */
    public function complete( string $key , IdempotencyRecord $record , int $ttl ) :void
    {
        $expires = $this->now() + $ttl ;

        if ( $this->model->replace( [ Arango::DOC => $this->document( $key , $record , $expires ) , Arango::VALUE => $key ] ) !== null )
        {
            return ;
        }

        if ( !$this->insertDocument( $key , $record , $expires ) )
        {
            throw new RuntimeException( 'The idempotency response could not be kept : the key was claimed again meanwhile.' ) ;
        }
    }

    /**
     * {@inheritdoc}
     *
     * A document past its `expires`, which the TTL sweeper has not removed yet, is read as absent.
     *
     * @throws Throwable When ArangoDB fails.
     */
    public function find( string $key ) :?IdempotencyRecord
    {
        $held = $this->read( $key ) ;

        if ( $held === null || ( $held[ Schema::EXPIRES ] ?? 0 ) <= $this->now() )
        {
            return null ;
        }

        return IdempotencyRecord::fromArray( $held ) ;
    }

    /**
     * {@inheritdoc}
     *
     * @throws Throwable When ArangoDB fails.
     */
    public function release( string $key ) :void
    {
        $this->model->delete( [ Arango::VALUE => $key ] ) ;
    }

    /**
     * Builds the stored document of a record : its fields, the store key and the expiry.
     *
     * @param string            $key     The store key.
     * @param IdempotencyRecord $record  The record.
     * @param int               $expires The Unix timestamp at which the TTL index removes the document.
     *
     * @return array<string, mixed> The document.
     */
    private function document( string $key , IdempotencyRecord $record , int $expires ) :array
    {
        return
        [
            ...$record->toArray() ,
            Schema::_KEY    => $key ,
            Schema::CREATED => date( DATE_ATOM , $this->now() ) ,
            Schema::EXPIRES => $expires ,
        ] ;
    }

    /**
     * Inserts the document of a record ; a store key already taken answers `false`.
     *
     * @param string            $key     The store key.
     * @param IdempotencyRecord $record  The record.
     * @param ?int              $expires The expiry ; defaults to the end of the record's lease.
     *
     * @return bool `true` when inserted, `false` when the key exists.
     *
     * @throws Throwable When ArangoDB fails for another reason than an existing key.
     */
    private function insertDocument( string $key , IdempotencyRecord $record , ?int $expires = null ) :bool
    {
        try
        {
            $this->model->insert( [ Arango::DOC => $this->document( $key , $record , $expires ?? $record->lockedUntil ) ] ) ;
            return true ;
        }
        catch ( ArangoException $exception )
        {
            if ( $exception->errorNum === ErrorCode::ARANGO_UNIQUE_CONSTRAINT_VIOLATED )
            {
                return false ;
            }
            throw $exception ;
        }
    }

    /**
     * Reads the current Unix timestamp from the injected clock, or `time()`.
     *
     * @return int The current Unix timestamp.
     */
    private function now() :int
    {
        return ( $this->clock !== null ) ? ( $this->clock )() : time() ;
    }

    /**
     * Reads the stored document of a key, expired or not.
     *
     * @param string $key The store key.
     *
     * @return ?array<array-key, mixed> The document, or `null` when absent.
     *
     * @throws Throwable When ArangoDB fails.
     */
    private function read( string $key ) :?array
    {
        $document = $this->model->get( [ Arango::VALUE => $key ] ) ;

        return $document === null ? null : toAssociativeArray( $document ) ;
    }

    /**
     * Takes over a lapsed claim : replaces the document only while its `expires` is past, in
     * a single query, so two processes taking over at once never both win.
     *
     * @param string            $key   The store key.
     * @param IdempotencyRecord $claim The new claim.
     * @param int               $now   The current Unix timestamp.
     *
     * @return bool `true` when this process took the key over, `false` when another one did.
     *
     * @throws Throwable When ArangoDB fails for another reason than a write-write conflict.
     */
    private function takeOver( string $key , IdempotencyRecord $claim , int $now ) :bool
    {
        $binds = [] ;

        $query = compile
        ([
            aqlFor( [ AQL::IN => $this->model->bindCollection( $binds ) ] ) ,
            aqlFilter
            ([
                equal          ( key( Schema::_KEY    , AQL::DOC ) , $this->model->bind( $key , $binds , self::BIND_KEY ) ) ,
                lessThanOrEqual( key( Schema::EXPIRES , AQL::DOC ) , $this->model->bind( $now , $binds , self::BIND_NOW ) ) ,
            ]) ,
            aqlUpdate
            (
                [
                    AQL::DOC        => $this->model->bind( $this->document( $key , $claim , $claim->lockedUntil ) , $binds , self::BIND_CLAIM ) ,
                    AQL::COLLECTION => $this->model->bindCollection( $binds ) ,
                ] ,
                Operation::REPLACE
            ) ,
            aqlReturn( Clause::NEW . Char::DOT . Schema::_KEY ) ,
        ]) ;

        try
        {
            return $this->model->getFirstResult( $query , $binds , raw : true ) !== null ;
        }
        catch ( ConflictException )
        {
            return false ; // another process replaced the same document at the same instant
        }
    }
}
