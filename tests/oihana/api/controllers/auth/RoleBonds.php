<?php

namespace tests\oihana\api\controllers\auth ;

use ReflectionClass ;

use oihana\arango\models\Documents ;
use oihana\arango\models\Edges ;

/**
 * The bonds between the users and the superadmin role : as many as told, whoever is asked.
 *
 * @package tests\oihana\api\controllers\auth
 * @author  Marc Alcaraz
 */
final class RoleBonds extends Edges
{
    /**
     * @param int $bonds The number every count answers.
     */
    public function __construct( private readonly int $bonds )
    {
        $this->from = new ReflectionClass( Documents::class )->newInstanceWithoutConstructor() ;
        $this->to   = new ReflectionClass( Documents::class )->newInstanceWithoutConstructor() ;

        $this->from->collection = 'users' ;
        $this->to->collection   = 'roles' ;
    }

    public function __destruct() { /* its ends never connected their signals */ }

    /**
     * @param array<mixed> $init
     */
    public function count( array $init = [] ) :int
    {
        return $this->bonds ;
    }
}
