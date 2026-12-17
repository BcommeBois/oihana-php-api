<?php

namespace oihana\api\controllers\auth\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * The keys of the structured log lines the public reset of a password and the Zitadel
 * password-changed webhook write — one line per call, read by whoever watches the logs.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\controllers\auth\enums
 */
class PasswordLogField
{
    use ConstantsTrait ;

    /**
     * The Zitadel user the event of the webhook is about.
     */
    public const string AGGREGATE_ID = 'aggregateId' ;

    /**
     * The time the call took, in milliseconds.
     */
    public const string DURATION_MS = 'durationMs' ;

    /**
     * The hash of the e-mail address a public reset was asked for — never the address.
     */
    public const string EMAIL_HASH = 'emailHash' ;

    /**
     * The name of the logged event.
     */
    public const string EVENT = 'event' ;

    /**
     * The id of the event of the webhook.
     */
    public const string EVENT_ID = 'eventId' ;

    /**
     * The type of the event of the webhook.
     */
    public const string EVENT_TYPE = 'eventType' ;

    /**
     * Whether a user holds the e-mail address of a public reset.
     */
    public const string FOUND = 'found' ;

    /**
     * The address of the client.
     */
    public const string IP = 'ip' ;

    /**
     * Whether the notice of the webhook was sent.
     */
    public const string MAIL_SENT = 'mailSent' ;

    /**
     * How the call ended : one of the {@see PasswordLogOutcome} values.
     */
    public const string OUTCOME = 'outcome' ;

    /**
     * The number of sessions the webhook revoked.
     */
    public const string SESSIONS_REVOKED = 'sessionsRevoked' ;

    /**
     * What a public reset did, as {@see PasswordResetSummary} says it.
     */
    public const string SUMMARY = 'summary' ;
}
