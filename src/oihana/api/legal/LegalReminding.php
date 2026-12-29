<?php

namespace oihana\api\legal ;

/**
 * What {@see LegalReminders::remind()} gives back : who is about to receive a mail, and who is not.
 *
 * It does not tell that a mail left : {@see LegalReminderLog::of()} does, once it did.
 *
 * @package oihana\api\legal
 * @author  Marc Alcaraz
 */
final readonly class LegalReminding
{
    /**
     * Creates the result.
     *
     * @param list<string>                               $sending The keys of the accounts a mail is about to leave for.
     * @param list<array{ _key: string, reason: string }> $skipped The keys of the others, each with one of
     *                                                             {@see \oihana\api\enums\LegalSkipReason}.
     */
    public function __construct( public array $sending , public array $skipped )
    {
    }

    /**
     * Why a person is left out, in {@see self::$skipped}.
     */
    public const string REASON = 'reason' ;
}
