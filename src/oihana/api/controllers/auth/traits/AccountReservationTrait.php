<?php

namespace oihana\api\controllers\auth\traits;

use Throwable;

use DI\Container;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

use oihana\middleware\idempotency\IdempotencyStore;

use function oihana\core\container\resolveDependency;

/**
 * Runs one request at a time on an account, for the gestures that ask Zitadel for a code.
 *
 * Zitadel keeps a single code of each kind per account : a new one replaces the former. The
 * API keeps the hash of the code it sent. When two requests cross, the hash kept here may be
 * the one of the first code while Zitadel only knows the second, and no link works.
 *
 * The account is claimed in an {@see IdempotencyStore}, whose claim is atomic. The second
 * request does not wait : it is told at once that the account is busy. The claim is given
 * back when the work ends, even on an exception, and lapses by itself after
 * {@see self::RESERVATION_LEASE} seconds when the process dies.
 *
 * Without a store, the work runs without a claim. The consumer class exposes its `$logger`.
 *
 * @package oihana\api\controllers\auth\traits
 * @author  Marc Alcaraz
 */
trait AccountReservationTrait
{
    /**
     * Initialization key of the store holding the claims : a service id or an instance.
     */
    public const string ACCOUNT_RESERVATIONS = 'accountReservations' ;

    /**
     * The seconds after which a claim nobody gave back lapses.
     */
    public const int RESERVATION_LEASE = 60 ;

    /**
     * The prefix of the key of a claim, followed by the key of the account.
     */
    public const string RESERVATION_PREFIX = 'account:' ;

    /**
     * The store holding the claims.
     */
    protected ?IdempotencyStore $accountReservations = null ;

    /**
     * Initializes the store of the claims from the `$init` array.
     *
     * @param array<string,mixed> $init      Reads {@see self::ACCOUNT_RESERVATIONS}.
     * @param Container|null      $container Used to resolve a service id.
     *
     * @return static
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    protected function initializeAccountReservations( array $init , ?Container $container ) :static
    {
        /** @var IdempotencyStore|null $store */
        $store = resolveDependency( $init[ self::ACCOUNT_RESERVATIONS ] ?? null , $container ) ;

        $this->accountReservations = $store ;

        return $this ;
    }

    /**
     * Runs the work while the account is claimed, or answers that it is busy.
     *
     * 🔑 The work reads the account itself : what was read before the claim may have changed.
     *
     * @template T
     *
     * @param string        $userKey The `_key` of the account.
     * @param callable(): T $work    What to run alone on this account.
     * @param callable(): T $busy    What to answer when another request holds the account.
     *
     * @return T
     *
     * @throws Throwable When the claim cannot be made, or when the work fails.
     */
    protected function whileAccountReserved( string $userKey , callable $work , callable $busy ) :mixed
    {
        if( $this->accountReservations === null )
        {
            return $work() ;
        }

        $key   = self::RESERVATION_PREFIX . $userKey ;
        $claim = bin2hex( random_bytes( 16 ) ) ;

        if( $this->accountReservations->begin( $key , $claim , self::RESERVATION_LEASE ) !== null )
        {
            return $busy() ;
        }

        try
        {
            return $work() ;
        }
        finally
        {
            $this->releaseAccount( $key , $claim ) ;
        }
    }

    /**
     * Gives a claim back, and never throws : the work is done, and the claim lapses by itself.
     *
     * A claim that lapsed during the work may belong to another request by now : it is left.
     *
     * @param string $key   The key of the claim.
     * @param string $claim The mark of the request that made it.
     *
     * @return void
     */
    private function releaseAccount( string $key , string $claim ) :void
    {
        try
        {
            if( $this->accountReservations?->find( $key )?->fingerprint === $claim )
            {
                $this->accountReservations->release( $key ) ;
            }
        }
        catch( Throwable $e )
        {
            $this->logger?->warning( "The claim $key could not be given back: " . $e->getMessage() ) ;
        }
    }
}
