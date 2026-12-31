<?php

namespace oihana\api\help ;

/**
 * What an export of the help guides wrote ({@see HelpExporter}), and what it left behind.
 *
 * @package oihana\api\help
 * @author  Marc Alcaraz
 */
final readonly class HelpExport
{
    /**
     * Creates the result.
     *
     * @param string                $directory The folder.
     * @param array<string, int>    $guides    How many images each guide written has, by the short name of the guide.
     * @param list<string>          $drafts    The guides online whose draft stayed behind.
     * @param array<string, string> $refused   Why each guide left out is not in the folder, by its short name.
     * @param array<string, int>    $icons     How many icons each guide written has among its words, by its short name.
     */
    public function __construct
    (
        public string $directory ,
        public array  $guides  = [] ,
        public array  $drafts  = [] ,
        public array  $refused = [] ,
        public array  $icons   = []
    )
    {
    }
}
