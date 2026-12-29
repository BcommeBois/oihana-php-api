<?php

namespace tests\oihana\api\auth ;

use DateTimeImmutable ;

use oihana\api\auth\KnownDevices ;
use oihana\arango\db\options\UpsertOptions ;
use oihana\arango\enums\Arango ;
use oihana\arango\models\Documents ;
use oihana\models\notices\AfterDelete ;
use oihana\signals\Signal ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use Psr\Log\LoggerInterface ;

use ReflectionProperty ;

use xyz\oihana\schema\auth\KnownDevice ;
use xyz\oihana\schema\constants\http\DeviceType ;

/**
 * The devices the users signed in from : what makes one, how long one is new, and when it is forgotten.
 *
 * @package tests\oihana\api\auth
 * @author  Marc Alcaraz
 */
#[CoversClass( KnownDevices::class )]
final class KnownDevicesTest extends TestCase
{
    /**
     * Chrome on a telephone.
     */
    private const string CHROME_PHONE = 'Mozilla/5.0 (Linux; Android 15) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Mobile Safari/537.36' ;

    /**
     * Chrome on a tablet, under the same system.
     */
    private const string CHROME_TABLET = 'Mozilla/5.0 (Linux; Android 15) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Safari/537.36' ;

    /**
     * Chrome on Windows.
     */
    private const string CHROME_WINDOWS = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Safari/537.36' ;

    /**
     * Chrome on Windows, once updated.
     */
    private const string CHROME_WINDOWS_NEXT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/141.0.0.0 Safari/537.36' ;

    /**
     * Firefox on Windows.
     */
    private const string FIREFOX_WINDOWS = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:140.0) Gecko/20100101 Firefox/140.0' ;

    protected function setUp() :void
    {
        $this->model = new KnownDevicesModel( new DateTimeImmutable( '2026-12-29T14:05:00Z' ) ) ;
    }

    /**
     * The devices, in memory.
     */
    private KnownDevicesModel $model ;

    /**
     * Returns the memory of the devices, on the clock of the model.
     */
    private function memory( int $days = KnownDevices::DEFAULT_DAYS , ?LoggerInterface $logger = null ) :KnownDevices
    {
        return new KnownDevices( $this->model , $days , $logger , fn() :DateTimeImmutable => $this->model->now ) ;
    }

    /**
     * Lets the time go by.
     */
    private function wait( string $time ) :void
    {
        $this->model->now = $this->model->now->modify( $time ) ;
    }

    /**
     * The first device of a user is not a new one ; the next one is, and the one of someone else changes nothing.
     */
    public function testTheFirstDeviceOfAUserIsNotANewOne() :void
    {
        $memory = $this->memory() ;

        $this->assertFalse( $memory->remember( '42' , self::CHROME_WINDOWS ) ) ;

        $this->wait( '+1 hour' ) ;

        $this->assertTrue ( $memory->remember( '42' , self::CHROME_PHONE ) ) ;
        $this->assertFalse( $memory->remember( '77' , self::CHROME_PHONE ) ) ;
        $this->assertCount( 3 , $this->model->devices ) ;
    }

    /**
     * What is told apart from a computer under Windows with Chrome, and what is not.
     *
     * @return array<string, array{0: string|null, 1: bool}>
     */
    public static function devices() :array
    {
        return
        [
            'the next version of the browser' => [ self::CHROME_WINDOWS_NEXT , false ] ,
            'another browser'                 => [ self::FIREFOX_WINDOWS     , true  ] ,
            'a telephone'                     => [ self::CHROME_PHONE        , true  ] ,
            'a script'                        => [ 'curl/8.7.1'              , true  ] ,
            'nothing sent'                    => [ null                      , true  ] ,
        ] ;
    }

    #[DataProvider( 'devices' )]
    public function testADeviceIsABrowserASystemAndAType( ?string $userAgent , bool $new ) :void
    {
        $memory = $this->memory() ;

        $memory->remember( '42' , self::CHROME_WINDOWS ) ;
        $this->wait( '+1 day' ) ;

        $this->assertSame( $new , $memory->remember( '42' , $userAgent ) ) ;
        $this->assertCount( $new ? 2 : 1 , $this->model->devices ) ;
    }

    /**
     * The type counts alone : the same browser on the same system, on a tablet and on a telephone.
     */
    public function testATabletIsNotATelephone() :void
    {
        $memory = $this->memory() ;

        $memory->remember( '42' , self::CHROME_TABLET ) ;
        $this->wait( '+1 day' ) ;

        $this->assertTrue( $memory->remember( '42' , self::CHROME_PHONE ) ) ;
    }

    /**
     * The requests sent together when a user signs in receive the same answer ; later, the device is known.
     */
    public function testTheRequestsOfTheSameSignInReceiveTheSameAnswer() :void
    {
        $memory = $this->memory() ;

        $memory->remember( '42' , self::CHROME_WINDOWS ) ;
        $this->wait( '+1 day' ) ;

        $this->assertTrue( $memory->remember( '42' , self::CHROME_PHONE ) ) ;
        $this->assertTrue( $memory->remember( '42' , self::CHROME_PHONE ) ) ;

        $this->wait( '+' . KnownDevices::NEW_FOR . ' seconds' ) ;
        $this->assertTrue( $memory->remember( '42' , self::CHROME_PHONE ) ) ;

        $this->wait( '+1 second' ) ;
        $this->assertFalse( $memory->remember( '42' , self::CHROME_PHONE ) ) ;
    }

    /**
     * The other requests of the first sign-in do not take their own device for an older one.
     */
    public function testTheFirstSignInIsNeverNew() :void
    {
        $memory = $this->memory() ;

        $this->assertFalse( $memory->remember( '42' , self::CHROME_WINDOWS ) ) ;
        $this->wait( '+2 seconds' ) ;
        $this->assertFalse( $memory->remember( '42' , self::CHROME_WINDOWS ) ) ;
    }

    /**
     * A known device is written once, without a second reading.
     */
    public function testAKnownDeviceAsksForNoList() :void
    {
        $memory = $this->memory() ;

        $memory->remember( '42' , self::CHROME_WINDOWS ) ;
        $this->wait( '+1 day' ) ;

        $lists = $this->model->lists ;

        $memory->remember( '42' , self::CHROME_WINDOWS ) ;

        $this->assertSame( $lists , $this->model->lists ) ;
    }

    /**
     * What is kept of a device : neither the address nor the whole signature, and the date it is forgotten, pushed back each time.
     */
    public function testWhatIsKeptOfADevice() :void
    {
        $memory = $this->memory( 30 ) ;

        $memory->remember( '42' , self::CHROME_WINDOWS ) ;

        $key    = (string) array_key_first( $this->model->devices ) ;
        $device = $this->model->devices[ $key ] ;

        $this->assertEqualsCanonicalizing
        (
            [ Schema::_KEY , KnownDevice::BROWSER , KnownDevice::DEVICE_TYPE , KnownDevice::EXPIRES_AT , KnownDevice::OS , KnownDevice::USER_ID , Schema::CREATED , Schema::MODIFIED ] ,
            array_keys( $device )
        ) ;

        $this->assertMatchesRegularExpression( '/^[0-9a-f]{64}$/' , $key ) ;
        $this->assertSame( '42'                   , $device[ KnownDevice::USER_ID     ] ) ;
        $this->assertSame( 'Chrome'               , $device[ KnownDevice::BROWSER     ] ) ;
        $this->assertSame( 'Windows'              , $device[ KnownDevice::OS          ] ) ;
        $this->assertSame( DeviceType::DESKTOP    , $device[ KnownDevice::DEVICE_TYPE ] ) ;
        $this->assertSame( '2027-01-28T14:05:00Z' , $device[ KnownDevice::EXPIRES_AT  ] ) ;
        $this->assertSame( [ UpsertOptions::EXCLUSIVE => true ] , $this->model->options ) ;

        $this->wait( '+10 days' ) ;
        $memory->remember( '42' , self::CHROME_WINDOWS ) ;

        $this->assertSame( '2027-02-07T14:05:00Z' , $this->model->devices[ $key ][ KnownDevice::EXPIRES_AT ] ) ;
        $this->assertSame( $device[ Schema::CREATED ] , $this->model->devices[ $key ][ Schema::CREATED ] ) ;
    }

    /**
     * The date is written in UTC, whatever the clock says.
     */
    public function testTheDateIsWrittenInUtc() :void
    {
        $this->model->now = new DateTimeImmutable( '2026-12-29T14:05:00+04:00' ) ;

        $this->memory( 1 )->remember( '42' , self::CHROME_WINDOWS ) ;

        $this->assertSame( '2026-12-30T10:05:00Z' , array_values( $this->model->devices )[ 0 ][ KnownDevice::EXPIRES_AT ] ) ;
    }

    /**
     * With no day to keep them, nothing is written and nothing is told.
     */
    public function testNothingIsRememberedWithoutADay() :void
    {
        $this->assertNull( $this->memory( 0 )->remember( '42' , self::CHROME_WINDOWS ) ) ;
        $this->assertSame( [] , $this->model->devices ) ;
    }

    /**
     * A store that gives no date tells nothing, rather than an alert for each session.
     */
    public function testAStoreThatGivesNoDateTellsNothing() :void
    {
        $model = $this->createStub( Documents::class ) ;

        $model->method( 'upsert' )->willReturn( null ) ;

        $this->assertNull( new KnownDevices( $model )->remember( '42' , self::CHROME_WINDOWS ) ) ;
    }

    /**
     * Without an injected clock, the one of the system is read.
     */
    public function testTheClockOfTheSystemIsRead() :void
    {
        $this->model->now = new DateTimeImmutable() ;

        $devices = new KnownDevices( $this->model ) ;

        $this->assertFalse( $devices->remember( '42' , self::CHROME_WINDOWS ) ) ;
        $this->assertGreaterThan( gmdate( 'Y-m-d' , time() + 364 * 86400 ) , array_values( $this->model->devices )[ 0 ][ KnownDevice::EXPIRES_AT ] ) ;
    }

    /**
     * The devices of the users removed go with them, one or several at once ; those of the others stay.
     */
    public function testTheDevicesGoWithTheirUser() :void
    {
        $users  = $this->users() ;
        $memory = $this->memory()->register( $users ) ;

        foreach( [ '42' , '77' , '91' , '105' ] as $userKey )
        {
            $memory->remember( $userKey , self::CHROME_WINDOWS ) ;
            $memory->remember( $userKey , self::CHROME_PHONE   ) ;
        }

        $users->afterDelete?->emit( new AfterDelete( data : (object) [ Schema::_KEY => '42' ] , target : $users ) ) ;

        $this->assertSame( [ '77' , '91' , '105' ] , $this->owners() ) ;

        $users->afterDelete?->emit( new AfterDelete( data : [ (object) [ Schema::_KEY => '77' ] , (object) [ Schema::_KEY => '91' ] ] , target : $users ) ) ;

        $this->assertSame( [ '105' ] , $this->owners() ) ;
    }

    /**
     * A removal that removed nobody forgets nothing.
     */
    public function testARemovalOfNobodyForgetsNothing() :void
    {
        $users  = $this->users() ;
        $memory = $this->memory()->register( $users ) ;

        $memory->remember( '42' , self::CHROME_WINDOWS ) ;

        foreach( [ null , [] , (object) [] , (object) [ Schema::_KEY => '' ] ] as $data )
        {
            $users->afterDelete?->emit( new AfterDelete( data : $data , target : $users ) ) ;
        }

        $this->assertSame( [ '42' ] , $this->owners() ) ;
    }

    /**
     * A store that fails is told to the log, and the removal of the user goes on.
     */
    public function testAStoreThatFailsDoesNotPreventTheRemoval() :void
    {
        $logger = $this->createMock( LoggerInterface::class ) ;
        $users  = $this->users() ;

        $logger->expects( $this->once() )->method( 'error' )->with( $this->logicalAnd( $this->stringContains( '42' ) , $this->stringContains( 'no base' ) ) ) ;

        $this->memory( logger : $logger )->register( $users ) ;
        $this->model->broken = true ;

        $users->afterDelete?->emit( new AfterDelete( data : (object) [ Schema::_KEY => '42' ] , target : $users ) ) ;
    }

    /**
     * The users who still have a device.
     *
     * @return list<string>
     */
    private function owners() :array
    {
        return array_values( array_unique( array_column( $this->model->devices , KnownDevice::USER_ID ) ) ) ;
    }

    /**
     * A model of the users, which tells when it removes one.
     */
    private function users() :Documents
    {
        $users = static::getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods( [] )->getStub() ;

        $users->afterDelete = new Signal() ;

        return $users ;
    }
}
