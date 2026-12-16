<?php

namespace tests\oihana\api\helpers\alerts;

use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function oihana\api\helpers\alerts\alertOrigin;

#[CoversFunction( 'oihana\api\helpers\alerts\alertOrigin' )]
final class AlertOriginTest extends TestCase
{
    /**
     * @return array<string,array{string,mixed,string,string,string}>
     */
    public static function origins() :array
    {
        return
        [
            'a name, then the system name' => [ 'STAGING' , 'example-vm'  , '/srv/api' , 'host-1' , 'STAGING — example-vm (host-1) — /srv/api' ] ,
            'no name : the system name'    => [ 'STAGING' , ''            , '/srv/api' , 'host-1' , 'STAGING — host-1 — /srv/api' ] ,
            'a name of spaces'             => [ 'STAGING' , '   '         , '/srv/api' , 'host-1' , 'STAGING — host-1 — /srv/api' ] ,
            'a name that is no string'     => [ 'STAGING' , 12            , '/srv/api' , 'host-1' , 'STAGING — host-1 — /srv/api' ] ,
            'the system name as name'      => [ 'STAGING' , 'host-1'      , '/srv/api' , 'host-1' , 'STAGING — host-1 — /srv/api' ] ,
            'no system name'               => [ 'STAGING' , 'example-vm'  , '/srv/api' , ''       , 'STAGING — example-vm — /srv/api' ] ,
            'trimmed parts'                => [ 'STAGING' , ' example-vm ', '/srv/api' , ' host-1 ' , 'STAGING — example-vm (host-1) — /srv/api' ] ,
            'no directory'                 => [ 'STAGING' , 'example-vm'  , ''         , 'host-1' , 'STAGING — example-vm (host-1)' ] ,
            'no environment'               => [ ''        , 'example-vm'  , '/srv/api' , 'host-1' , 'example-vm (host-1) — /srv/api' ] ,
        ] ;
    }

    #[DataProvider( 'origins' )]
    public function testTheOriginNamesTheEnvironmentTheMachineAndTheDirectory( string $environment , mixed $machine , string $directory , string $hostname , string $expected ) :void
    {
        $this->assertSame( $expected , alertOrigin( $environment , $machine , $directory , $hostname ) ) ;
    }

    public function testWithoutHostnameTheSystemNameIsRead() :void
    {
        $this->assertSame( 'STAGING — example-vm (' . gethostname() . ') — /srv/api' , alertOrigin( 'STAGING' , 'example-vm' , '/srv/api' ) ) ;
    }
}
