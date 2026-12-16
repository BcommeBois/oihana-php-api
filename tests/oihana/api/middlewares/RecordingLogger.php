<?php

namespace tests\oihana\api\middlewares ;

use Psr\Log\AbstractLogger ;

use RuntimeException ;

use Stringable ;

/**
 * A PSR-3 logger that keeps what it is given, or fails when asked to.
 */
final class RecordingLogger extends AbstractLogger
{
    /**
     * Creates a logger that keeps its lines, or one that throws on every line.
     *
     * @param bool $failing Whether every line throws.
     */
    public function __construct( private readonly bool $failing = false ) {}

    /**
     * The lines received, in their order : the level, the message and the context.
     *
     * @var list<array{level: mixed, message: string, context: array<mixed>}>
     */
    public array $lines = [] ;

    /**
     * Keeps a line, or throws when the logger fails.
     *
     * @param mixed              $level   The level.
     * @param string|Stringable  $message The message.
     * @param array<mixed>       $context The context.
     */
    public function log( $level , string|Stringable $message , array $context = [] ) :void
    {
        if( $this->failing )
        {
            throw new RuntimeException( 'disk full' ) ;
        }

        $this->lines[] = [ 'level' => $level , 'message' => (string) $message , 'context' => $context ] ;
    }
}
