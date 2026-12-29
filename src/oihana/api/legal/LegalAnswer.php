<?php

namespace oihana\api\legal ;

/**
 * What {@see LegalAgreements::agree()} gives back : the answer of the person, and whether it was just written.
 *
 * A request sent twice receives the first answer both times. A route tells the difference : `201` for a new answer, `200` for one
 * that was already there.
 *
 * @package oihana\api\legal
 * @author  Marc Alcaraz
 */
final readonly class LegalAnswer
{
    /**
     * Creates the result.
     *
     * @param object $agreement The answer, as it is stored : a {@see \xyz\oihana\schema\legal\LegalAgreement}.
     * @param bool   $created   Whether it is a new one.
     */
    public function __construct( public object $agreement , public bool $created )
    {
    }
}
