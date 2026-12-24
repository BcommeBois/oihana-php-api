<?php

namespace oihana\api\commands\medias ;

use InvalidArgumentException ;
use Throwable ;

use DI\Container ;
use DI\DependencyException ;
use DI\NotFoundException ;

use oihana\api\medias\enums\MediaDepositField ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaShareField ;
use oihana\api\medias\enums\MediaShareLinkField ;
use oihana\api\medias\MediaDeposits ;
use oihana\api\medias\MediaPurger ;
use oihana\api\medias\MediaShareLinks ;
use oihana\api\medias\MediaShares ;
use oihana\commands\enums\ExitCode ;
use oihana\commands\Kernel ;

use org\schema\constants\Schema ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;

use Symfony\Component\Console\Input\InputInterface ;
use Symfony\Component\Console\Input\InputOption ;
use Symfony\Component\Console\Output\OutputInterface ;
use Symfony\Component\Console\Style\SymfonyStyle ;

use function oihana\core\container\resolveDependency ;

/**
 * Purges the trash of the media library : removes for good the media thrown away for longer than their catalogue
 * keeps them (`trashDays`), then their file when no record holds it any more ({@see MediaPurger}). Then, with the
 * shares ({@see self::SHARES}), removes those ended for longer than they are kept ({@see MediaShares::expired()}) ; the
 * same with the share links ({@see self::LINKS}), and with the files these links received ({@see self::DEPOSITS}).
 *
 * - dry-run by default : it lists what it would remove, and removes nothing ;
 * - `--yes` (or `-y`) removes ;
 * - `--limit <n>` caps the records read in each catalogue, on one run.
 *
 * A record that cannot be purged is reported, and the others go on ; the command then ends on a failure.
 *
 * ```shell
 * bin/console.php command:medias:trash:purge
 * bin/console.php command:medias:trash:purge --yes
 * ```
 *
 * @package oihana\api\commands\medias
 * @author  Marc Alcaraz
 */
class MediasTrashPurgeCommand extends Kernel
{
    /**
     * Creates the command.
     *
     * @param string|null         $name      The name of the command.
     * @param Container           $container The DI container.
     * @param array<string,mixed> $init      The options of a command, {@see self::PURGER}, and maybe {@see self::SHARES},
     *                                       {@see self::LINKS} and {@see self::DEPOSITS}.
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws InvalidArgumentException When the way out is missing.
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     */
    public function __construct( ?string $name , Container $container , array $init = [] )
    {
        parent::__construct( $name , $container , $init ) ;

        $purger = resolveDependency( $init[ self::PURGER ] ?? null , $container ) ;

        if ( !$purger instanceof MediaPurger )
        {
            throw new InvalidArgumentException( 'The purge of the trash needs the way out of the media library, as an instance or a service of the container.' ) ;
        }

        $deposits = resolveDependency( $init[ self::DEPOSITS ] ?? null , $container ) ;
        $links    = resolveDependency( $init[ self::LINKS    ] ?? null , $container ) ;
        $shares   = resolveDependency( $init[ self::SHARES   ] ?? null , $container ) ;

        $this->deposits = $deposits instanceof MediaDeposits ? $deposits : null ;
        $this->links    = $links instanceof MediaShareLinks ? $links : null ;
        $this->purger   = $purger ;
        $this->shares   = $shares instanceof MediaShares ? $shares : null ;
    }

    /**
     * The option of the files received by the share links : a {@see MediaDeposits} instance, or its service in the container ;
     * none purges none of them.
     */
    public const string DEPOSITS = 'deposits' ;

    /**
     * The option of the share links : a {@see MediaShareLinks} instance, or its service in the container ; none purges no
     * link.
     */
    public const string LINKS = 'links' ;

    /**
     * The option that caps the records read in each catalogue.
     */
    public const string OPTION_LIMIT = 'limit' ;

    /**
     * The option that removes, instead of listing.
     */
    public const string OPTION_YES = 'yes' ;

    /**
     * The option of the way out : a {@see MediaPurger} instance, or its service in the container.
     */
    public const string PURGER = 'purger' ;

    /**
     * The option of the shares : a {@see MediaShares} instance, or its service in the container ; none purges no share.
     */
    public const string SHARES = 'shares' ;

    /**
     * The files received by the share links ; null purges none.
     */
    protected ?MediaDeposits $deposits = null ;

    /**
     * The share links ; null purges none.
     */
    protected ?MediaShareLinks $links = null ;

    /**
     * The way out.
     */
    protected MediaPurger $purger ;

    /**
     * The shares ; null purges none.
     */
    protected ?MediaShares $shares = null ;

    /**
     * Declares the options.
     *
     * @return void
     */
    protected function configure() :void
    {
        $this->addOption
        (
            name        : self::OPTION_YES ,
            shortcut    : 'y' ,
            mode        : InputOption::VALUE_NONE ,
            description : 'Remove the expired media and shares, instead of listing them.'
        ) ;

        $this->addOption
        (
            name        : self::OPTION_LIMIT ,
            mode        : InputOption::VALUE_REQUIRED ,
            description : 'The most records read in each catalogue, and the most shares read, on one run. Default : all of them.'
        ) ;
    }

    /**
     * Lists, or removes, the expired media of the trash, then the expired shares, share links and files they received.
     *
     * @param InputInterface  $input  The input.
     * @param OutputInterface $output The output.
     *
     * @return int {@see ExitCode::SUCCESS}, or {@see ExitCode::FAILURE} when a record or a share could not be purged.
     */
    protected function execute( InputInterface $input , OutputInterface $output ) :int
    {
        [ $io , $timestamp ] = $this->startCommand( $input , $output ) ;

        $io->title( 'Media library — purge of the trash' ) ;

        $yes   = (bool) $input->getOption( self::OPTION_YES ) ;
        $limit = $input->getOption( self::OPTION_LIMIT ) ;
        $limit = is_numeric( $limit ) && (int) $limit > 0 ? (int) $limit : null ;

        if ( !$yes )
        {
            $io->writeln( '  <comment>DRY-RUN</comment> — nothing is removed. Run again with <info>--yes</info> to remove.' ) ;
            $io->newLine() ;
        }

        $media    = $this->purgeMedia( $io , $yes , $limit ) ;
        $shares   = $this->purgeEnded( $io , $yes , $limit , $this->shares , 'share' , [ Schema::_KEY , Schema::_FROM , Schema::_TO , MediaShareField::EXPIRES ] ) ;
        $links    = $this->purgeEnded( $io , $yes , $limit , $this->links , 'share link' , [ Schema::_KEY , Schema::ADDITIONAL_TYPE , MediaShareLinkField::OBJECT , MediaShareLinkField::EXPIRES ] ) ;
        $deposits = $this->purgeEnded( $io , $yes , $limit , $this->deposits , 'received file' , [ Schema::_KEY , Schema::IS_PART_OF , MediaDepositField::STATUS , MediaDepositField::PURGE_DATE ] ) ;
        $strays   = $this->purgeStrays( $io , $yes ) ;

        return $this->endCommand( $input , $output , $media && $shares && $links && $deposits && $strays ? ExitCode::SUCCESS : ExitCode::FAILURE , $timestamp ) ;
    }

    /**
     * Lists, or removes, the shares, the share links or the files received ended for longer than they are kept.
     *
     * @param SymfonyStyle                                   $io     The output.
     * @param bool                                           $yes    Whether to remove.
     * @param int|null                                       $limit  The most of them read.
     * @param MediaDeposits|MediaShares|MediaShareLinks|null $ended  What gives them ; null purges none.
     * @param string                                         $name   What one of them is called.
     * @param array<int, string>                             $fields The four properties told of each : its key, the two ends, its
     *                                                               end.
     *
     * @return bool False when they could not be removed.
     */
    private function purgeEnded( SymfonyStyle $io , bool $yes , ?int $limit , MediaDeposits|MediaShares|MediaShareLinks|null $ended , string $name , array $fields ) :bool
    {
        if ( $ended === null )
        {
            return true ;
        }

        try
        {
            $expired = $ended->expired( $limit ) ;
        }
        catch ( Throwable $exception )
        {
            $io->error( sprintf( 'The expired %ss cannot be read : %s' , $name , $exception->getMessage() ) ) ;
            return false ;
        }

        if ( $expired === [] )
        {
            $io->writeln( sprintf( '  <info>No %s to purge.</info>' , $name ) ) ;
            return true ;
        }

        $keys = [] ;

        foreach ( $expired as $share )
        {
            $key = $share->{ Schema::_KEY } ?? null ;

            if ( is_string( $key ) )
            {
                $keys[] = $key ;
            }

            $io->writeln
            (
                vsprintf
                (
                    '  ' . $name . ' %s · %s → %s · ended on %s' ,
                    array_map
                    (
                        static fn( string $property ) :string => is_scalar( $share->{ $property } ?? null ) ? (string) $share->{ $property } : '-' ,
                        $fields
                    )
                )
            ) ;
        }

        $io->newLine() ;

        if ( !$yes )
        {
            $io->success( sprintf( 'Dry run complete. %d %ss would be purged.' , count( $expired ) , $name ) ) ;
            return true ;
        }

        try
        {
            $removed = $ended->remove( $keys ) ;
        }
        catch ( Throwable $exception )
        {
            $io->error( sprintf( 'The expired %ss cannot be removed : %s' , $name , $exception->getMessage() ) ) ;
            return false ;
        }

        $io->success( sprintf( '%d %ss purged.' , $removed , $name ) ) ;

        return true ;
    }

    /**
     * Lists, or removes, the expired media of the trash.
     *
     * @param SymfonyStyle $io    The output.
     * @param bool         $yes   Whether to remove.
     * @param int|null     $limit The most records read in each catalogue.
     *
     * @return bool False when a record could not be purged.
     */
    private function purgeMedia( SymfonyStyle $io , bool $yes , ?int $limit ) :bool
    {
        $expired = $this->purger->expired( $limit ) ;

        if ( $expired === [] )
        {
            $io->writeln( '  <info>No media to purge.</info>' ) ;
            return true ;
        }

        $failures = 0 ;
        $files    = 0 ;

        foreach ( $expired as $media )
        {
            $line = vsprintf
            (
                '  %s · %s · %s · thrown away on %s' ,
                array_map
                (
                    static fn( string $property ) :string => is_scalar( $media->{ $property } ?? null ) ? (string) $media->{ $property } : '-' ,
                    [ Schema::_KEY , MediaProp::CATALOGUE , Schema::NAME , MediaProp::TRASHED ]
                )
            ) ;

            if ( !$yes )
            {
                $io->writeln( $line ) ;
                continue ;
            }

            try
            {
                $erased = $this->purger->purge( $media ) ;
                $files += $erased ? 1 : 0 ;
                $io->writeln( $line . ( $erased ? ' — purged, file erased' : ' — purged, file kept' ) ) ;
            }
            catch ( Throwable $exception )
            {
                $failures++ ;
                $io->writeln( $line . ' — <error>failed : ' . $exception->getMessage() . '</error>' ) ;
            }
        }

        $io->newLine() ;

        $count = count( $expired ) ;

        if ( !$yes )
        {
            $io->success( sprintf( 'Dry run complete. %d media would be purged.' , $count ) ) ;
            return true ;
        }

        if ( $failures > 0 )
        {
            $io->error( sprintf( '%d media purged, %d failed ; %d files erased.' , $count - $failures , $failures , $files ) ) ;
            return false ;
        }

        $io->success( sprintf( '%d media purged ; %d files erased.' , $count , $files ) ) ;

        return true ;
    }

    /**
     * Counts, or erases, the files of the waiting room no record holds : what is left of one that could not be received.
     *
     * @param SymfonyStyle $io  The output.
     * @param bool         $yes Whether to erase.
     *
     * @return bool False when they could not be erased.
     */
    private function purgeStrays( SymfonyStyle $io , bool $yes ) :bool
    {
        if ( $this->deposits === null )
        {
            return true ;
        }

        try
        {
            $strays = $this->deposits->strays() ;

            if ( $strays !== [] )
            {
                $io->success( $yes ? sprintf( '%d files without a record erased.' , $this->deposits->remove( $strays ) ) : sprintf( '%d files without a record would be erased.' , count( $strays ) ) ) ;
            }

            return true ;
        }
        catch ( Throwable $exception )
        {
            $io->error( sprintf( 'The files without a record cannot be erased : %s' , $exception->getMessage() ) ) ;
            return false ;
        }
    }
}
