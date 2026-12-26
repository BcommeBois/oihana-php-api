<?php

namespace oihana\api\commands\auth\traits;

use DateInvalidTimeZoneException;
use DateMalformedStringException;
use ReflectionException;
use Throwable;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use Symfony\Component\Console\Style\SymfonyStyle;

use Devium\Toml\TomlError;

use oihana\api\controllers\auth\traits\ApiHasPermissionsTrait;
use oihana\arango\auth\traits\models\ApisModelTrait;
use oihana\arango\auth\traits\models\PermissionsModelTrait;
use oihana\arango\auth\traits\edges\RoleHasPermissionsTrait;
use oihana\arango\auth\traits\models\RolesModelTrait;
use oihana\arango\clients\exceptions\ArangoException;
use oihana\arango\enums\Arango;
use oihana\auth\enums\PermissionEffect;
use oihana\exceptions\BindException;
use oihana\exceptions\http\Error409;

use oihana\exceptions\UnsupportedOperationException;
use oihana\files\exceptions\DirectoryException;
use oihana\files\exceptions\FileException;
use org\schema\constants\Schema;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

use xyz\oihana\schema\constants\Oihana;

use function oihana\files\toml\resolveTomlConfig;

/**
 * Shared seed loading logic for auth commands.
 *
 * Provides methods to import permissions, roles, and role-permission mappings
 * from a TOML seed file into ArangoDB. Used by both AuthImportCommand
 * and AuthSetupCommand to avoid code duplication.
 *
 * Required properties on the using class:
 * - $apisModel (Documents)
 * - $permissionsModel (Documents)
 * - $rolesModel (Documents)
 * - $apiHasPermissions (Edges)
 * - $roleHasPermissions (Edges)
 * - $container (Container) — provided by Kernel
 *
 * @package oihana\api\commands\auth\traits
 * @author  Marc Alcaraz
 */
trait AuthSeedTrait
{
    use ApiHasPermissionsTrait  ,
        ApisModelTrait          ,
        PermissionsModelTrait   ,
        RoleHasPermissionsTrait ,
        RolesModelTrait         ;

    // =========================================================================
    // Initializer
    // =========================================================================

    /**
     * Initializes the seed trait dependencies from the $init array.
     *
     * @param array $init The initialization array.
     * @param Container|null $container The DI container.
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     *
     * @return static
     */
    protected function initializeSeedDependencies( array $init , ?Container $container ) :static
    {
        return $this->initializeApisModel           ( $init , $container )
                    ->initializePermissionsModel   ( $init , $container )
                    ->initializeRolesModel         ( $init , $container )
                    ->initializeApiHasPermissions  ( $init , $container )
                    ->initializeRoleHasPermissions ( $init , $container ) ;
    }

    // =========================================================================
    // Public methods
    // =========================================================================

    /**
     * Loads a TOML seed file and returns the parsed data.
     *
     * @param string|null $filePath Optional file path override (from --file option).
     * @param string $configSeed Default seed path from config.
     * @param string $configPath Base config directory path.
     *
     * @return array The parsed seed data.
     *
     * @throws DirectoryException
     * @throws FileException
     * @throws TomlError
     */
    protected function loadSeed( ?string $filePath , string $configSeed , string $configPath ) :array
    {
        $seedPath = $filePath ?? $configSeed ;

        return resolveTomlConfig( $seedPath , defaultPath: $configPath ) ;
    }

    /**
     * Resolves or creates the default API entry in ArangoDB.
     *
     * @param SymfonyStyle $io The console output.
     * @param string $identifier The API identifier.
     * @param string $name The API display name.
     *
     * @return string|null The API _key or null on failure.
     *
     * @throws ContainerExceptionInterface
     * @throws Error409
     * @throws NotFoundExceptionInterface
     * @throws Throwable
     * @throws DependencyException
     * @throws NotFoundException
     * @throws DateInvalidTimeZoneException
     * @throws DateMalformedStringException
     * @throws ReflectionException
     * @throws ArangoException
     * @throws BindException
     * @throws UnsupportedOperationException
     */
    protected function resolveApi( SymfonyStyle $io , string $identifier , string $name ) :?string
    {
        $existingApi = $this->apisModel->get([ Arango::KEY => Schema::IDENTIFIER , Arango::VALUE => $identifier ]) ;

        if( !$existingApi )
        {
            $this->apisModel->insert
            ([
                Arango::DOC =>
                [
                    Schema::NAME       => $name ,
                    Schema::IDENTIFIER => $identifier ,
                    Oihana::RBAC       => true ,
                ]
            ]) ;

            $existingApi = $this->apisModel->get([ Arango::KEY => Schema::IDENTIFIER , Arango::VALUE => $identifier ]) ;

            $io->writeln( "  <info>✓</info> API <comment>$identifier</comment> created" ) ;
        }
        else
        {
            $io->writeln( "  <comment>·</comment> API <comment>$identifier</comment> already exists" ) ;
        }

        return $existingApi->_key ?? null ;
    }

    /**
     * Imports permissions from the seed data into ArangoDB.
     *
     * Idempotent: the path, the method and the effect of an existing permission are never touched.
     * New permissions are linked to the API via api_has_permissions edges.
     *
     * @param SymfonyStyle $io                  The console output.
     * @param array        $permissions         The permissions array from the seed file.
     * @param string|null  $apiKey              The API _key to link permissions to.
     * @param bool         $refreshDescriptions When true, an existing permission takes the description of the array. To
     *                                          use with a seed, whose texts are written by hand — never with generated ones.
     *
     * @return array<string, string> Map of subject => _key for created/existing permissions.
     *
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DateInvalidTimeZoneException
     * @throws DateMalformedStringException
     * @throws DependencyException
     * @throws Error409
     * @throws ArangoException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     * @throws UnsupportedOperationException
     */
    protected function importPermissions( SymfonyStyle $io , array $permissions , ?string $apiKey , bool $refreshDescriptions = false ) :array
    {
        $map     = [] ;
        $created = 0 ;
        $updated = 0 ;
        $skipped = 0 ;

        foreach( $permissions as $perm )
        {
            $subject = $perm[ Oihana::SUBJECT ] ?? null ;

            if( !$subject )
            {
                continue ;
            }

            $existing = $this->permissionsModel->get([ Arango::KEY => Oihana::SUBJECT , Arango::VALUE => $subject ]) ;

            if( !$existing )
            {
                $doc = $this->permissionsModel->insert
                ([
                    Arango::DOC =>
                    [
                        Oihana::SUBJECT     => $subject ,
                        Oihana::OBJECT      => $perm[ Oihana::OBJECT      ] ?? null ,
                        Oihana::ACTION      => $perm[ Oihana::ACTION      ] ?? null ,
                        Oihana::EFFECT      => $perm[ Oihana::EFFECT      ] ?? PermissionEffect::ALLOW ,
                        Oihana::DESCRIPTION => $perm[ Oihana::DESCRIPTION ] ?? null ,
                    ]
                ]) ;

                $permKey = $doc->_key ?? null ;
                $map[ $subject ] = $permKey ;

                if( $apiKey && $permKey && $this->apiHasPermissions )
                {
                    try
                    {
                        $this->apiHasPermissions->insertEdge( $apiKey , $permKey ) ;
                    }
                    catch( Throwable ) {}
                }

                $created++ ;
            }
            else
            {
                $permKey = $existing->_key ?? null ;
                $map[ $subject ] = $permKey ;

                $patch = $refreshDescriptions ? $this->resolvePermissionDescriptionPatch( $perm , $existing ) : [] ;

                if( !empty( $patch ) && $permKey )
                {
                    $this->permissionsModel->update
                    ([
                        Arango::KEY   => Schema::_KEY ,
                        Arango::VALUE => $permKey ,
                        Arango::DOC   => $patch ,
                    ]) ;

                    $updated++ ;
                }

                $skipped++ ;
            }
        }

        $io->writeln( "  <info>✓</info> Permissions: <comment>$created</comment> created, <comment>$skipped</comment> already existed"
            . ( $refreshDescriptions ? ", <comment>$updated</comment> descriptions updated" : '' ) ) ;

        return $map ;
    }

    /**
     * Imports roles from the seed data and assigns permissions via edges.
     *
     * Behaviour on the three system flags (`system`, `protected`, `default`)
     * for **existing** roles:
     *
     *   - **default mode** (β — preserve runtime): the seed value is written
     *     only when the flag is missing or `null` in the stored document.
     *     A flag that already carries `true` or `false` is left as-is, so
     *     CLI commands like `auth:roles:set-default` are not silently
     *     reverted by a subsequent materialize.
     *   - **force mode** (γ — `--force-flags`): the seed value is always
     *     written, regardless of the runtime state. Use this once after
     *     bumping a flag in the seed and you want to propagate the new
     *     value to every existing role.
     *
     * @param SymfonyStyle $io The console output.
     * @param array        $roles          The roles array from the seed file.
     * @param array        $rolesPerms     The roles_permissions mapping from the seed file.
     * @param array        $permissionsMap Map of subject => _key from importPermissions().
     * @param bool         $forceFlags     When true, rewrite the system / protected / default
     *                                     flags on existing roles from the seed (γ mode).
     *
     * @return void
     *
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DateInvalidTimeZoneException
     * @throws DateMalformedStringException
     * @throws DependencyException
     * @throws Error409
     * @throws ArangoException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     * @throws UnsupportedOperationException
     */
    protected function importRoles
    (
        SymfonyStyle $io ,
        array        $roles ,
        array        $rolesPerms ,
        array        $permissionsMap ,
        bool         $forceFlags = false ,
    )
    :void
    {
        $created = 0 ;
        $patched = 0 ;
        $skipped = 0 ;

        foreach( $roles as $role )
        {
            $roleName = $role[ Schema::NAME ] ?? null ;

            if( !$roleName )
            {
                continue ;
            }

            $existing = $this->rolesModel->get([ Arango::KEY => Schema::NAME , Arango::VALUE => $roleName ]) ;

            if( !$existing )
            {
                // Seeded roles use `identifier = name` as the canonical
                // pinning convention — opposite of HTTP-created roles
                // which use `identifier = role_<_key>`. The two are
                // intentionally different : seeded roles are immutable
                // by design (system flag locks the rename), so the name
                // is already a stable Casbin / Zitadel key. Wrapping it
                // in `role_<_key>` would force a costly migration of
                // the existing Zitadel rôle and Casbin policies for no
                // real gain.
                $this->rolesModel->insert
                ([
                    Arango::DOC =>
                    [
                        Schema::NAME           => $roleName ,
                        Schema::ALTERNATE_NAME => $role[ Schema::ALTERNATE_NAME ] ?? null ,
                        Schema::DESCRIPTION    => $role[ Schema::DESCRIPTION ]    ?? null ,
                        Oihana::COLOR          => $role[ Oihana::COLOR ]          ?? null ,
                        Oihana::LEVEL          => $role[ Oihana::LEVEL ]          ?? 0 ,
                        Oihana::SYSTEM         => $role[ Oihana::SYSTEM ]         ?? false ,
                        Oihana::PROTECTED      => $role[ Oihana::PROTECTED ]      ?? false ,
                        Oihana::DEFAULT        => $role[ Oihana::DEFAULT ]        ?? false ,
                        Schema::IDENTIFIER     => $roleName ,
                    ]
                ]) ;

                $existing = $this->rolesModel->get([ Arango::KEY => Schema::NAME , Arango::VALUE => $roleName ]) ;

                $created++ ;
            }
            else
            {
                // Combine the flags, identifier and alternateName patches so a
                // single update writes them all. The identifier patch never
                // overwrites an existing value (no force mode) — Casbin
                // groupings and Zitadel role keys depend on whatever the
                // current identifier already is. The alternateName patch is
                // fill-if-missing for a different reason : the label is
                // admin-owned once set.
                $patch = $this->resolveRoleFlagsPatch( $role , $existing , $forceFlags )
                       + $this->resolveRoleIdentifierPatch( $roleName , $existing )
                       + $this->resolveRoleAlternateNamePatch( $role , $existing ) ;

                if( !empty( $patch ) && ( $existing->_key ?? null ) )
                {
                    $this->rolesModel->update
                    ([
                        Arango::KEY   => Schema::_KEY ,
                        Arango::VALUE => $existing->_key ,
                        Arango::DOC   => $patch ,
                    ]) ;

                    // Refresh so the rest of the loop (permission edges)
                    // sees the just-written values.
                    $existing = $this->rolesModel->get([ Arango::KEY => Schema::NAME , Arango::VALUE => $roleName ]) ;

                    $reason  = $forceFlags ? 'forced' : 'filled missing' ;
                    $changed = implode( ', ' , array_keys( $patch ) ) ;
                    $io->writeln( "    <info>→</info> Role <comment>$roleName</comment>: $reason ($changed)" ) ;

                    $patched++ ;
                }
                else
                {
                    $skipped++ ;
                }
            }

            $this->attachRolePermissions
            (
                $io ,
                $existing->_key ?? null ,
                $roleName ,
                $rolesPerms[ $roleName ] ?? [] ,
                $permissionsMap
            ) ;
        }

        // Second pass: process additive role-permission mappings — entries
        // in `[roles_permissions]` whose role is NOT declared as a `[[roles]]`
        // in the same seed (typical of the seeds of the business modules, which
        // extend roles created by auth-seed). Without this pass the edges
        // would never be created and the parent role would silently miss
        // the permissions the seed intended to grant.

        $declaredNames = array_filter( array_map( fn( array $r ) => $r[ Schema::NAME ] ?? null , $roles ) ) ;
        $additiveNames = array_diff( array_keys( $rolesPerms ) , $declaredNames ) ;

        foreach( $additiveNames as $roleName )
        {
            $rolePerms = $rolesPerms[ $roleName ] ?? [] ;

            if( empty( $rolePerms ) )
            {
                continue ;
            }

            $existing = $this->rolesModel->get([ Arango::KEY => Schema::NAME , Arango::VALUE => $roleName ]) ;

            if( !$existing )
            {
                $io->writeln( "    <comment>!</comment> Skipping permissions for unknown role <comment>$roleName</comment> — declare it in an earlier seed first." ) ;
                continue ;
            }

            $this->attachRolePermissions
            (
                $io ,
                $existing->_key ?? null ,
                (string) $roleName ,
                $rolePerms ,
                $permissionsMap
            ) ;
        }

        $io->writeln( "  <info>✓</info> Roles: <comment>$created</comment> created, <comment>$patched</comment> patched, <comment>$skipped</comment> unchanged" ) ;
    }

    /**
     * Attaches permissions to a role via `role_has_permissions` edges.
     *
     * Idempotent — Arango raises a 409 on a duplicate edge, which we
     * swallow and count as « already existing ». Silent no-op when
     * the role has no key, the seed declares no permissions for it,
     * or the edge model is not wired.
     *
     * @param SymfonyStyle      $io
     * @param string|null       $roleKey         Arango `_key` of the role document.
     * @param string            $roleName        Role name (for logging).
     * @param array<int,string> $permSubjects    Permission subjects from the seed.
     * @param array<string,string> $permissionsMap Map `subject => permission _key`.
     *
     * @return void
     */
    private function attachRolePermissions
    (
        SymfonyStyle $io ,
        ?string      $roleKey ,
        string       $roleName ,
        array        $permSubjects ,
        array        $permissionsMap
    )
    :void
    {
        if( !$roleKey || empty( $permSubjects ) || !$this->roleHasPermissions )
        {
            return ;
        }

        $edgesCreated = 0 ;
        $edgesSkipped = 0 ;

        foreach( $permSubjects as $permSubject )
        {
            $permKey = $permissionsMap[ $permSubject ] ?? null ;

            if( !$permKey )
            {
                continue ;
            }

            try
            {
                $this->roleHasPermissions->insertEdge( $roleKey , $permKey ) ;
                $edgesCreated++ ;
            }
            catch( Error409 )
            {
                $edgesSkipped++ ;
            }
            catch( Throwable ) {}
        }

        if( $edgesCreated > 0 )
        {
            $io->writeln( "    <info>→</info> Role <comment>$roleName</comment>: $edgesCreated new, $edgesSkipped existing" ) ;
        }
    }

    /**
     * Compute the partial document needed to bring the description of an
     * existing permission in line with the seed.
     *
     * The seed owns the text of its permissions : each language it gives
     * replaces the stored one. A language stored but absent from the seed is
     * kept, and an empty text of the seed never erases a stored one.
     *
     * @param array  $seedPermission The permission definition from the seed file.
     * @param object $existing       The permission document currently stored in Arango.
     *
     * @return array Sparse partial document — `['description' => …]` when a text
     *               differs, empty array otherwise.
     */
    private function resolvePermissionDescriptionPatch( array $seedPermission , object $existing ) :array
    {
        $current = (array) ( $existing->description ?? [] ) ;
        $seeded  = array_filter( (array) ( $seedPermission[ Oihana::DESCRIPTION ] ?? [] ) ) ;
        $merged  = [ ...$current , ...$seeded ] ;

        return $merged === $current ? [] : [ Oihana::DESCRIPTION => $merged ] ;
    }

    /**
     * Compute the partial document needed to materialise the human-readable
     * label on a seeded role.
     *
     * `name` is a canonical lowercased ASCII handle (`superadmin`), which reads
     * as an identifier in an admin UI. `alternateName` carries the i18n label to
     * display instead (`{ "fr": "Super administrateur" }`).
     *
     * The patch is **fill-if-missing only**. Unlike the system flags, the label
     * is cosmetic and stays editable over HTTP even on a system role — so once
     * an administrator has set one, the seed must never silently overwrite it on
     * the next `auth:import`. An empty i18n object counts as missing, which is
     * what lets an existing installation pick the seeded label up on the first
     * import after this field shipped.
     *
     * @param array  $seedRole The role definition from the seed file.
     * @param object $existing The role document currently stored in Arango.
     *
     * @return array Sparse partial document — `['alternateName' => …]` when the
     *               field is missing, empty array otherwise.
     */
    private function resolveRoleAlternateNamePatch( array $seedRole , object $existing ) :array
    {
        $seeded = $seedRole[ Schema::ALTERNATE_NAME ] ?? null ;

        if( empty( $seeded ) )
        {
            return [] ;
        }

        $current = $existing->alternateName ?? null ;

        return empty( (array) $current ) ? [ Schema::ALTERNATE_NAME => $seeded ] : [] ;
    }

    /**
     * Compute the partial document needed to bring an existing role's
     * system flags in line with the seed.
     *
     * Returns an array containing only the flags that need to be written:
     *
     *   - In **default mode** (`$forceFlags = false`): a flag is included
     *     only when it is missing or `null` in the stored document, AND
     *     the seed value differs from the current one. A flag already
     *     carrying `true` or `false` is preserved (β).
     *   - In **force mode** (`$forceFlags = true`): every flag whose seed
     *     value differs from the current value is included (γ).
     *
     * Empty array means "no patch needed" — the caller skips the update.
     *
     * @param array  $seedRole   The role definition from the seed file.
     * @param object $existing   The role document currently stored in Arango.
     * @param bool   $forceFlags True to always rewrite from the seed (γ mode).
     *
     * @return array Sparse partial document (keys present only when a write is needed).
     */
    private function resolveRoleFlagsPatch( array $seedRole , object $existing , bool $forceFlags ) :array
    {
        $patch = [] ;

        foreach( [ Oihana::SYSTEM , Oihana::PROTECTED , Oihana::DEFAULT ] as $flag )
        {
            $seedValue    = (bool) ( $seedRole[ $flag ] ?? false ) ;
            $currentValue = $existing->{ $flag } ?? null ;

            $shouldWrite = $forceFlags || $currentValue === null ;

            if( $shouldWrite && $currentValue !== $seedValue )
            {
                $patch[ $flag ] = $seedValue ;
            }
        }

        return $patch ;
    }

    /**
     * Compute the partial document needed to materialise the identifier
     * on a seeded role.
     *
     * Convention: seeded roles use `identifier = name` (immutable since the
     * name itself cannot be renamed when `system: true`). This is distinct
     * from the HTTP-created roles which use `identifier = role_<_key>` for
     * stability against renames.
     *
     * The patch is **fill-if-missing only** — there is no force mode for
     * the identifier because it is already pinned in Casbin policies /
     * groupings and in the Zitadel project. Rewriting it would orphan
     * those references silently.
     *
     * @param string $roleName The seeded role's canonical name.
     * @param object $existing The role document currently stored in Arango.
     *
     * @return array Sparse partial document — `['identifier' => $roleName]`
     *               when the field is missing, empty array otherwise.
     */
    private function resolveRoleIdentifierPatch( string $roleName , object $existing ) :array
    {
        $current = $existing->identifier ?? null ;

        if( $current === null || $current === '' )
        {
            return [ Schema::IDENTIFIER => $roleName ] ;
        }

        return [] ;
    }
}
