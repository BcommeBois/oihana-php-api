<?php

namespace tests\oihana\api\medias ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\MediaDepositLimits ;
use oihana\api\medias\MediaSecurity ;
use oihana\api\medias\MediaShareLinks ;
use oihana\api\medias\MediaShareLinkSigner ;
use oihana\api\medias\MediaShares ;

/**
 * The share links of the tests, and what they open, on 2027-01-12 at 08:00.
 *
 * Lea (73005) and Paul (73006) make links. `posters` lets its media out by a link, personal or not, and its closed folders by a personal one, `invoices` does not,
 * `flyers` does by a link that is not personal, for ten days at most. In `posters` : the folder « Decks » (200), which holds « Oak » (210) and the closed « Prices » (220) ;
 * `deck.jpg` (100042), which Lea owns, lies in « Decks », `old.jpg` (100043) is in the trash, `far.jpg` (100045) has its
 * file elsewhere.
 *
 * @package tests\oihana\api\medias
 * @author  Marc Alcaraz
 */
trait MediaShareLinksFixtureTrait
{
    /**
     * The register of the catalogues.
     */
    protected Catalogues $catalogues ;

    /**
     * The most a link takes ; null when no link takes files.
     */
    protected ?MediaDepositLimits $deposits = null ;

    /**
     * The documents a link opens, and the users : by type, then by key.
     *
     * @var array<string, MediaShareEndsModel>
     */
    protected array $ends = [] ;

    /**
     * The links.
     */
    protected MediaShareLinks $links ;

    /**
     * The current date.
     */
    protected string $now = '2027-01-12T08:00:00Z' ;

    /**
     * The links kept.
     */
    protected MediaShareLinksModel $records ;

    /**
     * The edges of the shares.
     */
    protected MediaSharesModel $edges ;

    /**
     * The shares.
     */
    protected MediaShares $shares ;

    /**
     * Sets the links, with a secret or without one.
     */
    protected function openLinks( string $secret = 'a-secret-of-the-tests' ) :void
    {
        $this->catalogues = self::cataloguesWith( new MediaSecurity( [ 'link' , 'code' , 'closed' ] ) ) ;

        $this->ends =
        [
            'folder' => new MediaShareEndsModel
            ([
                '200' => [ 'name' => 'Decks'  , 'catalogue' => 'posters'  , 'ancestors' => []                , 'closedIn' => null  ] ,
                '201' => [ 'name' => 'Paid'   , 'catalogue' => 'invoices' , 'ancestors' => []                , 'closedIn' => null  ] ,
                '202' => [ 'name' => 'Fairs'  , 'catalogue' => 'flyers'   , 'ancestors' => []                , 'closedIn' => null  ] ,
                '210' => [ 'name' => 'Oak'    , 'catalogue' => 'posters'  , 'ancestors' => [ '200' ]         , 'closedIn' => null  ] ,
                '220' => [ 'name' => 'Prices' , 'catalogue' => 'posters'  , 'ancestors' => [ '200' ]         , 'closedIn' => '220' , 'closedDate' => '2027-01-05T08:00:00.000Z' ] ,
                '221' => [ 'name' => 'Oaks'   , 'catalogue' => 'posters'  , 'ancestors' => [ '200' , '220' ] , 'closedIn' => '220' ] ,
            ]) ,
            'media' => new MediaShareEndsModel
            ([
                '100042' => [ 'name' => 'deck.jpg' , 'catalogue' => 'posters' , 'nature' => 'hosted' , 'owner' => '73005' , 'trashed' => null , 'ancestors' => [ '200' ] ] ,
                '100043' => [ 'name' => 'old.jpg'  , 'catalogue' => 'posters' , 'nature' => 'hosted' , 'trashed' => '2027-01-10T08:00:00Z' ] ,
                '100045' => [ 'name' => 'far.jpg'  , 'catalogue' => 'posters' , 'nature' => 'remote' , 'trashed' => null ] ,
            ]) ,
            'user' => new MediaShareEndsModel
            ([
                '73005' => [ 'givenName' => 'Lea'  , 'familyName' => 'Dubois' , 'status' => 'active' ] ,
                '73006' => [ 'givenName' => 'Paul' , 'familyName' => 'Martin' , 'status' => 'active' ] ,
            ]) ,
            'role' => new MediaShareEndsModel() ,
        ] ;

        $this->edges  = new MediaSharesModel() ;
        $this->shares = new MediaShares
        (
            $this->edges ,
            $this->ends ,
            [ 'folder' => 'medias_folders' , 'media' => 'medias' , 'user' => 'users' , 'role' => 'roles' ] ,
            new MediaShareEndsModel() ,
            fn() :string => $this->now
        ) ;

        $this->records = new MediaShareLinksModel() ;
        $this->links   = $this->linksOf( $this->catalogues , $secret ) ;
    }

    /**
     * Gives `posters` another security, or archives it, as a superadmin does : the links already made stay as they are.
     */
    protected function secure( MediaSecurity $security , bool $active = true ) :void
    {
        $this->catalogues = self::cataloguesWith( $security , $active ) ;
        $this->links      = $this->linksOf( $this->catalogues ) ;
    }

    /**
     * Lets `posters` take files by a link, and lets its closed folders out : 20 files of 512 KiB at most, 5 MiB in all.
     */
    protected function takeDeposits() :void
    {
        $this->deposits = new MediaDepositLimits( 524288 , 20 , 5242880 ) ;

        $this->secure( new MediaSecurity( [ 'closed' ] , deposit : true ) ) ;
    }

    /**
     * The catalogues of the tests, `posters` with a security.
     */
    private static function cataloguesWith( MediaSecurity $posters , bool $active = true ) :Catalogues
    {
        return new Catalogues
        ([
            new Catalogue( 'posters'  , 'Posters'  , [ 'image/*' ]         , 1048576 , maxPixels : 1000000 , active : $active , security : $posters ) ,
            new Catalogue( 'flyers'   , 'Flyers'   , [ 'application/pdf' ] , 1048576 , security : new MediaSecurity( [ 'link' ] , 10 ) ) ,
            new Catalogue( 'invoices' , 'Invoices' , [ 'application/pdf' ] , 1048576 ) ,
        ]) ;
    }

    /**
     * The links of the tests, over the links kept.
     */
    private function linksOf( Catalogues $catalogues , string $secret = 'a-secret-of-the-tests' ) :MediaShareLinks
    {
        return new MediaShareLinks
        (
            $this->records ,
            $this->shares ,
            $catalogues ,
            new MediaShareLinkSigner( $secret , 'https://app.example.org/l/{token}' ) ,
            fn() :string => $this->now ,
            deposits : $this->deposits
        ) ;
    }

    /**
     * Makes a link that takes files into « Decks » for Jane Doe, as Lea by default.
     *
     * @param array<string, mixed> $fields
     */
    protected function depositLink( array $fields = [] , string $key = '200' , string $type = 'folder' ) :object
    {
        return $this->link( $type , $key , [ 'email' => 'jane.doe@example.org' , 'role' => 'deposit' , ...$fields ] ) ;
    }

    /**
     * Shares a closed folder with a user, who manages it by default, and returns the key of the share.
     */
    protected function enter( string $user , string $role = 'manage' , string $folder = '220' , ?string $expires = null ) :string
    {
        $key = $folder . '-' . $user ;

        $this->edges->edges[ $key ] = [ '_key' => $key , '_from' => 'medias_folders/' . $folder , '_to' => 'users/' . $user , 'role' => $role , 'expires' => $expires , 'catalogue' => 'posters' ] ;

        return $key ;
    }

    /**
     * Makes a personal link to the closed folder « Prices », as Lea by default.
     */
    protected function linkToPrices( string $author = '73005' ) :object
    {
        return $this->link( 'folder' , '220' , [ 'email' => 'jane.doe@example.org' ] , $author ) ;
    }

    /**
     * Makes a link, as Lea by default.
     *
     * @param array<string, mixed> $fields
     */
    protected function link( string $type = 'folder' , string $key = '200' , array $fields = [] , string $author = '73005' ) :object
    {
        return $this->links->create( $type , $this->shares->object( $type , $key ) ?? (object) [] , $fields , $author ) ;
    }

    /**
     * The token of a link.
     */
    protected function tokenOf( object $link ) :string
    {
        $url = $this->links->present( [ $link ] , MediaShareLinks::authorOf( $link ) )[ 0 ][ 'url' ] ?? null ;

        return is_string( $url ) ? substr( $url , strlen( 'https://app.example.org/l/' ) ) : '' ;
    }
}
