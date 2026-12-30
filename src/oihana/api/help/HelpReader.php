<?php

namespace oihana\api\help ;

use Throwable ;

use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Field ;
use oihana\arango\enums\Filter ;
use oihana\arango\models\Documents ;
use oihana\exceptions\http\Error404 ;

use org\schema\constants\Schema ;

use xyz\oihana\schema\enumerations\HelpGuideStatus ;
use xyz\oihana\schema\help\HelpGuide ;
use xyz\oihana\schema\help\HelpGuideRevision ;

use function oihana\api\helpers\accounts\accountJoins ;
use function oihana\arango\db\binds\aqlBind ;
use function oihana\arango\db\operators\equal ;
use function oihana\controllers\helpers\translate ;
use function oihana\core\accessors\getKeyValue ;
use function oihana\core\accessors\setKeyValue ;
use function oihana\core\strings\key ;

/**
 * Reads the help guides, for their readers and for those who write them.
 *
 * **A reader** sees the guides that are online. One that is not is not found, and nothing tells that a guide is being corrected, nor
 * who wrote it.
 *
 * **Who writes** sees everything : the guides that are not online, the state of each one, and the draft that waits.
 *
 * A guide is read in the language asked, or in the first one of the application when it is not translated : `inLanguage` tells
 * which languages it has. Without a language, each text is given in all of them.
 *
 * What a guide says is long : it is read with one guide, one draft or one former content, never in a list.
 *
 * With {@see HelpMedias}, what says something comes with `medias`, the images it shows and their addresses. Without it, there is no such
 * field.
 *
 * ```php
 * $reader = new HelpReader( $guides , $revisions , 'users.model' , 'fr' ) ;
 *
 * $reader->guides( language : 'en' ) ;                      // the guides online, sorted by subject then by place
 * $reader->guides( manage : true ) ;                        // all of them, with their state
 * $reader->guide ( 'from-basket-to-quote' ) ;               // one of them, with what it says
 * $reader->draft ( 'from-basket-to-quote' ) ;               // what is being written, for who writes it
 * ```
 *
 * The model of the guides joins the subject, `about`, with the fields it shows of it, its `position` among them : it sorts the
 * list. Both models give the names of the accounts when they spread {@see accountJoins()}, with `modifiedBy` and `publishedBy`.
 *
 * @package oihana\api\help
 * @author  Marc Alcaraz
 */
class HelpReader
{
    /**
     * Creates the reader.
     *
     * @param Documents       $guides          The model of the guides : {@see HelpGuide}.
     * @param Documents       $revisions       The model of the contents published : {@see HelpGuideRevision}.
     * @param string          $users           The users model, its service in the container : it gives the name of the author of a
     *                                         draft.
     * @param string          $defaultLanguage The language read when the one asked is missing.
     * @param HelpMedias|null $medias          The media the contents name ; `null` when they name none.
     */
    public function __construct
    (
        protected readonly Documents $guides ,
        protected readonly Documents $revisions ,
        protected readonly string    $users ,
        protected readonly string    $defaultLanguage ,
        public readonly ?HelpMedias  $medias = null
    )
    {
    }

    /**
     * What everybody reads of a guide, what it says aside. A subject that is gone is given by its key.
     */
    public const array GUIDE_FIELDS =
    [
        HelpGuide::ABOUT       => [ Field::FILTER => Filter::JOIN , Field::ELSE => true ] ,
        HelpGuide::COLOR       => Filter::DEFAULT ,
        HelpGuide::PLACES      => Filter::DEFAULT ,
        Schema::_KEY           => Filter::DEFAULT ,
        Schema::ALTERNATE_NAME => Filter::DEFAULT ,
        Schema::DATE_PUBLISHED => Filter::DEFAULT ,
        Schema::DESCRIPTION    => Filter::DEFAULT ,
        Schema::IN_LANGUAGE    => Filter::DEFAULT ,
        Schema::NAME           => Filter::DEFAULT ,
        Schema::POSITION       => Filter::DEFAULT ,
    ] ;

    /**
     * What those who write read of a guide besides, its draft aside.
     */
    public const array MANAGED_FIELDS =
    [
        HelpGuide::MODIFIED_BY  => Filter::JOIN    ,
        HelpGuide::PUBLISHED_BY => Filter::JOIN    ,
        HelpGuide::STATUS       => Filter::DEFAULT ,
        Schema::CREATED         => Filter::DEFAULT ,
        Schema::KEYWORDS        => Filter::DEFAULT ,
        Schema::MODIFIED        => Filter::DEFAULT ,
    ] ;

    /**
     * What is read of a content published, what it says aside.
     */
    public const array REVISION_FIELDS =
    [
        HelpGuideRevision::PUBLISHED_BY => Filter::JOIN    ,
        Schema::_KEY                    => Filter::DEFAULT ,
        Schema::ALTERNATE_NAME          => Filter::DEFAULT ,
        Schema::DATE_PUBLISHED          => Filter::DEFAULT ,
        Schema::DESCRIPTION             => Filter::DEFAULT ,
        Schema::IN_LANGUAGE             => Filter::DEFAULT ,
        Schema::IS_PART_OF              => Filter::DEFAULT ,
        Schema::KEYWORDS                => Filter::DEFAULT ,
    ] ;

    /**
     * The start of the bind variables of the conditions.
     */
    private const string BIND = 'help_' ;

    /**
     * What is read of a draft, what it says aside. Its date is given as it is stored : it is sent back to write or to publish it.
     */
    private const array DRAFT_FIELDS =
    [
        Schema::ALTERNATE_NAME => Filter::DEFAULT ,
        Schema::AUTHOR         => Filter::JOIN    ,
        Schema::DESCRIPTION    => Filter::DEFAULT ,
        Schema::KEYWORDS       => Filter::DEFAULT ,
        Schema::MODIFIED       => Filter::DEFAULT ,
    ] ;

    /**
     * The fields of a subject that hold a text by language.
     */
    private const array SUBJECT_TEXTS = [ Schema::ALTERNATE_NAME , Schema::DESCRIPTION ] ;

    /**
     * What says something.
     */
    private const array TEXT_FIELDS = [ Schema::TEXT => Filter::DEFAULT ] ;

    /**
     * Reads the draft of a guide, with what it says. It is for those who write only.
     *
     * @param string      $name     The short name of the guide.
     * @param string|null $language The language asked ; `null` for all of them.
     *
     * @return HelpGuideRevision
     *
     * @throws Error404  When there is no such guide, or when it has no draft.
     * @throws Throwable When the base cannot be read.
     */
    public function draft( string $name , ?string $language = null ) :HelpGuideRevision
    {
        $guide = $this->guides->get( [ Arango::VALUE => $name , Arango::QUERY_FIELDS => $this->draftField( self::TEXT_FIELDS ) ] ) ;
        $draft = $guide?->{ HelpGuide::DRAFT } ?? throw self::notFound() ;

        $draft = $this->translated( (array) $draft , HelpRegister::CONTENT_FIELDS , $language ) ;

        return new HelpGuideRevision( $this->illustrated( $draft , $name ) ) ;
    }

    /**
     * Reads a guide, with what it says.
     *
     * @param string      $name     The short name of the guide.
     * @param bool        $manage   Whether it is for who writes : they find it whatever its state.
     * @param string|null $language The language asked ; `null` for all of them.
     *
     * @return object
     *
     * @throws Error404  When there is no such guide for this person.
     * @throws Throwable When the base cannot be read.
     */
    public function guide( string $name , bool $manage = false , ?string $language = null ) :object
    {
        $guide = $this->guides->get
        ([
            Arango::VALUE => $name ,
            ...self::where( $manage ? [] : [ HelpGuide::STATUS => HelpGuideStatus::PUBLISHED ] ) ,
            Arango::QUERY_FIELDS => [ ...$this->guideFields( $manage ) , ...self::TEXT_FIELDS ] ,
        ]) ;

        return $this->illustrated( $this->shown( $guide ?? throw self::notFound() , $manage , $language ) , $name ) ;
    }

    /**
     * Reads the guides, without what they say : by the place of their subject, then by their own.
     *
     * @param bool        $manage   Whether it is for who writes : they find every guide, whatever its state.
     * @param string|null $language The language asked ; `null` for all of them.
     * @param string|null $about    The key of a subject, to read its guides alone.
     *
     * @return list<object>
     *
     * @throws Throwable When the base cannot be read.
     */
    public function guides( bool $manage = false , ?string $language = null , ?string $about = null ) :array
    {
        $asked = $manage ? [] : [ HelpGuide::STATUS => HelpGuideStatus::PUBLISHED ] ;

        if( $about !== null )
        {
            $asked[ HelpGuide::ABOUT ] = $about ;
        }

        $guides = $this->guides->list( [ ...self::where( $asked ) , Arango::QUERY_FIELDS => $this->guideFields( $manage ) ] ) ;

        usort( $guides , static fn( object $a , object $b ) :int => self::placeOf( $a ) <=> self::placeOf( $b ) ) ;

        return array_map( fn( object $guide ) :object => $this->shown( $guide , $manage , $language ) , $guides ) ;
    }

    /**
     * Reads a content a guide had, with what it says. It is for those who write only.
     *
     * @param string      $name     The short name of the guide.
     * @param string      $key      The key of the content.
     * @param string|null $language The language asked ; `null` for all of them.
     *
     * @return object
     *
     * @throws Error404  When this guide has no such content.
     * @throws Throwable When the base cannot be read.
     */
    public function revision( string $name , string $key , ?string $language = null ) :object
    {
        $revision = $this->revisions->get
        ([
            Arango::VALUE => $key ,
            ...self::where( [ Schema::IS_PART_OF => $name ] ) ,
            Arango::QUERY_FIELDS => [ ...self::REVISION_FIELDS , ...self::TEXT_FIELDS ] ,
        ]) ;

        $revision = $this->translated( $revision ?? throw self::notFound() , HelpRegister::CONTENT_FIELDS , $language ) ;

        return $this->illustrated( $revision , $name ) ;
    }

    /**
     * Reads the last contents a guide had, the last one first, without what they say. It is for those who write only.
     *
     * @param string      $name     The short name of the guide.
     * @param string|null $language The language asked ; `null` for all of them.
     *
     * @return list<object> Empty when the guide was never published.
     *
     * @throws Error404  When there is no such guide.
     * @throws Throwable When the base cannot be read.
     */
    public function revisions( string $name , ?string $language = null ) :array
    {
        if( $this->guides->get( [ Arango::VALUE => $name , Arango::QUERY_FIELDS => [ Schema::_KEY => Filter::DEFAULT ] ] ) === null )
        {
            throw self::notFound() ;
        }

        $asked     = self::where( [ Schema::IS_PART_OF => $name ] ) ;
        $revisions = $this->revisions->list( [ ...$asked , Arango::QUERY_FIELDS => self::REVISION_FIELDS ] ) ;

        usort( $revisions , static fn( object $a , object $b ) :int => $b->{ Schema::DATE_PUBLISHED } <=> $a->{ Schema::DATE_PUBLISHED } ) ;

        return array_map
        (
            fn( object $revision ) :object => $this->translated( $revision , HelpRegister::CONTENT_FIELDS , $language ) ,
            $revisions
        ) ;
    }

    /**
     * Whether a guide shows a media to somebody.
     *
     * A reader is shown those of what is online. Who writes is also shown those of the draft, and of the former contents : they are
     * read to go back to one of them.
     *
     * @param string $name   The short name of the guide.
     * @param string $media  The key of the media.
     * @param bool   $manage Whether it is for who writes.
     *
     * @return bool False also when there is no such guide for this person.
     *
     * @throws Throwable When the base cannot be read.
     */
    public function shows( string $name , string $media , bool $manage = false ) :bool
    {
        $guide = $this->guides->get
        ([
            Arango::VALUE => $name ,
            ...self::where( $manage ? [] : [ HelpGuide::STATUS => HelpGuideStatus::PUBLISHED ] ) ,
            Arango::QUERY_FIELDS => $manage ? [ ...self::TEXT_FIELDS , HelpGuide::DRAFT => Filter::DEFAULT ] : self::TEXT_FIELDS ,
        ]) ;

        if( $guide === null )
        {
            return false ;
        }

        $draft = $manage ? (object) ( $guide->{ HelpGuide::DRAFT } ?? [] ) : null ;
        $named = HelpMedias::keysOf( $guide->{ Schema::TEXT } ?? null , $draft->{ Schema::TEXT } ?? null ) ;

        if( !$manage || in_array( $media , $named , true ) )
        {
            return in_array( $media , $named , true ) ;
        }

        $revisions = $this->revisions->list( [ ...self::where( [ Schema::IS_PART_OF => $name ] ) , Arango::QUERY_FIELDS => self::TEXT_FIELDS ] ) ;

        return in_array( $media , HelpMedias::keysOf( ...array_column( $revisions , Schema::TEXT ) ) , true ) ;
    }

    /**
     * Returns how the draft of a guide is read : null when there is none.
     *
     * @param array<string, string> $besides What is read of it besides {@see self::DRAFT_FIELDS}.
     *
     * @return array<string, array<string, mixed>>
     */
    private function draftField( array $besides = [] ) :array
    {
        return
        [
            HelpGuide::DRAFT =>
            [
                Field::FILTER   => Filter::DOCUMENT ,
                Field::FIELDS   => [ ...self::DRAFT_FIELDS , ...$besides ] ,
                Field::JOINS    => accountJoins( $this->users , Schema::AUTHOR ) ,
                Field::NULLABLE => true ,
            ] ,
        ] ;
    }

    /**
     * Returns what is read of a guide in the base, what it says aside.
     *
     * @param bool $manage Whether it is for who writes.
     *
     * @return array<string, mixed>
     */
    private function guideFields( bool $manage ) :array
    {
        return $manage ? [ ...self::GUIDE_FIELDS , ...self::MANAGED_FIELDS , ...$this->draftField() ] : self::GUIDE_FIELDS ;
    }

    /**
     * Gives a content the media it names, in the languages it is read in.
     *
     * @template T of array<string, mixed>|object
     *
     * @param T      $content A guide, its draft or a former content, with its text.
     * @param string $name    The short name of the guide.
     *
     * @return T
     */
    private function illustrated( array|object $content , string $name ) :array|object
    {
        return $this->medias === null
             ? $content
             : setKeyValue( $content , HelpGuide::MEDIAS , $this->medias->show( $name , HelpMedias::keysOf( getKeyValue( $content , Schema::TEXT ) ) ) ) ;
    }

    /**
     * Says that there is nothing here. It never tells why.
     *
     * @return Error404
     */
    private static function notFound() :Error404
    {
        return new Error404( 'Not found' ) ;
    }

    /**
     * Returns what sorts a guide among the others : the place of its subject, then its own. What has none comes last, and the keys
     * settle a tie.
     *
     * @param object $guide The guide.
     *
     * @return array{int, string, int, string}
     */
    private static function placeOf( object $guide ) :array
    {
        $about  = $guide->{ HelpGuide::ABOUT } ?? null ;
        $joined = $about !== null && !is_string( $about ) ;

        return
        [
            ( $joined ? getKeyValue( $about , Schema::POSITION ) : null ) ?? PHP_INT_MAX ,
            (string) ( $joined ? getKeyValue( $about , Schema::_KEY ) : $about ) ,
            $guide->{ Schema::POSITION } ?? PHP_INT_MAX ,
            (string) $guide->{ Schema::_KEY } ,
        ] ;
    }

    /**
     * Returns a guide as it is shown.
     *
     * @param object      $guide    The guide, as it was read.
     * @param bool        $manage   Whether it is for who writes.
     * @param string|null $language The language asked.
     *
     * @return object
     */
    private function shown( object $guide , bool $manage , ?string $language ) :object
    {
        $about = $guide->{ HelpGuide::ABOUT } ?? null ;

        if( $about !== null && !is_string( $about ) )
        {
            $guide->{ HelpGuide::ABOUT } = $this->translated( $about , self::SUBJECT_TEXTS , $language ) ;
        }

        if( $manage )
        {
            $draft = $guide->{ HelpGuide::DRAFT } ?? null ;

            if( $draft !== null )
            {
                $guide->{ HelpGuide::DRAFT } = $this->translated( $draft , HelpRegister::CONTENT_FIELDS , $language ) ;
            }

            $guide->{ HelpGuide::PENDING } = $draft !== null && $guide->{ HelpGuide::STATUS } === HelpGuideStatus::PUBLISHED ;
        }

        return $this->translated( $guide , HelpRegister::CONTENT_FIELDS , $language ) ;
    }

    /**
     * Keeps one language of the fields that hold a text, or a list of words, by language.
     *
     * @template T of array<string, mixed>|object
     *
     * @param T            $thing    A guide, its draft, a former content or a subject. What a document holds may be read as a table.
     * @param list<string> $fields   The fields.
     * @param string|null  $language The language asked ; `null` to leave them as they are.
     *
     * @return T
     */
    private function translated( array|object $thing , array $fields , ?string $language ) :array|object
    {
        foreach( $language === null ? [] : $fields as $field )
        {
            $texts = getKeyValue( $thing , $field ) ;

            if( is_array( $texts ) || is_object( $texts ) )
            {
                $thing = setKeyValue( $thing , $field , translate( array_filter( (array) $texts ) , $language , $this->defaultLanguage ) ) ;
            }
        }

        return $thing ;
    }

    /**
     * Writes the conditions that some fields have a value, for the model.
     *
     * @param array<string, string> $asked The value of each field.
     *
     * @return array<string, mixed>
     *
     * @throws Throwable When a bind variable is refused.
     */
    private static function where( array $asked ) :array
    {
        $binds      = [] ;
        $conditions = [] ;

        foreach( $asked as $field => $value )
        {
            $conditions[] = equal( key( $field , AQL::DOC ) , aqlBind( $value , $binds , self::BIND . $field ) ) ;
        }

        return [ Arango::BINDS => $binds , Arango::CONDITIONS => $conditions ] ;
    }
}
