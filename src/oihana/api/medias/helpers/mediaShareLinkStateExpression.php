<?php

namespace oihana\api\medias\helpers ;

use InvalidArgumentException ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\enums\MediaExternal ;
use oihana\api\medias\enums\MediaNature ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaShareCollection ;
use oihana\api\medias\enums\MediaShareField ;
use oihana\api\medias\enums\MediaShareLinkField ;
use oihana\api\medias\enums\MediaShareObject ;
use oihana\api\medias\enums\MediaSharePause ;
use oihana\api\medias\enums\MediaShareRole ;
use oihana\api\medias\enums\MediaShareStatus ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\db\enums\Logic ;
use oihana\enums\Char ;
use oihana\exceptions\BindException ;

use org\schema\constants\Schema ;

use xyz\oihana\schema\constants\UserStatus ;

use function oihana\arango\db\binds\aqlBind ;
use function oihana\arango\db\functions\arrays\first ;
use function oihana\arango\db\functions\arrays\length ;
use function oihana\arango\db\functions\dates\dateNow ;
use function oihana\arango\db\functions\dates\dateTimeStamp ;
use function oihana\arango\db\functions\document ;
use function oihana\arango\db\functions\isDateString ;
use function oihana\arango\db\functions\isNumber ;
use function oihana\arango\db\functions\notNull ;
use function oihana\arango\db\functions\strings\concat ;
use function oihana\arango\db\functions\toNumber ;
use function oihana\arango\db\helpers\aqlString ;
use function oihana\arango\db\operations\aqlFilter ;
use function oihana\arango\db\operations\aqlFor ;
use function oihana\arango\db\operations\aqlLet ;
use function oihana\arango\db\operations\aqlLimit ;
use function oihana\arango\db\operations\aqlReturn ;
use function oihana\arango\db\operators\equal ;
use function oihana\arango\db\operators\greaterThan ;
use function oihana\arango\db\operators\greaterThanOrEqual ;
use function oihana\arango\db\operators\in ;
use function oihana\arango\db\operators\lessThanOrEqual ;
use function oihana\arango\db\operators\logicalNot ;
use function oihana\arango\db\operators\notEqual ;
use function oihana\arango\db\operators\notIn ;
use function oihana\arango\db\operators\ternary ;
use function oihana\core\strings\betweenBrackets ;
use function oihana\core\strings\betweenParentheses ;
use function oihana\core\strings\compile ;
use function oihana\core\strings\key ;
use function oihana\core\strings\predicates ;

/**
 * Writes in AQL the state of a share link now, one of {@see MediaShareStatus}, or why it is paused, one of
 * {@see MediaSharePause} : the value a filter compares ({@see mediaShareLinkStateCondition()}) and a facet counts.
 *
 * The state of a link is kept nowhere : it comes from the link, its object, its catalogue, the account of its author, and
 * those who manage a closed folder. The expression reads them, in one subquery :
 *
 * ```aql
 * FIRST( FOR linkObject IN [ doc.additionalType == 'folder' ? DOCUMENT( … ) : … ]
 *     LET linkClosed   = …
 *     LET linkPersonal = …
 *     LET linkManaged  = …
 *     LET linkPause    = …
 *     LET linkStatus   = …
 *     RETURN linkStatus )
 * ```
 *
 * Why a link is paused is null when it is not, and when its object is gone.
 *
 * ```php
 * $collections =
 * [
 *     MediaShareCollection::FOLDER => 'medias_folders' ,
 *     MediaShareCollection::MEDIA  => 'medias' ,
 *     MediaShareCollection::SHARE  => 'medias_shares' ,
 *     MediaShareCollection::USER   => 'users' ,
 * ] ;
 *
 * mediaShareLinkStateExpression( $catalogues , $collections , $binds , AQL::DOC , MediaShareLinkField::PAUSE_REASON ) ;
 * ```
 *
 * The rules of the catalogues are bound under the same names each time : a filter and a facet of the same query share
 * them. The moment is that of the store, the same for the whole query.
 *
 * 🚨 The rule is that of {@see \oihana\api\medias\MediaShareLinks::statusOf()} and
 * {@see \oihana\api\medias\MediaShareLinks::pauseOf()}, written once in PHP and once here, in the same order : they change
 * together. One difference remains : an end PHP reads and AQL does not (`31 March 2027`) is `expired` here. The API writes
 * every end in ISO 8601, which both read.
 *
 * @param Catalogues            $catalogues  The register of the catalogues.
 * @param array<string, string> $collections The name of each collection of {@see MediaShareCollection}.
 * @param array<mixed>          $binds       The bind variables (by reference).
 * @param string                $docRef      The reference of the link in the query.
 * @param string                $property    What it gives : {@see MediaShareLinkField::STATUS} or
 *                                           {@see MediaShareLinkField::PAUSE_REASON}.
 *
 * @return string The expression.
 *
 * @throws BindException            If a bind variable is already bound to another value.
 * @throws InvalidArgumentException When a collection is missing, or the property is none of the two.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaShareLinkStateExpression
(
    Catalogues $catalogues ,
    array      $collections ,
    array     &$binds ,
    string     $docRef   = AQL::DOC ,
    string     $property = MediaShareLinkField::STATUS
)
:string
{
    if ( !in_array( $property , [ MediaShareLinkField::PAUSE_REASON , MediaShareLinkField::STATUS ] , true ) )
    {
        throw new InvalidArgumentException( sprintf( 'The state of a share link is its status or its pauseReason, not "%s".' , $property ) ) ;
    }

    foreach ( [ MediaShareCollection::FOLDER , MediaShareCollection::MEDIA , MediaShareCollection::SHARE , MediaShareCollection::USER ] as $name )
    {
        if ( ( $collections[ $name ] ?? Char::EMPTY ) === Char::EMPTY )
        {
            throw new InvalidArgumentException( sprintf( 'The state of a share link needs the collection "%s".' , $name ) ) ;
        }
    }

    $object = 'linkObject' ;
    $share  = 'linkShare' ;
    $user   = 'linkUser' ;

    $closed   = 'linkClosed' ;
    $managed  = 'linkManaged' ;
    $pause    = 'linkPause' ;
    $personal = 'linkPersonal' ;
    $status   = 'linkStatus' ;

    $empty = aqlString( Char::EMPTY ) ;
    $all   = static fn( string ...$conditions ) :string => (string) predicates( array_values( $conditions ) , Logic::AND , true ) ;
    $any   = static fn( string ...$conditions ) :string => (string) predicates( array_values( $conditions ) , Logic::OR  , true ) ;
    $text  = static fn( string $value ) :string => $all( notEqual( $value , AQL::NULL ) , notEqual( $value , $empty ) ) ;

    // The catalogues that let their media out by each way, those that take files by a link, and those that ask a password.

    $keysOf = static fn( callable $rule ) :array => array_values( array_filter( $catalogues->keys() , static fn( string $key ) :bool => $rule( $catalogues->get( $key ) ) === true ) ) ;
    $ways   = [] ;

    foreach ( [ MediaExternal::CLOSED , MediaExternal::CODE , MediaExternal::LINK ] as $way )
    {
        $ways[ $way ] = aqlBind( $keysOf( static fn( ?Catalogue $rules ) :bool => $rules?->security->allows( $way ) === true ) , $binds , Catalogues::BIND_EXTERNAL . ucfirst( $way ) ) ;
    }

    $takes = aqlBind( $keysOf( static fn( ?Catalogue $rules ) :bool => $rules?->active === true && $rules->security->deposit ) , $binds , Catalogues::BIND_DEPOSIT  ) ;
    $asked = aqlBind( $keysOf( static fn( ?Catalogue $rules ) :bool => $rules?->security->passwordRequired === true          ) , $binds , Catalogues::BIND_PASSWORD ) ;

    // What the link opens.

    $folders = $collections[ MediaShareCollection::FOLDER ] ;
    $medias  = $collections[ MediaShareCollection::MEDIA  ] ;
    $shares  = $collections[ MediaShareCollection::SHARE  ] ;
    $users   = $collections[ MediaShareCollection::USER   ] ;

    $isFolder = equal( key( Schema::ADDITIONAL_TYPE , $docRef ) , aqlString( MediaShareObject::FOLDER ) ) ;
    $isMedia  = equal( key( Schema::ADDITIONAL_TYPE , $docRef ) , aqlString( MediaShareObject::MEDIA  ) ) ;
    $key      = key( MediaShareLinkField::OBJECT , $docRef ) ;

    $opened = ternary
    (
        $isFolder ,
        document( aqlString( $folders ) , $key ) ,
        betweenParentheses( ternary( $isMedia , document( aqlString( $medias ) , $key ) , AQL::NULL ) , trim : false )
    ) ;

    $closedIn = key( MediaProp::CLOSED_IN , $object ) ;
    $nature   = key( MediaProp::NATURE    , $object ) ;

    // Who answers for it : an account neither gone nor disabled.

    $enabled  = $all( notEqual( $user , AQL::NULL ) , notEqual( key( Schema::STATUS , $user ) , aqlString( UserStatus::DISABLED ) ) ) ;
    $shareEnd = key( MediaShareField::EXPIRES , $share ) ;

    $managers = compile
    ([
        aqlFor   ( [ AQL::DOC_REF => $share , AQL::IN => $shares ] ) ,
        aqlFilter
        ([
            equal( key( Schema::_FROM , $share ) , concat( [ aqlString( $folders . Char::SLASH ) , $closedIn ] ) ) ,
            equal( key( Schema::_TO   , $share ) , concat( [ aqlString( $users   . Char::SLASH ) , key( MediaShareLinkField::VOUCHED_BY , $docRef ) ] ) ) ,
            equal( key( MediaShareField::ROLE , $share ) , aqlString( MediaShareRole::MANAGE ) ) ,
            $any( logicalNot( isDateString( $shareEnd ) ) , greaterThan( dateTimeStamp( $shareEnd ) , dateNow() ) ) ,
        ]) ,
        aqlLet   ( $user , document( key( Schema::_TO , $share ) ) ) ,
        aqlFilter( $enabled ) ,
        aqlLimit ( 1 ) ,
        aqlReturn( 1 ) ,
    ]) ;

    $author = first( compile
    ([
        aqlFor   ( [ AQL::DOC_REF => $user , AQL::IN => betweenBrackets( document( aqlString( $users ) , key( Schema::AUTHOR , $docRef ) ) ) ] ) ,
        aqlReturn( $enabled ) ,
    ]) ) ;

    // Why it opens nothing, the first true : the order of MediaSharePause, written from the last.

    $itself  = $all( $isFolder , equal( $closedIn , key( Schema::_KEY , $object ) ) , $personal ) ;
    $deposit = equal( key( MediaShareLinkField::ROLE , $docRef ) , aqlString( MediaShareRole::DEPOSIT ) ) ;
    $since   = static fn( string $reference ) :string => notNull( key( MediaProp::CLOSED_DATE , $reference ) , $empty ) ;
    $way     = betweenParentheses( ternary
    (
        $closed ,
        $ways[ MediaExternal::CLOSED ] ,
        betweenParentheses( ternary
        (
            $deposit ,
            $takes ,
            betweenParentheses( ternary( $personal , $ways[ MediaExternal::CODE ] , $ways[ MediaExternal::LINK ] ) , trim : false )
        ) , trim : false )
    ) , trim : false ) ;

    $reasons =
    [
        MediaSharePause::NOT_MANAGER      => $all( $closed , logicalNot( $managed ) ) ,
        MediaSharePause::CLOSED_AGAIN     => $all( $closed , notEqual( $since( $docRef ) , $since( $object ) ) ) ,
        MediaSharePause::AUTHOR_DISABLED  => $all( logicalNot( $closed ) , logicalNot( $author ) ) ,
        MediaSharePause::PASSWORD_MISSING => $all
        (
            logicalNot( $personal ) ,
            in( key( MediaProp::CATALOGUE , $docRef ) , $asked ) ,
            logicalNot( $text( key( MediaShareLinkField::PASSWORD , $docRef ) ) )
        ) ,
        MediaSharePause::NOT_ALLOWED      => $any
        (
            notIn( key( MediaProp::CATALOGUE , $object ) , $way ) ,
            $all( $deposit , notIn( key( MediaProp::CATALOGUE , $object ) , $takes ) ) ,
            $all( notEqual( $nature , AQL::NULL ) , notEqual( $nature , aqlString( MediaNature::HOSTED ) ) )
        ) ,
        MediaSharePause::TRASHED          => notEqual( key( MediaProp::TRASHED , $object ) , AQL::NULL ) ,
        MediaSharePause::CLOSED           => $all( $closed , logicalNot( $itself ) ) ,
    ] ;

    $why = AQL::NULL ;

    foreach ( $reasons as $reason => $condition )
    {
        $why = betweenParentheses( ternary( $condition , aqlString( $reason ) , $why ) , trim : false ) ;
    }

    // Its end, then its downloads, then what keeps it closed.

    $expires = key( MediaShareLinkField::EXPIRES       , $docRef ) ;
    $most    = key( MediaShareLinkField::MAX_DOWNLOADS , $docRef ) ;

    $states =
    [
        MediaShareStatus::PAUSED    => $any( equal( $object , AQL::NULL ) , notEqual( $pause , AQL::NULL ) ) ,
        MediaShareStatus::EXHAUSTED => $all( isNumber( $most ) , greaterThanOrEqual( toNumber( key( MediaShareLinkField::DOWNLOADS , $docRef ) ) , $most ) ) ,
        MediaShareStatus::EXPIRED   => $any( logicalNot( isDateString( $expires ) ) , lessThanOrEqual( dateTimeStamp( $expires ) , dateNow() ) ) ,
    ] ;

    $state = aqlString( MediaShareStatus::ACTIVE ) ;

    foreach ( $states as $name => $condition )
    {
        $state = betweenParentheses( ternary( $condition , aqlString( $name ) , $state ) , trim : false ) ;
    }

    $reason = ternary( $all( equal( $status , aqlString( MediaShareStatus::PAUSED ) ) , notEqual( $object , AQL::NULL ) ) , $pause , AQL::NULL ) ;

    return first( compile
    ([
        aqlFor   ( [ AQL::DOC_REF => $object , AQL::IN => betweenBrackets( $opened ) ] ) ,
        aqlLet   ( $closed   , $text( $closedIn ) ) ,
        aqlLet   ( $personal , $text( key( MediaShareLinkField::EMAIL , $docRef ) ) ) ,
        aqlLet   ( $managed  , greaterThan( length( $managers ) , 0 ) ) ,
        aqlLet   ( $pause    , $why ) ,
        aqlLet   ( $status   , $state ) ,
        aqlReturn( $property === MediaShareLinkField::STATUS ? $status : $reason ) ,
    ]) ) ;
}
