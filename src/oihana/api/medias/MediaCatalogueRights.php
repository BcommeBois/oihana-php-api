<?php

namespace oihana\api\medias ;

use Closure ;
use InvalidArgumentException ;

use oihana\api\medias\enums\MediaCapability ;
use oihana\api\medias\enums\MediaCatalogueAccess ;
use oihana\api\medias\enums\MediaProp ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Arango ;
use oihana\arango\models\Edges ;
use oihana\auth\enums\CapabilityAction ;
use oihana\auth\enums\PermissionEffect ;
use oihana\enums\Char ;
use oihana\exceptions\http\Error409 ;
use oihana\models\interfaces\DeleteModel ;
use oihana\models\interfaces\GetModel ;
use oihana\models\interfaces\InsertModel ;

use org\iso\ISO639_1 ;
use org\schema\constants\Schema ;

use xyz\oihana\schema\constants\Oihana ;

use function oihana\api\medias\helpers\mediaCatalogueCapability ;
use function oihana\api\medias\helpers\mediaManageCapability ;
use function oihana\api\medias\helpers\mediaPublishCapability ;
use function oihana\api\medias\helpers\mediaUploadCapability ;
use function oihana\arango\db\functions\documents\keep ;

/**
 * The rights a catalogue is born with : its capabilities — read its media, send files to it, manage its media,
 * publish them, this one for a public catalogue only —, written as permissions and given to the roles every new
 * catalogue goes to — the superadmin by default — and to the policies named.
 *
 * Casbin compares strictly : no right reaches every catalogue. A catalogue made after the seeds has no right until
 * its capabilities are written ; {@see grant()} writes them, the same as a seed would :
 *
 * ```toml
 * [[permissions]]
 * subject = "medias:catalogue.posters"
 * object  = "/medias"
 * action  = "PARAM:catalogue.posters"
 * ```
 *
 * A permission already there is kept as it is, an edge already there too : granting twice changes nothing. Every
 * role a policy is given to follows it — the way to open every catalogue to a role is a policy the new ones are added
 * to. The edges are what Casbin reads : its copy follows them.
 *
 * ```php
 * $rights = new MediaCatalogueRights( $permissions , $roles , $policies , $roleHasPermissions , $policyHasPermissions , '/medias' , 'medias' ) ;
 *
 * $rights->grant( $posters , [ 'library_readers' ] ) ;
 * // [ 'medias:catalogue.posters' , 'medias:upload.posters' , 'medias:manage.posters' , 'medias:publish.posters' ]
 *
 * $rights->withdraw( $posters ) ; // made not public : [ 'medias:publish.posters' ], gone with its edges
 * $rights->publish( $posters ) ;  // made public again : [ 'superadmin' ], the roles of the rights that read it
 *
 * $rights->revoke( 'posters' ) ; // the same four, gone with their edges
 * ```
 *
 * {@see holders()} reads who holds them : the roles, the policies — with the services that carry them —, the users and
 * the services they are given to directly.
 *
 * {@see publish()} gives a catalogue made public the capability that publishes, and nothing else : to the roles of the
 * rights that read it.
 *
 * {@see withdraw()} removes those a catalogue no longer receives — the one that publishes, from a catalogue made not
 * public — and {@see revoke()} the four, with a catalogue destroyed : the edges that give them first — Casbin
 * follows —, then the permissions.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final readonly class MediaCatalogueRights
{
    /**
     * Creates the rights.
     *
     * @param DeleteModel&GetModel&InsertModel $permissions The model of the permissions.
     * @param GetModel             $roles                The model of the roles.
     * @param GetModel             $policies             The model of the policies.
     * @param Edges                $roleHasPermissions   The edges from a role to its permissions.
     * @param Edges                $policyHasPermissions The edges from a policy to its permissions.
     * @param string               $object               The object of the capabilities : the path of the media
     *                                                   controller (`/medias`).
     * @param string               $resource             What the subject of a capability starts with (`medias`).
     * @param list<string>         $givenTo              The names of the roles every new catalogue is given to, but those
     *                                                   `$givenToByCatalogue` names.
     * @param Edges|null           $userHasPermissions    The edges from a user to its permissions : without them, no
     *                                                    user is read as a holder, nor freed of a catalogue destroyed.
     * @param Edges|null           $serviceHasPermissions The edges from a service to its permissions, the same.
     * @param Edges|null           $serviceHasPolicies    The edges from a service to its policies : the services a
     *                                                    policy holder is carried by.
     * @param array<string, list<string>> $givenToByCatalogue The names of the roles of the catalogues that are not given
     *                                                    to those of `$givenTo`, by key : `[ 'logos' => [ 'superadmin' ] ]`.
     */
    public function __construct
    (
        private DeleteModel&GetModel&InsertModel $permissions ,
        private GetModel             $roles                ,
        private GetModel             $policies             ,
        private Edges                $roleHasPermissions   ,
        private Edges                $policyHasPermissions ,
        private string               $object               ,
        private string               $resource             ,
        private array                $givenTo               = self::GIVEN_TO ,
        private ?Edges               $userHasPermissions    = null ,
        private ?Edges               $serviceHasPermissions = null ,
        private ?Edges               $serviceHasPolicies    = null ,
        private array                $givenToByCatalogue    = []
    )
    {
    }

    /**
     * The roles that receive the capabilities of a new catalogue, when the application names none.
     */
    public const array GIVEN_TO = [ 'superadmin' ] ;

    /**
     * What each capability opens, by language : the label of the catalogue goes in place of `%s`.
     */
    public const array DESCRIPTIONS =
    [
        MediaProp::CATALOGUE =>
        [
            ISO639_1::EN => 'Read the media of the catalogue "%s"' ,
            ISO639_1::FR => 'Lire les médias du catalogue « %s »' ,
        ] ,
        MediaCapability::UPLOAD =>
        [
            ISO639_1::EN => 'Send files to the catalogue "%s"' ,
            ISO639_1::FR => 'Envoyer des fichiers dans le catalogue « %s »' ,
        ] ,
        MediaCapability::MANAGE =>
        [
            ISO639_1::EN => 'Manage the media of the catalogue "%s" : change, throw away, restore, purge, arrange' ,
            ISO639_1::FR => 'Gérer les médias du catalogue « %s » : modifier, jeter, restaurer, purger, ranger' ,
        ] ,
        MediaCapability::PUBLISH =>
        [
            ISO639_1::EN => 'Publish the media of the catalogue "%s" : read without a token' ,
            ISO639_1::FR => 'Publier les médias du catalogue « %s » : lus sans jeton' ,
        ] ,
    ] ;

    /**
     * The field a holder keeps the vertex it was read from in, until its list is sorted.
     */
    private const string VERTEX = '#vertex' ;

    /**
     * Returns the capabilities of a catalogue, by what they open : `catalogue`, `upload`, `manage`, `publish`.
     *
     * ```php
     * $rights->capabilities( 'posters' ) ;
     * // [ 'catalogue' => 'catalogue.posters' , 'upload' => 'upload.posters' , 'manage' => 'manage.posters' , 'publish' => 'publish.posters' ]
     * ```
     *
     * @param string $key The key of the catalogue.
     *
     * @return array<string, string>
     */
    public function capabilities( string $key ) :array
    {
        return
        [
            MediaProp::CATALOGUE     => mediaCatalogueCapability ( $key ) ,
            MediaCapability::UPLOAD  => mediaUploadCapability    ( $key ) ,
            MediaCapability::MANAGE  => mediaManageCapability    ( $key ) ,
            MediaCapability::PUBLISH => mediaPublishCapability   ( $key ) ,
        ] ;
    }

    /**
     * Finds the roles and every policy the capabilities of a catalogue would be given to — before anything is
     * written, a catalogue included.
     *
     * @param string       $key      The key of the catalogue : it may be given to roles of its own.
     * @param list<string> $policies The keys of the policies.
     *
     * @return list<string> The keys of the roles.
     *
     * @throws InvalidArgumentException When a role, or a policy, is not in the base.
     */
    public function check( string $key , array $policies = [] ) :array
    {
        $roles = [] ;

        foreach ( $this->rolesOf( $key ) as $name )
        {
            $role = $this->roles->get( [ Arango::KEY => Schema::NAME , Arango::VALUE => $name ] ) ;
            $role = is_object( $role ) ? ( $role->{ Schema::_KEY } ?? null ) : null ;

            if ( !is_string( $role ) )
            {
                throw new InvalidArgumentException( sprintf( 'The role "%s" is not in the base : import the seeds first.' , $name ) ) ;
            }

            $roles[] = $role ;
        }

        foreach ( $policies as $policy )
        {
            if ( !is_object( $this->policies->get( [ Arango::KEY => Schema::_KEY , Arango::VALUE => $policy ] ) ) )
            {
                throw new InvalidArgumentException( sprintf( 'The policy "%s" is not in the base.' , $policy ) ) ;
            }
        }

        return $roles ;
    }

    /**
     * Returns the subjects of the capabilities a catalogue receives, by what they open : those of {@see subjects()},
     * but the one that publishes for a public catalogue only — what {@see grant()} writes.
     *
     * ```php
     * $rights->given( $notes ) ; // [ 'catalogue' => 'medias:catalogue.notes' , 'upload' => … , 'manage' => … ]
     * ```
     *
     * @param Catalogue $catalogue The catalogue.
     *
     * @return array<string, string>
     */
    public function given( Catalogue $catalogue ) :array
    {
        return array_filter
        (
            $this->subjects( $catalogue->key ) ,
            fn( string $kind ) :bool => self::receives( $catalogue , $kind ) ,
            ARRAY_FILTER_USE_KEY
        ) ;
    }

    /**
     * Writes the capabilities of a catalogue, and gives them to the roles and to the policies named. The roles and
     * every policy are found before anything is written. The capability that publishes is written for a public catalogue
     * only : nothing is published in another one, and a right that opens nothing is not given. Granted again once the
     * catalogue is public, it writes the one missing.
     *
     * @param Catalogue    $catalogue The catalogue.
     * @param list<string> $policies  The keys of the policies that receive them too.
     *
     * @return list<string> The subjects of the permissions written ; those already there are not named.
     *
     * @throws InvalidArgumentException When a role, or a policy, is not in the base.
     */
    public function grant( Catalogue $catalogue , array $policies = [] ) :array
    {
        $roles   = $this->check( $catalogue->key , $policies ) ;
        $written = [] ;

        foreach ( $this->capabilities( $catalogue->key ) as $kind => $capability )
        {
            if ( !self::receives( $catalogue , $kind ) )
            {
                continue ;
            }

            $key = $this->write( $catalogue , $kind , $capability , $written ) ;

            if ( $key === null )
            {
                continue ;
            }

            foreach ( $roles as $role )
            {
                self::link( $this->roleHasPermissions , $role , $key ) ;
            }

            foreach ( $policies as $policy )
            {
                self::link( $this->policyHasPermissions , $policy , $key ) ;
            }
        }

        return $written ;
    }

    /**
     * Returns who holds the capabilities of a catalogue, each with the capabilities he holds, by what they open :
     *
     * - `permissions` : the key of the permission of each capability — null for one not written, and for one the
     *   catalogue does not receive : the one that publishes of a catalogue that is not public, never read, its
     *   holders left out ;
     * - `roles` : each role, its labels (`alternateName`, every language) and its `color`, and `blocked` when it holds
     *   a capability but cannot read the media library — the question is asked to `$reads`, never when it is null ;
     * - `policies` : each policy, its `color`, with the services that carry it (`services`) ;
     * - `users` and `services` : those that hold a capability directly — a user who holds one through a role is the
     *   role's line, a service that holds one through a policy is the policy's.
     *
     * A field a holder does not have is null. A list is sorted by name — a user by family name, given name, then email.
     *
     * ```php
     * $rights->holders( $posters , fn( object $role ) :bool => $role->name !== 'seller' ) ;
     * // [ 'catalogue' => 'posters' , 'permissions' => [ 'catalogue' => '40210' , … , 'publish' => null ] ,
     * //   'roles' => [ [ '_key' => '7' , 'name' => 'seller' , 'alternateName' => [ 'en' => 'Seller' , … ] ,
     * //                  'color' => '#F97316' , 'rights' => [ 'catalogue' ] , 'blocked' => true ] , … ] , … ]
     * ```
     *
     * @param Catalogue    $catalogue The catalogue.
     * @param Closure|null $reads     Whether a role reads the media library : `fn( object $role ) :bool`.
     *
     * @return array<string, mixed>
     */
    public function holders( Catalogue $catalogue , ?Closure $reads = null ) :array
    {
        $permissions = [] ;
        $roles       = [] ;
        $policies    = [] ;
        $users       = [] ;
        $services    = [] ;

        foreach ( $this->subjects( $catalogue->key ) as $kind => $subject )
        {
            $permissions[ $kind ] = null ;

            if ( !self::receives( $catalogue , $kind ) )
            {
                continue ;
            }

            $permission = $this->permission( $subject ) ;

            if ( $permission === null )
            {
                continue ;
            }

            $permissions[ $kind ] = $permission ;

            self::collect( $roles    , $this->roleHasPermissions    , $permission , $kind , [ Schema::NAME , Schema::ALTERNATE_NAME , Schema::COLOR ] ) ;
            self::collect( $policies , $this->policyHasPermissions  , $permission , $kind , [ Schema::NAME , Schema::COLOR ] ) ;
            self::collect( $users    , $this->userHasPermissions    , $permission , $kind , [ Oihana::GIVEN_NAME , Oihana::FAMILY_NAME , Oihana::EMAIL ] ) ;
            self::collect( $services , $this->serviceHasPermissions , $permission , $kind , [ Schema::NAME ] ) ;
        }

        foreach ( $roles as $roleKey => $role )
        {
            $roles[ $roleKey ][ MediaCatalogueAccess::BLOCKED ] = $reads !== null && $reads( (object) $role[ self::VERTEX ] ) !== true ;
        }

        foreach ( $policies as $policyKey => $policy )
        {
            $carriers = [] ;

            self::collect( $carriers , $this->serviceHasPolicies , (string) $policyKey , null , [ Schema::NAME ] ) ;

            $policies[ $policyKey ][ Oihana::SERVICES ] = self::sorted( $carriers , [ Schema::NAME ] ) ;
        }

        return
        [
            MediaProp::CATALOGUE => $catalogue->key ,
            Oihana::PERMISSIONS  => $permissions ,
            Oihana::ROLES        => self::sorted( $roles    , [ Schema::NAME ] ) ,
            Oihana::POLICIES     => self::sorted( $policies , [ Schema::NAME ] ) ,
            Oihana::USERS        => self::sorted( $users    , [ Oihana::FAMILY_NAME , Oihana::GIVEN_NAME , Oihana::EMAIL ] ) ,
            Oihana::SERVICES     => self::sorted( $services , [ Schema::NAME ] ) ,
        ] ;
    }

    /**
     * Gives the capability that publishes to a catalogue made public : the permission, written when it is missing, and
     * the edges to the roles of the rights **that read the catalogue** — those an edge gives its capability to read
     * (`catalogue.<key>`). Nothing else : neither the three other capabilities, nor a policy. A role that no longer reads
     * the catalogue gets no right to publish in it : a right that opens nothing is not given. {@see grant()}, which gives
     * the four again, is for a catalogue made, or whose rights are written again.
     *
     * ```php
     * $rights->publish( $posters ) ; // [ 'superadmin' ] — the admin no longer reads it
     * $rights->publish( $notes ) ;   // not public : []
     * ```
     *
     * @param Catalogue $catalogue The catalogue.
     *
     * @return list<string> The names of the roles given the capability that publishes.
     *
     * @throws InvalidArgumentException When a role of the rights is not in the base.
     */
    public function publish( Catalogue $catalogue ) :array
    {
        if ( !self::receives( $catalogue , MediaCapability::PUBLISH ) )
        {
            return [] ;
        }

        $roles    = array_combine( $this->rolesOf( $catalogue->key ) , $this->check( $catalogue->key ) ) ;
        $reads    = $this->permission( $this->subjects( $catalogue->key )[ MediaProp::CATALOGUE ] ) ;
        $vertices = $reads === null ? [] : self::holding( $this->roleHasPermissions , $reads ) ;
        $readers  = [] ;

        foreach ( $vertices as $vertex )
        {
            $role = $vertex->{ Schema::_KEY } ?? null ;

            if ( is_string( $role ) || is_int( $role ) )
            {
                $readers[] = (string) $role ;
            }
        }

        $written = [] ;
        $key     = $this->write( $catalogue , MediaCapability::PUBLISH , $this->capabilities( $catalogue->key )[ MediaCapability::PUBLISH ] , $written ) ;
        $given   = [] ;

        if ( $key === null )
        {
            return [] ;
        }

        foreach ( $roles as $name => $role )
        {
            if ( in_array( $role , $readers , true ) )
            {
                self::link( $this->roleHasPermissions , $role , $key ) ;
                $given[] = (string) $name ;
            }
        }

        return $given ;
    }

    /**
     * Removes the four capabilities of a catalogue : the edges that give them to a role, a policy, a user or a service,
     * then the permissions. A capability that is not there is left aside.
     *
     * @param string $key The key of the catalogue.
     *
     * @return list<string> The subjects of the permissions removed.
     */
    public function revoke( string $key ) :array
    {
        $removed = [] ;

        foreach ( $this->subjects( $key ) as $subject )
        {
            if ( $this->remove( $subject ) )
            {
                $removed[] = $subject ;
            }
        }

        return $removed ;
    }

    /**
     * Returns the subjects of the capabilities of a catalogue, by what they open.
     *
     * ```php
     * $rights->subjects( 'posters' ) ; // [ 'catalogue' => 'medias:catalogue.posters' , 'upload' => 'medias:upload.posters' , … ]
     * ```
     *
     * @param string $key The key of the catalogue.
     *
     * @return array<string, string>
     */
    public function subjects( string $key ) :array
    {
        return array_map( fn( string $capability ) :string => $this->resource . Char::COLON . $capability , $this->capabilities( $key ) ) ;
    }

    /**
     * Removes the capabilities a catalogue does not receive — the one that publishes, from a catalogue that is not
     * public — : the edges that give them to a role, a policy, a user or a service, then the permissions. What
     * {@see grant()} would not write is taken away : made public again, the catalogue receives the capability that
     * publishes anew ({@see publish()}), given to the roles of the rights that read it only — those it was given to by hand
     * have to be given it again.
     *
     * ```php
     * $rights->withdraw( $notes ) ; // not public : [ 'medias:publish.notes' ] ; public, or nothing to remove : []
     * ```
     *
     * @param Catalogue $catalogue The catalogue.
     *
     * @return list<string> The subjects of the permissions removed.
     */
    public function withdraw( Catalogue $catalogue ) :array
    {
        $removed = [] ;

        foreach ( $this->subjects( $catalogue->key ) as $kind => $subject )
        {
            if ( !self::receives( $catalogue , $kind ) && $this->remove( $subject ) )
            {
                $removed[] = $subject ;
            }
        }

        return $removed ;
    }

    /**
     * Adds to a list of holders the vertices an edge collection leads from to a vertex : each holder once, by key, with
     * the fields named and the capability it holds — none when `$kind` is null.
     *
     * @param array<string, array<string, mixed>> $holders The holders, by key.
     * @param Edges|null                          $edges   The edges ; null : nothing to add.
     * @param string                              $to      The key of the vertex the edges lead to.
     * @param string|null                         $kind    What the capability opens, or null.
     * @param list<string>                        $fields  The fields of a holder kept.
     */
    private static function collect( array &$holders , ?Edges $edges , string $to , ?string $kind , array $fields ) :void
    {
        foreach ( $edges === null ? [] : self::holding( $edges , $to , $fields ) as $vertex )
        {
            $key = $vertex->{ Schema::_KEY } ?? null ;

            if ( !is_string( $key ) && !is_int( $key ) )
            {
                continue ;
            }

            $key = (string) $key ;

            if ( !isset( $holders[ $key ] ) )
            {
                $holders[ $key ] = [ Schema::_KEY => $key ] ;

                foreach ( $fields as $field )
                {
                    $holders[ $key ][ $field ] = $vertex->{ $field } ?? null ;
                }

                if ( $kind !== null )
                {
                    $holders[ $key ][ MediaCatalogueAccess::RIGHTS ] = [] ;
                }

                $holders[ $key ][ self::VERTEX ] = $vertex ;
            }

            if ( $kind !== null )
            {
                $rights   = $holders[ $key ][ MediaCatalogueAccess::RIGHTS ] ?? [] ;
                $rights   = is_array( $rights ) ? $rights : [] ;
                $rights[] = $kind ;

                $holders[ $key ][ MediaCatalogueAccess::RIGHTS ] = $rights ;
            }
        }
    }

    /**
     * Returns what a capability opens, in each language, with the label of the catalogue in that language — the first
     * label it gives, or its name, in a language it gives none.
     *
     * @return array<string, string>
     */
    private static function description( Catalogue $catalogue , string $kind ) :array
    {
        $descriptions = [] ;

        foreach ( self::DESCRIPTIONS[ $kind ] ?? [] as $language => $text )
        {
            $labels = $catalogue->labels( $language ) ;

            $descriptions[ $language ] = sprintf( $text , $labels[ $language ] ?? reset( $labels ) ?: $catalogue->name ) ;
        }

        return $descriptions ;
    }

    /**
     * Returns the vertices an edge collection leads from to a vertex, with their key, their identifier and the fields
     * named, as the base holds them. They are read outside of their model : an account read by its own also gives who it
     * is in the business, one query more for each, and none of it is shown here.
     *
     * @param Edges        $edges  The edges.
     * @param string       $to     The key of the vertex the edges lead to.
     * @param list<string> $fields The other fields to read.
     *
     * @return list<object>
     */
    private static function holding( Edges $edges , string $to , array $fields = [] ) :array
    {
        $vertices = $edges->getInboundVertices( $to ,
        [
            AQL::RAW    => true ,
            AQL::RETURN => keep( AQL::VERTEX , Schema::_KEY , Schema::IDENTIFIER , ...$fields ) ,
        ]) ;

        return is_array( $vertices ) ? array_values( array_filter( $vertices , is_object( ... ) ) ) : [] ;
    }

    /**
     * Writes an edge, unless it is there.
     */
    private static function link( Edges $edges , string $from , string $to ) :void
    {
        try
        {
            $edges->insertEdge( $from , $to ) ;
        }
        catch ( Error409 )
        {
            // already given
        }
    }

    /**
     * Returns the key of the permission of a subject, or null when it is not written.
     */
    private function permission( string $subject ) :?string
    {
        $current    = $this->permissions->get( [ Arango::KEY => Oihana::SUBJECT , Arango::VALUE => $subject ] ) ;
        $permission = is_object( $current ) ? ( $current->{ Schema::_KEY } ?? null ) : null ;

        return is_string( $permission ) ? $permission : null ;
    }

    /**
     * Whether a catalogue receives a capability : the one that publishes goes to a public catalogue only — nothing is
     * published in another one.
     */
    private static function receives( Catalogue $catalogue , string $kind ) :bool
    {
        return $kind !== MediaCapability::PUBLISH || $catalogue->public ;
    }

    /**
     * Removes a permission : the edges that give it to a role, a policy, a user or a service first — Casbin follows —,
     * then the permission.
     *
     * @return bool Whether it was there.
     */
    private function remove( string $subject ) :bool
    {
        $permission = $this->permission( $subject ) ;

        if ( $permission === null )
        {
            return false ;
        }

        $this->roleHasPermissions->deleteEdgeTo( $permission ) ;
        $this->policyHasPermissions->deleteEdgeTo( $permission ) ;
        $this->userHasPermissions?->deleteEdgeTo( $permission ) ;
        $this->serviceHasPermissions?->deleteEdgeTo( $permission ) ;
        $this->permissions->delete( [ Arango::VALUE => $permission ] ) ;

        return true ;
    }

    /**
     * Returns the names of the roles a catalogue is given to : its own, or those of every catalogue.
     *
     * @param string $key The key of the catalogue.
     *
     * @return list<string>
     */
    private function rolesOf( string $key ) :array
    {
        return $this->givenToByCatalogue[ $key ] ?? $this->givenTo ;
    }

    /**
     * Returns holders as a list, sorted on the fields named, one after the other, without the vertex each was read
     * from.
     *
     * @param array<string, array<string, mixed>> $holders The holders, by key.
     * @param list<string>                        $fields  The fields to sort on.
     *
     * @return list<array<string, mixed>>
     */
    private static function sorted( array $holders , array $fields ) :array
    {
        $holders = array_map
        (
            static function( array $holder ) :array
            {
                unset( $holder[ self::VERTEX ] ) ;
                return $holder ;
            } ,
            array_values( $holders )
        ) ;

        usort( $holders , static function( array $a , array $b ) use ( $fields ) :int
        {
            foreach ( $fields as $field )
            {
                $order = strcasecmp( self::text( $a[ $field ] ?? null ) , self::text( $b[ $field ] ?? null ) ) ;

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
     */
    private static function text( mixed $value ) :string
    {
        return is_scalar( $value ) ? (string) $value : Char::EMPTY ;
    }

    /**
     * Returns the key of the permission of a capability of a catalogue, written when it is missing — its subject then
     * added to `$written` —, or null when it cannot be written.
     *
     * @param list<string> $written The subjects of the permissions written.
     */
    private function write( Catalogue $catalogue , string $kind , string $capability , array &$written ) :?string
    {
        $subject = $this->resource . Char::COLON . $capability ;
        $key     = $this->permission( $subject ) ;

        if ( $key !== null )
        {
            return $key ;
        }

        $current = $this->permissions->insert
        ([
            Arango::DOC =>
            [
                Oihana::SUBJECT     => $subject ,
                Oihana::OBJECT      => $this->object ,
                Oihana::ACTION      => CapabilityAction::PARAM . Char::COLON . $capability ,
                Oihana::EFFECT      => PermissionEffect::ALLOW ,
                Oihana::DESCRIPTION => self::description( $catalogue , $kind ) ,
            ] ,
        ]) ;

        $key = is_object( $current ) ? ( $current->{ Schema::_KEY } ?? null ) : null ;

        if ( !is_string( $key ) )
        {
            return null ;
        }

        $written[] = $subject ;

        return $key ;
    }
}
