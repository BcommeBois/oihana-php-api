<?php

namespace oihana\api\init ;

use Closure ;
use Throwable ;

use oihana\api\medias\interfaces\MediaDeferrer ;

use Psr\Log\LoggerInterface ;

/**
 * Keeps the tasks a request leaves for after its response — a mail to send, for instance —, so that the caller does not
 * wait for them.
 *
 * PHP-FPM hands the response over, then goes on : the process stays busy until the tasks end, and nobody retries one
 * that fails. Meant for a short task whose failure is told elsewhere. Outside PHP-FPM nothing hands the response over :
 * {@see isAvailable()} is false, and a task deferred runs at once.
 *
 * The entry point of the application runs the tasks, once the response is sent :
 *
 * ```php
 * $app->run() ;
 *
 * $container->get( AfterResponse::class )->run() ;
 * ```
 *
 * ⚠️ Without that call, the tasks deferred under PHP-FPM never run.
 *
 * ```php
 * $afterResponse->defer( fn() => $notifier->notify( $share ) ) ;
 * ```
 *
 * @package oihana\api\init
 * @author  Marc Alcaraz
 */
final class AfterResponse implements MediaDeferrer
{
    /**
     * Creates the keeper of the tasks.
     *
     * @param LoggerInterface|null $logger  The logger of a task that fails.
     * @param Closure|null         $release Hands the response over ; `fastcgi_finish_request()` when null, if PHP has it.
     */
    public function __construct( private readonly ?LoggerInterface $logger = null , ?Closure $release = null )
    {
        $this->release = $release ?? ( function_exists( self::FINISH_REQUEST ) ? Closure::fromCallable( self::FINISH_REQUEST ) : null ) ;
    }

    /**
     * The function of PHP-FPM that hands the response over.
     */
    private const string FINISH_REQUEST = 'fastcgi_finish_request' ;

    /**
     * Hands the response over ; null when nothing can.
     */
    private readonly ?Closure $release ;

    /**
     * The tasks to run, in the order they were deferred.
     *
     * @var list<Closure>
     */
    private array $tasks = [] ;

    /**
     * Keeps a task for after the response ; runs it at once when nothing hands the response over.
     *
     * A task that fails is logged, never thrown. Once a task is kept, a caller that leaves no longer stops PHP.
     *
     * @param Closure $task The task ; what it returns is lost.
     *
     * @return void
     */
    public function defer( Closure $task ) :void
    {
        if ( !$this->isAvailable() )
        {
            $this->execute( $task ) ;
            return ;
        }

        ignore_user_abort( true ) ;

        $this->tasks[] = $task ;
    }

    /**
     * Whether a task can wait for the response to be sent.
     *
     * @return bool
     */
    public function isAvailable() :bool
    {
        return $this->release !== null ;
    }

    /**
     * Hands the response over, then runs the tasks, each once — those a task defers in turn too. Does nothing without a
     * task.
     *
     * The session is written and closed first : the next request of the same caller would wait for it otherwise.
     *
     * @return void
     */
    public function run() :void
    {
        if ( $this->tasks === [] )
        {
            return ;
        }

        if ( session_status() === PHP_SESSION_ACTIVE )
        {
            session_write_close() ;
        }

        if ( $this->release !== null )
        {
            ( $this->release )() ;
        }

        while ( ( $task = array_shift( $this->tasks ) ) !== null )
        {
            $this->execute( $task ) ;
        }
    }

    /**
     * Runs a task ; a failure is logged.
     *
     * @param Closure $task The task.
     *
     * @return void
     */
    private function execute( Closure $task ) :void
    {
        try
        {
            $task() ;
        }
        catch ( Throwable $error )
        {
            $this->logger?->error( sprintf( 'A task left for after the response failed : %s' , $error->getMessage() ) ) ;
        }
    }
}
