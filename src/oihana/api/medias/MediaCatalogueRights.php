<?php

namespace oihana\api\medias ;

use InvalidArgumentException ;

use oihana\api\enums\RoleName ;
use oihana\api\medias\enums\MediaCapability ;
use oihana\api\medias\enums\MediaProp ;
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

/**
 * The rights a catalogue is born with : its capabilities — read its media, send files to it, manage its media,
 * publish them, this one for a public catalogue only —, written as permissions and given to a role — the superadmin —
 * and to the policies named.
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
 * $rights->revoke( 'posters' ) ; // the same four, gone with their edges
 * ```
 *
 * {@see revoke()} removes them with a catalogue destroyed : the edges that give them first — Casbin follows —, then
 * the permissions.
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
     * @param string               $role                 The name of the role every new catalogue is given to.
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
        private string               $role                 = RoleName::SUPERADMIN
    )
    {
    }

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
     * Finds the role and every policy the capabilities of a catalogue would be given to — before anything is written,
     * a catalogue included.
     *
     * @param list<string> $policies The keys of the policies.
     *
     * @return string The key of the role.
     *
     * @throws InvalidArgumentException When the role, or a policy, is not in the base.
     */
    public function check( array $policies = [] ) :string
    {
        $role = $this->roles->get( [ Arango::KEY => Schema::NAME , Arango::VALUE => $this->role ] ) ;
        $role = is_object( $role ) ? ( $role->{ Schema::_KEY } ?? null ) : null ;

        if ( !is_string( $role ) )
        {
            throw new InvalidArgumentException( sprintf( 'The role "%s" is not in the base : import the seeds first.' , $this->role ) ) ;
        }

        foreach ( $policies as $policy )
        {
            if ( !is_object( $this->policies->get( [ Arango::KEY => Schema::_KEY , Arango::VALUE => $policy ] ) ) )
            {
                throw new InvalidArgumentException( sprintf( 'The policy "%s" is not in the base.' , $policy ) ) ;
            }
        }

        return $role ;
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
     * Writes the capabilities of a catalogue, and gives them to the role and to the policies named. The role and every
     * policy are found before anything is written. The capability that publishes is written for a public catalogue
     * only : nothing is published in another one, and a right that opens nothing is not given. Granted again once the
     * catalogue is public, it writes the one missing.
     *
     * @param Catalogue    $catalogue The catalogue.
     * @param list<string> $policies  The keys of the policies that receive them too.
     *
     * @return list<string> The subjects of the permissions written ; those already there are not named.
     *
     * @throws InvalidArgumentException When the role, or a policy, is not in the base.
     */
    public function grant( Catalogue $catalogue , array $policies = [] ) :array
    {
        $role    = $this->check( $policies ) ;
        $written = [] ;

        foreach ( $this->capabilities( $catalogue->key ) as $kind => $capability )
        {
            if ( !self::receives( $catalogue , $kind ) )
            {
                continue ;
            }

            $subject = $this->resource . Char::COLON . $capability ;
            $current = $this->permissions->get( [ Arango::KEY => Oihana::SUBJECT , Arango::VALUE => $subject ] ) ;
            $key     = is_object( $current ) ? ( $current->{ Schema::_KEY } ?? null ) : null ;

            if ( !is_string( $key ) )
            {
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
                    continue ;
                }

                $written[] = $subject ;
            }

            self::link( $this->roleHasPermissions , $role , $key ) ;

            foreach ( $policies as $policy )
            {
                self::link( $this->policyHasPermissions , $policy , $key ) ;
            }
        }

        return $written ;
    }

    /**
     * Removes the four capabilities of a catalogue : the edges that give them to a role or to a policy, then the
     * permissions. A capability that is not there is left aside.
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
            $current    = $this->permissions->get( [ Arango::KEY => Oihana::SUBJECT , Arango::VALUE => $subject ] ) ;
            $permission = is_object( $current ) ? ( $current->{ Schema::_KEY } ?? null ) : null ;

            if ( !is_string( $permission ) )
            {
                continue ;
            }

            $this->roleHasPermissions->deleteEdgeTo( $permission ) ;
            $this->policyHasPermissions->deleteEdgeTo( $permission ) ;
            $this->permissions->delete( [ Arango::VALUE => $permission ] ) ;

            $removed[] = $subject ;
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
     * Whether a catalogue receives a capability : the one that publishes goes to a public catalogue only — nothing is
     * published in another one.
     */
    private static function receives( Catalogue $catalogue , string $kind ) :bool
    {
        return $kind !== MediaCapability::PUBLISH || $catalogue->public ;
    }
}
