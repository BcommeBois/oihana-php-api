<?php

namespace oihana\api\help ;

use Throwable ;

use Psr\Log\LoggerInterface ;

use oihana\api\exceptions\HelpMediaRefusedException ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;
use oihana\enums\Char ;
use oihana\medias\Catalogues ;
use oihana\medias\enums\MediaLinkField ;
use oihana\medias\enums\MediaNature ;
use oihana\medias\enums\MediaProp ;
use oihana\medias\exceptions\MediaRejectedException ;
use oihana\medias\MediaAttacher ;
use oihana\medias\MediaResource ;
use oihana\models\interfaces\ListModel ;

use org\schema\constants\Schema ;

use xyz\oihana\schema\help\HelpGuide ;

use function oihana\api\helpers\markdown\getMarkdownMedias ;
use function oihana\arango\db\binds\aqlBind ;
use function oihana\arango\db\operators\equal ;
use function oihana\arango\db\operators\in ;
use function oihana\arango\helpers\parseKey ;
use function oihana\core\strings\key ;
use function oihana\medias\helpers\mediaThumbnails ;
use function oihana\medias\helpers\mediaTrashCondition ;

/**
 * The media the contents of the help guides show : the images written `![description](/medias/100042)`.
 *
 * A guide holds the media of what is online and of its draft, by the property `medias` of its type : the media library then tells
 * that they are used. A former content holds none.
 *
 * **Its readers need no right on the catalogue** : a guide gives the address of each of its media, `…/help/{name}/medias/{key}`, and
 * the route decides who reads it. The catalogue, with the images of the guides nobody published, stays closed to them. Those who
 * write choose in the catalogues they read.
 *
 * ```php
 * $medias = new HelpMedias( $attacher , $guidesType , $model , $catalogues , 'https://api.example.org/help' ) ;
 * $keys   = HelpMedias::keysOf( [ 'fr' => 'Ouvrez le panier : ![Le panier](/medias/100042)' ] ) ; // [ '100042' ]
 *
 * $medias->check( 'from-basket-to-quote' , $keys , [] , [ 'help' ] ) ; // before the guide is written
 * $medias->link ( 'from-basket-to-quote' , $keys ) ;                   // after
 * $medias->show ( 'from-basket-to-quote' , $keys ) ;                   // [ [ '_key' => '100042' , 'contentUrl' => '…' , … ] ]
 * ```
 *
 * {@see HelpRegister} checks and links, {@see HelpReader} shows. {@see HelpInput} has to take the images too.
 *
 * @package oihana\api\help
 * @author  Marc Alcaraz
 */
final readonly class HelpMedias
{
    /**
     * Creates the service.
     *
     * @param MediaAttacher        $attacher   The links between the media and what uses them.
     * @param MediaResource        $resource   The type of the guides. It has the property `medias`.
     * @param ListModel            $medias     The model of the media.
     * @param Catalogues           $catalogues The register of the catalogues.
     * @param string               $url        The absolute address of the guides, without a slash at its end.
     * @param string               $object     The object the capabilities of the catalogues are given on : the path of the media library.
     * @param LoggerInterface|null $logger     Where a failure that stops nothing is told.
     */
    public function __construct
    (
        private MediaAttacher    $attacher ,
        private MediaResource    $resource ,
        private ListModel        $medias ,
        public  Catalogues       $catalogues ,
        private string           $url ,
        public  string           $object = '/medias' ,
        private ?LoggerInterface $logger = null
    )
    {
    }

    /**
     * The bind variable of the keys of the media.
     */
    public const string BIND_KEYS = 'helpMediasKeys' ;

    /**
     * What is read of a media, to show it or to send its file.
     */
    public const array FIELDS =
    [
        Schema::_KEY            => Filter::DEFAULT ,
        Schema::ADDITIONAL_TYPE => Filter::DEFAULT ,
        Schema::ENCODING_FORMAT => Filter::DEFAULT ,
        Schema::HEIGHT          => Filter::DEFAULT ,
        Schema::NAME            => Filter::DEFAULT ,
        Schema::SHA256          => Filter::DEFAULT ,
        Schema::WIDTH           => Filter::DEFAULT ,
        MediaProp::CATALOGUE    => Filter::DEFAULT ,
        MediaProp::COMPANIONS   => Filter::DEFAULT ,
        MediaProp::NATURE       => Filter::DEFAULT ,
        MediaProp::STORAGE      => Filter::DEFAULT ,
    ] ;

    /**
     * Who holds the links of the guides : the contents, not somebody who chose a media.
     */
    public const string ORIGIN = 'help' ;

    /**
     * The bind variable of where the file of the media is kept.
     */
    private const string BIND_NATURE = 'helpMediasNature' ;

    /**
     * What a reader is told of a media.
     */
    private const array SHOWN =
    [
        Schema::_KEY ,
        Schema::ADDITIONAL_TYPE ,
        Schema::CONTENT_URL ,
        Schema::ENCODING_FORMAT ,
        Schema::HEIGHT ,
        Schema::THUMBNAIL ,
        Schema::WIDTH ,
    ] ;

    /**
     * Refuses the media a content cannot name, before anything is written.
     *
     * A media the guide already names is not checked again, even gone or in the trash : it would keep people from correcting the
     * rest of the content.
     *
     * @param string|null       $name       The short name of the guide ; null when it is about to be created.
     * @param list<string>      $medias     The keys of all the media the guide would name, online and in its draft.
     * @param list<string>      $known      Those it already names.
     * @param list<string>|null $catalogues The catalogues the writer reads ; null for all. A media of another one is refused as one
     *                                      that does not exist.
     *
     * @return void
     *
     * @throws HelpMediaRefusedException When a media is refused, or when the guide would hold too many.
     * @throws Throwable                 When the base cannot be read.
     */
    public function check( ?string $name , array $medias , array $known = [] , ?array $catalogues = null ) :void
    {
        if( array_diff( $medias , $known ) === [] )
        {
            return ;
        }

        // A media erased from the media library lost its link, and the content still names it : it would be checked as a new one.
        $gone = $known === [] || $name === null ? [] : array_diff( $known , $this->held( $name ) ) ;

        try
        {
            $this->attacher->assertLinkable
            (
                $this->resource ,
                $name ,
                HelpGuide::MEDIAS ,
                array_values( array_diff( $medias , $gone ) ) ,
                self::ORIGIN ,
                $catalogues
            ) ;
        }
        catch( MediaRejectedException $rejection )
        {
            throw new HelpMediaRefusedException( $rejection ) ;
        }
    }

    /**
     * Finds a media, to send its file.
     *
     * @param string $media The key of the media.
     *
     * @return object|null Null when it is gone, or in the trash.
     *
     * @throws Throwable When the base cannot be read.
     */
    public function find( string $media ) :?object
    {
        return $this->read( [ $media ] )[ 0 ] ?? null ;
    }

    /**
     * Returns the media some contents name.
     *
     * @param mixed ...$texts The contents : each one is a text, a text by language, or null.
     *
     * @return list<string> The keys of the media, each once, in the order of the contents.
     */
    public static function keysOf( mixed ...$texts ) :array
    {
        $keys = [] ;

        foreach( $texts as $byLanguage )
        {
            foreach( (array) $byLanguage as $text )
            {
                $keys = is_string( $text ) ? [ ...$keys , ...getMarkdownMedias( $text ) ] : $keys ;
            }
        }

        return array_values( array_unique( $keys ) ) ;
    }

    /**
     * Links to a guide the media it names, just written, and takes the others out.
     *
     * A media that left the media library meanwhile has no link : it is told to the logger, and the guide stays as it was written.
     *
     * @param string       $name   The short name of the guide.
     * @param list<string> $medias The keys of all the media it names, online and in its draft, each once.
     *
     * @return void
     *
     * @throws Throwable When the base cannot be read or written.
     */
    public function link( string $name , array $medias ) :void
    {
        $failures = $this->attacher->sync( $this->resource , $name , self::ORIGIN , [ HelpGuide::MEDIAS => $medias ] )[ 'failures' ] ;

        foreach( $failures as $failure )
        {
            $this->logger?->warning( sprintf( 'The help guide "%s" names a media it cannot be linked to : %s' , $name , $failure ) ) ;
        }
    }

    /**
     * Returns how many media a guide holds at most, online and in its draft.
     *
     * @return int
     *
     * @throws MediaRejectedException When the guides have no property `medias`.
     * @throws Throwable              When the base cannot be read.
     */
    public function max() :int
    {
        return $this->attacher->property( $this->resource , HelpGuide::MEDIAS )->max ;
    }

    /**
     * Returns the media of a content as its reader sees them, with their addresses.
     *
     * One that is gone is left out. When none can be read, the logger tells why and none is given : a guide is read without its
     * images rather than not at all.
     *
     * @param string       $name   The short name of the guide.
     * @param list<string> $medias The keys of the media.
     *
     * @return list<array<string, mixed>> The media, in the same order.
     */
    public function show( string $name , array $medias ) :array
    {
        try
        {
            $found = $this->read( $medias ) ;
            $shown = [] ;

            foreach( $found as $media )
            {
                $shown[] = $this->shown( $name , $media ) ;
            }

            return $shown ;
        }
        catch( Throwable $exception )
        {
            $this->logger?->error( sprintf( 'The media of the help guide "%s" cannot be read : %s' , $name , $exception->getMessage() ) ) ;

            return [] ;
        }
    }

    /**
     * Returns the media linked to a guide, whoever linked them.
     *
     * @param string $name The short name of the guide.
     *
     * @return array<int, string> Their keys.
     *
     * @throws Throwable When the base cannot be read.
     */
    private function held( string $name ) :array
    {
        $links = $this->attacher->links( $this->resource , $name , HelpGuide::MEDIAS ) ;

        return array_filter( array_map( static fn( object $link ) :?string => parseKey( $link->{ Schema::_TO } ?? null ) , $links ) ) ;
    }

    /**
     * Reads some media, out of the trash : those whose file is kept here.
     *
     * @param list<string> $keys Their keys.
     *
     * @return list<object> The media found, in the same order.
     *
     * @throws Throwable When the base cannot be read.
     */
    private function read( array $keys ) :array
    {
        if( $keys === [] )
        {
            return [] ;
        }

        $binds = [] ;
        $found = $this->medias->list
        ([
            Arango::CONDITIONS   =>
            [
                in   ( key( Schema::_KEY      , AQL::DOC ) , aqlBind( $keys               , $binds , self::BIND_KEYS   ) ) ,
                equal( key( MediaProp::NATURE , AQL::DOC ) , aqlBind( MediaNature::HOSTED , $binds , self::BIND_NATURE ) ) ,
                mediaTrashCondition() ,
            ] ,
            Arango::BINDS        => $binds ,
            Arango::LIMIT        => count( $keys ) ,
            Arango::QUERY_FIELDS => self::FIELDS ,
        ]) ;

        $rank = array_flip( $keys ) ;

        usort( $found , static fn( object $a , object $b ) :int => $rank[ $a->{ Schema::_KEY } ] <=> $rank[ $b->{ Schema::_KEY } ] ) ;

        return $found ;
    }

    /**
     * Returns what a reader needs to show a media.
     *
     * @param string $name  The short name of the guide.
     * @param object $media The media, with the fields of {@see self::FIELDS}.
     *
     * @return array<string, mixed>
     */
    private function shown( string $name , object $media ) :array
    {
        $address = [ $this->url , rawurlencode( $name ) , HelpGuide::MEDIAS , rawurlencode( $media->{ Schema::_KEY } ) ] ;
        $shown   = [ ...get_object_vars( $media ) , Schema::CONTENT_URL => implode( Char::SLASH , $address ) ] ;

        mediaThumbnails( $this->catalogues , $shown ) ;

        $shown = array_intersect_key( $shown , array_flip( self::SHOWN ) ) ;

        return array_filter( $shown , static fn( mixed $value ) :bool => $value !== null ) ;
    }
}
