<?php

namespace oihana\api\auth ;

use Collator ;
use ReflectionException ;

use DI\DependencyException ;
use DI\NotFoundException ;

use oihana\api\auth\enums\PermissionAccess ;
use oihana\arango\clients\exceptions\ArangoException ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\models\Edges ;
use oihana\enums\Char ;
use oihana\enums\Output ;
use oihana\exceptions\BindException ;
use oihana\reflect\exceptions\ConstantException ;

use org\schema\constants\Schema ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;

use xyz\oihana\schema\constants\Oihana ;

use function oihana\arango\db\functions\documents\keep ;

/**
 * Who holds a permission : the roles, the policies, the services and the users, each told whether it is given the
 * permission itself (`direct`), and through which role or policy it comes.
 *
 * It follows the edges, the ones the Casbin rules are written from :
 *
 * - a role holds the permission itself, or through a policy ;
 * - a service holds it itself, or through a policy ;
 * - a user holds it itself, or through a role — whatever gives it to the role.
 *
 * Both may be true at once. A blocked account stays in the list : its `status`, or `active` for a service, tells it.
 *
 * Every role inherits from the base role. When the base role holds the permission, `everyone` is true, and the users
 * are only those who hold it **by another way** : the list would otherwise be the one of every account.
 *
 * ```php
 * $holders = new PermissionHolders( … , baseRole : 'guest' ) ;
 *
 * $holders->read( '81001' , limit : 50 ) ;
 * // [ 'everyone' => false ,
 * //   'roles'    => [ [ '_key' => '70007' , 'name' => 'designer' , … , 'direct' => true , 'policies' => [] ] ] ,
 * //   'policies' => [ [ '_key' => '71003' , 'name' => 'quote_readers' , 'color' => '#0EA5E9' ] ] ,
 * //   'services' => [ [ '_key' => '72002' , 'name' => 'showcase-site' , 'active' => false , 'direct' => false ,
 * //                     'policies' => [ [ '_key' => '71003' , 'name' => 'quote_readers' ] ] ] ] ,
 * //   'users'    => [ 'total' => 132 , 'items' => [ … ] ] ]
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\auth
 */
final readonly class PermissionHolders
{
    /**
     * Creates the reading.
     *
     * @param Edges  $roleHasPermissions    The edges from a role to its permissions.
     * @param Edges  $policyHasPermissions  The edges from a policy to its permissions.
     * @param Edges  $serviceHasPermissions The edges from a service to its permissions.
     * @param Edges  $userHasPermissions    The edges from a user to its permissions.
     * @param Edges  $roleHasPolicies       The edges from a role to its policies.
     * @param Edges  $serviceHasPolicies    The edges from a service to its policies.
     * @param Edges  $userHasRoles          The edges from a user to its roles.
     * @param string $baseRole              The name of the role every other role inherits from ; empty, none does.
     */
    public function __construct
    (
        private Edges  $roleHasPermissions    ,
        private Edges  $policyHasPermissions  ,
        private Edges  $serviceHasPermissions ,
        private Edges  $userHasPermissions    ,
        private Edges  $roleHasPolicies       ,
        private Edges  $serviceHasPolicies    ,
        private Edges  $userHasRoles          ,
        private string $baseRole = Char::EMPTY
    )
    {
    }

    /**
     * The lists of holders, each one shown or not.
     *
     * @var list<string>
     */
    public const array LISTS = [ Oihana::ROLES , Oihana::POLICIES , Oihana::SERVICES , Oihana::USERS ] ;

    /**
     * Returns who holds a permission.
     *
     * A list that is not shown is **absent** from the answer, never empty, and so is each mention of it : without the
     * roles, a user no longer tells through which one he holds the permission.
     *
     * A list is sorted by name — a user by family name, given name, then email —, an accented letter with its letter.
     * A field a holder does not have is null.
     *
     * @param string       $permission The key of the permission.
     * @param list<string> $shown      The lists to show, among {@see self::LISTS}.
     * @param int          $limit      How many users at most ; 0, all of them.
     * @param int          $offset     How many users to skip first.
     *
     * @return array<string, mixed>
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ConstantException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function read( string $permission , array $shown = self::LISTS , int $limit = 0 , int $offset = 0 ) :array
    {
        $policies = $this->policies( $permission ) ;
        $roles    = $this->roles( $permission , $policies ) ;
        $others   = array_filter( $roles , fn( array $role ) :bool => !$this->isBase( $role ) ) ;

        $access = [ PermissionAccess::EVERYONE => count( $others ) < count( $roles ) ] ;

        if ( in_array( Oihana::ROLES , $shown , true ) )
        {
            $access[ Oihana::ROLES ] = self::shown( $roles , Oihana::POLICIES , $shown ) ;
        }

        if ( in_array( Oihana::POLICIES , $shown , true ) )
        {
            $access[ Oihana::POLICIES ] = array_values( $policies ) ;
        }

        if ( in_array( Oihana::SERVICES , $shown , true ) )
        {
            $access[ Oihana::SERVICES ] = self::shown( $this->services( $permission , $policies ) , Oihana::POLICIES , $shown ) ;
        }

        if ( in_array( Oihana::USERS , $shown , true ) )
        {
            $users = $this->users( $permission , $others ) ;

            $access[ Oihana::USERS ] =
            [
                Output::TOTAL           => count( $users ) ,
                PermissionAccess::ITEMS => self::shown( array_slice( $users , $offset , $limit > 0 ? $limit : null ) , Oihana::ROLES , $shown ) ,
            ] ;
        }

        return $access ;
    }

    /**
     * Adds to a list of holders the vertices an edge collection leads from to a vertex : each holder once, by key, with
     * the fields named, whether it is given the permission itself, and what it comes through.
     *
     * @param array<array-key, array<string, mixed>> $holders The holders, by key.
     * @param Edges                                  $edges   The edges.
     * @param string                                 $to      The key of the vertex the edges lead to.
     * @param list<string>                           $fields  The fields of a holder.
     * @param string                                 $through The field that lists what the permission comes through.
     * @param array<string, mixed>|null              $giver   The role or the policy the edges lead to ; null for the
     *                                                        permission itself.
     *
     * @return array<array-key, array<string, mixed>>
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ConstantException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    private static function collect( array $holders , Edges $edges , string $to , array $fields , string $through , ?array $giver = null ) :array
    {
        foreach ( self::holding( $edges , $to , $fields ) as $key => $holder )
        {
            $holders[ $key ] ??= [ ...$holder , PermissionAccess::DIRECT => false , $through => [] ] ;

            if ( $giver === null )
            {
                $holders[ $key ][ PermissionAccess::DIRECT ] = true ;
            }
            else
            {
                $givers   = $holders[ $key ][ $through ] ;
                $givers   = is_array( $givers ) ? $givers : [] ;
                $givers[] = [ Schema::_KEY => $giver[ Schema::_KEY ] ?? null , Schema::NAME => $giver[ Schema::NAME ] ?? null ] ;

                $holders[ $key ][ $through ] = $givers ;
            }
        }

        return $holders ;
    }

    /**
     * Returns the vertices an edge collection leads from to a vertex, by key, with the fields named. They are read
     * outside of their model : an account read by its own also gives who it is in the business, one query more for each,
     * and none of it is shown here.
     *
     * @param Edges        $edges  The edges.
     * @param string       $to     The key of the vertex the edges lead to.
     * @param list<string> $fields The fields to read, besides the key.
     *
     * @return array<array-key, array<string, mixed>>
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ConstantException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    private static function holding( Edges $edges , string $to , array $fields ) :array
    {
        $vertices = $edges->getInboundVertices( $to ,
        [
            AQL::RAW    => true ,
            AQL::RETURN => keep( AQL::VERTEX , Schema::_KEY , ...$fields ) ,
        ]) ;

        $holders = [] ;

        foreach ( is_array( $vertices ) ? $vertices : [] as $vertex )
        {
            $key = is_object( $vertex ) ? ( $vertex->{ Schema::_KEY } ?? null ) : null ;

            if ( !is_string( $key ) || $key === Char::EMPTY )
            {
                continue ;
            }

            $holders[ $key ] = [ Schema::_KEY => $key ] ;

            foreach ( $fields as $field )
            {
                $holders[ $key ][ $field ] = $vertex->{ $field } ?? null ;
            }
        }

        return $holders ;
    }

    /**
     * Whether a role is the base role, the one every other role inherits from.
     *
     * @param array<string, mixed> $role The role.
     */
    private function isBase( array $role ) :bool
    {
        return $this->baseRole !== Char::EMPTY && ( $role[ Schema::NAME ] ?? null ) === $this->baseRole ;
    }

    /**
     * Returns the policies that hold a permission.
     *
     * @param string $permission The key of the permission.
     *
     * @return array<array-key, array<string, mixed>>
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ConstantException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    private function policies( string $permission ) :array
    {
        return self::sorted( self::holding( $this->policyHasPermissions , $permission , [ Schema::NAME , Schema::COLOR ] ) , [ Schema::NAME ] ) ;
    }

    /**
     * Returns the roles that hold a permission, themselves or through a policy.
     *
     * @param string                                 $permission The key of the permission.
     * @param array<array-key, array<string, mixed>> $policies   The policies that hold it, by key.
     *
     * @return array<array-key, array<string, mixed>>
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ConstantException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    private function roles( string $permission , array $policies ) :array
    {
        $fields = [ Schema::NAME , Schema::ALTERNATE_NAME , Schema::COLOR ] ;
        $roles  = self::collect( [] , $this->roleHasPermissions , $permission , $fields , Oihana::POLICIES ) ;

        foreach ( $policies as $key => $policy )
        {
            $roles = self::collect( $roles , $this->roleHasPolicies , (string) $key , $fields , Oihana::POLICIES , $policy ) ;
        }

        return self::sorted( $roles , [ Schema::NAME ] ) ;
    }

    /**
     * Returns the services that hold a permission, themselves or through a policy.
     *
     * @param string                                 $permission The key of the permission.
     * @param array<array-key, array<string, mixed>> $policies   The policies that hold it, by key.
     *
     * @return array<array-key, array<string, mixed>>
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ConstantException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    private function services( string $permission , array $policies ) :array
    {
        $fields   = [ Schema::NAME , Schema::ACTIVE ] ;
        $services = self::collect( [] , $this->serviceHasPermissions , $permission , $fields , Oihana::POLICIES ) ;

        foreach ( $policies as $key => $policy )
        {
            $services = self::collect( $services , $this->serviceHasPolicies , (string) $key , $fields , Oihana::POLICIES , $policy ) ;
        }

        return self::sorted( $services , [ Schema::NAME ] ) ;
    }

    /**
     * Returns holders as a list, without what they hold the permission through when that is not shown.
     *
     * @param array<array-key, array<string, mixed>> $holders The holders.
     * @param string                                 $through The field that lists what the permission comes through.
     * @param list<string>                           $shown   The lists shown.
     *
     * @return list<array<string, mixed>>
     */
    private static function shown( array $holders , string $through , array $shown ) :array
    {
        $holders = array_values( $holders ) ;

        return in_array( $through , $shown , true )
             ? $holders
             : array_map( static fn( array $holder ) :array => array_diff_key( $holder , [ $through => true ] ) , $holders ) ;
    }

    /**
     * Sorts holders on the fields named, one after the other, then on their key : the pages of a list never repeat nor
     * omit one. An accented letter is sorted with its letter.
     *
     * @param array<array-key, array<string, mixed>> $holders The holders, by key.
     * @param list<string>                           $fields  The fields to sort on.
     *
     * @return array<array-key, array<string, mixed>> The holders, by key still.
     */
    private static function sorted( array $holders , array $fields ) :array
    {
        $collator = new Collator( Char::EMPTY ) ;

        uasort( $holders , static function( array $a , array $b ) use ( $collator , $fields ) :int
        {
            foreach ( $fields as $field )
            {
                $order = (int) $collator->compare( self::text( $a[ $field ] ?? null ) , self::text( $b[ $field ] ?? null ) ) ;

                if ( $order !== 0 )
                {
                    return $order ;
                }
            }

            return strcmp( self::text( $a[ Schema::_KEY ] ?? null ) , self::text( $b[ Schema::_KEY ] ?? null ) ) ;
        }) ;

        return $holders ;
    }

    /**
     * Returns a value as a text to sort on : an empty one for what is not a scalar.
     *
     * @param mixed $value The value.
     */
    private static function text( mixed $value ) :string
    {
        return is_scalar( $value ) ? (string) $value : Char::EMPTY ;
    }

    /**
     * Returns the users that hold a permission, themselves or through a role.
     *
     * @param string                                 $permission The key of the permission.
     * @param array<array-key, array<string, mixed>> $roles      The roles that hold it, by key, without the base role.
     *
     * @return array<array-key, array<string, mixed>>
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ConstantException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    private function users( string $permission , array $roles ) :array
    {
        $fields = [ Oihana::GIVEN_NAME , Oihana::FAMILY_NAME , Oihana::EMAIL , Oihana::STATUS ] ;
        $users  = self::collect( [] , $this->userHasPermissions , $permission , $fields , Oihana::ROLES ) ;

        foreach ( $roles as $key => $role )
        {
            $users = self::collect( $users , $this->userHasRoles , (string) $key , $fields , Oihana::ROLES , $role ) ;
        }

        return self::sorted( $users , [ Oihana::FAMILY_NAME , Oihana::GIVEN_NAME , Oihana::EMAIL ] ) ;
    }
}
