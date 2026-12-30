<?php

namespace oihana\api\search ;

use Throwable ;

use oihana\api\enums\MarkdownStep ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\db\enums\Logic ;
use oihana\arango\models\Documents ;
use oihana\arango\models\enums\Search ;
use oihana\enums\Char ;

use function oihana\api\helpers\markdown\getMarkdownSteps ;
use function oihana\arango\db\binds\aqlBind ;
use function oihana\arango\db\functions\arrays\first ;
use function oihana\arango\db\functions\arrays\length ;
use function oihana\arango\db\functions\documents\merge ;
use function oihana\arango\db\functions\strings\contains ;
use function oihana\arango\db\functions\strings\levenshtein ;
use function oihana\arango\db\functions\strings\tokens ;
use function oihana\arango\db\functions\toString ;
use function oihana\arango\db\helpers\aqlDocument ;
use function oihana\arango\db\operations\aqlFilter ;
use function oihana\arango\db\operations\aqlFor ;
use function oihana\arango\db\operations\aqlLet ;
use function oihana\arango\db\operations\aqlReturn ;
use function oihana\arango\db\operators\anyIn ;
use function oihana\arango\db\operators\greaterThan ;
use function oihana\arango\db\operators\lessThanOrEqual ;
use function oihana\core\strings\betweenBrackets ;
use function oihana\core\strings\compile ;
use function oihana\core\strings\key ;
use function oihana\core\strings\predicates ;

/**
 * Finds where the words of a question are in some texts in Markdown : the step to open a text at, and a few words around them.
 *
 * ArangoDB finds the documents ; only its paid edition tells where the words are. This class cuts the texts in words, and asks the base
 * which ones answer the question, with the Analyzers of the search : the same stem, a part of the word, or a typo. What is found here
 * is therefore what found the document, as long as its View forgives as much : {@see self::FUZZY}, {@see self::FUZZY_MIN}, and the
 * parts of a word from {@see self::PART_MIN} characters.
 *
 * The step that holds the most words of the question wins, then the one that holds them the most often, then the first.
 *
 * ```php
 * $analyzers = [ 'fr' => [ Search::ANALYZER => 'text_fr' , Search::EXACT => 'words' ] ] ;
 * $question  = SearchQuestion::of( 'Où est le prix ?' , [ 'fr' ] ) ;
 *
 * $matches = new SearchMatcher( $model , $analyzers )->match( $question , [ 'terms' => [ [ 'fr' , '## 1. Le prix…' ] ] ] ) ;
 *
 * $matches[ 'terms' ]->heading ; // '1. Le prix'
 * ```
 *
 * @package oihana\api\search
 * @author  Marc Alcaraz
 */
final readonly class SearchMatcher
{
    /**
     * Creates the matcher.
     *
     * @param Documents                            $model     A model of the base, that its queries go through.
     * @param array<string, array<string, string>> $analyzers The Analyzers of each language : {@see Search::ANALYZER}, that keeps
     *                                                        the stem of the words, and {@see Search::EXACT}, that keeps them whole.
     */
    public function __construct( private Documents $model , private array $analyzers )
    {
    }

    /**
     * How many characters an extract holds, about.
     */
    public const int EXTRACT = 160 ;

    /**
     * How many letters differ, at most, between a word typed and the one it means.
     */
    public const int FUZZY = 1 ;

    /**
     * How many letters a word has, at least, for a typo to be forgiven.
     */
    public const int FUZZY_MIN = 5 ;

    /**
     * How many characters a part of a word has, at least, to find it.
     */
    public const int PART_MIN = 3 ;

    /**
     * What tells that the text goes on.
     */
    private const string MORE = '…' ;

    /**
     * Whether a part of a word is enough to find it.
     */
    private const string PART = 'part' ;

    /**
     * The words of the text of a step.
     */
    private const string PLACES = 'places' ;

    /**
     * The stems of a word.
     */
    private const string STEMS = 'stems' ;

    /**
     * The words of the heading of a step.
     */
    private const string TITLE = 'title' ;

    /**
     * Whether a typo is forgiven in a word.
     */
    private const string TYPO = 'typo' ;

    /**
     * A word without its capitals nor its accents.
     */
    private const string WHOLE = 'whole' ;

    /**
     * A word, as it is typed.
     */
    private const string WORD = 'word' ;

    /**
     * Finds the words of a question in some texts.
     *
     * @param SearchQuestion                                      $question The question.
     * @param array<array-key, list<array{0: string, 1: string}>> $texts    The texts of each document : a language, then the Markdown. When
     *                                                                      two of them are as good, the first one is kept.
     *
     * @return array<array-key, SearchMatch> By document. One whose texts do not hold the words is left out.
     *
     * @throws Throwable When the base cannot be read.
     */
    public function match( SearchQuestion $question , array $texts ) :array
    {
        $documents = [] ;
        $words  = [] ;

        foreach( $texts as $document => $contents )
        {
            foreach( $contents as [ $language , $markdown ] )
            {
                $steps = [] ;

                foreach( getMarkdownSteps( $markdown ) as $step )
                {
                    $title   = self::places( $step[ MarkdownStep::HEADING ] ?? Char::EMPTY ) ;
                    $places  = self::places( $step[ MarkdownStep::TEXT    ] ) ;
                    $steps[] = [ ...$step , self::PLACES => $places , self::TITLE => $title ] ;

                    foreach( [ ...$title , ...$places ] as [ $word ] )
                    {
                        $words[ $language ][ $word ] = true ;
                    }
                }

                $documents[ $document ][] = [ $language , $steps ] ;
            }
        }

        $answers = [] ;

        foreach( $words as $language => $said )
        {
            $answers[ $language ] = $this->answers( $question , (string) $language , array_map( strval( ... ) , array_keys( $said ) ) ) ;
        }

        $matches = [] ;

        foreach( $documents as $document => $contents )
        {
            $match = self::best( $contents , $answers ) ;

            if( $match !== null )
            {
                $matches[ $document ] = $match ;
            }
        }

        return $matches ;
    }

    /**
     * Asks the base which words answer the question.
     *
     * @param SearchQuestion $question The question.
     * @param string       $language The language of the words.
     * @param list<string> $words    The words of the contents, each once.
     *
     * @return array<array-key, list<string>> The words of the question each one answers, by word. The others are left out.
     *
     * @throws Throwable When the base cannot be read.
     */
    private function answers( SearchQuestion $question , string $language , array $words ) :array
    {
        $analyzers = $this->analyzers[ $language ] ;
        $asked     = [] ;

        foreach( $question->words as $word )
        {
            $asked[] =
            [
                self::PART => mb_strlen( $word ) >= self::PART_MIN ,
                self::TYPO => preg_match_all( '~\p{L}~u' , $word ) >= self::FUZZY_MIN && preg_match( '~\p{N}~u' , $word ) !== 1 ,
                self::WORD => $word ,
            ] ;
        }

        $binds = [] ;
        $exact = aqlBind( $analyzers[ Search::EXACT    ] , $binds , Search::EXACT    ) ;
        $stem  = aqlBind( $analyzers[ Search::ANALYZER ] , $binds , Search::ANALYZER ) ;

        $one   = static fn( string $field ) :string => key( $field , 'one' ) ;
        $all   = static fn( string ...$conditions ) :string => (string) predicates( array_values( $conditions ) , Logic::AND , true ) ;
        $read  = static fn( string $word ) :array => // how the search reads a word
        [
            [ self::STEMS , tokens( $word , $stem ) ] ,
            [ self::WHOLE , toString( first( tokens( $word , $exact ) ) ) ] ,
        ] ;

        $query = compile
        ([
            aqlLet( 'question' , compile
            ([
                aqlFor   ( [ AQL::DOC_REF => 'one' , AQL::IN => aqlBind( $asked , $binds , 'asked' ) ] ) ,
                aqlReturn( merge( [ 'one' , aqlDocument( $read( $one( self::WORD ) ) , [ AQL::RAW_KEYS => [ self::STEMS , self::WHOLE ] ] ) ] ) ) ,
            ]) , true ) ,

            aqlFor( [ AQL::DOC_REF => self::WORD , AQL::IN => aqlBind( $words , $binds , 'words' ) ] ) ,

            ...array_map( static fn( array $let ) :string => aqlLet( ...$let ) , $read( self::WORD ) ) ,

            aqlLet( 'answers' , compile
            ([
                aqlFor   ( [ AQL::DOC_REF => 'one' , AQL::IN => 'question' ] ) ,
                aqlFilter
                (
                    [
                        anyIn( self::STEMS , $one( self::STEMS ) ) ,
                        $all( $one( self::PART ) , contains( toString( self::WHOLE ) , $one( self::WHOLE ) ) ) , // alone, the name would be a text
                        $all( $one( self::TYPO ) , lessThanOrEqual( levenshtein( self::WHOLE , $one( self::WHOLE ) ) , self::FUZZY ) ) ,
                    ] ,
                    Logic::OR
                ) ,
                aqlReturn( $one( self::WORD ) ) ,
            ]) , true ) ,

            aqlFilter( greaterThan( length( 'answers' ) , 0 ) ) ,
            aqlReturn( betweenBrackets( compile( [ self::WORD , 'answers' ] , Char::COMMA ) ) ) ,
        ]) ;

        return array_column( $this->model->getResult( $query , $binds , raw : true ) ?? [] , 1 , 0 ) ;
    }

    /**
     * Chooses the step to open a document at.
     *
     * @param list<array{0: string, 1: list<array<string, mixed>>}> $contents The texts of the document, cut in steps.
     * @param array<array-key, array<array-key, list<string>>>      $answers  The words of the question each word answers, by language.
     *
     * @return SearchMatch|null `null` when none holds a word of the question.
     */
    private static function best( array $contents , array $answers ) :?SearchMatch
    {
        $best  = null ;
        $score = [ 0 , 0 ] ;

        foreach( $contents as [ $language , $steps ] )
        {
            foreach( $steps as $step )
            {
                $marks = self::marks( $step[ self::PLACES ] , $answers[ $language ] ?? [] ) ;
                $worth =
                [
                    self::variety( [ ...self::marks( $step[ self::TITLE ] , $answers[ $language ] ?? [] ) , ...$marks ] ) ,
                    count( $marks ) ,
                ] ;

                if( $worth > $score )
                {
                    $score = $worth ;
                    $best  = [ $step[ MarkdownStep::HEADING ] , $step[ MarkdownStep::TEXT ] , $marks ] ;
                }
            }
        }

        return $best === null ? null : self::extract( ...$best ) ;
    }

    /**
     * Cuts a few words around those that were found.
     *
     * @param string|null                                  $heading The heading of the step.
     * @param string                                       $text    What the step says.
     * @param list<array{0: int, 1: int, 2: list<string>}> $marks   The words found in it.
     *
     * @return SearchMatch
     */
    private static function extract( ?string $heading , string $text , array $marks ) :SearchMatch
    {
        $inside = [] ;

        // Of the words that fit together, those that answer the most words of the question, then the most of them, then the first.
        foreach( $marks as $index => [ $start ] )
        {
            $fit = [ $marks[ $index ] ] ;

            for( $next = $index + 1 ; isset( $marks[ $next ] ) && $marks[ $next ][ 1 ] <= $start + self::EXTRACT ; $next++ )
            {
                $fit[] = $marks[ $next ] ;
            }

            if( [ self::variety( $fit ) , count( $fit ) ] > [ self::variety( $inside ) , count( $inside ) ] )
            {
                $inside = $fit ;
            }
        }

        $length = mb_strlen( $text ) ;
        $first  = $inside[ 0 ][ 0 ] ?? 0 ;
        $last   = $inside[ count( $inside ) - 1 ][ 1 ] ?? 0 ;

        // The room left is shared on both sides. No word is cut, and no word found is left out.
        $from = max( 0 , min( $first - intdiv( max( 0 , self::EXTRACT - $last + $first ) , 2 ) , $length - self::EXTRACT ) ) ;
        $to   = min( $length , max( $last , $from + self::EXTRACT ) ) ;

        while( $from > 0 && $from < $first && mb_substr( $text , $from - 1 , 1 ) !== Char::SPACE )
        {
            $from++ ;
        }

        while( $to < $length && $to > $last && mb_substr( $text , $to , 1 ) !== Char::SPACE )
        {
            $to-- ;
        }

        $before  = $from > 0 ? self::MORE . Char::SPACE : Char::EMPTY ;
        $extract = mb_substr( $text , $from , $to - $from ) ;
        $places  = [] ;

        foreach( $marks as [ $start , $end ] )
        {
            if( $start >= $from && $end <= $to )
            {
                $places[] =
                [
                    self::units( $before . mb_substr( $extract , 0 , $start - $from ) ) ,
                    self::units( $before . mb_substr( $extract , 0 , $end   - $from ) ) ,
                ] ;
            }
        }

        return new SearchMatch
        (
            heading : $heading ,
            text    : $before . $extract . ( $to < $length ? Char::SPACE . self::MORE : Char::EMPTY ) ,
            marks   : $places ,
        ) ;
    }

    /**
     * Keeps the words of a text that answer the question.
     *
     * @param list<array{0: string, 1: int, 2: int}> $places  The words of the text.
     * @param array<array-key, list<string>>         $answers The words of the question each word answers.
     *
     * @return list<array{0: int, 1: int, 2: list<string>}> Where each one starts and ends, and the words of the question it answers.
     */
    private static function marks( array $places , array $answers ) :array
    {
        $marks = [] ;

        foreach( $places as [ $word , $start , $end ] )
        {
            if( isset( $answers[ $word ] ) )
            {
                $marks[] = [ $start , $end , $answers[ $word ] ] ;
            }
        }

        return $marks ;
    }

    /**
     * Returns the words of a text, in small letters, with where each one starts and ends, in characters.
     *
     * @param string $text The text.
     *
     * @return list<array{0: string, 1: int, 2: int}>
     */
    private static function places( string $text ) :array
    {
        preg_match_all( SearchQuestion::WORD , $text , $found , PREG_OFFSET_CAPTURE ) ;

        $places = [] ;
        $at     = 0 ; // in characters
        $byte   = 0 ;

        foreach( $found[ 0 ] as [ $word , $offset ] )
        {
            $start    = $at + mb_strlen( substr( $text , $byte , $offset - $byte ) ) ;
            $at       = $start + mb_strlen( $word ) ;
            $byte     = $offset + strlen( $word ) ;
            $places[] = [ mb_strtolower( $word ) , $start , $at ] ;
        }

        return $places ;
    }

    /**
     * Returns how long a text is in UTF-16 units, as JavaScript counts : a character out of the basic plane, an emoji for instance,
     * counts for two.
     *
     * @param string $text The text.
     *
     * @return int
     */
    private static function units( string $text ) :int
    {
        return intdiv( strlen( mb_convert_encoding( $text , 'UTF-16LE' , 'UTF-8' ) ) , 2 ) ;
    }

    /**
     * Counts the words of the question that some words answer, each once.
     *
     * @param list<array{0: int, 1: int, 2: list<string>}> $marks The words found.
     *
     * @return int
     */
    private static function variety( array $marks ) :int
    {
        $asked = [] ;

        foreach( $marks as [ , , $words ] )
        {
            $asked += array_flip( $words ) ;
        }

        return count( $asked ) ;
    }
}
