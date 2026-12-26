<?php

namespace tests\oihana\api\commands\auth ;

use oihana\api\commands\auth\AuthImportCommand ;
use oihana\api\commands\auth\traits\AuthSeedTrait ;
use oihana\auth\enums\PermissionEffect ;
use oihana\commands\enums\ExitCode ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\CoversTrait ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use Symfony\Component\Console\Tester\CommandTester ;

use tests\oihana\api\controllers\ControllerContainer ;

use xyz\oihana\schema\constants\Oihana ;

/**
 * Tests that `auth:import` brings the texts of the seed to the permissions already there, and nothing else.
 */
#[CoversClass( AuthImportCommand::class )]
#[CoversTrait( AuthSeedTrait::class )]
final class AuthImportCommandTest extends TestCase
{
    private string $seed ;

    private AuthSeedStore $store ;

    protected function setUp() :void
    {
        $this->seed  = tempnam( sys_get_temp_dir() , 'auth-import-' ) . '.toml' ;
        $this->store = new AuthSeedStore() ;

        $this->store->documents =
        [
            'apis'        => [ 'a1' => [ Schema::_KEY => 'a1' , Schema::IDENTIFIER => 'my-api' ] ] ,
            'permissions' => [] ,
            'roles'       => [] ,
        ] ;

        file_put_contents( $this->seed , <<<'TOML'
            [[permissions]]
            subject = "articles:create"
            object  = "/articles"
            action  = "POST"

            [permissions.description]
            fr = "Créer un article"
            en = "Create an article"
            TOML
        ) ;
    }

    protected function tearDown() :void
    {
        @unlink( $this->seed ) ;
        @unlink( substr( $this->seed , 0 , -strlen( '.toml' ) ) ) ;
    }

    public function testANewPermissionIsWrittenWithItsText() :void
    {
        $tester = $this->launch() ;

        $this->assertSame( ExitCode::SUCCESS , $tester->getStatusCode() ) ;
        $this->assertSame( 'Créer un article' , $this->store->documents[ 'permissions' ][ 'permissions1' ][ Oihana::DESCRIPTION ][ 'fr' ] ) ;
        $this->assertStringContainsString( '1 created, 0 already existed, 0 descriptions updated' , $tester->getDisplay() ) ;
    }

    /**
     * @param mixed                 $stored   The description of the permission in the base.
     * @param array<string, string> $expected The one it has after the import.
     */
    #[DataProvider( 'provideFormerTexts' )]
    public function testTheTextOfTheSeedReplacesTheFormerOne( mixed $stored , array $expected ) :void
    {
        $this->storePermission( $stored ) ;

        $tester = $this->launch() ;

        $this->assertSame( $expected , $this->store->documents[ 'permissions' ][ 'p1' ][ Oihana::DESCRIPTION ] ) ;
        $this->assertStringContainsString( '0 created, 1 already existed, 1 descriptions updated' , $tester->getDisplay() ) ;
    }

    /**
     * @return iterable<string, array{mixed, array<string, string>}>
     */
    public static function provideFormerTexts() :iterable
    {
        $seed = [ 'fr' => 'Créer un article' , 'en' => 'Create an article' ] ;

        yield 'a former text'                => [ [ 'fr' => 'Creer articles' , 'en' => 'Create articles' ] , $seed ] ;
        yield 'one language only differs'    => [ [ 'fr' => 'Creer articles' , 'en' => 'Create an article' ] , $seed ] ;
        yield 'no text'                      => [ null , $seed ] ;
        yield 'a missing language'           => [ [ 'fr' => 'Créer un article' ] , $seed ] ;
        yield 'an object'                    => [ (object) [ 'fr' => 'Creer articles' , 'en' => 'Create articles' ] , $seed ] ;
        yield 'a language the seed has not'  => [ [ 'fr' => 'Creer articles' , 'es' => 'Crear un artículo' ] , [ 'fr' => 'Créer un article' , 'es' => 'Crear un artículo' , 'en' => 'Create an article' ] ] ;
    }

    public function testATextAlreadyRightIsNotWritten() :void
    {
        $this->storePermission([ 'en' => 'Create an article' , 'fr' => 'Créer un article' ]) ;

        $tester = $this->launch() ;

        $this->assertSame( [] , $this->store->updated ) ;
        $this->assertStringContainsString( '0 descriptions updated' , $tester->getDisplay() ) ;
    }

    public function testASecondImportWritesNothing() :void
    {
        $this->storePermission([ 'fr' => 'Creer articles' ]) ;

        $this->launch() ;
        $this->launch() ;

        $this->assertSame( [ 'permissions' => [ 'p1' ] ] , $this->store->updated ) ;
    }

    public function testAnEmptyTextOfTheSeedErasesNothing() :void
    {
        file_put_contents( $this->seed , "[[permissions]]\nsubject = \"articles:create\"\nobject = \"/articles\"\naction = \"POST\"\n\n[permissions.description]\nfr = \"\"\n" ) ;

        $this->storePermission([ 'fr' => 'Créer un article' ]) ;
        $this->launch() ;

        $this->assertSame( [] , $this->store->updated ) ;
    }

    public function testThePathTheMethodAndTheEffectAreNeverTouched() :void
    {
        $this->storePermission( [ 'fr' => 'Creer articles' ] , '/former' ) ;

        $this->launch() ;

        $permission = $this->store->documents[ 'permissions' ][ 'p1' ] ;

        $this->assertSame( [ '/former' , 'POST' , PermissionEffect::DENY ] , [ $permission[ Oihana::OBJECT ] , $permission[ Oihana::ACTION ] , $permission[ Oihana::EFFECT ] ] ) ;
        $this->assertSame( 'Créer un article' , $permission[ Oihana::DESCRIPTION ][ 'fr' ] ) ;
    }

    // =========================================================================
    // Private
    // =========================================================================

    /**
     * Runs the command on the seed.
     */
    private function launch() :CommandTester
    {
        $tester = new CommandTester
        (
            new AuthImportCommand
            (
                'command:auth:import' ,
                ControllerContainer::create() ,
                [
                    AuthImportCommand::API_HAS_PERMISSIONS  => $this->store->edges( 'api_has_permissions' ) ,
                    AuthImportCommand::API_IDENTIFIER       => 'my-api' ,
                    AuthImportCommand::APIS_MODEL           => $this->store->documents( 'apis' ) ,
                    AuthImportCommand::PERMISSIONS_MODEL    => $this->store->documents( 'permissions' ) ,
                    AuthImportCommand::ROLE_HAS_PERMISSIONS => $this->store->edges( 'role_has_permissions' ) ,
                    AuthImportCommand::ROLES_MODEL          => $this->store->documents( 'roles' ) ,
                ]
            )
        ) ;

        $tester->execute([ '--file' => $this->seed ]) ;

        return $tester ;
    }

    /**
     * Puts the permission of the seed in the base, denied, with the given text.
     *
     * @param mixed  $description Its description.
     * @param string $object      Its path.
     */
    private function storePermission( mixed $description , string $object = '/articles' ) :void
    {
        $this->store->documents[ 'permissions' ][ 'p1' ] =
        [
            Schema::_KEY        => 'p1' ,
            Oihana::SUBJECT     => 'articles:create' ,
            Oihana::OBJECT      => $object ,
            Oihana::ACTION      => 'POST' ,
            Oihana::EFFECT      => PermissionEffect::DENY ,
            Oihana::DESCRIPTION => $description ,
        ] ;
    }
}
