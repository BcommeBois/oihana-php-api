<?php

namespace oihana\api\help ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * What an import does of a guide ({@see HelpImporter}).
 *
 * @package oihana\api\help
 * @author  Marc Alcaraz
 */
class HelpImportOutcome
{
    use ConstantsTrait ;

    /**
     * It was not there : it enters, as a draft.
     */
    public const string CREATED = 'created' ;

    /**
     * It is there and somebody is correcting it : it stays as it is.
     */
    public const string DRAFTED = 'drafted' ;

    /**
     * It is there : it stays as it is.
     */
    public const string PRESENT = 'present' ;

    /**
     * It stays out.
     */
    public const string REFUSED = 'refused' ;

    /**
     * It is there, and receives a new draft. What is online stays.
     */
    public const string REPLACED = 'replaced' ;
}
