<?php

namespace oihana\api\help ;

/**
 * What an import of the help guides did, or would do ({@see HelpImporter}).
 *
 * @package oihana\api\help
 * @author  Marc Alcaraz
 */
final readonly class HelpImport
{
    /**
     * Creates the result.
     *
     * @param bool                              $applied Whether it was written.
     * @param array<array-key, HelpImportGuide> $guides  What became of each guide of the folder, by its short name.
     */
    public function __construct( public bool $applied , public array $guides )
    {
    }

    /**
     * Returns the guides of an outcome.
     *
     * @param string $outcome One of {@see HelpImportOutcome}.
     *
     * @return list<string> Their short names.
     */
    public function named( string $outcome ) :array
    {
        $guides = array_filter( $this->guides , static fn( HelpImportGuide $guide ) :bool => $guide->outcome === $outcome ) ;

        return array_map( strval( ... ) , array_keys( $guides ) ) ;
    }
}
