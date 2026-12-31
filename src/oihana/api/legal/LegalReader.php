<?php

namespace oihana\api\legal ;

use DateTimeImmutable ;
use Throwable ;

use oihana\api\audience\AudienceMember ;
use oihana\api\audience\AudienceRegister ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;
use oihana\arango\models\Documents ;
use oihana\exceptions\http\Error404 ;

use org\schema\constants\Schema ;

use xyz\oihana\schema\enumerations\LegalDocumentStatus ;
use xyz\oihana\schema\legal\LegalAgreement ;
use xyz\oihana\schema\legal\LegalDocument ;
use xyz\oihana\schema\legal\LegalDocumentVersion ;

use function oihana\arango\db\binds\aqlBind ;
use function oihana\arango\db\operators\equal ;
use function oihana\arango\db\operators\in ;
use function oihana\controllers\helpers\translate ;
use function oihana\core\strings\key ;

/**
 * Reads the texts people read or accept, for their readers and for those who write them.
 *
 * **A reader** sees the texts that are for them, for one of their roles or for everybody, with the version in force, and those it
 * replaced. A text that is not for them is not found, no more than one that is retired or that has no version in force. Nothing tells
 * that a version is being written, waits for its date or was cancelled, nor who wrote one.
 *
 * **Who writes** sees everything : no reader is then told, `null`.
 *
 * A text is read in the language asked, or in the first one of the application when it is not translated : `inLanguage` tells
 * which languages a version has. Without a language, each text is given in all of them.
 *
 * **Who answered** to a version finds it again, even once it was cancelled or its text retired : {@see self::answers()}. They are
 * told that it was, neither why nor by whom.
 *
 * What a version says is long : it is read with one version, never in a list. A list is searched in it all the same :
 * {@see self::documents()}.
 *
 * ```php
 * $reader = new LegalReader( $documents , $versions , 'fr' ) ;
 *
 * $member = fn() => new AudienceMember( '4242' , [ '12' ] ) ;
 *
 * $reader->documents( $member , 'en' ) ;                             // the texts in force for the account 4242 and the role 12
 * $reader->documents( null , search : 'retention' ) ;                // those that speak of it, for who writes them
 * $reader->document ( 'personal-data' , fn() => [ '12' ] , 'en' ) ;  // one of them, with what it says
 * $reader->document ( 'personal-data' , null ) ;                     // the same, for who writes it
 * ```
 *
 * The models give the names of the accounts when they spread {@see \oihana\api\helpers\legal\legalAccountJoins()}.
 *
 * @package oihana\api\legal
 * @author  Marc Alcaraz
 */
class LegalReader
{
    /**
     * Creates the reader.
     *
     * @param Documents                         $documents       The model of the texts : {@see LegalDocument}.
     * @param Documents                         $versions        The model of their versions : {@see LegalDocumentVersion}.
     * @param string                            $defaultLanguage The language read when the one asked is missing.
     * @param callable():DateTimeImmutable|null $clock           Returns the current date ; `null` to read the one of the system.
     */
    public function __construct
    (
        protected readonly Documents $documents ,
        protected readonly Documents $versions ,
        protected readonly string    $defaultLanguage ,
        ?callable                    $clock = null
    )
    {
        $this->clock = $clock ;
    }

    /**
     * What everybody reads of a text.
     */
    public const array DOCUMENT_FIELDS =
    [
        LegalDocument::AGREEMENT_TYPE => Filter::DEFAULT ,
        LegalDocument::COLOR          => Filter::DEFAULT ,
        Schema::_KEY                  => Filter::DEFAULT ,
        Schema::ADDITIONAL_TYPE       => Filter::DEFAULT ,
        Schema::ALTERNATE_NAME        => Filter::DEFAULT ,
        Schema::DESCRIPTION           => Filter::DEFAULT ,
        Schema::NAME                  => Filter::DEFAULT ,
    ] ;

    /**
     * What is read of a text to know whether it is for a reader, who does not see it.
     */
    public const array HIDDEN_DOCUMENT_FIELDS =
    [
        LegalDocument::RESTRICTED => Filter::DEFAULT ,
        LegalDocument::RETIRED_AT => Filter::DEFAULT ,
        LegalDocument::ROLES      => Filter::DEFAULT ,
        LegalDocument::USERS      => Filter::DEFAULT ,
    ] ;

    /**
     * What is read of a version to know whether a reader sees it, who is not told.
     */
    public const array HIDDEN_VERSION_FIELDS =
    [
        LegalDocumentVersion::CANCELLED_AT => Filter::DEFAULT ,
    ] ;

    /**
     * What those who write read of a text besides. The roles are given by their keys, and the people by their names : one whose account
     * is gone is not shown.
     */
    public const array MANAGED_DOCUMENT_FIELDS =
    [
        LegalDocument::RESTRICTED => Filter::DEFAULT ,
        LegalDocument::RETIRED_AT => Filter::DEFAULT ,
        LegalDocument::RETIRED_BY => Filter::JOIN    ,
        LegalDocument::ROLES      => Filter::DEFAULT ,
        LegalDocument::USERS      => Filter::JOINS   ,
        Schema::CREATED           => Filter::DEFAULT ,
        Schema::MODIFIED          => Filter::DEFAULT ,
    ] ;

    /**
     * What those who write read of a version besides. The date of a draft is given as it is stored : it is sent back to publish it.
     */
    public const array MANAGED_VERSION_FIELDS =
    [
        LegalDocumentVersion::CANCELLED_AT     => Filter::DEFAULT ,
        LegalDocumentVersion::CANCELLED_BY     => Filter::JOIN    ,
        LegalDocumentVersion::CANCELLED_REASON => Filter::DEFAULT ,
        LegalDocumentVersion::PUBLISHED_BY     => Filter::JOIN    ,
        Schema::AUTHOR                         => Filter::JOIN    ,
        Schema::CREATED                        => Filter::DEFAULT ,
        Schema::MODIFIED                       => Filter::DEFAULT ,
    ] ;

    /**
     * What everybody reads of a version, what it says aside.
     */
    public const array VERSION_FIELDS =
    [
        LegalDocumentVersion::CHANGE_SUMMARY     => Filter::DEFAULT ,
        LegalDocumentVersion::DEADLINE           => Filter::DEFAULT ,
        LegalDocumentVersion::FULL_READ_REQUIRED => Filter::DEFAULT ,
        LegalDocumentVersion::REVIEW_REQUIRED    => Filter::DEFAULT ,
        LegalDocumentVersion::SHA256             => Filter::DEFAULT ,
        LegalDocumentVersion::STRATEGY           => Filter::DEFAULT ,
        LegalDocumentVersion::VALID_FROM         => Filter::DEFAULT ,
        LegalDocumentVersion::VALID_THROUGH      => Filter::DEFAULT ,
        Schema::_KEY                             => Filter::DEFAULT ,
        Schema::DATE_PUBLISHED                   => Filter::DEFAULT ,
        Schema::HEADLINE                         => Filter::DEFAULT ,
        Schema::IN_LANGUAGE                      => Filter::DEFAULT ,
        Schema::IS_PART_OF                       => Filter::DEFAULT ,
        Schema::VERSION                          => Filter::DEFAULT ,
    ] ;

    /**
     * The bind variable of the keys a search is made in.
     */
    private const string BIND_KEYS = 'legalKeys' ;

    /**
     * The bind variable of the name of a text.
     */
    private const string BIND_NAME = 'legalName' ;

    /**
     * The fields of a text that hold a text by language.
     */
    private const array DOCUMENT_TEXTS = [ Schema::ALTERNATE_NAME , Schema::DESCRIPTION ] ;

    /**
     * The fields of a version that hold a text by language, what it says aside.
     */
    private const array VERSION_TEXTS = [ LegalDocumentVersion::CHANGE_SUMMARY , Schema::HEADLINE ] ;

    /**
     * The injected clock, if any.
     *
     * @var callable():DateTimeImmutable|null
     */
    private $clock ;

    /**
     * Completes an answer with the text and the version it is about, with what the version says, in the language it was shown in.
     *
     * @param object $agreement The answer, as it is stored : a {@see LegalAgreement}. It is left as it was.
     *
     * @return object
     *
     * @throws Throwable When the base cannot be read.
     */
    public function answer( object $agreement ) :object
    {
        $language = $agreement->{ LegalAgreement::IN_LANGUAGE } ?? null ;
        $answer   = $this->answers( [ $agreement ] , $language )[ 0 ] ;

        if( is_object( $answer->{ LegalAgreement::OBJECT } ) )
        {
            $this->tell( $answer->{ LegalAgreement::OBJECT } , $language ) ;
        }

        return $answer ;
    }

    /**
     * Completes some answers with the text and the version each one is about, without what the versions say.
     *
     * @param list<object> $agreements The answers, as they are stored : {@see LegalAgreement}. They are left as they were.
     * @param string|null  $language   The language asked ; `null` for all of them.
     *
     * @return list<object> The answers, in the same order. A text or a version that is not found stays a key.
     *
     * @throws Throwable When the base cannot be read.
     */
    public function answers( array $agreements , ?string $language = null ) :array
    {
        if( $agreements === [] )
        {
            return [] ;
        }

        $answers   = [] ;
        $documents = [] ;
        $reader    = static fn() :AudienceMember => new AudienceMember() ; // a reader, whoever they are
        $versions  = $this->versionsByText( $reader ) ;

        foreach( $this->documents->list( [ Arango::QUERY_FIELDS => self::documentFields( $reader ) ] ) as $document )
        {
            $documents[ $document->{ Schema::_KEY } ] = $document ;
        }

        foreach( $agreements as $agreement )
        {
            $answer   = clone $agreement ;
            $name     = $agreement->{ LegalAgreement::DOCUMENT } ;
            $document = $documents[ $name ] ?? null ;
            $version  = array_find
            (
                $versions[ $name ] ?? [] ,
                static fn( object $version ) :bool => $version->{ Schema::_KEY } === $agreement->{ LegalAgreement::OBJECT }
            ) ;

            if( $document !== null )
            {
                $answer->{ LegalAgreement::DOCUMENT } = $this->answered( $document , $language ) ;
            }

            if( $version !== null )
            {
                $timeline = $this->timeline( $versions[ $name ] ) ;

                $answer->{ LegalAgreement::OBJECT } = $this->shown( $version , $timeline , $reader , $language ) ;
            }

            $answers[] = $answer ;
        }

        return $answers ;
    }

    /**
     * Reads who a text is for, and its versions as they stand today. It is for those who follow the text.
     *
     * @param string $name The short name of the text.
     *
     * @return LegalAudience
     *
     * @throws Error404  When there is no such text.
     * @throws Throwable When the base cannot be read.
     */
    public function audience( string $name ) :LegalAudience
    {
        $document = $this->documents->get( [ Arango::VALUE => $name , Arango::QUERY_FIELDS => self::HIDDEN_DOCUMENT_FIELDS ] )
                 ?? throw self::notFound() ;

        $versions = $this->versionsOf( $name , static fn() :AudienceMember => new AudienceMember() ) ;

        return new LegalAudience
        (
            name       : $name ,
            roles      : array_values( $document->{ LegalDocument::ROLES } ?? [] ) ,
            retired    : ( $document->{ LegalDocument::RETIRED_AT } ?? null ) !== null ,
            timeline   : $this->timeline( $versions ) ,
            users      : array_values( $document->{ LegalDocument::USERS } ?? [] ) ,
            restricted : AudienceRegister::isRestricted( $document ) ,
        ) ;
    }

    /**
     * Reads a text, with what its version in force says.
     *
     * @param string                         $name     The short name of the text.
     * @param callable():AudienceMember|null $member   Returns who reads ; `null` for who writes.
     * @param string|null                    $language The language asked ; `null` for all of them.
     *
     * @return object
     *
     * @throws Error404  When there is no such text for this reader.
     * @throws Throwable When the base cannot be read.
     */
    public function document( string $name , ?callable $member , ?string $language = null ) :object
    {
        $found    = $this->find( $name , $member ) ;
        $versions = $this->versionsOf( $name , $member ) ;
        $document = $this->described( $found , $versions , $this->timeline( $versions ) , $member , $language ) ;

        if( $document === null )
        {
            throw self::notFound() ;
        }

        if( $document->{ LegalDocument::CURRENT_VERSION } !== null )
        {
            $this->tell( $document->{ LegalDocument::CURRENT_VERSION } , $language ) ;
        }

        return $document ;
    }

    /**
     * Reads the texts, by their names, with their versions but not what they say.
     *
     * A search keeps the texts that hold it, or that have a version that does. It reads the versions the text is shown with, and
     * no other : a reader is told nothing of a draft, nor of a version to come. Each model tells the fields it is made in, by
     * `AQL::SEARCHABLE`, and how. A model that tells none finds nothing ; when none of the two does, the search is ignored.
     *
     * @param callable():AudienceMember|null               $member   Returns who reads ; `null` for who writes.
     * @param string|null                                  $language The language asked ; `null` for all of them.
     * @param callable( object , LegalTimeline ):void|null $complete Completes each text that is shown, from its versions.
     * @param string|null                                  $search   The words searched ; `null` or blank for every text.
     *
     * @return list<object>
     *
     * @throws Throwable When the base cannot be read.
     */
    public function documents
    (
        ?callable $member ,
        ?string   $language = null ,
        ?callable $complete = null ,
        ?string   $search   = null
    )
    :array
    {
        $documents = [] ;
        $versions  = $this->versionsByText( $member ) ;

        foreach( $this->documents->list( [ Arango::QUERY_FIELDS => self::documentFields( $member ) ] ) as $document )
        {
            if( self::isFor( $document , $member ) )
            {
                $name     = $document->{ Schema::_KEY } ;
                $timeline = $this->timeline( $versions[ $name ] ?? [] ) ;
                $shown    = $this->described( $document , $versions[ $name ] ?? [] , $timeline , $member , $language ) ;

                if( $shown !== null && $complete !== null )
                {
                    $complete( $shown , $timeline ) ;
                }

                $documents[ $name ] = $shown ;
            }
        }

        ksort( $documents ) ;

        return $this->searched( array_values( array_filter( $documents ) ) , $search ) ;
    }

    /**
     * Reads the draft of a text, with what it says. It is for those who write only.
     *
     * @param string      $name     The short name of the text.
     * @param string|null $language The language asked ; `null` for all of them.
     *
     * @return object
     *
     * @throws Error404  When there is no such text, or when it has no draft.
     * @throws Throwable When the base cannot be read.
     */
    public function draft( string $name , ?string $language = null ) :object
    {
        $versions = $this->versionsOf( $name , null ) ;
        $draft    = self::draftOf( $versions ) ?? throw self::notFound() ;

        return $this->tell( $this->shown( $draft , $this->timeline( $versions ) , null , $language ) , $language ) ;
    }

    /**
     * Reads a version of a text, with what it says.
     *
     * @param string                         $name     The short name of the text.
     * @param int                            $number   The number of the version.
     * @param callable():AudienceMember|null $member   Returns who reads ; `null` for who writes.
     * @param string|null                    $language The language asked ; `null` for all of them.
     *
     * @return object
     *
     * @throws Error404  When there is no such version for this reader.
     * @throws Throwable When the base cannot be read.
     */
    public function version( string $name , int $number , ?callable $member , ?string $language = null ) :object
    {
        foreach( $this->versions( $name , $member , $language ) as $version )
        {
            if( $version->{ Schema::VERSION } === $number )
            {
                return $this->tell( $version , $language ) ;
            }
        }

        throw self::notFound() ;
    }

    /**
     * Reads the versions of a text, the last one first, without what they say.
     *
     * A reader sees the one in force and those it replaced ; who writes sees also the one to come and those cancelled. The draft is
     * not a version yet : {@see self::draft()}.
     *
     * @param string                         $name     The short name of the text.
     * @param callable():AudienceMember|null $member   Returns who reads ; `null` for who writes.
     * @param string|null                    $language The language asked ; `null` for all of them.
     *
     * @return list<object>
     *
     * @throws Error404  When there is no such text for this reader.
     * @throws Throwable When the base cannot be read.
     */
    public function versions( string $name , ?callable $member , ?string $language = null ) :array
    {
        $this->find( $name , $member ) ;

        $versions = $this->versionsOf( $name , $member ) ;
        $timeline = $this->timeline( $versions ) ;

        if( $member !== null && $timeline->current() === null )
        {
            throw self::notFound() ;
        }

        $shown = [] ;

        foreach( $versions as $version )
        {
            $status = $timeline->statusOf( $version ) ;
            $hidden = $status === LegalDocumentStatus::CANCELLED || $version === $timeline->upcoming() ;

            if( $status !== LegalDocumentStatus::DRAFT && ( $member === null || !$hidden ) )
            {
                $shown[ $version->{ Schema::VERSION } ] = $this->shown( $version , $timeline , $member , $language ) ;
            }
        }

        krsort( $shown ) ;

        return array_values( $shown ) ;
    }

    /**
     * Returns a text as it is shown to who answered to one of its versions : it may be retired since.
     *
     * @param object      $document The text, as it is stored. It is left as it was.
     * @param string|null $language The language asked.
     *
     * @return object
     */
    private function answered( object $document , ?string $language ) :object
    {
        $shown = clone $document ;

        if( $document->{ LegalDocument::RETIRED_AT } !== null )
        {
            $shown->{ Schema::CREATIVE_WORK_STATUS } = LegalDocumentStatus::RETIRED ;
        }

        return self::without( $this->translated( $shown , self::DOCUMENT_TEXTS , $language ) , self::HIDDEN_DOCUMENT_FIELDS ) ;
    }

    /**
     * Completes a text with its versions.
     *
     * @param object                         $document The text, as it is stored.
     * @param list<object>                   $versions Its versions, as they are stored.
     * @param LegalTimeline                  $timeline The same, today.
     * @param callable():AudienceMember|null $member   Returns who reads ; `null` for who writes.
     * @param string|null                    $language The language asked.
     *
     * @return object|null The text, or `null` when a reader has nothing to read in it.
     *
     * @throws Throwable When a date of a version cannot be read.
     */
    private function described
    (
        object        $document ,
        array         $versions ,
        LegalTimeline $timeline ,
        ?callable     $member ,
        ?string       $language
    )
    :?object
    {
        $current = $timeline->current() ;

        if( $member !== null && $current === null )
        {
            return null ;
        }

        $show = fn( ?object $version ) :?object => $version === null
              ? null
              : $this->shown( $version , $timeline , $member , $language ) ;

        $document->{ LegalDocument::CURRENT_VERSION } = $show( $current ) ;

        $this->translated( $document , self::DOCUMENT_TEXTS , $language ) ;

        if( $member !== null )
        {
            return self::without( $document , self::HIDDEN_DOCUMENT_FIELDS ) ;
        }

        $document->{ LegalDocument::DRAFT }            = $show( self::draftOf( $versions ) ) ;
        $document->{ LegalDocument::RESTRICTED }       = AudienceRegister::isRestricted( $document ) ; // an older text has its roles alone
        $document->{ LegalDocument::UPCOMING_VERSION } = $show( $timeline->upcoming() ) ;
        $document->{ LegalDocument::USERS }          ??= [] ;

        if( $document->{ LegalDocument::RETIRED_AT } !== null )
        {
            $document->{ Schema::CREATIVE_WORK_STATUS } = LegalDocumentStatus::RETIRED ;
        }

        return $document ;
    }

    /**
     * Returns what is read of a text in the base.
     *
     * @param callable():AudienceMember|null $member Returns who reads ; `null` for who writes.
     *
     * @return array<string, string>
     */
    private static function documentFields( ?callable $member ) :array
    {
        $besides = $member === null ? self::MANAGED_DOCUMENT_FIELDS : self::HIDDEN_DOCUMENT_FIELDS ;

        return [ ...self::DOCUMENT_FIELDS , ...$besides ] ;
    }

    /**
     * Returns the draft among the versions of a text.
     *
     * @param list<object> $versions The versions.
     *
     * @return object|null
     */
    private static function draftOf( array $versions ) :?object
    {
        return array_find( $versions , static fn( object $version ) :bool => $version->{ Schema::VERSION } === null ) ;
    }

    /**
     * Reads a text that is for a reader.
     *
     * @param string                         $name   The short name of the text.
     * @param callable():AudienceMember|null $member Returns who reads ; `null` for who writes.
     *
     * @return object
     *
     * @throws Error404  When there is no such text for this reader.
     * @throws Throwable When the base cannot be read.
     */
    private function find( string $name , ?callable $member ) :object
    {
        $document = $this->documents->get( [ Arango::VALUE => $name , Arango::QUERY_FIELDS => self::documentFields( $member ) ] ) ;

        return $document !== null && self::isFor( $document , $member ) ? $document : throw self::notFound() ;
    }

    /**
     * Returns the keys, among some, of what holds a search.
     *
     * @param Documents    $model  The model of the texts, or the one of the versions.
     * @param list<string> $keys   The keys the search is made in.
     * @param string       $search The words searched.
     *
     * @return list<string>
     *
     * @throws Throwable When the base cannot be read.
     */
    private static function holding( Documents $model , array $keys , string $search ) :array
    {
        $binds = [] ;
        $among = in( key( Schema::_KEY , AQL::DOC ) , aqlBind( $keys , $binds , self::BIND_KEYS ) ) ;

        return array_column( $model->list
        ([
            Arango::BINDS        => $binds ,
            Arango::CONDITIONS   => [ $among ] ,
            Arango::QUERY_FIELDS => [ Schema::_KEY => Filter::DEFAULT ] ,
            Arango::SEARCH       => $search ,
        ]) , Schema::_KEY ) ;
    }

    /**
     * Whether a text is for a reader : it is used, and for everybody, for one of their roles or for them.
     *
     * @param object                         $document The text.
     * @param callable():AudienceMember|null $member   Returns who reads, asked only when the text is not for everybody ; `null`
     *                                                 for who writes, who reads every text.
     *
     * @return bool
     */
    private static function isFor( object $document , ?callable $member ) :bool
    {
        if( $member === null )
        {
            return true ;
        }

        if( $document->{ LegalDocument::RETIRED_AT } !== null )
        {
            return false ;
        }

        return !AudienceRegister::isRestricted( $document ) || $member()->isNamedBy( $document ) ;
    }

    /**
     * Says that a reader finds nothing. It never tells why.
     *
     * @return Error404
     */
    private static function notFound() :Error404
    {
        return new Error404( 'Not found' ) ;
    }

    /**
     * Keeps the texts that hold a search, or that are shown with a version that does.
     *
     * @param list<object> $documents The texts, as they are shown.
     * @param string|null  $search    The words searched.
     *
     * @return list<object>
     *
     * @throws Throwable When the base cannot be read.
     */
    private function searched( array $documents , ?string $search ) :array
    {
        $inDocuments = self::searches( $this->documents , $search ) ;
        $inVersions  = self::searches( $this->versions  , $search ) ;

        if( !$inDocuments && !$inVersions )
        {
            return $documents ;
        }

        $versionsOf = static fn( object $document ) :array => array_column( array_filter
        ([
            $document->{ LegalDocument::CURRENT_VERSION } ,
            $document->{ LegalDocument::DRAFT }            ?? null ,
            $document->{ LegalDocument::UPCOMING_VERSION } ?? null ,
        ]) , Schema::_KEY ) ;

        $shown    = array_merge( ...array_map( $versionsOf , $documents ) ) ;
        $names    = $inDocuments ? self::holding( $this->documents , array_column( $documents , Schema::_KEY ) , $search ) : [] ;
        $versions = $inVersions  ? self::holding( $this->versions  , $shown                                    , $search ) : [] ;

        return array_values( array_filter
        (
            $documents ,
            static fn( object $document ) :bool => in_array( $document->{ Schema::_KEY } , $names , true )
                                                || array_intersect( $versionsOf( $document ) , $versions ) !== []
        )) ;
    }

    /**
     * Whether a model searches something : without words, or without a field to search in, it would give everything.
     *
     * @param Documents   $model  The model.
     * @param string|null $search The words searched.
     *
     * @return bool
     *
     * @throws Throwable When the words cannot be bound.
     */
    private static function searches( Documents $model , ?string $search ) :bool
    {
        $binds = [] ;

        return $model->prepareSearch( $search , $binds ) !== null ;
    }

    /**
     * Returns a version as it is shown. One published before `fullReadRequired` existed does not hold it : it is `false`.
     *
     * @param object                         $version  The version, as it is stored. It is left as it was.
     * @param LegalTimeline                  $timeline The versions of its text.
     * @param callable():AudienceMember|null $member   Returns who reads ; `null` for who writes.
     * @param string|null                    $language The language asked.
     *
     * @return object
     *
     * @throws Throwable When a date of a version cannot be read.
     */
    private function shown( object $version , LegalTimeline $timeline , ?callable $member , ?string $language ) :object
    {
        $shown = clone $version ;

        $shown->{ LegalDocumentVersion::FULL_READ_REQUIRED } = $version->{ LegalDocumentVersion::FULL_READ_REQUIRED } ?? false ;
        $shown->{ LegalDocumentVersion::VALID_THROUGH }      = $timeline->endOf( $version ) ;
        $shown->{ Schema::CREATIVE_WORK_STATUS }             = $timeline->statusOf( $version ) ;

        $this->translated( $shown , self::VERSION_TEXTS , $language ) ;

        return $member === null ? $shown : self::without( $shown , self::HIDDEN_VERSION_FIELDS ) ;
    }

    /**
     * Adds what a version says.
     *
     * @param object      $version  The version, as it is shown.
     * @param string|null $language The language asked.
     *
     * @return object
     *
     * @throws Throwable When the base cannot be read.
     */
    private function tell( object $version , ?string $language ) :object
    {
        $stored = $this->versions->get
        ([
            Arango::VALUE        => $version->{ Schema::_KEY } ,
            Arango::QUERY_FIELDS => [ Schema::TEXT => Filter::DEFAULT ] ,
        ]) ;

        $version->{ Schema::TEXT } = $stored->{ Schema::TEXT } ?? null ;

        return $this->translated( $version , [ Schema::TEXT ] , $language ) ;
    }

    /**
     * Returns the timeline of the versions of a text, today.
     *
     * @param list<object> $versions The versions.
     *
     * @return LegalTimeline
     *
     * @throws Throwable When a date of a version cannot be read.
     */
    private function timeline( array $versions ) :LegalTimeline
    {
        return new LegalTimeline( $versions , $this->clock === null ? new DateTimeImmutable() : ( $this->clock )() ) ;
    }

    /**
     * Gives some fields in the language asked, or in the first one of the application.
     *
     * @param object       $thing    The text, or the version.
     * @param list<string> $fields   The fields that hold a text by language.
     * @param string|null  $language The language asked ; `null` leaves them in all of them.
     *
     * @return object The same.
     */
    private function translated( object $thing , array $fields , ?string $language ) :object
    {
        foreach( $language === null ? [] : $fields as $field )
        {
            $texts = $thing->{ $field } ?? null ;

            if( is_array( $texts ) || is_object( $texts ) )
            {
                $thing->{ $field } = translate( array_filter( (array) $texts ) , $language , $this->defaultLanguage ) ;
            }
        }

        return $thing ;
    }

    /**
     * Returns what is read of a version in the base.
     *
     * @param callable():AudienceMember|null $member Returns who reads ; `null` for who writes.
     *
     * @return array<string, string>
     */
    private static function versionFields( ?callable $member ) :array
    {
        $besides = $member === null ? self::MANAGED_VERSION_FIELDS : self::HIDDEN_VERSION_FIELDS ;

        return [ ...self::VERSION_FIELDS , ...$besides ] ;
    }

    /**
     * Reads the versions of every text.
     *
     * @param callable():AudienceMember|null $member Returns who reads ; `null` for who writes.
     *
     * @return array<string, list<object>> The versions, by the short name of their text.
     *
     * @throws Throwable When the base cannot be read.
     */
    private function versionsByText( ?callable $member ) :array
    {
        $versions = [] ;

        foreach( $this->versions->list( [ Arango::QUERY_FIELDS => self::versionFields( $member ) ] ) as $version )
        {
            $versions[ $version->{ Schema::IS_PART_OF } ][] = $version ;
        }

        return $versions ;
    }

    /**
     * Reads the versions of a text.
     *
     * @param string                         $name   The short name of the text.
     * @param callable():AudienceMember|null $member Returns who reads ; `null` for who writes.
     *
     * @return list<object>
     *
     * @throws Throwable When the base cannot be read.
     */
    private function versionsOf( string $name , ?callable $member ) :array
    {
        $binds    = [] ;
        $isPartOf = equal( key( Schema::IS_PART_OF , AQL::DOC ) , aqlBind( $name , $binds , self::BIND_NAME ) ) ;

        return $this->versions->list
        ([
            Arango::CONDITIONS   => [ $isPartOf ] ,
            Arango::BINDS        => $binds ,
            Arango::QUERY_FIELDS => self::versionFields( $member ) ,
        ]) ;
    }

    /**
     * Takes away what a reader does not see.
     *
     * @param object                $thing  The text, or the version.
     * @param array<string, string> $fields The fields, by name.
     *
     * @return object The same.
     */
    private static function without( object $thing , array $fields ) :object
    {
        foreach( array_keys( $fields ) as $field )
        {
            unset( $thing->{ $field } ) ;
        }

        return $thing ;
    }
}
