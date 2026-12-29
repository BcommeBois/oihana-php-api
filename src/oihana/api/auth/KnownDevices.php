<?php

namespace oihana\api\auth ;

use DateTimeImmutable ;
use DateTimeZone ;
use Throwable ;

use oihana\arango\db\enums\AQL ;
use oihana\arango\db\options\UpsertOptions ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;
use oihana\arango\models\Documents ;
use oihana\core\date\Timezone ;
use oihana\enums\HashAlgorithm ;
use oihana\signals\notices\Payload ;
use oihana\zitadel\DeviceMemory ;

use org\iso\Iso8601Format ;
use org\schema\constants\Schema ;

use Psr\Log\LoggerInterface ;

use xyz\oihana\schema\auth\KnownDevice ;

use function oihana\arango\db\binds\aqlBind ;
use function oihana\arango\db\operators\equal ;
use function oihana\arango\db\operators\lessThan ;
use function oihana\core\strings\key ;
use function oihana\http\helpers\parseUserAgent ;

/**
 * The devices the users signed in from, kept in a collection : they tell whether a session comes from a device its user had
 * never used.
 *
 * A device is a browser, an operating system and a type of device, without any version : an update of the browser does not make
 * a new device. It is a hint, not a protection : an intruder with the same browser on the same system is not noticed.
 *
 * What is kept of a device holds neither the IP address nor the whole `User-Agent`. It is forgotten a number of days after its
 * last use, by a TTL index on `expiresAt`, and with its user : {@see self::register()} listens to the users removed.
 *
 * ```php
 * $devices = new KnownDevices( $model , days : 365 )->register( $users ) ;
 *
 * $devices->remember( '42' , $firefoxOnWindows ) ; // false : the first device of a user is not a new one
 * $devices->remember( '42' , $chromeOnAndroid  ) ; // true
 *
 * // A few minutes later.
 * $devices->remember( '42' , $chromeOnAndroid  ) ; // false : it is known
 * ```
 *
 * @package oihana\api\auth
 * @author  Marc Alcaraz
 */
class KnownDevices implements DeviceMemory
{
    /**
     * Creates the memory of the devices.
     *
     * @param Documents                          $devices The model of the devices, whose documents are {@see KnownDevice}.
     * @param int                                $days    How many days a device is remembered after its last use. `0` : nothing is
     *                                                    remembered, and no session tells anything.
     * @param LoggerInterface|null               $logger  Where a failure to forget the devices of a user is told.
     * @param callable():DateTimeImmutable|null  $clock   Returns the current date ; `null` to read the one of the system.
     */
    public function __construct
    (
        protected readonly Documents        $devices ,
        protected readonly int              $days   = self::DEFAULT_DAYS ,
        protected readonly ?LoggerInterface $logger = null ,
        ?callable                           $clock  = null
    )
    {
        $this->clock = $clock ;
    }

    /**
     * How many days a device is remembered after its last use, when nothing says otherwise.
     */
    public const int DEFAULT_DAYS = 365 ;

    /**
     * How many seconds a device stays new after its first use.
     *
     * An application sends several requests as soon as its user signs in : each of them remembers the device, and only one creates
     * the session. They all have to receive the same answer.
     */
    public const int NEW_FOR = 60 ;

    /**
     * The bind variable of the first use of the device.
     */
    private const string BIND_CREATED = 'knownDeviceCreated' ;

    /**
     * The bind variable of the key of the user.
     */
    private const string BIND_USER = 'knownDeviceUser' ;

    /**
     * The injected clock, if any.
     *
     * @var callable():DateTimeImmutable|null
     */
    private $clock ;

    /**
     * Forgets every device of a user.
     *
     * @param string $userKey The key of the user.
     *
     * @return void
     *
     * @throws Throwable When the devices cannot be removed.
     */
    public function forget( string $userKey ) :void
    {
        $this->devices->delete( [ Arango::KEY => KnownDevice::USER_ID , Arango::VALUE => $userKey ] ) ;
    }

    /**
     * Called when users are removed : forgets their devices. A failure is logged, and the user is removed in any case.
     *
     * @param Payload $payload The notice of the model ; its `data` is the user removed, or the list of the users removed.
     *
     * @return void
     */
    public function onUserDeleted( Payload $payload ) :void
    {
        $data = $payload->data ;

        foreach( is_array( $data ) ? $data : [ $data ] as $user )
        {
            $userKey = is_object( $user ) ? ( $user->{ Schema::_KEY } ?? null ) : null ;

            if( !is_string( $userKey ) || $userKey === '' )
            {
                continue ;
            }

            try
            {
                $this->forget( $userKey ) ;
            }
            catch( Throwable $e )
            {
                $this->logger?->error( sprintf( 'The devices of the user %s, who was removed, cannot be forgotten : %s' , $userKey , $e->getMessage() ) ) ;
            }
        }
    }

    /**
     * Forgets the devices of each user a model removes.
     *
     * @param Documents $users The model of the users.
     *
     * @return static Returns the current instance for method chaining.
     */
    public function register( Documents $users ) :static
    {
        $users->afterDelete?->connect( fn( Payload $payload ) => $this->onUserDeleted( $payload ) ) ;

        return $this ;
    }

    /**
     * Remembers that a user uses a device, and tells whether it is new for that user.
     *
     * It is new during {@see self::NEW_FOR} seconds after its first use, when the user already had another one.
     *
     * @param string      $userKey   The key of the user.
     * @param string|null $userAgent The `User-Agent` of the request. One that is not recognized, or missing, is a device too.
     *
     * @return bool|null Whether the user had never used this device, or null when the devices are not remembered.
     *
     * @throws Throwable When the device cannot be written or read.
     */
    public function remember( string $userKey , ?string $userAgent ) :?bool
    {
        if( $this->days <= 0 )
        {
            return null ;
        }

        $now     = $this->clock === null ? new DateTimeImmutable() : ( $this->clock )() ;
        $created = $this->write( $userKey , $userAgent , $now ) ;

        if( $created === null )
        {
            return null ;
        }

        if( new DateTimeImmutable( $created )->getTimestamp() < $now->getTimestamp() - self::NEW_FOR )
        {
            return false ;
        }

        return $this->hasOlderDevice( $userKey , $created ) ;
    }

    /**
     * Tells whether a user used another device before a date.
     *
     * @param string $userKey The key of the user.
     * @param string $created The first use of the device just written, as it is stored.
     *
     * @return bool
     *
     * @throws Throwable When the devices cannot be read.
     */
    private function hasOlderDevice( string $userKey , string $created ) :bool
    {
        $binds = [] ;

        return $this->devices->list
        ([
            Arango::CONDITIONS =>
            [
                equal   ( key( KnownDevice::USER_ID , AQL::DOC ) , aqlBind( $userKey , $binds , self::BIND_USER    ) ) ,
                lessThan( key( Schema::CREATED      , AQL::DOC ) , aqlBind( $created , $binds , self::BIND_CREATED ) ) ,
            ] ,
            Arango::BINDS        => $binds ,
            Arango::LIMIT        => 1 ,
            Arango::QUERY_FIELDS => [ Schema::_KEY => Filter::DEFAULT ] ,
        ])
        !== [] ;
    }

    /**
     * Writes a device : creates it, or remembers it for longer.
     *
     * Its key is computed from what makes it, and the write is exclusive : two requests at the same time write one device.
     *
     * @param string            $userKey   The key of the user.
     * @param string|null       $userAgent The `User-Agent` of the request.
     * @param DateTimeImmutable $now       The current date.
     *
     * @return string|null The first use of the device, as it is stored.
     *
     * @throws Throwable When the device cannot be written.
     */
    private function write( string $userKey , ?string $userAgent , DateTimeImmutable $now ) :?string
    {
        $agent  = parseUserAgent( $userAgent ) ;
        $parts  = [ $userKey , $agent->browser ?? null , $agent->os ?? null , $agent->deviceType ?? null ] ;
        $key    = hash( HashAlgorithm::SHA256 , (string) json_encode( $parts ) ) ;
        $expiry = $now->setTimezone( new DateTimeZone( Timezone::UTC ) )->modify( sprintf( '+%d days' , $this->days ) )->format( Iso8601Format::DATE_TIME_ZULU ) ;

        $device = $this->devices->upsert
        ([
            Arango::SEARCH => [ Schema::_KEY => $key ] ,
            Arango::INSERT =>
            [
                Schema::_KEY             => $key ,
                KnownDevice::BROWSER     => $agent->browser    ?? null ,
                KnownDevice::DEVICE_TYPE => $agent->deviceType ?? null ,
                KnownDevice::EXPIRES_AT  => $expiry ,
                KnownDevice::OS          => $agent->os         ?? null ,
                KnownDevice::USER_ID     => $userKey ,
            ] ,
            Arango::UPDATE  => [ KnownDevice::EXPIRES_AT => $expiry ] ,
            Arango::OPTIONS => [ UpsertOptions::EXCLUSIVE => true ] ,
        ]) ;

        $created = is_object( $device ) ? ( $device->{ Schema::CREATED } ?? null ) : null ;

        return is_string( $created ) ? $created : null ;
    }
}
