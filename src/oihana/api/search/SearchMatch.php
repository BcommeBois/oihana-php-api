<?php

namespace oihana\api\search ;

/**
 * Where {@see SearchMatcher} found the words of a question in a text : the step to open it at, and a few words around them.
 *
 * @package oihana\api\search
 * @author  Marc Alcaraz
 */
final readonly class SearchMatch
{
    /**
     * Creates the match.
     *
     * @param string|null                    $heading The heading of the step ; `null` before the first one.
     * @param string                         $text    The extract, a plain text : neither Markdown nor HTML.
     * @param list<array{0: int, 1: int}>    $marks   Where each word starts and ends in the extract, the end not included, in UTF-16
     *                                                units as JavaScript counts. Empty when the words are only in the heading.
     */
    public function __construct
    (
        public ?string $heading ,
        public string  $text ,
        public array   $marks
    )
    {
    }
}
