<?php

namespace oihana\api\help ;

use oihana\api\enums\MarkdownPattern ;

use org\schema\constants\Schema ;

/**
 * A help guide as a folder holds it ({@see HelpFolder}) : nothing in it belongs to an installation.
 *
 * Its subject is told by its name, not by its key, and its images by the names of their files, `![The basket](images/basket.png)`.
 *
 * @package oihana\api\help
 * @author  Marc Alcaraz
 */
final readonly class HelpFolderGuide
{
    /**
     * Creates the guide.
     *
     * @param string               $name   Its short name.
     * @param array<string, mixed> $fields What is told of it, and what it says, by language : the fields {@see HelpRegister::create()}
     *                                     takes, with the name of the subject in `about`.
     */
    public function __construct
    (
        public string $name ,
        public array  $fields
    )
    {
    }

    /**
     * Returns the images its texts show.
     *
     * @return list<string> The names of their files, each once, in the order of the texts.
     */
    public function images() :array
    {
        $images = [] ;

        foreach( $this->texts() as $text )
        {
            preg_match_all( MarkdownPattern::FILE , $text , $matches ) ;

            $images = [ ...$images , ...$matches[ 1 ] ] ;
        }

        return array_values( array_unique( $images ) ) ;
    }

    /**
     * Returns its texts.
     *
     * @return array<string, string> By language.
     */
    public function texts() :array
    {
        $texts = [] ;

        foreach( (array) ( $this->fields[ Schema::TEXT ] ?? [] ) as $language => $text )
        {
            if( is_string( $text ) )
            {
                $texts[ (string) $language ] = $text ;
            }
        }

        return $texts ;
    }
}
