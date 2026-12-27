<?php

namespace oihana\api\commands\auth ;

use DI\Container ;
use DI\DependencyException ;
use DI\NotFoundException ;

use oihana\api\controllers\auth\traits\AccountPhotosTrait ;
use oihana\api\enums\AccountPhotoOutcome ;
use oihana\commands\enums\ExitCode ;
use oihana\commands\Kernel ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;

use Symfony\Component\Console\Input\InputInterface ;
use Symfony\Component\Console\Input\InputOption ;
use Symfony\Component\Console\Output\OutputInterface ;

use Throwable ;

/**
 * Reads the photo each user of the API has in Zitadel again.
 *
 * The API keeps the address of this photo, and reads it when the user signs in. One who does not come back would be shown
 * without the photo they have, or with one they took out. This command reads those of everyone, at once.
 *
 * ```shell
 * bin/console.php command:auth:zitadel:photos            # writes the addresses that changed
 * bin/console.php command:auth:zitadel:photos --dry-run  # tells what would change, writes nothing
 * ```
 *
 * - Only the users of the API are read : an account Zitadel holds and the API does not know is left out.
 * - Nothing is written in Zitadel, and the choice of a user who hid this photo is kept.
 * - Without an answer of Zitadel for a user, the address stays as it is, and the report names the user.
 *
 * It fails when Zitadel answered for nobody. One account taken out of Zitadel is not a failure : a job run every day would
 * send an alert every day.
 *
 * @package oihana\api\commands\auth
 * @author  Marc Alcaraz
 */
class AuthZitadelPhotosCommand extends Kernel
{
    /**
     * Creates the command.
     *
     * @param string|null          $name      The name of the command.
     * @param Container|null       $container The DI container.
     * @param array<string, mixed> $init      The options : {@see self::ACCOUNT_PHOTOS}, besides those of the kernel.
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     */
    public function __construct( ?string $name , ?Container $container = null , array $init = [] )
    {
        parent::__construct( $name , $container , $init ) ;

        $this->initializeAccountPhotos( $init , $container ) ;
    }

    use AccountPhotosTrait ;

    /**
     * The option that writes nothing.
     */
    public const string OPTION_DRY_RUN = 'dry-run' ;

    /**
     * How each outcome worth a line is told, in the order of the report.
     */
    private const array LABELS =
    [
        AccountPhotoOutcome::ADDED   => 'photo added'         ,
        AccountPhotoOutcome::CHANGED => 'photo changed'       ,
        AccountPhotoOutcome::REMOVED => 'photo taken out'     ,
        AccountPhotoOutcome::UNREAD  => 'no answer of Zitadel' ,
    ] ;

    /**
     * Declares the options.
     */
    protected function configure() :void
    {
        $this->addOption
        (
            name        : self::OPTION_DRY_RUN ,
            mode        : InputOption::VALUE_NONE ,
            description : 'Tell what would change, without writing.'
        ) ;
    }

    /**
     * Reads the photos, and reports what changed.
     *
     * @param InputInterface  $input  The input.
     * @param OutputInterface $output The output.
     *
     * @return int The exit code.
     */
    protected function execute( InputInterface $input , OutputInterface $output ) :int
    {
        [ $io , $timestamp ] = $this->startCommand( $input , $output ) ;

        $io->title( 'Zitadel — Photos of the users' ) ;

        $dryRun = (bool) $input->getOption( self::OPTION_DRY_RUN ) ;

        if ( $dryRun )
        {
            $io->writeln( '  <comment>DRY RUN</comment> — nothing is written.' ) ;
            $io->newLine() ;
        }

        if ( $this->accountPhotos === null )
        {
            $io->error( 'The photo of the accounts is not configured.' ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        try
        {
            $outcomes = $this->accountPhotos->refreshAll( $dryRun ) ;
        }
        catch ( Throwable $error )
        {
            $io->error( 'The photos could not be read : ' . $error->getMessage() ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        foreach ( self::LABELS as $outcome => $label )
        {
            foreach ( array_keys( $outcomes , $outcome , true ) as $user )
            {
                $io->writeln( sprintf( '  User <comment>%s</comment> : %s' , $user , $label ) ) ;
            }
        }

        $counts = array_count_values( $outcomes ) ;
        $asked  = count( $outcomes ) - ( $counts[ AccountPhotoOutcome::NO_ACCOUNT ] ?? 0 ) ;
        $unread = $counts[ AccountPhotoOutcome::UNREAD ] ?? 0 ;

        if ( $asked > 0 && $unread === $asked )
        {
            $io->error( sprintf( 'Zitadel answered for none of the %d users : no photo was changed.' , $asked ) ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        $io->success( sprintf
        (
            'Users read : %d. Photos added : %d, changed : %d, taken out : %d.' ,
            $asked - $unread ,
            $counts[ AccountPhotoOutcome::ADDED   ] ?? 0 ,
            $counts[ AccountPhotoOutcome::CHANGED ] ?? 0 ,
            $counts[ AccountPhotoOutcome::REMOVED ] ?? 0
        ) ) ;

        return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
    }
}
