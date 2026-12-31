<?php

namespace tests\oihana\api\contact ;

use oihana\arango\enums\Arango ;
use oihana\arango\models\Documents ;

/**
 * Accounts in memory, looked for by their identifier.
 *
 * @package tests\oihana\api\contact
 * @author  Marc Alcaraz
 */
final class ContactAccounts extends Documents
{
    /**
     * Creates the model.
     *
     * @param array<string, object> $rows The accounts, by their identifier.
     */
    public function __construct( public array $rows = [] )
    {
        $this->queryId = 'users' ;
    }

    /**
     * What the last reading was asked.
     *
     * @var array<array-key, mixed>
     */
    public array $asked = [] ;

    /**
     * @param array<array-key, mixed> $init
     */
    public function get( array $init = [] ) :?object
    {
        $this->asked = $init ;

        return $this->rows[ $init[ Arango::VALUE ] ] ?? null ;
    }
}
