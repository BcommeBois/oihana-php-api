<?php

namespace oihana\api\commands\medias\traits ;

use Throwable ;

use oihana\arango\auth\traits\models\AuditLogsModelTrait ;
use oihana\arango\enums\Arango ;

use org\schema\constants\Schema ;

use xyz\oihana\schema\constants\Oihana ;

use function oihana\core\env\processUserName ;

/**
 * The trace of what a command of the media library changes, in the journal of the audit : the user of the system who runs
 * it, the command and its action, what changes, before and after.
 *
 * The command tells the start of its events in `EVENT_PREFIX` — `medias.catalogues.` — ; without the model of the audit,
 * nothing is written. A trace that cannot be written never stops the command : the change is done.
 *
 * ```php
 * use MediaTraceTrait ;
 *
 * private const string EVENT_PREFIX = 'medias.catalogues.' ;
 *
 * $this->trace( 'archive' , AuditActionType::UPDATE , 'posters' , $before , $after ) ; // medias.catalogues.archive
 * ```
 *
 * @package oihana\api\commands\medias\traits
 * @author  Marc Alcaraz
 */
trait MediaTraceTrait
{
    use AuditLogsModelTrait ;

    /**
     * The field of the user of the system who runs the command.
     */
    private const string AUDIT_ACTOR = 'actor' ;

    /**
     * The field of the event.
     */
    private const string AUDIT_EVENT = 'event' ;

    /**
     * The method of a change made by a command, where a route has its verb.
     */
    private const string AUDIT_METHOD = 'CLI' ;

    /**
     * What changes is of the media library, as for its routes : the first segment of their path.
     */
    private const string AUDIT_RESOURCE = 'medias' ;

    /**
     * Writes the trace of a change.
     *
     * @param string      $action The action of the command, the end of the event.
     * @param string      $type   What the change does, one of {@see \xyz\oihana\schema\enumerations\AuditActionType}.
     * @param string      $key    The key of what changes.
     * @param object|null $before What it was ; null when it is new.
     * @param object|null $after  What it is ; null when it is gone.
     *
     * @return void
     */
    private function trace( string $action , string $type , string $key , ?object $before , ?object $after ) :void
    {
        if ( $this->auditLogsModel === null )
        {
            return ;
        }

        try
        {
            $this->auditLogsModel->insert
            ([
                Arango::DOC =>
                [
                    Schema::ADDITIONAL_TYPE => $type ,
                    self::AUDIT_EVENT       => self::EVENT_PREFIX . $action ,
                    self::AUDIT_ACTOR       => [ Schema::NAME => processUserName() ] ,
                    Oihana::METHOD          => self::AUDIT_METHOD ,
                    Oihana::PATH            => trim( $this->getName() . ' ' . $action ) ,
                    Oihana::RESOURCE        => self::AUDIT_RESOURCE ,
                    Oihana::RESOURCE_ID     => $key ,
                    Schema::OBJECT          => $before ,
                    Schema::RESULT          => $after ,
                ] ,
            ]) ;
        }
        catch ( Throwable )
        {
            // The trace failed : the change is done all the same.
        }
    }
}
