<?php

namespace oihana\api\help ;

use Closure ;
use InvalidArgumentException ;

use oihana\api\enums\MarkdownStep ;
use oihana\api\search\SearchMatcher ;
use oihana\api\search\SearchQuestion ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\db\enums\Logic ;
use oihana\arango\exceptions\RequestValidationException ;
use oihana\arango\models\enums\Facet ;
use oihana\arango\models\enums\filters\FilterComparator ;
use oihana\arango\models\enums\filters\FilterParam ;
use oihana\arango\models\enums\filters\FilterType ;
use oihana\arango\models\enums\Search ;
use oihana\enums\Char ;

use org\schema\constants\Schema ;

use xyz\oihana\schema\enumerations\HelpGuideStatus ;
use xyz\oihana\schema\help\HelpGuide ;

use function oihana\api\helpers\markdown\getMarkdownSteps ;
use function oihana\arango\db\helpers\aqlString ;
use function oihana\arango\db\operators\equal ;
use function oihana\arango\db\operators\logicalNot ;
use function oihana\arango\db\operators\notEqual ;
use function oihana\core\strings\betweenParentheses ;
use function oihana\core\strings\key ;
use function oihana\core\strings\predicates ;
use function oihana\medias\helpers\mediaFilterOperator ;

/**
 * How the help guides are searched : what is kept of each one to be searched, and where the base looks.
 *
 * **What is searched is what is shown.** The content of a guide is Markdown : searched as it is, the word `quote` would find a guide
 * that only holds the address `#create-quote`. Each guide therefore keeps, beside its content, the text its readers see, by language.
 * {@see HelpRegister} writes it with the content, in the same write.
 *
 * | Kept in | What it holds | Who searches it |
 * |---|---|---|
 * | `searchOnline`    | what is online ; nothing once the guide is taken offline | its readers |
 * | `searchPublished` | the last content published, online or not                 | those who write |
 * | `searchDraft`     | the draft                                                | those who write |
 *
 * **A draft never reaches a reader** : they do not search the same View as those who write, and theirs holds `searchOnline` alone. A
 * filter on what they do not see, the state of a guide or its buttons for instance, is refused. They may ask whether a guide is for some
 * readers only, among those they read : it is not told to whom.
 *
 * A reader searches one language. A guide that is not translated in it is searched in the first language of the application, the one
 * they will read. Who writes searches them all.
 *
 * ```php
 * $search = new HelpSearch
 * (
 *     analyzers :
 *     [
 *         'fr' => [ Search::ANALYZER => 'text_fr' , Search::EXACT => 'words'    ] , // the first language of the application
 *         'en' => [ Search::ANALYZER => 'text_en' , Search::EXACT => 'words_en' ] ,
 *     ] ,
 *     parts : 'autocomplete'
 * ) ;
 *
 * $readers = new Documents( $container , [ AQL::COLLECTION => 'help_guides' , …$search->model( 'help_guides_online' ) ] ) ;
 * $writers = new Documents( $container , [ AQL::COLLECTION => 'help_guides' , …$search->model( 'help_guides_all' , manage : true ) ] ) ;
 * ```
 *
 * A guide written before the search was set is found once it is written, or published, again.
 *
 * @package oihana\api\help
 * @author  Marc Alcaraz
 */
class HelpSearch
{
    /**
     * Creates the search.
     *
     * @param array<string, array<string, string>> $analyzers The Analyzers of each language, the first one of the application first :
     *                                                        {@see Search::ANALYZER}, that keeps the stem of the words, and
     *                                                        {@see Search::EXACT}, that keeps them whole.
     * @param string                               $parts     The Analyzer of the parts of a word : its trigrams, without capitals nor
     *                                                        accents.
     *
     * @throws InvalidArgumentException When an Analyzer is missing.
     */
    public function __construct
    (
        public readonly array   $analyzers ,
        private readonly string $parts
    )
    {
        $names = [ $parts ] ;

        foreach( $analyzers as $byRole )
        {
            array_push( $names , $byRole[ Search::ANALYZER ] ?? Char::EMPTY , $byRole[ Search::EXACT ] ?? Char::EMPTY ) ;
        }

        if( $analyzers === [] || in_array( Char::EMPTY , $names , true ) )
        {
            throw new InvalidArgumentException( 'The search of the guides needs the Analyzers of a language at least, and the one of the parts of a word.' ) ;
        }

        $this->languages = array_keys( $analyzers ) ;
    }

    /**
     * The field that keeps the text of the draft.
     */
    public const string DRAFT = 'searchDraft' ;

    /**
     * The field that keeps the text that is online.
     */
    public const string ONLINE = 'searchOnline' ;

    /**
     * The field that keeps the last text published, online or not.
     */
    public const string PUBLISHED = 'searchPublished' ;

    /**
     * What each part of a guide weighs. The headings and the text are those of its steps.
     */
    public const array WEIGHTS =
    [
        Schema::ALTERNATE_NAME => 5 ,
        Schema::KEYWORDS       => 4 ,
        Schema::DESCRIPTION    => 3 ,
        MarkdownStep::HEADING  => 3 ,
        MarkdownStep::TEXT     => 1 ,
    ] ;

    /**
     * Under it, in {@see self::ONLINE}, the text read in the languages a guide is not translated in.
     */
    private const string FALLBACK = 'fallback' ;

    /**
     * The languages that are searched, the first one of the application first.
     *
     * @var non-empty-list<string>
     */
    public readonly array $languages ;

    /**
     * Returns what a draft keeps to be searched.
     *
     * @param array<string, mixed>|null $said What it says, by field then by language ; `null` when there is no draft any more.
     *
     * @return array<string, mixed>
     */
    public function drafted( ?array $said ) :array
    {
        return [ self::DRAFT => $said === null ? null : $this->texts( $said ) ] ;
    }

    /**
     * Returns the language a reader searches in : the one asked, or the first one of the application.
     *
     * @param string|null $language The language asked.
     *
     * @return string
     */
    public function languageOf( ?string $language ) :string
    {
        return in_array( $language , $this->languages , true ) ? $language : $this->languages[ 0 ] ;
    }

    /**
     * Returns the options of a model that searches the guides, to spread among its own : its View, its filters, its facets, and what
     * settles a tie.
     *
     * @param string $view   The name of the View. The two models need one each.
     * @param bool   $manage Whether it is for who writes : it searches the drafts too, and filters on the state.
     *
     * @return array<string, mixed>
     */
    public function model( string $view , bool $manage = false ) :array
    {
        return
        [
            AQL::FACETS        => self::facets( $manage ) ,
            AQL::FILTERS       => self::filters( $manage ) ,
            AQL::SORT_TIEBREAK => Schema::_KEY , // two guides as good keep their order from one page to the next
            AQL::SORTABLE      => [ Schema::_KEY ] ,
            AQL::VIEW          =>
            [
                Search::ACROSS    => true ,
                Search::ANALYZER  => $this->analyzers[ $this->languages[ 0 ] ][ Search::ANALYZER ] ,
                Search::FIELDS    => $manage ? $this->managedFields() : $this->readFields() ,
                Search::FUZZY     => SearchMatcher::FUZZY ,
                Search::FUZZY_MIN => SearchMatcher::FUZZY_MIN ,
                Search::NAME      => $view ,
                Search::OPERATOR  => Logic::AND ,
                Search::PHRASE    => true ,
            ] ,
        ] ;
    }

    /**
     * Returns what a content that is online keeps to be searched.
     *
     * @param array<string, mixed> $said What it says, by field then by language.
     *
     * @return array<string, mixed>
     */
    public function published( array $said ) :array
    {
        $texts    = $this->texts( $said ) ;
        $first    = $texts[ $this->languages[ 0 ] ] ?? null ;
        $missing  = $first === null ? [] : array_diff( $this->languages , array_keys( $texts ) ) ;
        $fallback = array_fill_keys( $missing , $first ) ;

        return
        [
            self::ONLINE    => $fallback === [] ? $texts : [ ...$texts , self::FALLBACK => $fallback ] ,
            self::PUBLISHED => $texts ,
        ] ;
    }

    /**
     * Returns what a guide that is taken offline keeps to be searched by its readers : nothing.
     *
     * @return array<string, null>
     */
    public function withdrawn() :array
    {
        return [ self::ONLINE => null ] ;
    }

    /**
     * Returns the facets of the guides.
     *
     * @param bool $manage Whether they are for who writes.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function facets( bool $manage ) :array
    {
        $facets =
        [
            HelpGuide::ABOUT  => [ Facet::TYPE => Facet::FIELD ] ,
            HelpGuide::PLACES => [ Facet::TYPE => Facet::IN    ] ,
        ] ;

        return !$manage ? $facets :
        [
            ...$facets ,
            HelpGuide::BUTTONS  => [ Facet::TYPE => Facet::IN    ] ,
            HelpGuide::PENDING  =>
            [
                Facet::TYPE       => Facet::FIELD ,
                Facet::OP         => FilterComparator::EQ ,
                Facet::EXPRESSION => static fn( array &$binds , string $docRef ) :string => self::pending( $docRef ) ,
            ] ,
            HelpGuide::OUTDATED => [ Facet::TYPE => Facet::IN    ] ,
            HelpGuide::STATUS   => [ Facet::TYPE => Facet::FIELD ] ,
            Schema::IN_LANGUAGE => [ Facet::TYPE => Facet::IN    ] ,
        ] ;
    }

    /**
     * Returns how some texts are searched.
     *
     * @param string      $path     Where they are.
     * @param string      $language Their language.
     * @param string|null $only     The language a reader has to ask for, to search them ; `null` for any.
     *
     * @return array<string, array<string, mixed>>
     */
    private function fields( string $path , string $language , ?string $only = null ) :array
    {
        $analyzers = $this->analyzers[ $language ] ;
        $fields    = [] ;

        foreach( self::WEIGHTS as $field => $weight )
        {
            $fields[ key( $field , $path ) ] =
            [
                Search::ANALYZER       => $analyzers[ Search::ANALYZER ] ,
                Search::BOOST          => $weight ,
                Search::EXACT          => $analyzers[ Search::EXACT ] ,
                Search::FUZZY_ANALYZER => $analyzers[ Search::EXACT ] ,
                Search::NGRAM          => [ Search::ANALYZER => $this->parts , Search::THRESHOLD => 1 ] ,
                ...( $only === null ? [] : [ Search::LANG => $only ] ) ,
            ] ;
        }

        return $fields ;
    }

    /**
     * Returns the filters of the guides.
     *
     * @param bool $manage Whether they are for who writes.
     *
     * @return array<string, mixed>
     */
    private static function filters( bool $manage ) :array
    {
        $filters =
        [
            HelpGuide::ABOUT      => FilterType::STRING ,
            HelpGuide::PLACES     => FilterType::ARRAY  ,
            HelpGuide::RESTRICTED => self::flagFilter( HelpGuide::RESTRICTED , self::restricted( ... ) ) ,
        ] ;

        return !$manage ? $filters :
        [
            ...$filters ,
            HelpGuide::BUTTONS     => FilterType::ARRAY  ,
            HelpGuide::MODIFIED_BY => FilterType::STRING ,
            HelpGuide::OUTDATED    => FilterType::ARRAY  ,
            HelpGuide::PENDING     => self::flagFilter( HelpGuide::PENDING , self::pending( ... ) ) ,
            HelpGuide::STATUS      => FilterType::STRING ,
            Schema::IN_LANGUAGE    => FilterType::ARRAY  ,
            Schema::MODIFIED       => FilterType::DATE   ,
        ] ;
    }

    /**
     * Returns the filter on what is true or false of a guide : `{"key":"pending","val":true}`.
     *
     * A guide that does not hold the field is found with `false`.
     *
     * @param string                  $field      The name of the filter.
     * @param Closure(string): string $expression Writes the expression that is true or false, from the name of the guide in the query.
     *
     * @return Closure
     */
    private static function flagFilter( string $field , Closure $expression ) :Closure
    {
        return static function( array $init , array &$binds , string $docRef ) use ( $field , $expression ) :string
        {
            $operator = mediaFilterOperator( $field , $init ) ;
            $value    = $init[ FilterParam::VAL ] ?? null ;

            if( !is_bool( $value ) || !in_array( $operator , [ FilterComparator::EQ , FilterComparator::NE ] , true ) )
            {
                throw new RequestValidationException( sprintf( 'The filter "%s" expects true or false, with eq or ne.' , $field ) ) ;
            }

            $flag = $expression( $docRef ) ;

            return $value === ( $operator === FilterComparator::EQ ) ? $flag : logicalNot( $flag ) ;
        } ;
    }

    /**
     * Returns what those who write search : every language of what was published, and of the drafts.
     *
     * @return array<string, array<string, mixed>>
     */
    private function managedFields() :array
    {
        $fields = [] ;

        foreach( $this->languages as $language )
        {
            $fields +=
            [
                ...$this->fields( key( $language , self::PUBLISHED ) , $language ) ,
                ...$this->fields( key( $language , self::DRAFT     ) , $language ) ,
            ] ;
        }

        return $fields ;
    }

    /**
     * Returns the expression that tells whether a guide that is online is being corrected.
     *
     * @param string $docRef The name of the guide in the query.
     *
     * @return string
     */
    private static function pending( string $docRef ) :string
    {
        return betweenParentheses( (string) predicates
        ([
            notEqual( key( HelpGuide::DRAFT  , $docRef ) , AQL::NULL ) ,
            equal   ( key( HelpGuide::STATUS , $docRef ) , aqlString( HelpGuideStatus::PUBLISHED ) ) ,
        ] , Logic::AND ) , trim : false ) ;
    }

    /**
     * Returns what the readers search : what is online, in the language they read it.
     *
     * @return array<string, array<string, mixed>>
     */
    private function readFields() :array
    {
        $first  = $this->languages[ 0 ] ;
        $fields = [] ;

        foreach( $this->languages as $language )
        {
            $fields += $this->fields( key( $language , self::ONLINE ) , $language , $language ) ;

            if( $language !== $first )
            {
                $fields += $this->fields( key( $language , key( self::FALLBACK , self::ONLINE ) ) , $first , $language ) ;
            }
        }

        return $fields ;
    }

    /**
     * Returns the expression that tells whether a guide is for some readers only.
     *
     * @param string $docRef The name of the guide in the query.
     *
     * @return string
     */
    private static function restricted( string $docRef ) :string
    {
        return betweenParentheses( equal( key( HelpGuide::RESTRICTED , $docRef ) , 'true' ) , trim : false ) ;
    }

    /**
     * Returns the text a content shows, by language then by field. A language that says nothing is left out.
     *
     * @param array<string, mixed> $said What it says, by field then by language.
     *
     * @return array<string, array<string, string>>
     */
    private function texts( array $said ) :array
    {
        $texts = [] ;

        foreach( $this->languages as $language )
        {
            $in = static fn( string $field ) :array => array_filter // a text, or a list of words
            (
                (array) ( ( (array) ( $said[ $field ] ?? [] ) )[ $language ] ?? [] ) ,
                is_string( ... )
            ) ;

            $steps = getMarkdownSteps( implode( $in( Schema::TEXT ) ) ) ;

            $shown = array_map
            (
                static fn( array $parts ) :string => implode( Char::SPACE , SearchQuestion::wordsOf( implode( Char::SPACE , $parts ) ) ) ,
                [
                    Schema::ALTERNATE_NAME => $in( Schema::ALTERNATE_NAME ) ,
                    Schema::DESCRIPTION    => $in( Schema::DESCRIPTION    ) ,
                    Schema::KEYWORDS       => $in( Schema::KEYWORDS       ) ,
                    MarkdownStep::HEADING  => array_column( $steps , MarkdownStep::HEADING ) ,
                    MarkdownStep::TEXT     => array_column( $steps , MarkdownStep::TEXT    ) ,
                ]
            ) ;

            $shown = array_filter( $shown , static fn( string $text ) :bool => $text !== Char::EMPTY ) ;

            if( $shown !== [] )
            {
                $texts[ $language ] = $shown ;
            }
        }

        return $texts ;
    }
}
