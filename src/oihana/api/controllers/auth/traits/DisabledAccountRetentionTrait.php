<?php

namespace oihana\api\controllers\auth\traits ;

use Throwable ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;

use org\iso\Iso8601Format ;
use org\schema\constants\Schema ;

use xyz\oihana\schema\auth\User ;
use xyz\oihana\schema\constants\Oihana ;
use xyz\oihana\schema\constants\UserStatus ;

/**
 * How long a disabled account is kept, and which ones are never removed.
 *
 * The rule is written once : {@see \oihana\api\commands\auth\AuthUsersPurgeCommand} removes the accounts by it, and
 * {@see \oihana\api\controllers\auth\UsersController} tells from when an account may be removed. They cannot disagree.
 *
 * An account is removed once it has been disabled for {@see self::PURGE_DISABLED_AFTER} days. A protected account and a superadmin
 * never are, and nobody is when the superadmin role cannot be found : nothing would tell who holds it.
 *
 * The class gives its models by {@see SuperadminGuardTrait}, and calls {@see self::initializePurgeDisabledAfter()}.
 *
 * @package oihana\api\controllers\auth\traits
 * @author  Marc Alcaraz
 */
trait DisabledAccountRetentionTrait
{
    use SuperadminGuardTrait ;

    /**
     * What keeps a protected account.
     */
    protected const string KEPT_PROTECTED = 'protected' ;

    /**
     * What keeps the account of a superadmin.
     */
    protected const string KEPT_SUPERADMIN = 'superadmin' ;

    /**
     * `$init` key carrying the days a disabled account is kept ; 0 keeps it for ever.
     */
    public const string PURGE_DISABLED_AFTER = 'purgeDisabledAfter' ;

    /**
     * The seconds of a day.
     */
    protected const int SECONDS_PER_DAY = 86400 ;

    /**
     * The days a disabled account is kept ; 0 keeps it for ever, and so does null, when nothing was said.
     *
     * @var int|null
     */
    public ?int $purgeDisabledAfter = null ;

    /**
     * Tells what keeps a disabled account for ever, however long it has been disabled.
     *
     * @param object $account        The account, with its key and its `protected` field.
     * @param object $superadminRole The role {@see SuperadminGuardTrait::findSuperadminRole()} returned.
     *
     * @return string|null {@see self::KEPT_PROTECTED}, {@see self::KEPT_SUPERADMIN}, or null when nothing keeps it.
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws Throwable When the roles of the account cannot be read.
     */
    protected function disabledAccountKeptBy( object $account , object $superadminRole ) :?string
    {
        return match( true )
        {
            (bool) ( $account->{ Oihana::PROTECTED } ?? false )                              => self::KEPT_PROTECTED  ,
            $this->userIsSuperadmin( (string) $account->{ Schema::_KEY } , $superadminRole ) => self::KEPT_SUPERADMIN ,
            default                                                                          => null                  ,
        } ;
    }

    /**
     * Returns the date from which an account may be removed.
     *
     * The roles are read for a disabled account alone.
     *
     * @param object $account The account, with its key and its `status`, `disabledAt` and `protected` fields.
     *
     * @return string|null The date (ISO 8601, in UTC), or null when no removal is planned.
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws Throwable When the superadmin role, or the roles of the account, cannot be read.
     */
    protected function disabledAccountPurgeAt( object $account ) :?string
    {
        $disabledAt = $account->{ User::DISABLED_AT } ?? null ;
        $time       = is_string( $disabledAt ) && $disabledAt !== '' ? strtotime( $disabledAt ) : false ;

        if( !$this->purgesDisabledAccounts() || $time === false || ( $account->{ User::STATUS } ?? null ) !== UserStatus::DISABLED )
        {
            return null ;
        }

        $role = $this->findRemovalRole() ;

        if( $role === null || $this->disabledAccountKeptBy( $account , $role ) !== null )
        {
            return null ;
        }

        return gmdate( Iso8601Format::DATE_TIME_ZULU , $time + (int) $this->purgeDisabledAfter * self::SECONDS_PER_DAY ) ;
    }

    /**
     * Returns the superadmin role, without which nobody is removed.
     *
     * @return object|null The role, or null when it cannot be found or has no key to recognize it by.
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws Throwable When the role cannot be read.
     */
    protected function findRemovalRole() :?object
    {
        $role = $this->findSuperadminRole() ;

        return $role !== null && $this->superadminRoleId( $role ) !== null ? $role : null ;
    }

    /**
     * Reads the days a disabled account is kept.
     *
     * @param array<array-key, mixed> $init The options : {@see self::PURGE_DISABLED_AFTER}, a number of days. A negative one is 0,
     *                                      and anything else is left aside.
     *
     * @return static
     */
    protected function initializePurgeDisabledAfter( array $init ) :static
    {
        $days = $init[ self::PURGE_DISABLED_AFTER ] ?? null ;

        $this->purgeDisabledAfter = is_int( $days ) ? max( 0 , $days ) : null ;

        return $this ;
    }

    /**
     * Tells whether the accounts disabled for long are removed at all.
     *
     * @return bool
     */
    protected function purgesDisabledAccounts() :bool
    {
        return (int) $this->purgeDisabledAfter > 0 ;
    }
}
