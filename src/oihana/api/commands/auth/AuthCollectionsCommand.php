<?php

namespace oihana\api\commands\auth ;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use oihana\arango\clients\collection\enums\CollectionField;
use oihana\arango\clients\collection\enums\CollectionType;
use oihana\arango\enums\Arango;
use oihana\arango\models\traits\ArangoTrait;
use oihana\commands\enums\ExitCode;
use oihana\commands\Kernel;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

use Throwable;

/**
 * Creates ArangoDB collections from a configurable map.
 *
 * The list of collections to provision is supplied via
 * `$init[ self::COLLECTIONS ]` as a map of
 * `[ collection name => Arango::DOCUMENT|Arango::EDGE ]`. The command
 * iterates the map, optionally truncates with `--reset`, and creates
 * each collection with the matching Arango type. Decoupling the list
 * from the command lets any project plug its own collection set in
 * via DI without forking — the auth seed is the historical caller.
 *
 * Usage:
 * ```shell
 * bin/console.php command:auth:collections
 * bin/console.php command:auth:collections --reset
 * ```
 *
 * @package oihana\api\commands\auth
 * @author  Marc Alcaraz
 */
class AuthCollectionsCommand extends Kernel
{
    /**
     * Creates a new AuthCollectionsCommand instance.
     *
     * @param string|null    $name
     * @param Container|null $container
     * @param array          $init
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
    }

    use ArangoTrait ;

    /**
     * `$init` key carrying the `[ name => Arango::DOCUMENT|Arango::EDGE ]` map.
     */
    public const string COLLECTIONS = 'collections' ;

    public const string OPTION_RESET = 'reset' ;

    /**
     * Collections to create, indexed by name with the Arango type as value.
     *
     * @var array<string, string>
     */
    public array $collections = [] ;

    /**
     * Configures the current command.
     */
    protected function configure() :void
    {
        $this->addOption
        (
            name        : self::OPTION_RESET ,
            mode        : InputOption::VALUE_NONE ,
            description : 'Truncate existing collections before creation (destructive).'
        ) ;
    }

    /**
     * Executes the current command.
     */
    protected function execute( InputInterface $input , OutputInterface $output ) :int
    {
        [ $io , $timestamp ] = $this->startCommand( $input , $output ) ;

        $io->title( 'Auth Collections' ) ;

        if( empty( $this->collections ) )
        {
            $io->warning( 'No collections configured — pass them via the `' . self::COLLECTIONS . '` init key.' ) ;
            return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
        }

        $reset = (bool) $input->getOption( self::OPTION_RESET ) ;

        foreach( $this->collections as $name => $type )
        {
            try
            {
                if( $reset )
                {
                    $this->collectionTruncate( $name ) ;
                }

                $isEdge  = $type === Arango::EDGE ;
                $options = [ CollectionField::TYPE => $isEdge ? CollectionType::EDGE : CollectionType::DOCUMENT ] ;

                if( $this->collectionCreate( $name , $options ) )
                {
                    $io->writeln( "  <info>✓</info> Created <comment>$name</comment>" . ( $isEdge ? ' (edge)' : '' ) ) ;
                }
                else
                {
                    $io->writeln( "  <comment>·</comment> Already exists: <comment>$name</comment>" ) ;
                }
            }
            catch( Throwable $e )
            {
                $io->writeln( "  <error>✗</error> Error creating <comment>$name</comment>: " . $e->getMessage() ) ;
            }
        }

        $io->success( 'Collections ready.' ) ;

        return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
    }
}
