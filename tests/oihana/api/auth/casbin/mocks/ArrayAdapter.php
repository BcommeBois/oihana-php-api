<?php

namespace tests\oihana\api\auth\casbin\mocks ;

use Casbin\Model\Model ;
use Casbin\Persist\Adapter ;
use Casbin\Persist\AdapterHelper ;

/**
 * A policy adapter that lives in an array, and counts what the enforcer asks of
 * it : how many times the policy was loaded, which rules were written.
 */
class ArrayAdapter implements Adapter
{
    use AdapterHelper ;

    /**
     * @param array<int, string> $lines The policy lines, `p, sub, dom, obj, act, eft` and `g, user, role, dom`.
     */
    public function __construct( public array $lines = [] )
    {
    }

    public int $loads = 0 ;

    /** @var array<int, string> */
    public array $written = [] ;

    public function loadPolicy( Model $model ) :void
    {
        $this->loads++ ;

        foreach ( $this->lines as $line )
        {
            $this->loadPolicyLine( $line , $model ) ;
        }
    }

    public function savePolicy( Model $model ) :void
    {
        $this->written[] = 'save' ;
    }

    public function addPolicy( string $sec , string $ptype , array $rule ) :void
    {
        $line = $ptype . ', ' . implode( ', ' , $rule ) ;
        $this->lines[]   = $line ;
        $this->written[] = 'add ' . $line ;
    }

    public function removePolicy( string $sec , string $ptype , array $rule ) :void
    {
        $line = $ptype . ', ' . implode( ', ' , $rule ) ;
        $this->lines     = array_values( array_diff( $this->lines , [ $line ] ) ) ;
        $this->written[] = 'remove ' . $line ;
    }

    public function removeFilteredPolicy( string $sec , string $ptype , int $fieldIndex , string ...$fieldValues ) :void
    {
        $this->written[] = 'removeFiltered ' . $ptype ;
    }
}
