<?php

namespace oihana\api\legal ;

use DateTimeImmutable ;
use DateTimeZone ;
use Throwable ;

use oihana\api\audience\AudienceRegister ;
use oihana\api\enums\ApiReason ;
use oihana\api\exceptions\InvalidFieldsException ;
use oihana\api\exceptions\LegalInvalidException ;
use oihana\api\exceptions\LegalRefusedException ;
use oihana\arango\clients\exceptions\ArangoException ;
use oihana\arango\clients\exceptions\ConflictException ;
use oihana\arango\clients\exceptions\enums\ErrorCode ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\db\options\InsertOptions ;
use oihana\arango\db\options\UpdateOptions ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;
use oihana\arango\models\Documents ;
use oihana\core\date\Timezone ;
use oihana\enums\Char ;
use oihana\exceptions\http\Error404 ;

use org\iso\Iso8601Format ;
use org\schema\constants\Schema ;

use xyz\oihana\schema\constants\LegalStrategy ;
use xyz\oihana\schema\legal\LegalDocument ;
use xyz\oihana\schema\legal\LegalDocumentVersion ;

use function oihana\api\helpers\legal\legalFingerprint ;
use function oihana\arango\db\binds\aqlBind ;
use function oihana\arango\db\operators\equal ;
use function oihana\core\date\parseDateTime ;
use function oihana\core\strings\key ;

/**
 * The register of the texts people read or accept : it creates them, writes their draft, publishes it, cancels a version, and
 * retires a text.
 *
 * It keeps the rules that hold whoever writes :
 *
 * - **a published version is neither changed nor removed**. A mistake is corrected by the next version, or by cancelling this
 *   one ;
 * - a text has one draft at most. It starts as a copy of the version in force ;
 * - a draft is written, published or given up by who read it : each one receives the `modified` of the draft that was shown, and is
 *   refused when somebody changed it since ;
 * - one version at most waits for its date ;
 * - a number is never given twice, even once its version is cancelled ;
 * - a text that was published is retired, never removed.
 *
 * Two people who publish at once do not both succeed, nor does a request sent twice : the first one takes the draft, and the
 * second one no longer finds the one it read. The writes wait for one another.
 *
 * It does not look at the shape of what it receives — the length of a title, the Markdown of a text, the languages : the routes
 * do. It checks what a version needs to be published, which a draft may still lack.
 *
 * ```php
 * $register = new LegalRegister( $documents , $versions , [ 'fr' , 'en' ] ) ;
 *
 * $register->create( 'personal-data' , [ LegalDocument::AGREEMENT_TYPE => LegalAgreementType::READ ] ) ;
 * $register->write( 'personal-data' , [ Schema::HEADLINE => [ 'fr' => 'Vos données' ] , … ] , null , $userKey ) ; // begins the draft
 * $register->write( 'personal-data' , [ Schema::TEXT => [ 'fr' => '…' ] ] , $draft->modified , $userKey ) ;
 *
 * $register->publish( 'personal-data' , $draft->modified , $userKey ) ;                      // 1, in force now
 * $register->publish( 'personal-data' , $draft->modified , $userKey , '2030-03-16' ) ;       // 2, in force on the 16th of March
 * $register->cancel ( 'personal-data' , 2 , 'A period is wrong' , $userKey ) ;               // the version 1 is in force again
 * ```
 *
 * @package oihana\api\legal
 * @author  Marc Alcaraz
 */
class LegalRegister
{
    /**
     * Creates the register.
     *
     * @param Documents                         $documents The model of the texts : {@see LegalDocument}.
     * @param Documents                         $versions  The model of their versions : {@see LegalDocumentVersion}.
     * @param list<string>                      $languages The languages of the application. A version needs the first one only.
     * @param callable():DateTimeImmutable|null $clock     Returns the current date ; `null` to read the one of the system.
     * @param AudienceRegister|null             $audience  Who the texts are for ; `null` when they name roles only, that nothing checks.
     */
    public function __construct
    (
        protected readonly Documents       $documents ,
        protected readonly Documents       $versions ,
        protected readonly array           $languages ,
        ?callable                          $clock = null ,
        private readonly ?AudienceRegister $audience = null
    )
    {
        $this->clock = $clock ;
    }

    /**
     * Who a text is for.
     */
    public const array AUDIENCE_FIELDS = [ LegalDocument::ROLES , LegalDocument::USERS ] ;

    /**
     * What the caller tells of a text, besides who it is for. Its name is told once, when it is created.
     */
    public const array DOCUMENT_FIELDS =
    [
        LegalDocument::AGREEMENT_TYPE ,
        LegalDocument::COLOR          ,
        Schema::ADDITIONAL_TYPE       ,
        Schema::ALTERNATE_NAME        ,
        Schema::DESCRIPTION           ,
    ] ;

    /**
     * What the caller tells of a draft. The rest is told when it is published, or never.
     */
    public const array DRAFT_FIELDS =
    [
        LegalDocumentVersion::CHANGE_SUMMARY     ,
        LegalDocumentVersion::DEADLINE           ,
        LegalDocumentVersion::FULL_READ_REQUIRED ,
        LegalDocumentVersion::REVIEW_REQUIRED    ,
        LegalDocumentVersion::STRATEGY           ,
        Schema::HEADLINE                         ,
        Schema::TEXT                             ,
    ] ;

    /**
     * The end of the key of a draft, where the one of a version has its number.
     */
    public const string DRAFT_KEY = 'draft' ;

    /**
     * The bind variable of the value a condition compares with.
     */
    private const string BIND_VALUE = 'legalValue' ;

    /**
     * What is read of a text, as it is stored.
     */
    private const array STORED_DOCUMENT =
    [
        LegalDocument::AGREEMENT_TYPE => Filter::DEFAULT ,
        LegalDocument::RETIRED_AT     => Filter::DEFAULT ,
        LegalDocument::ROLES          => Filter::DEFAULT ,
        LegalDocument::USERS          => Filter::DEFAULT ,
        Schema::_KEY                  => Filter::DEFAULT ,
    ] ;

    /**
     * What is read of a version, as it is stored.
     */
    private const array STORED_VERSION =
    [
        LegalDocumentVersion::CANCELLED_AT       => Filter::DEFAULT ,
        LegalDocumentVersion::CHANGE_SUMMARY     => Filter::DEFAULT ,
        LegalDocumentVersion::DEADLINE           => Filter::DEFAULT ,
        LegalDocumentVersion::FULL_READ_REQUIRED => Filter::DEFAULT ,
        LegalDocumentVersion::REVIEW_REQUIRED    => Filter::DEFAULT ,
        LegalDocumentVersion::STRATEGY           => Filter::DEFAULT ,
        LegalDocumentVersion::VALID_FROM         => Filter::DEFAULT ,
        LegalDocumentVersion::VALID_THROUGH      => Filter::DEFAULT ,
        Schema::_KEY                             => Filter::DEFAULT ,
        Schema::AUTHOR                           => Filter::DEFAULT ,
        Schema::DATE_PUBLISHED                   => Filter::DEFAULT ,
        Schema::HEADLINE                         => Filter::DEFAULT ,
        Schema::MODIFIED                         => Filter::DEFAULT ,
        Schema::TEXT                             => Filter::DEFAULT ,
        Schema::VERSION                          => Filter::DEFAULT ,
    ] ;

    /**
     * The injected clock, if any.
     *
     * @var callable():DateTimeImmutable|null
     */
    private $clock ;

    /**
     * Cancels a version published by mistake. The one before is in force again, if there is one.
     *
     * @param string      $name   The short name of the text.
     * @param int         $number The number of the version : the one in force, or the one to come.
     * @param string      $reason Why, for those who read the history later.
     * @param string|null $by     The key of the user who cancels it.
     *
     * @return void
     *
     * @throws Error404              When there is no such text, or no such version.
     * @throws LegalInvalidException When no reason is given.
     * @throws LegalRefusedException When the text is retired, or when the version is neither in force nor to come.
     * @throws Throwable             When the base cannot be read or written.
     */
    public function cancel( string $name , int $number , string $reason , ?string $by ) :void
    {
        $this->used( $name ) ;

        $versions = $this->versionsOf( $name ) ;
        $now      = $this->now() ;

        if( !array_key_exists( $number , $versions ) )
        {
            throw new Error404( 'Not found' ) ;
        }

        if( trim( $reason ) === '' )
        {
            throw new LegalInvalidException
            ([
                LegalDocumentVersion::CANCELLED_REASON => self::required( LegalDocumentVersion::CANCELLED_REASON ) ,
            ]) ;
        }

        $timeline = new LegalTimeline( $versions , $now ) ;

        if( !in_array( $versions[ $number ] , [ $timeline->current() , $timeline->upcoming() ] , true ) )
        {
            throw new LegalRefusedException( ApiReason::LEGAL_VERSION_NOT_CANCELLABLE ) ;
        }

        $patch =
        [
            LegalDocumentVersion::CANCELLED_AT     => $this->written( $now ) ,
            LegalDocumentVersion::CANCELLED_BY     => $by ,
            LegalDocumentVersion::CANCELLED_REASON => trim( $reason ) ,
        ] ;

        // The condition is asked again when it is written : two people who cancel at once do not both give their reason.
        $key       = $this->versionKey( $name , $number ) ;
        $cancelled = $this->patch( $this->versions , $key , $patch , LegalDocumentVersion::CANCELLED_AT ) ;

        if( $cancelled === null )
        {
            throw new LegalRefusedException( ApiReason::LEGAL_VERSION_NOT_CANCELLABLE ) ;
        }
    }

    /**
     * Changes what is told of a text, whatever its version. Who it is for changes at once, and what they answered stays.
     *
     * @param string               $name   The short name of the text.
     * @param array<string, mixed> $fields What changes, among {@see self::DOCUMENT_FIELDS} and {@see self::AUDIENCE_FIELDS} ; the rest
     *                                     is left out.
     *
     * @return void
     *
     * @throws Error404               When there is no such text.
     * @throws InvalidFieldsException When a role or a person is not known, or when the roles come alone and the text names people.
     * @throws LegalRefusedException  When the text is retired, or when what it asks would change once it was published.
     * @throws Throwable              When the base cannot be read or written.
     */
    public function change( string $name , array $fields ) :void
    {
        $document = $this->used( $name ) ;
        $patch    = [ ...self::only( $fields , self::DOCUMENT_FIELDS ) , ...$this->audienceOf( $fields , $document ) ] ;

        if( $patch === [] )
        {
            return ;
        }

        $asked = $document->{ LegalDocument::AGREEMENT_TYPE } ?? null ;

        if( ( $patch[ LegalDocument::AGREEMENT_TYPE ] ?? $asked ) !== $asked && $this->wasPublished( $this->versionsOf( $name ) ) )
        {
            throw new LegalRefusedException( ApiReason::LEGAL_DOCUMENT_PUBLISHED ) ;
        }

        $this->patch( $this->documents , $name , $patch ) ;
    }

    /**
     * Creates a text. It has no version yet : its draft is written next.
     *
     * @param string               $name   Its short name, which never changes.
     * @param array<string, mixed> $fields What is told of it, among {@see self::DOCUMENT_FIELDS} and {@see self::AUDIENCE_FIELDS} ; the
     *                                     rest is left out. It is for everybody when nothing tells who it is for.
     *
     * @return void
     *
     * @throws InvalidFieldsException When a role or a person is not known.
     * @throws LegalRefusedException  When a text already has this name.
     * @throws Throwable              When the base cannot be read or written.
     */
    public function create( string $name , array $fields ) :void
    {
        $document =
        [
            ...self::only( $fields , self::DOCUMENT_FIELDS ) ,
            ...$this->audienceOf( $fields ) ,
            Schema::_KEY => $name ,
            Schema::NAME => $name ,
        ] ;

        if( !$this->insert( $this->documents , $document ) )
        {
            throw new LegalRefusedException( ApiReason::LEGAL_DOCUMENT_EXISTS ) ;
        }
    }

    /**
     * Removes the draft of a text. Its versions stay.
     *
     * @param string      $name     The short name of the text.
     * @param string|null $modified The `modified` of the draft, as it was shown to the person who gives it up.
     *
     * @return void
     *
     * @throws Error404              When there is no such text, or when it has no draft.
     * @throws LegalRefusedException When the text is retired, or when the draft is not the one that was shown.
     * @throws Throwable             When the base cannot be read or written.
     */
    public function discard( string $name , ?string $modified ) :void
    {
        $this->used( $name ) ;

        if( !$this->forgetDraft( $name , $modified ) )
        {
            throw array_key_exists( self::DRAFT_KEY , $this->versionsOf( $name ) )
                ? new LegalRefusedException( ApiReason::LEGAL_DRAFT_CHANGED )
                : new Error404( 'Not found' ) ;
        }
    }

    /**
     * Publishes the draft of a text : it becomes a version, which is never changed again.
     *
     * A language is published when its title, its content and, from the second version on, what changes are all written. The first
     * language of the application is needed, the others are not : but one that is begun has to be finished.
     *
     * @param string      $name     The short name of the text.
     * @param string      $modified The `modified` of the draft, as it was shown to the person who publishes it.
     * @param string|null $by       The key of the user who publishes it.
     * @param string|null $from     The date it comes into force ; `null` for now.
     * @param string|null $through  The date it ends ; `null` when none is known.
     *
     * @return int The number of the version.
     *
     * @throws Error404              When there is no such text.
     * @throws LegalInvalidException When the draft is not complete, or when a date does not suit.
     * @throws LegalRefusedException When the text is retired, when a version already waits for its date, when there is no draft, or
     *                               when it is not the one that was shown.
     * @throws Throwable             When the base cannot be read or written.
     */
    public function publish( string $name , string $modified , ?string $by , ?string $from = null , ?string $through = null ) :int
    {
        $this->used( $name ) ;

        $versions = $this->versionsOf( $name ) ;
        $now      = $this->now() ;

        if( new LegalTimeline( $versions , $now )->upcoming() !== null )
        {
            throw new LegalRefusedException( ApiReason::LEGAL_VERSION_UPCOMING ) ;
        }

        $draft = $versions[ self::DRAFT_KEY ] ?? throw new LegalRefusedException( ApiReason::LEGAL_DRAFT_MISSING ) ;

        if( ( $draft->{ Schema::MODIFIED } ?? null ) !== $modified )
        {
            throw new LegalRefusedException( ApiReason::LEGAL_DRAFT_CHANGED ) ;
        }

        $key     = $this->versionKey( $name , self::DRAFT_KEY ) ;
        $number  = max( [ 0 , ...array_filter( array_keys( $versions ) , is_int( ... ) ) ] ) + 1 ;
        $version = $this->versionFrom( $draft , $number , $now , $from , $through ) ;
        $sha256  = legalFingerprint( $name , $number , $version[ Schema::HEADLINE ] , $version[ Schema::TEXT ] ) ;

        // Takes the draft : its date changes, so the same request sent twice finds another draft than the one it read.
        $taken = $this->patch( $this->versions , $key , [] , Schema::MODIFIED , $modified ) ;

        if( $taken === null )
        {
            throw new LegalRefusedException( ApiReason::LEGAL_DRAFT_CHANGED ) ;
        }

        $published = $this->insert( $this->versions ,
        [
            ...$version ,
            LegalDocumentVersion::PUBLISHED_BY => $by ,
            LegalDocumentVersion::SHA256       => $sha256 ,
            Schema::_KEY                       => $this->versionKey( $name , $number ) ,
            Schema::AUTHOR                     => $draft->{ Schema::AUTHOR } ?? null ,
            Schema::DATE_PUBLISHED             => $this->written( $now ) ,
            Schema::IS_PART_OF                 => $name ,
            Schema::VERSION                    => $number ,
        ]) ;

        if( !$published )
        {
            throw new LegalRefusedException( ApiReason::LEGAL_DRAFT_CHANGED ) ; // another draft was published at the same moment
        }

        $this->forgetDraft( $name , (string) $taken->{ Schema::MODIFIED } ) ;

        return $number ;
    }

    /**
     * Removes a text that was never published, with its draft.
     *
     * @param string $name The short name of the text.
     *
     * @return void
     *
     * @throws Error404              When there is no such text.
     * @throws LegalRefusedException When the text was published, even if every version was cancelled : it is retired instead.
     * @throws Throwable             When the base cannot be read or written.
     */
    public function remove( string $name ) :void
    {
        $this->read( $name ) ;

        if( $this->wasPublished( $this->versionsOf( $name ) ) )
        {
            throw new LegalRefusedException( ApiReason::LEGAL_DOCUMENT_PUBLISHED ) ;
        }

        $this->versions ->delete( [ Arango::VALUE => $this->versionKey( $name , self::DRAFT_KEY ) ] ) ;
        $this->documents->delete( [ Arango::VALUE => $name ] ) ;
    }

    /**
     * Puts a retired text back in use, as it was. Nothing changes when it is not retired.
     *
     * @param string $name The short name of the text.
     *
     * @return void
     *
     * @throws Error404  When there is no such text.
     * @throws Throwable When the base cannot be read or written.
     */
    public function restore( string $name ) :void
    {
        if( self::isRetired( $this->read( $name ) ) )
        {
            $this->patch( $this->documents , $name , [ LegalDocument::RETIRED_AT => null , LegalDocument::RETIRED_BY => null ] ) ;
        }
    }

    /**
     * Retires a text : it asks nothing of anybody any more. Its versions are kept.
     *
     * @param string      $name The short name of the text.
     * @param string|null $by   The key of the user who retires it.
     *
     * @return void
     *
     * @throws Error404              When there is no such text.
     * @throws LegalRefusedException When it is already retired.
     * @throws Throwable             When the base cannot be read or written.
     */
    public function retire( string $name , ?string $by ) :void
    {
        $this->used( $name ) ;

        $this->patch( $this->documents , $name ,
        [
            LegalDocument::RETIRED_AT => $this->written( $this->now() ) ,
            LegalDocument::RETIRED_BY => $by ,
        ]) ;
    }

    /**
     * Writes the draft of a text : creates it, or changes what is told.
     *
     * Who writes tells which draft they read. When somebody changed it since, or began one meanwhile, nothing is written : what the
     * second person sends would bring back what the first one corrected.
     *
     * A new draft starts with the title, the content and the strategy of the version to come, or else of the one in force, and
     * with whether it has to be read in full : what was just published is not lost by the next one. When there is neither, it
     * starts with those of the last one published, so that a version cancelled for a mistake is corrected, not written again.
     * What changes, the date limit and whether to read again are told anew each time.
     *
     * A text by language replaces the former one whole : a language left out is no longer there.
     *
     * @param string               $name     The short name of the text.
     * @param array<string, mixed> $fields   What is told, among {@see self::DRAFT_FIELDS} ; the rest is left out.
     * @param string|null          $modified The `modified` of the draft, as it was shown to the person who writes it ; `null` when
     *                                       there was none.
     * @param string|null          $by       The key of the user who writes it : the author of a draft is the last one who wrote it.
     *
     * @return void
     *
     * @throws Error404              When there is no such text.
     * @throws LegalRefusedException When the text is retired, or when the draft is not the one that was shown.
     * @throws Throwable             When the base cannot be read or written.
     */
    public function write( string $name , array $fields , ?string $modified , ?string $by ) :void
    {
        $this->used( $name ) ;

        $key   = $this->versionKey( $name , self::DRAFT_KEY ) ;
        $patch = [ ...self::only( $fields , self::DRAFT_FIELDS ) , Schema::AUTHOR => $by ] ;

        // The base looks at the date, or at the key, when it writes : of two people who write at once, the second one is refused.
        $written = $modified === null
                 ? $this->insert( $this->versions ,
                   [
                       ...$this->startingPoint( $this->versionsOf( $name ) ) ,
                       ...$patch ,
                       Schema::_KEY       => $key ,
                       Schema::IS_PART_OF => $name ,
                   ])
                 : $this->patch( $this->versions , $key , $patch , Schema::MODIFIED , $modified ) !== null ;

        if( !$written )
        {
            throw new LegalRefusedException( ApiReason::LEGAL_DRAFT_CHANGED ) ;
        }
    }

    /**
     * Returns what is written of who a text is for.
     *
     * The roles may come alone while the text names nobody, as before it could. An application that sends them back with the rest does
     * not open a text by mistake : the same roles change nothing, and a text whose last person is gone stays for nobody.
     *
     * @param array<string, mixed> $fields   What the caller tells.
     * @param object|null          $document The text, as it is stored ; `null` when it is about to be created.
     *
     * @return array<string, mixed> Empty when it stays as it is.
     *
     * @throws InvalidFieldsException When a role or a person is not known, or when one of the lists is missing or not expected.
     * @throws Throwable              When the base cannot be read.
     */
    private function audienceOf( array $fields , ?object $document = null ) :array
    {
        $told = array_intersect_key( $fields , array_flip( self::AUDIENCE_FIELDS ) ) ;

        if( $told === [] )
        {
            return [] ;
        }

        $named = array_key_exists( LegalDocument::USERS , $told ) ;

        if( $this->audience === null )
        {
            return $named
                 ? throw new InvalidFieldsException( [ LegalDocument::USERS => LegalDocument::USERS . ' is not expected here' ] )
                 : self::only( $told , self::AUDIENCE_FIELDS ) ;
        }

        $roles = $told[ LegalDocument::ROLES ] ?? [] ;

        if( !$named )
        {
            if( ( $document->{ LegalDocument::USERS } ?? [] ) !== [] )
            {
                throw new InvalidFieldsException( [ LegalDocument::USERS => sprintf( '%s must be sent with %s' , LegalDocument::USERS , LegalDocument::ROLES ) ] ) ;
            }

            $held = $document->{ LegalDocument::ROLES } ?? [] ;

            if( $document !== null && array_diff( $roles , $held ) === [] && array_diff( $held , $roles ) === [] )
            {
                return [] ;
            }
        }

        return $this->audience->chosen( $roles , $told[ LegalDocument::USERS ] ?? [] , $document ) ;
    }

    /**
     * Removes a draft, unless somebody changed it in between : what they wrote is still to publish.
     *
     * @param string      $name     The short name of the text.
     * @param string|null $modified The `modified` the draft has to hold.
     *
     * @return bool False when it stays, or when there is none.
     *
     * @throws Throwable When the base cannot be written.
     */
    private function forgetDraft( string $name , ?string $modified ) :bool
    {
        $binds = [] ;

        try
        {
            return $this->versions->delete
            ([
                Arango::VALUE      => $this->versionKey( $name , self::DRAFT_KEY ) ,
                Arango::CONDITIONS => [ self::where( Schema::MODIFIED , $modified , $binds ) ] ,
                Arango::BINDS      => $binds ,
            ])
            !== null ;
        }
        catch( ConflictException )
        {
            return false ; // somebody is writing it right now
        }
    }

    /**
     * Inserts a document whose key is given.
     *
     * @param Documents            $model    The model.
     * @param array<string, mixed> $document The document.
     *
     * @return bool False when the key is taken.
     *
     * @throws Throwable When the base cannot be written.
     */
    private function insert( Documents $model , array $document ) :bool
    {
        $options = new InsertOptions() ;

        $options->exclusive = true ; // two writes wait for one another

        try
        {
            $model->insert( [ Arango::DOC => $document , Arango::OPTIONS => $options ] ) ;

            return true ;
        }
        catch( ArangoException $exception )
        {
            if( $exception->errorNum === ErrorCode::ARANGO_UNIQUE_CONSTRAINT_VIOLATED )
            {
                return false ;
            }

            throw $exception ;
        }
    }

    /**
     * Tells whether a text is retired.
     *
     * @param object $document The text.
     *
     * @return bool
     */
    private static function isRetired( object $document ) :bool
    {
        return ( $document->{ LegalDocument::RETIRED_AT } ?? null ) !== null ;
    }

    /**
     * Reads the texts of a version, language by language, and tells what is missing.
     *
     * @param array<string, mixed>  $texts  The title, the content and what changes, each by language.
     * @param array<string, string> $errors What is wrong, by field.
     *
     * @return list<string> The languages the version is written in, in the order of the application.
     */
    private function languagesOf( array $texts , array &$errors ) :array
    {
        $languages = [] ;

        foreach( $this->languages as $index => $language )
        {
            $missing = [] ;

            foreach( $texts as $field => $byLanguage )
            {
                $text = ( (array) $byLanguage )[ $language ] ?? null ;

                if( !is_string( $text ) || trim( $text ) === '' )
                {
                    $missing[] = $field . Char::DOT . $language ;
                }
            }

            if( $missing === [] )
            {
                $languages[] = $language ;
            }
            else if( $index === 0 || count( $missing ) < count( $texts ) )
            {
                foreach( $missing as $field )
                {
                    $errors[ $field ] = self::required( $field ) ;
                }
            }
        }

        return $languages ;
    }

    /**
     * Returns the current date, to the second : it is what the dates are written with.
     *
     * @return DateTimeImmutable
     */
    private function now() :DateTimeImmutable
    {
        $now = $this->clock === null ? new DateTimeImmutable() : ( $this->clock )() ;

        return $now->setTimestamp( $now->getTimestamp() ) ;
    }

    /**
     * Keeps the fields a caller may tell.
     *
     * @param array<string, mixed> $fields  The fields.
     * @param list<string>         $allowed The names kept.
     *
     * @return array<string, mixed>
     */
    private static function only( array $fields , array $allowed ) :array
    {
        $kept = array_intersect_key( $fields , array_flip( $allowed ) ) ;

        // An empty list says nothing.
        return array_map( static fn( mixed $value ) :mixed => $value === [] ? null : $value , $kept ) ;
    }

    /**
     * Changes some fields of a document, and the date it was modified.
     *
     * @param Documents            $model The model.
     * @param string               $key   The key of the document.
     * @param array<string, mixed> $patch What changes.
     * @param string|null          $field A field the document has to hold a value in when it is written ; `null` for any document.
     * @param string|null          $value The value of that field.
     *
     * @return object|null The document, or `null` when there is none, or when it does not hold that.
     *
     * @throws Throwable When the base cannot be written.
     */
    private function patch( Documents $model , string $key , array $patch , ?string $field = null , ?string $value = null ) :?object
    {
        $binds   = [] ;
        $options = new UpdateOptions() ;

        $options->exclusive    = true ;  // two writes wait for one another
        $options->mergeObjects = false ; // a language left out would stay

        return $model->update
        ([
            Arango::VALUE      => $key ,
            Arango::CONDITIONS => $field === null ? [] : [ self::where( $field , $value , $binds ) ] ,
            Arango::BINDS      => $binds ,
            Arango::DOC        => $patch ,
            Arango::OPTIONS    => $options ,
        ]) ;
    }

    /**
     * Reads a text.
     *
     * @param string $name The short name of the text.
     *
     * @return object
     *
     * @throws Error404  When there is no such text.
     * @throws Throwable When the base cannot be read.
     */
    private function read( string $name ) :object
    {
        return $this->documents->get( [ Arango::VALUE => $name , Arango::QUERY_FIELDS => self::STORED_DOCUMENT ] )
            ?? throw new Error404( 'Not found' ) ;
    }

    /**
     * Says that a field is missing.
     *
     * @param string $field The name of the field.
     *
     * @return string
     */
    private static function required( string $field ) :string
    {
        return sprintf( '%s is required' , $field ) ;
    }

    /**
     * Returns what a new draft starts with.
     *
     * @param array<int|string, object> $versions The versions of the text, by {@see self::versionsOf()}.
     *
     * @return array<string, mixed>
     *
     * @throws Throwable When a date of a version cannot be read.
     */
    private function startingPoint( array $versions ) :array
    {
        ksort( $versions ) ;

        $last     = array_key_last( $versions ) ;
        $timeline = new LegalTimeline( $versions , $this->now() ) ;
        $from     = $timeline->upcoming() ?? $timeline->current() ?? ( $last === null ? null : $versions[ $last ] ) ;

        return
        [
            LegalDocumentVersion::FULL_READ_REQUIRED => $from->{ LegalDocumentVersion::FULL_READ_REQUIRED } ?? false ,
            LegalDocumentVersion::REVIEW_REQUIRED    => true ,
            LegalDocumentVersion::STRATEGY           => $from->{ LegalDocumentVersion::STRATEGY } ?? null ,
            Schema::HEADLINE                         => $from->{ Schema::HEADLINE } ?? null ,
            Schema::TEXT                             => $from->{ Schema::TEXT }     ?? null ,
        ] ;
    }

    /**
     * Reads a text that is still used.
     *
     * @param string $name The short name of the text.
     *
     * @return object
     *
     * @throws Error404              When there is no such text.
     * @throws LegalRefusedException When the text is retired.
     * @throws Throwable             When the base cannot be read.
     */
    private function used( string $name ) :object
    {
        $document = $this->read( $name ) ;

        return self::isRetired( $document ) ? throw new LegalRefusedException( ApiReason::LEGAL_DOCUMENT_RETIRED ) : $document ;
    }

    /**
     * Makes a version of a draft.
     *
     * @param object            $draft   The draft.
     * @param int               $number  The number of the version.
     * @param DateTimeImmutable $now     The current date.
     * @param string|null       $from    The date it comes into force ; `null` for now.
     * @param string|null       $through The date it ends ; `null` when none is known.
     *
     * @return array<string, mixed> What the version says, how it is put before its readers, and when it is in force.
     *
     * @throws LegalInvalidException When the draft is not complete, or when a date does not suit.
     */
    private function versionFrom( object $draft , int $number , DateTimeImmutable $now , ?string $from , ?string $through ) :array
    {
        $errors = [] ;
        $texts  = [ Schema::HEADLINE => $draft->{ Schema::HEADLINE } ?? null , Schema::TEXT => $draft->{ Schema::TEXT } ?? null ] ;

        if( $number > 1 )
        {
            $texts[ LegalDocumentVersion::CHANGE_SUMMARY ] = $draft->{ LegalDocumentVersion::CHANGE_SUMMARY } ?? null ;
        }

        $languages = $this->languagesOf( $texts , $errors ) ;
        $strategy  = $draft->{ LegalDocumentVersion::STRATEGY } ?? null ;

        if( !is_string( $strategy ) || !LegalStrategy::includes( $strategy ) )
        {
            $errors[ LegalDocumentVersion::STRATEGY ] = self::required( LegalDocumentVersion::STRATEGY ) ;
        }

        $start = $from === null ? $now : parseDateTime( $from ) ;

        if( $start === null || $start < $now )
        {
            $errors[ LegalDocumentVersion::VALID_FROM ] = LegalDocumentVersion::VALID_FROM . ' must be a date to come' ;
            $start = $now ; // the other dates are still looked at
        }

        $deadline = $strategy === LegalStrategy::DEADLINE ? ( $draft->{ LegalDocumentVersion::DEADLINE } ?? '' ) : null ;

        $dates =
        [
            LegalDocumentVersion::DEADLINE      => $deadline ,
            LegalDocumentVersion::VALID_THROUGH => $through ,
        ] ;

        foreach( $dates as $field => $date )
        {
            if( $date === null )
            {
                continue ;
            }

            $date = parseDateTime( (string) $date ) ;

            if( $date === null || $date <= $start )
            {
                $errors[ $field ] = sprintf( '%s must be a date after the one the version comes into force' , $field ) ;
                continue ;
            }

            $dates[ $field ] = $this->written( $date ) ;
        }

        if( $errors !== [] )
        {
            throw new LegalInvalidException( $errors ) ;
        }

        $kept = array_flip( $languages ) ;

        return
        [
            ...array_map( static fn( mixed $byLanguage ) :array => array_intersect_key( (array) $byLanguage , $kept ) , $texts ) ,
            ...$dates ,
            LegalDocumentVersion::FULL_READ_REQUIRED => $draft->{ LegalDocumentVersion::FULL_READ_REQUIRED } ?? false ,
            LegalDocumentVersion::REVIEW_REQUIRED    => ( $draft->{ LegalDocumentVersion::REVIEW_REQUIRED } ?? true ) !== false ,
            LegalDocumentVersion::STRATEGY           => $strategy ,
            LegalDocumentVersion::VALID_FROM         => $this->written( $start ) ,
            Schema::IN_LANGUAGE                      => $languages ,
        ] ;
    }

    /**
     * Returns the key of a version, or the one of the draft.
     *
     * @param string     $name    The short name of the text.
     * @param int|string $version The number of the version, or {@see self::DRAFT_KEY}.
     *
     * @return string
     */
    private function versionKey( string $name , int|string $version ) :string
    {
        return $name . Char::HYPHEN . $version ;
    }

    /**
     * Reads the versions of a text.
     *
     * @param string $name The short name of the text.
     *
     * @return array<int|string, object> The versions by their number, and the draft by {@see self::DRAFT_KEY}.
     *
     * @throws Throwable When the base cannot be read.
     */
    private function versionsOf( string $name ) :array
    {
        $binds    = [] ;
        $versions = [] ;

        $found = $this->versions->list
        ([
            Arango::CONDITIONS   => [ self::where( Schema::IS_PART_OF , $name , $binds ) ] ,
            Arango::BINDS        => $binds ,
            Arango::QUERY_FIELDS => self::STORED_VERSION ,
        ]) ;

        foreach( $found as $version )
        {
            $versions[ $version->{ Schema::VERSION } ?? self::DRAFT_KEY ] = $version ;
        }

        return $versions ;
    }

    /**
     * Tells whether a text was published, even if every version was cancelled.
     *
     * @param array<int|string, object> $versions The versions of the text, by {@see self::versionsOf()}.
     *
     * @return bool
     */
    private function wasPublished( array $versions ) :bool
    {
        unset( $versions[ self::DRAFT_KEY ] ) ;

        return $versions !== [] ;
    }

    /**
     * Writes the condition that a field has a value.
     *
     * @param string               $field The name of the field.
     * @param string|null          $value The value ; `null` also when the document has no such field.
     * @param array<string, mixed> $binds The bind variables, completed.
     *
     * @return string
     *
     * @throws Throwable When the bind variable is refused.
     */
    private static function where( string $field , ?string $value , array &$binds ) :string
    {
        return equal( key( $field , AQL::DOC ) , aqlBind( $value , $binds , self::BIND_VALUE ) ) ;
    }

    /**
     * Writes a date as it is stored.
     *
     * @param DateTimeImmutable $date The date.
     *
     * @return string
     */
    private function written( DateTimeImmutable $date ) :string
    {
        return $date->setTimezone( new DateTimeZone( Timezone::UTC ) )->format( Iso8601Format::DATE_TIME_ZULU ) ;
    }
}
