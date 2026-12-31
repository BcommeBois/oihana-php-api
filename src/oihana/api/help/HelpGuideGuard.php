<?php

namespace oihana\api\help ;

use Throwable ;

use oihana\api\audience\AudienceMember ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;
use oihana\auth\CapabilityEnforcerInterface ;
use oihana\auth\controllers\traits\PermissionAuthorizerTrait ;
use oihana\auth\PermissionSubjectResolverInterface ;
use oihana\medias\interfaces\MediaResourceGuard ;
use oihana\medias\MediaResource ;
use oihana\models\interfaces\ListModel ;

use org\schema\constants\Schema ;

use Psr\Http\Message\ServerRequestInterface as Request ;

use xyz\oihana\schema\enumerations\HelpGuideStatus ;
use xyz\oihana\schema\help\HelpGuide ;

use function oihana\api\helpers\audience\audienceCondition ;
use function oihana\arango\db\binds\aqlBind ;
use function oihana\arango\db\operators\equal ;
use function oihana\arango\db\operators\in ;
use function oihana\core\strings\key ;

/**
 * Keeps the help guides that are not online, or that are for some readers only, from those who only read them, where the media library
 * tells what uses a media.
 *
 * The icon of a guide may be in a catalogue everybody reads : its uses would give the name of a guide nobody published yet. Whoever
 * holds the permission to read the drafts is told everything. The others are not told the guides that are for some readers, even when they
 * are one of them. When nothing can tell whether the caller holds it, they do not.
 *
 * ```php
 * MediaResource::from( 'help_guides' , [ … , MediaResource::GUARD => HelpGuideGuard::class ] ) ;
 * ```
 *
 * @package oihana\api\help
 * @author  Marc Alcaraz
 */
class HelpGuideGuard implements MediaResourceGuard
{
    /**
     * Creates the guard.
     *
     * @param ListModel                               $guides     The model of the guides.
     * @param string                                  $permission The subject of the permission to read the drafts, `help.draft:get` for
     *                                                            instance.
     * @param CapabilityEnforcerInterface|null        $enforcer   What tells the permissions of a person.
     * @param PermissionSubjectResolverInterface|null $resolver   What tells the route a permission is about.
     */
    public function __construct
    (
        private readonly ListModel          $guides ,
        private readonly string             $permission ,
        ?CapabilityEnforcerInterface        $enforcer = null ,
        ?PermissionSubjectResolverInterface $resolver = null
    )
    {
        $this->capabilityEnforcer = $enforcer ;

        $this->initializePermissionSubjectResolver( $resolver ) ;
    }

    use PermissionAuthorizerTrait ;

    /**
     * What the bind variables of the readers begin with.
     */
    private const string BIND = 'helpGuard_' ;

    /**
     * The bind variable of the short names of the guides.
     */
    private const string BIND_KEYS = 'helpGuardKeys' ;

    /**
     * The bind variable of the state that is online.
     */
    private const string BIND_STATUS = 'helpGuardStatus' ;

    /**
     * What tells the permissions of a person.
     */
    protected ?CapabilityEnforcerInterface $capabilityEnforcer ;

    /**
     * Returns the guides the caller may not know : those that are not online, that are for some readers only, or that are gone.
     *
     * @param Request|null  $request  The request.
     * @param MediaResource $resource The type of the guides.
     * @param list<string>  $ids      Their short names, each once.
     *
     * @return list<string>
     *
     * @throws Throwable When the base cannot be read.
     */
    public function hidden( ?Request $request , MediaResource $resource , array $ids ) :array
    {
        $authorizer = $this->buildPermissionAuthorizer( $request ) ;

        if( $ids === [] || ( $authorizer !== null && $authorizer( $this->permission ) ) )
        {
            return [] ;
        }

        $binds  = [] ;
        $online = $this->guides->list
        ([
            Arango::CONDITIONS   =>
            [
                in   ( key( Schema::_KEY      , AQL::DOC ) , aqlBind( $ids                       , $binds , self::BIND_KEYS   ) ) ,
                equal( key( HelpGuide::STATUS , AQL::DOC ) , aqlBind( HelpGuideStatus::PUBLISHED , $binds , self::BIND_STATUS ) ) ,
                audienceCondition( new AudienceMember() , $binds , self::BIND ) ,
            ] ,
            Arango::BINDS        => $binds ,
            Arango::LIMIT        => count( $ids ) ,
            Arango::QUERY_FIELDS => [ Schema::_KEY => Filter::DEFAULT ] ,
        ]) ;

        return array_values( array_diff( $ids , array_column( $online , Schema::_KEY ) ) ) ;
    }
}
