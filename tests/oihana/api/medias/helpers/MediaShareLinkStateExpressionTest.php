<?php

namespace tests\oihana\api\medias\helpers ;

use InvalidArgumentException ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\MediaSecurity ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use function oihana\api\medias\helpers\mediaShareLinkStateExpression ;

/**
 * The state of a share link, written in AQL.
 *
 * The rule itself is that of {@see \oihana\api\medias\MediaShareLinks} : what is checked here is the text sent to the
 * base, and its order.
 *
 * @package tests\oihana\api\medias\helpers
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\api\medias\helpers\mediaShareLinkStateExpression' )]
final class MediaShareLinkStateExpressionTest extends TestCase
{
    /**
     * The collections of the tests.
     */
    private const array COLLECTIONS = [ 'folder' => 'folders' , 'media' => 'medias' , 'share' => 'shares' , 'user' => 'users' ] ;

    /**
     * What the two properties read.
     */
    private const string RULE = "FIRST(FOR linkObject IN [doc.additionalType == 'folder' ? DOCUMENT('folders',doc.object)"
        . " : (doc.additionalType == 'media' ? DOCUMENT('medias',doc.object) : null)]"
        . " LET linkClosed = (linkObject.closedIn != null && linkObject.closedIn != '')"
        . " LET linkPersonal = (doc.email != null && doc.email != '')"
        . " LET linkManaged = LENGTH(FOR linkShare IN shares"
        . " FILTER linkShare._from == CONCAT('folders/',linkObject.closedIn) && linkShare._to == CONCAT('users/',doc.vouchedBy)"
        . " && linkShare.role == 'manage' && (!IS_DATESTRING(linkShare.expires) || DATE_TIMESTAMP(linkShare.expires) > DATE_NOW())"
        . " LET linkUser = DOCUMENT(linkShare._to) FILTER (linkUser != null && linkUser.status != 'disabled') LIMIT 1 RETURN 1) > 0"
        . " LET linkPause = ((linkClosed && !(doc.additionalType == 'folder' && linkObject.closedIn == linkObject._key && linkPersonal)) ? 'closed'"
        . " : (linkObject.trashed != null ? 'trashed'"
        . " : ((linkObject.catalogue NOT IN (linkClosed ? @mediaExternalCataloguesClosed"
        . " : (doc.role == 'deposit' ? @mediaDepositCatalogues"
        . " : (linkPersonal ? @mediaExternalCataloguesCode : @mediaExternalCataloguesLink)))"
        . " || (doc.role == 'deposit' && linkObject.catalogue NOT IN @mediaDepositCatalogues)"
        . " || (linkObject.nature != null && linkObject.nature != 'hosted')) ? 'notAllowed'"
        . " : ((!linkPersonal && doc.catalogue IN @mediaPasswordCatalogues && !(doc.password != null && doc.password != '')) ? 'passwordMissing'"
        . " : ((!linkClosed && !FIRST(FOR linkUser IN [DOCUMENT('users',doc.author)]"
        . " RETURN (linkUser != null && linkUser.status != 'disabled'))) ? 'authorDisabled'"
        . " : ((linkClosed && NOT_NULL(doc.closedDate,'') != NOT_NULL(linkObject.closedDate,'')) ? 'closedAgain'"
        . " : ((linkClosed && !linkManaged) ? 'notManager' : null)))))))"
        . " LET linkStatus = ((!IS_DATESTRING(doc.expires) || DATE_TIMESTAMP(doc.expires) <= DATE_NOW()) ? 'expired'"
        . " : ((IS_NUMBER(doc.maxDownloads) && TO_NUMBER(doc.downloads) >= doc.maxDownloads) ? 'exhausted'"
        . " : ((linkObject == null || linkPause != null) ? 'paused' : 'active')))" ;

    /**
     * The rules of the catalogues of the tests.
     */
    private const array RULES =
    [
        'mediaDepositCatalogues'        => [ 'flyers' ] ,
        'mediaExternalCataloguesClosed' => [ 'posters' ] ,
        'mediaExternalCataloguesCode'   => [ 'posters' , 'banners' ] ,
        'mediaExternalCataloguesLink'   => [ 'flyers' ] ,
        'mediaPasswordCatalogues'       => [ 'flyers' ] ,
    ] ;

    private static function catalogues() :Catalogues
    {
        return new Catalogues
        ([
            new Catalogue( 'old'     , 'Old'     , [ 'application/pdf' ] , 1024 , active : false , security : new MediaSecurity( deposit : true ) ) ,
            new Catalogue( 'sheets'  , 'Sheets'  , [ 'application/pdf' ] , 1024 ) ,
            new Catalogue( 'posters' , 'Posters' , [ 'application/pdf' ] , 1024 , security : new MediaSecurity( [ 'code' , 'closed' ] ) ) ,
            new Catalogue( 'banners' , 'Banners' , [ 'application/pdf' ] , 1024 , security : new MediaSecurity( [ 'code' ] ) ) ,
            new Catalogue( 'flyers'  , 'Flyers'  , [ 'application/pdf' ] , 1024 , security : new MediaSecurity( [ 'link' ] , passwordRequired : true , deposit : true ) ) ,
        ]) ;
    }

    /**
     * @return array<string, array{0: array<string, string>}>
     */
    public static function missing() :array
    {
        return array_map( static fn( string $name ) :array => [ array_diff_key( self::COLLECTIONS , [ $name => true ] ) ] , array_combine( array_keys( self::COLLECTIONS ) , array_keys( self::COLLECTIONS ) ) ) ;
    }

    /**
     * @param array<string, string> $collections
     */
    #[DataProvider( 'missing' )]
    public function testEveryCollectionIsNeeded( array $collections ) :void
    {
        $binds = [] ;

        $this->expectException( InvalidArgumentException::class ) ;

        mediaShareLinkStateExpression( self::catalogues() , $collections , $binds ) ;
    }

    public function testItGivesTheStatus() :void
    {
        $binds = [ 'other' => 1 ] ;

        $this->assertSame( self::RULE . ' RETURN linkStatus)' , mediaShareLinkStateExpression( self::catalogues() , self::COLLECTIONS , $binds ) ) ;
        $this->assertEquals( [ 'other' => 1 , ...self::RULES ] , $binds ) ;
    }

    public function testItGivesWhyALinkIsPaused() :void
    {
        $binds = [] ;

        $this->assertSame
        (
            self::RULE . " RETURN (linkStatus == 'paused' && linkObject != null) ? linkPause : null)" ,
            mediaShareLinkStateExpression( self::catalogues() , self::COLLECTIONS , $binds , property : 'pauseReason' )
        ) ;
    }

    public function testItIsWrittenTwiceInAQuery() :void
    {
        $binds = [] ;

        mediaShareLinkStateExpression( self::catalogues() , self::COLLECTIONS , $binds ) ;
        mediaShareLinkStateExpression( self::catalogues() , self::COLLECTIONS , $binds , property : 'pauseReason' ) ;

        $this->assertEquals( self::RULES , $binds ) ;
    }

    public function testNoOtherPropertyIsGiven() :void
    {
        $binds = [] ;

        $this->expectException( InvalidArgumentException::class ) ;

        mediaShareLinkStateExpression( self::catalogues() , self::COLLECTIONS , $binds , property : 'password' ) ;
    }

    public function testTheReferenceOfTheLinkIsFollowed() :void
    {
        $binds = [] ;

        $this->assertSame
        (
            str_replace( 'doc.' , 'link.' , self::RULE ) . ' RETURN linkStatus)' ,
            mediaShareLinkStateExpression( self::catalogues() , self::COLLECTIONS , $binds , 'link' )
        ) ;
    }
}
