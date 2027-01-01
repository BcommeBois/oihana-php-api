<?php

namespace oihana\api\help ;

use Collator ;
use Throwable ;

use oihana\api\audience\AudienceMember ;
use oihana\api\search\SearchMatcher ;
use oihana\api\search\SearchQuestion ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Field ;
use oihana\arango\enums\Filter ;
use oihana\arango\models\Documents ;
use oihana\enums\Char ;
use oihana\exceptions\http\Error400 ;
use oihana\exceptions\http\Error404 ;

use org\schema\constants\Schema ;

use xyz\oihana\schema\enumerations\HelpGuideStatus ;
use xyz\oihana\schema\help\HelpGuide ;
use xyz\oihana\schema\help\HelpGuideMatch ;
use xyz\oihana\schema\help\HelpGuideRevision ;

use function oihana\api\helpers\accounts\accountJoins ;
use function oihana\api\helpers\audience\audienceCondition ;
use function oihana\arango\db\binds\aqlBind ;
use function oihana\arango\db\operators\equal ;
use function oihana\arango\db\operators\in ;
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
 * A guide may be for some roles and some people only : for anybody else, it does not exist ({@see AudienceMember}). It is found by none of
 * their readings, neither counted nor offered.
 *
 * **Who writes** sees everything : the guides that are not online, the state of each one, the translations to read again, and the
 * draft that waits.
 *
 * A guide is read in the language asked, or in the first one of the application when it is not translated : `inLanguage` tells
 * which languages it has. Without a language, each text is given in all of them.
 *
 * What a guide says is long : it is read with one guide, one draft or one former content, never in a list.
 *
 * With {@see HelpSearch}, the guides are searched, filtered, counted and given by pages ({@see self::page()}). The readers then have a
 * model of their own, which knows nothing of the drafts.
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
 *
 * $reader->guides( member : $member ) ;                     // with those that are for this person, or for one of their roles
 *
 * $reader->page( [ Arango::SEARCH => 'how do I make a quote ?' ] , language : 'en' ) ; // those that say it, the best one first
 * ```
 *
 * The model of the guides joins the subject, `about`, with the fields it shows of it, its `position` among them : it sorts the
 * list. Both models give the names of the accounts when they spread {@see accountJoins()}, with `modifiedBy` and `publishedBy`. The one of
 * the guides gives their readers when it spreads {@see \oihana\api\helpers\audience\audienceJoins()}.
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
     * @param HelpSearch|null $search          How the guides are searched ; `null` when they are not. Both models then spread
     *                                         {@see HelpSearch::model()}.
     * @param Documents|null  $online          The model the readers search : the same collection, with the View of what is online.
     * @param bool            $audience        Whether who writes is shown who reads each guide ({@see self::AUDIENCE_FIELDS}). The model of
     *                                         the guides then joins the roles and the accounts.
     * @param bool            $profiles        Whether the profiles are among them ({@see self::PROFILE_FIELDS}) : the model joins them too.
     */
    public function __construct
    (
        protected readonly Documents $guides ,
        protected readonly Documents $revisions ,
        protected readonly string    $users ,
        protected readonly string    $defaultLanguage ,
        public readonly ?HelpMedias  $medias = null ,
        private readonly ?HelpSearch $search = null ,
        private readonly ?Documents  $online = null ,
        private readonly bool        $audience = false ,
        private readonly bool        $profiles = false
    )
    {
    }

    /**
     * Who reads a guide, for those who write. A role or an account that is gone is not shown : `restricted` tells whether the guide is for
     * everybody, never the length of the lists.
     */
    public const array AUDIENCE_FIELDS =
    [
        HelpGuide::RESTRICTED => Filter::DEFAULT ,
        HelpGuide::ROLES      => Filter::JOINS   ,
        HelpGuide::USERS      => Filter::JOINS   ,
    ] ;

    /**
     * The profiles that read a guide, for those who write, beside {@see self::AUDIENCE_FIELDS}.
     */
    public const array PROFILE_FIELDS = [ HelpGuide::PROFILES => Filter::JOINS ] ;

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
        HelpGuide::BUTTONS      => Filter::DEFAULT ,
        HelpGuide::MODIFIED_BY  => Filter::JOIN    ,
        HelpGuide::OUTDATED     => Filter::DEFAULT ,
        HelpGuide::PUBLISHED_BY => Filter::JOIN    ,
        HelpGuide::STATUS       => Filter::DEFAULT ,
        Schema::CREATED         => Filter::DEFAULT ,
        Schema::KEYWORDS        => Filter::DEFAULT ,
        Schema::MODIFIED        => Filter::DEFAULT ,
    ] ;

    /**
     * How many guides are offered at most, when none has all the words that are searched.
     */
    public const int MAX_CLOSEST = 3 ;

    /**
     * How many guides a page holds at most, when they are searched.
     */
    public const int MAX_FOUND = 50 ;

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
     * What the guides are sorted by ; `-` before it turns the order round.
     */
    public const array SORTS = [ Schema::ALTERNATE_NAME , Schema::POSITION ] ;

    /**
     * What those who write sort the guides by besides.
     */
    public const array MANAGED_SORTS = [ Schema::DATE_PUBLISHED , Schema::MODIFIED ] ;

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
     * @param string              $name     The short name of the guide.
     * @param bool                $manage   Whether it is for who writes : they find it whatever its state.
     * @param string|null         $language The language asked ; `null` for all of them.
     * @param AudienceMember|null $member   Who reads, among those a guide may be for ; `null` for nobody in particular : what is for
     *                                     everybody. Who writes finds every guide.
     *
     * @return object
     *
     * @throws Error404  When there is no such guide for this person.
     * @throws Throwable When the base cannot be read.
     */
    public function guide( string $name , bool $manage = false , ?string $language = null , ?AudienceMember $member = null ) :object
    {
        $guide = $this->guides->get
        ([
            Arango::VALUE => $name ,
            ...self::visible( $manage , $member ) ,
            Arango::QUERY_FIELDS => [ ...$this->guideFields( $manage ) , ...self::TEXT_FIELDS ] ,
        ]) ;

        return $this->illustrated( $this->shown( $guide ?? throw self::notFound() , $manage , $language ) , $name ) ;
    }

    /**
     * Reads the guides, without what they say : by the place of their subject, then by their own.
     *
     * @param bool                $manage   Whether it is for who writes : they find every guide, whatever its state.
     * @param string|null         $language The language asked ; `null` for all of them.
     * @param string|null         $about    The key of a subject, to read its guides alone.
     * @param AudienceMember|null $member   Who reads, among those a guide may be for ; `null` for nobody in particular : what is for
     *                                     everybody. Who writes finds every guide.
     *
     * @return list<object>
     *
     * @throws Throwable When the base cannot be read.
     */
    public function guides( bool $manage = false , ?string $language = null , ?string $about = null , ?AudienceMember $member = null ) :array
    {
        $kept = self::visible( $manage , $member , $about === null ? [] : [ HelpGuide::ABOUT => $about ] ) ;

        $guides = $this->guides->list( [ ...$kept , Arango::QUERY_FIELDS => $this->guideFields( $manage ) ] ) ;

        $this->sort( $guides , Schema::POSITION , $language ) ;

        return array_map( fn( object $guide ) :object => $this->shown( $guide , $manage , $language ) , $guides ) ;
    }

    /**
     * Reads some guides, without what they say : those that are searched, or that a filter keeps, a page of them.
     *
     * Without a search, they come by the place of their subject, then by their own, all of them unless a limit is asked. With one, the
     * best comes first, {@see self::MAX_FOUND} at most, and each guide has `match` ({@see SearchMatcher}), where the words were found :
     * `null` when they are in its title, its sentence or its other words only.
     *
     * A question made only of small words asks nothing yet ({@see SearchQuestion}) : it gives the same as none.
     *
     * **The closest guides.** When no guide has all the words, a reader is offered those that have the most of them : half of the words
     * at least, and {@see self::MAX_CLOSEST} guides at most. {@see HelpPage::$closest} tells it, the total and the facets count these
     * guides alone. Who writes looks for a guide they know : they are offered nothing.
     *
     * | Asked | What it is |
     * |---|---|
     * | `search`           | what somebody typed |
     * | `filter`           | the filters, as the other lists read them |
     * | `sort`             | one of {@see self::SORTS}, or of {@see self::MANAGED_SORTS} ; it wins over the best first |
     * | `limit`, `offset`  | the page ; 0 for no limit |
     * | `facetCounts`      | the facets to count, among the guides that are kept, whatever the page |
     * | `facetCountsLimit` | how many values each one counts |
     *
     * @param array<string, mixed> $asked    What is asked.
     * @param bool                 $manage   Whether it is for who writes : they find every guide, whatever its state, and search the drafts.
     * @param string|null          $language The language asked ; `null` for all of them. The readers then search in the first one of the
     *                                       application.
     * @param AudienceMember|null  $member   Who reads, among those a guide may be for ; `null` for nobody in particular : what is for
     *                                       everybody. Who writes finds every guide.
     *
     * @return HelpPage
     *
     * @throws Error400                                                 When the search is too long, the sort is not known, or the guides
     *                                                                  are not searched here.
     * @throws \oihana\arango\exceptions\RequestValidationException When a filter cannot be read, or is not one of this person.
     * @throws Throwable                                                When the base cannot be read.
     */
    public function page( array $asked = [] , bool $manage = false , ?string $language = null , ?AudienceMember $member = null ) :HelpPage
    {
        $sort     = self::sortOf( $asked[ Arango::SORT ] ?? null , $manage ) ;
        $question = $this->questionOf( $asked[ Arango::SEARCH ] ?? null , $manage , $language ) ;
        $filter   = $asked[ Arango::FILTER ] ?? null ;
        $counted  = $asked[ Arango::FACET_COUNTS ] ?? null ;
        $model    = $manage ? $this->guides : $this->online ;

        if( ( $this->search === null || $model === null ) && !( $question->isEmpty() && empty( $filter ) && empty( $counted ) ) )
        {
            throw new Error400( 'The guides are neither searched nor filtered here.' ) ;
        }

        $model ??= $this->guides ;

        $visible = self::visible( $manage , $member ) ;
        $kept    = [ ...$visible , ...$this->searched( $question , $manage , $language ) , Arango::FILTER => $filter ] ;

        $guides  = $model->list( [ ...$kept , Arango::QUERY_FIELDS => $this->guideFields( $manage ) ] ) ;
        $offered = $guides === [] && !$manage ? $this->closest( $model , $kept , $question ) : [] ;

        if( $offered !== [] )
        {
            $guides = $offered ;
            $kept   = [ ...self::among( $offered , $kept ) , Arango::SEARCH => null ] ;
        }

        if( $question->isEmpty() || $sort !== null )
        {
            $this->sort( $guides , $sort ?? Schema::POSITION , $language ) ;
        }

        $limit = max( 0 , (int) ( $asked[ Arango::LIMIT ] ?? 0 ) ) ;
        $limit = $question->isEmpty() ? $limit : min( $limit === 0 ? self::MAX_FOUND : $limit , self::MAX_FOUND ) ;
        $page  = array_slice( $guides , max( 0 , (int) ( $asked[ Arango::OFFSET ] ?? 0 ) ) , $limit === 0 ? null : $limit ) ;
        $page  = array_map( fn( object $guide ) :object => $this->shown( $guide , $manage , $language ) , $page ) ;

        if( !$question->isEmpty() )
        {
            $this->mark( $page , $question , $model , $visible , $manage , $language ) ;
        }

        return new HelpPage
        (
            guides  : $page ,
            total   : count( $guides ) ,
            facets  : empty( $counted ) ? null : $model->facetCounts
            ([
                ...$kept ,
                Arango::FACET_COUNTS       => $counted ,
                Arango::FACET_COUNTS_LIMIT => $asked[ Arango::FACET_COUNTS_LIMIT ] ?? null ,
            ]) ,
            closest : $offered !== []
        ) ;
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
     * @param string              $name   The short name of the guide.
     * @param string              $media  The key of the media.
     * @param bool                $manage Whether it is for who writes.
     * @param AudienceMember|null $member Who reads, among those a guide may be for ; `null` for nobody in particular.
     *
     * @return bool False also when there is no such guide for this person.
     *
     * @throws Throwable When the base cannot be read.
     */
    public function shows( string $name , string $media , bool $manage = false , ?AudienceMember $member = null ) :bool
    {
        $guide = $this->guides->get
        ([
            Arango::VALUE => $name ,
            ...self::visible( $manage , $member ) ,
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
     * Returns the words of a search that no guide online has all of. The closest guides do not count : they do not answer it.
     *
     * A guide that is for some readers only does, whoever searches : it is written, so there is nothing to write.
     *
     * @param string      $search   What somebody typed.
     * @param string|null $language The language asked ; `null` for the first one of the application.
     *
     * @return list<string> Empty when a guide has them all, when nothing is searched, or when the guides are not searched here.
     *
     * @throws Error400  When the search is too long.
     * @throws Throwable When the base cannot be read.
     */
    public function unanswered( string $search , ?string $language = null ) :array
    {
        $question = $this->questionOf( $search , false , $language ) ;

        if( $question->isEmpty() || $this->search === null || $this->online === null )
        {
            return [] ;
        }

        $found = $this->online->list
        ([
            ...self::where( [ HelpGuide::STATUS => HelpGuideStatus::PUBLISHED ] ) ,
            ...$this->searched( $question , false , $language ) ,
            Arango::LIMIT        => 1 ,
            Arango::QUERY_FIELDS => [ Schema::_KEY => Filter::DEFAULT ] ,
        ]) ;

        return $found === [] ? $question->words : [] ;
    }

    /**
     * Keeps some guides alone.
     *
     * @param list<object>            $guides The guides, with their key.
     * @param array<array-key, mixed> $kept   What is asked of the base, with the conditions of {@see self::where()}.
     *
     * @return array<array-key, mixed>
     */
    private static function among( array $guides , array $kept ) :array
    {
        $binds = [] ;
        $keys  = aqlBind( array_column( $guides , Schema::_KEY ) , $binds , self::BIND . Schema::_KEY ) ;

        return
        [
            ...$kept ,
            Arango::BINDS      => [ ...$kept[ Arango::BINDS ] , ...$binds ] ,
            Arango::CONDITIONS => [ ...$kept[ Arango::CONDITIONS ] , in( key( Schema::_KEY , AQL::DOC ) , $keys ) ] ,
        ] ;
    }

    /**
     * Finds the guides that have the most words of a question, half of them at least, the best one first.
     *
     * @param Documents               $model    The model of the readers.
     * @param array<array-key, mixed> $kept     What is asked of the base, the search among it.
     * @param SearchQuestion          $question What is searched. A question of one word, or of none, has nothing to give up.
     *
     * @return list<object> {@see self::MAX_CLOSEST} at most, empty when no guide has enough words.
     *
     * @throws Throwable When the base cannot be read.
     */
    private function closest( Documents $model , array $kept , SearchQuestion $question ) :array
    {
        $words = count( $question->words ) ;

        for( $least = $words - 1 ; $least > 0 && $least * 2 >= $words ; $least-- )
        {
            $guides = $model->list( [ ...$kept , Arango::SEARCH_WORDS => $least , Arango::QUERY_FIELDS => self::GUIDE_FIELDS ] ) ;

            if( $guides !== [] )
            {
                return array_slice( $guides , 0 , self::MAX_CLOSEST ) ;
            }
        }

        return [] ;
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
        if( !$manage )
        {
            return self::GUIDE_FIELDS ;
        }

        return
        [
            ...self::GUIDE_FIELDS ,
            ...self::MANAGED_FIELDS ,
            ...( $this->audience ? self::AUDIENCE_FIELDS : [] ) ,
            ...( $this->audience && $this->profiles ? self::PROFILE_FIELDS : [] ) ,
            ...$this->draftField() ,
        ] ;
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
     * Gives each guide of a page the place where the words were found.
     *
     * @param list<object>         $guides   The guides, as they are shown.
     * @param SearchQuestion       $question What is searched.
     * @param Documents            $model    The model of this person.
     * @param array<string, mixed> $visible  The conditions of the guides this person finds.
     * @param bool                 $manage   Whether it is for who writes : the words may be in the draft, or in any language.
     * @param string|null          $language The language asked.
     *
     * @return void
     *
     * @throws Throwable When the base cannot be read.
     */
    private function mark( array $guides , SearchQuestion $question , Documents $model , array $visible , bool $manage , ?string $language ) :void
    {
        if( $guides === [] || $this->search === null )
        {
            return ;
        }

        $said = $model->list
        ([
            ...self::among( $guides , $visible ) ,
            Arango::QUERY_FIELDS => [ Schema::_KEY => Filter::DEFAULT , ...self::TEXT_FIELDS , ...( $manage ? [ HelpGuide::DRAFT => Filter::DEFAULT ] : [] ) ] ,
        ]) ;

        $first = $this->search->languageOf( $language ) ;
        $texts = [] ;

        foreach( $said as $guide )
        {
            $online = array_filter( (array) ( $guide->{ Schema::TEXT } ?? [] ) ) ;
            $draft  = $manage ? array_filter( (array) getKeyValue( $guide->{ HelpGuide::DRAFT } ?? [] , Schema::TEXT , [] ) ) : [] ;

            // A reader reads one text ; who writes finds all of them, in the language asked first.
            $read = $manage ? [ $first , ...array_diff( $this->search->languages , [ $first ] ) ] : [ isset( $online[ $first ] ) ? $first : $this->search->languages[ 0 ] ] ;

            foreach( $read as $in )
            {
                foreach( array_filter( [ $online[ $in ] ?? null , $draft[ $in ] ?? null ] ) as $text )
                {
                    $texts[ $guide->{ Schema::_KEY } ][] = [ $in , $text ] ;
                }
            }
        }

        $matches = new SearchMatcher( $model , $this->search->analyzers )->match( $question , $texts ) ;

        foreach( $guides as $guide )
        {
            $match = $matches[ $guide->{ Schema::_KEY } ] ?? null ;

            $guide->{ HelpGuide::MATCH } = $match === null ? null : new HelpGuideMatch
            ([
                HelpGuideMatch::HEADING => $match->heading ,
                HelpGuideMatch::MARKS   => $match->marks ,
                HelpGuideMatch::TEXT    => $match->text ,
            ]) ;
        }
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
     * Reads what somebody searches.
     *
     * @param string|null $search   What they typed.
     * @param bool        $manage   Whether it is somebody who writes : without a language asked, they search in any.
     * @param string|null $language The language asked.
     *
     * @return SearchQuestion
     *
     * @throws Error400 When it is too long.
     */
    private function questionOf( ?string $search , bool $manage , ?string $language ) :SearchQuestion
    {
        $languages = $manage && $language === null ? $this->search?->languages : null ;

        return SearchQuestion::of( $search , $languages ?? [ $this->search?->languageOf( $language ) ?? $this->defaultLanguage ] ) ;
    }

    /**
     * Returns what is asked of the base to search the guides, whatever keeps some of them.
     *
     * @param SearchQuestion $question What is searched.
     * @param bool           $manage   Whether it is for who writes : they search every guide, in any language.
     * @param string|null    $language The language asked.
     *
     * @return array<array-key, mixed>
     */
    private function searched( SearchQuestion $question , bool $manage , ?string $language ) :array
    {
        return
        [
            Arango::LANG   => $manage ? null : $this->search?->languageOf( $language ) ,
            Arango::SEARCH => $question->isEmpty() ? null : implode( Char::SPACE , $question->words ) ,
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

            if( $this->audience )
            {
                $named = fn( mixed $role ) :mixed => is_array( $role ) || is_object( $role ) ? $this->translated( $role , [ Schema::ALTERNATE_NAME ] , $language ) : $role ;

                $guide->{ HelpGuide::RESTRICTED } = ( $guide->{ HelpGuide::RESTRICTED } ?? false ) === true ;
                $guide->{ HelpGuide::ROLES      } = array_map( $named , (array) ( $guide->{ HelpGuide::ROLES } ?? [] ) ) ;
                $guide->{ HelpGuide::USERS      } ??= [] ;

                if( $this->profiles )
                {
                    $guide->{ HelpGuide::PROFILES } ??= [] ;
                }
            }

            $guide->{ HelpGuide::PENDING } = $draft !== null && $guide->{ HelpGuide::STATUS } === HelpGuideStatus::PUBLISHED ;
        }

        return $this->translated( $guide , HelpRegister::CONTENT_FIELDS , $language ) ;
    }

    /**
     * Sorts some guides, as they were read. Their place settles a tie, and what lacks the value comes last.
     *
     * @param list<object> $guides   The guides, sorted in place.
     * @param string       $sort     The field, with `-` before it to turn the order round.
     * @param string|null  $language The language the titles are read in.
     *
     * @return void
     */
    private function sort( array &$guides , string $sort , ?string $language ) :void
    {
        $turned = str_starts_with( $sort , Char::HYPHEN ) ;
        $field  = ltrim( $sort , Char::HYPHEN ) ;

        if( $field === Schema::POSITION )
        {
            usort( $guides , static fn( object $a , object $b ) :int => ( self::placeOf( $a ) <=> self::placeOf( $b ) ) * ( $turned ? -1 : 1 ) ) ;
            return ;
        }

        $language ??= $this->defaultLanguage ;
        $byTitle    = $field === Schema::ALTERNATE_NAME ;
        $collator   = new Collator( $language ) ;
        $compare    = $byTitle ? static fn( string $a , string $b ) :int => (int) $collator->compare( $a , $b ) : strcmp( ... ) ;
        $values     = [] ;

        foreach( $guides as $guide )
        {
            $value = $guide->{ $field } ?? ( $byTitle ? getKeyValue( $guide->{ HelpGuide::DRAFT } ?? [] , $field ) : null ) ; // one never published
            $value = is_string( $value ) ? $value : translate( array_filter( (array) $value ) , $language , $this->defaultLanguage ) ;

            $values[ $guide->{ Schema::_KEY } ] = is_string( $value ) ? $value : null ;
        }

        usort( $guides , static function( object $a , object $b ) use ( $values , $compare , $turned ) :int
        {
            [ $first , $second ] = [ $values[ $a->{ Schema::_KEY } ] , $values[ $b->{ Schema::_KEY } ] ] ;

            $order = $first === null || $second === null
                   ? ( $first === null ) <=> ( $second === null )
                   : $compare( $first , $second ) * ( $turned ? -1 : 1 ) ;

            return $order !== 0 ? $order : self::placeOf( $a ) <=> self::placeOf( $b ) ;
        }) ;
    }

    /**
     * Checks what the guides are sorted by.
     *
     * @param string|null $sort   What is asked.
     * @param bool        $manage Whether it is for who writes.
     *
     * @return string|null `null` when nothing is asked.
     *
     * @throws Error400 When it is not known.
     */
    private static function sortOf( ?string $sort , bool $manage ) :?string
    {
        if( $sort === null || $sort === Char::EMPTY )
        {
            return null ;
        }

        $known = [ ...self::SORTS , ...( $manage ? self::MANAGED_SORTS : [] ) ] ;

        if( !in_array( str_starts_with( $sort , Char::HYPHEN ) ? substr( $sort , 1 ) : $sort , $known , true ) )
        {
            throw new Error400( sprintf( 'The guides are sorted by one of %s.' , implode( ', ' , $known ) ) ) ;
        }

        return $sort ;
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
     * Writes the conditions of the guides somebody finds, for the model : all of them for who writes ; else those that are online and for
     * this person.
     *
     * @param bool                  $manage Whether it is for who writes.
     * @param AudienceMember|null   $member Who reads ; `null` for nobody in particular.
     * @param array<string, string> $asked  The value some fields must have besides.
     *
     * @return array<string, mixed>
     *
     * @throws Throwable When a bind variable is refused.
     */
    private static function visible( bool $manage , ?AudienceMember $member , array $asked = [] ) :array
    {
        if( $manage )
        {
            return self::where( $asked ) ;
        }

        $kept = self::where( [ HelpGuide::STATUS => HelpGuideStatus::PUBLISHED , ...$asked ] ) ;

        $kept[ Arango::CONDITIONS ][] = audienceCondition( $member ?? new AudienceMember() , $kept[ Arango::BINDS ] , self::BIND ) ;

        return $kept ;
    }

    /**
     * Writes the conditions that some fields have a value, for the model.
     *
     * @param array<string, string> $asked The value of each field.
     *
     * @return array{binds: array<string, mixed>, conditions: list<string>}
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
