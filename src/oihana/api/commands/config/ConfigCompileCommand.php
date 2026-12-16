<?php

namespace oihana\api\commands\config ;

use DI\Container;
use Throwable;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

use oihana\api\config\ConfigCompiler;
use oihana\commands\enums\ExitCode;
use oihana\commands\Kernel;

use function oihana\files\path\canonicalizePath;

/**
 * Compiles `config.toml` into `config.php`, the PHP array the API reads on
 * every request instead of parsing the TOML.
 *
 * Chained by `bun refresh` and `bun config:refresh` right after the TOML is
 * rendered, so the compiled file is written by the deployment user, never by
 * the web server. See {@see ConfigCompiler} for what the file is and why PHP
 * writes it.
 *
 * @package oihana\api\commands\config
 * @author  Marc Alcaraz
 */
class ConfigCompileCommand extends Kernel
{
    /**
     * Creates a new ConfigCompileCommand instance.
     *
     * @param string|null          $name      The command name.
     * @param Container            $container The DI container.
     * @param array<string, mixed> $init      Supports {@see self::CONFIG_PATH}, {@see self::COMPILED_PATH}, {@see self::MODE}, {@see self::GROUP}.
     */
    public function __construct( ?string $name , Container $container , array $init = [] )
    {
        parent::__construct( $name , $container , $init ) ;

        $this->configPath   = is_string( $init[ self::CONFIG_PATH   ] ?? null ) ? $init[ self::CONFIG_PATH   ] : '' ;
        $this->compiledPath = is_string( $init[ self::COMPILED_PATH ] ?? null ) ? $init[ self::COMPILED_PATH ] : '' ;
        $this->group        = is_string( $init[ self::GROUP         ] ?? null ) ? $init[ self::GROUP         ] : null ;

        $mode       = $init[ self::MODE ] ?? null ;
        $this->mode = is_string( $mode ) && $mode !== '' ? intval( $mode , 8 ) : ( is_int( $mode ) ? $mode : 0640 ) ;
    }

    // CONFIG_PATH (init key) + $configPath (property) are inherited from
    // Kernel's ConfigTrait — do not redeclare.

    /**
     * The init key of the compiled file path.
     */
    public const string COMPILED_PATH = 'compiledPath' ;

    /**
     * The init key of the group to give the compiled file.
     */
    public const string GROUP = 'group' ;

    /**
     * The init key of the mode to give the compiled file, as an octal string (`"640"`).
     */
    public const string MODE = 'mode' ;

    public const string OPTION_CONFIG = 'config' ;

    protected string $compiledPath = '' ;

    protected ?string $group = null ;

    protected int $mode = 0640 ;

    protected function configure() :void
    {
        $this->addOption( self::OPTION_CONFIG , 'c' , InputOption::VALUE_OPTIONAL , 'TOML file to compile (overrides the configured path)' ) ;
    }

    protected function execute( InputInterface $input , OutputInterface $output ) :int
    {
        [ $io , $timestamp ] = $this->startCommand( $input , $output ) ;

        $configOption = $input->getOption( self::OPTION_CONFIG ) ;
        $configPath   = is_string( $configOption ) && $configOption !== '' ? $configOption : $this->configPath ;
        $configPath   = $configPath === '' ? '' : canonicalizePath( $configPath ) ;

        if ( $configPath === '' || !is_file( $configPath ) )
        {
            $io->error( 'Config file not found: ' . ( $configPath === '' ? '(empty path)' : $configPath ) ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        $compiledPath = $this->compiledPath !== '' ? canonicalizePath( $this->compiledPath ) : dirname( $configPath ) . DIRECTORY_SEPARATOR . 'config.php' ;

        try
        {
            $config = ConfigCompiler::compile( $configPath , $compiledPath , $this->mode , $this->group ) ;
        }
        catch ( Throwable $exception )
        {
            $io->error( 'The configuration could not be compiled: ' . $exception->getMessage() ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        $sections = count( $config ) ;
        $mode     = substr( sprintf( '%o' , fileperms( $compiledPath ) ) , -4 ) ;
        $group    = ( $info = @posix_getgrgid( (int) filegroup( $compiledPath ) ) ) !== false ? $info[ 'name' ] : (string) filegroup( $compiledPath ) ;

        $io->success( 'Configuration compiled to ' . $compiledPath . ' — ' . $sections . ' sections, mode ' . $mode . ', group ' . $group . '.' ) ;

        if ( $this->group !== null && $this->group !== '' && $group !== $this->group )
        {
            $io->warning( 'The group "' . $this->group . '" could not be applied (' . $group . ' kept) : the file stays readable by its owner and its current group only.' ) ;
        }

        return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
    }
}
