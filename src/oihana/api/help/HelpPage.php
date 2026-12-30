<?php

namespace oihana\api\help ;

/**
 * A page of the help guides, as {@see HelpReader::page()} reads it.
 *
 * @package oihana\api\help
 * @author  Marc Alcaraz
 */
final readonly class HelpPage
{
    /**
     * Creates the page.
     *
     * @param list<object>              $guides The guides of the page.
     * @param int                       $total  How many guides there are, whatever the page.
     * @param array<string, mixed>|null $facets How many guides have each value, by facet ; `null` when none is counted.
     */
    public function __construct
    (
        public array  $guides ,
        public int    $total ,
        public ?array $facets = null
    )
    {
    }
}
