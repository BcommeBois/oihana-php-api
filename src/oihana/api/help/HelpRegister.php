<?php

namespace oihana\api\help ;

use DateTimeImmutable ;
use DateTimeZone ;
use Throwable ;

use oihana\api\audience\AudienceRegister ;
use oihana\api\enums\ApiReason ;
use oihana\api\exceptions\HelpMediaRefusedException ;
use oihana\api\exceptions\HelpRefusedException ;
use oihana\api\exceptions\InvalidFieldsException ;
use oihana\arango\clients\exceptions\ArangoException ;
use oihana\arango\clients\exceptions\ConflictException ;
use oihana\arango\clients\exceptions\enums\ErrorCode ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\db\options\InsertOptions ;
use oihana\arango\db\options\UpdateOptions ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;
use oihana\arango\models\Documents ;
use oihana\core\date\DateFormat ;
use oihana\core\date\Timezone ;
use oihana\enums\Char ;
use oihana\exceptions\http\Error404 ;

use org\schema\constants\Schema ;

use xyz\oihana\schema\enumerations\HelpGuideStatus ;
use xyz\oihana\schema\help\HelpGuide ;
use xyz\oihana\schema\help\HelpGuideRevision ;

use function oihana\api\helpers\markdown\getMarkdownButtons ;
use function oihana\arango\db\binds\aqlBind ;
use function oihana\arango\db\operators\equal ;
use function oihana\core\strings\key ;

/**
 * The register of the help guides : it creates them, writes their draft, publishes it, takes a guide offline, sorts the guides of a
 * subject and removes one.
 *
 * It keeps the rules that hold whoever writes :
 *
 * - a guide holds what is online and, beside it, one draft at most. **Publishing replaces the first by the second in one write** :
 *   nobody reads a guide half changed ;
 * - a draft starts as a copy of what is online, and goes once it is published ;
 * - two people do not overwrite one another : {@see self::write()}, {@see self::publish()} and {@see self::discard()} receive the
 *   `modified` of the draft that was shown, and write nothing when it changed ;
 * - a translation that did not follow is told : when the first language is corrected and another one is not, publishing names the
 *   latter in `outdated`. It leaves it once it is corrected too, or when somebody tells that it is right ({@see self::change()}) ;
 * - the buttons of the application that what is online shows are kept in `buttons`, in the same write : the application finds the guides
 *   that show one it no longer has ;
 * - the last contents published are kept ({@see self::MAX_REVISIONS}), the one online among them ;
 * - what belongs to the guide, not to what it says — its subject, its place, its pages, its color, its readers — changes at once.
 *
 * With {@see HelpMedias}, a content may name images of the media library. Each one it did not name yet is checked before anything is
 * written, and the guide is linked to those of what is online and of its draft once it is.
 *
 * With {@see HelpSearch}, a guide keeps the text to search beside what it says. Both are written at once.
 *
 * With an {@see AudienceRegister}, a guide may be for some profiles, some roles and some people only. Without it, a guide that is given
 * readers is refused.
 *
 * It does not look at the shape of what it receives : {@see HelpInput} does. It checks what a guide needs to be published, which a
 * draft may still lack.
 *
 * ```php
 * $register = new HelpRegister( $guides , $revisions , $subjects , [ 'fr' , 'en' ] ) ;
 *
 * $register->create ( 'from-basket-to-quote' , [ HelpGuide::ABOUT => 'selling' ] , $userKey ) ;
 * $register->write  ( 'from-basket-to-quote' , [ Schema::TEXT => [ 'fr' => '…' ] , … ] , null , $userKey ) ; // the first draft
 * $register->publish( 'from-basket-to-quote' , $draft->modified , $userKey ) ;
 * ```
 *
 * @package oihana\api\help
 * @author  Marc Alcaraz
 */
class HelpRegister
{
    /**
     * Creates the register.
     *
     * @param Documents                         $guides    The model of the guides : {@see HelpGuide}.
     * @param Documents                         $revisions The model of the contents published : {@see HelpGuideRevision}.
     * @param Documents                         $subjects  The model of the subjects : {@see \xyz\oihana\schema\thesaurus\HelpSubjectTerm}.
     * @param list<string>                      $languages The languages of the application. A guide needs the first one only.
     * @param callable():DateTimeImmutable|null $clock     Returns the current date ; `null` to read the one of the system.
     * @param HelpMedias|null                   $medias    The media the contents name ; `null` when they name none.
     * @param HelpSearch|null                   $search    How the guides are searched ; `null` when they are not.
     * @param AudienceRegister|null             $audience  Who reads the guides ; `null` when each one is for everybody.
     */
    public function __construct
    (
        protected readonly Documents      $guides ,
        protected readonly Documents      $revisions ,
        protected readonly Documents      $subjects ,
        protected readonly array          $languages ,
        ?callable                         $clock = null ,
        public readonly ?HelpMedias       $medias = null ,
        private readonly ?HelpSearch      $search = null ,
        public readonly ?AudienceRegister $audience = null
    )
    {
        $this->clock = $clock ;
    }

    /**
     * What a guide says, by language : its draft holds it, then what is online.
     */
    public const array CONTENT_FIELDS =
    [
        Schema::ALTERNATE_NAME ,
        Schema::DESCRIPTION    ,
        Schema::KEYWORDS       ,
        Schema::TEXT           ,
    ] ;

    /**
     * Who reads a guide : they are told together.
     */
    public const array AUDIENCE_FIELDS = [ HelpGuide::PROFILES , HelpGuide::ROLES , HelpGuide::USERS ] ;

    /**
     * How many contents published are kept for each guide, the one online among them.
     */
    public const int MAX_REVISIONS = 10 ;

    /**
     * What belongs to a guide, whatever it says.
     */
    public const array SETTING_FIELDS =
    [
        HelpGuide::ABOUT  ,
        HelpGuide::COLOR  ,
        HelpGuide::PLACES ,
        Schema::POSITION  ,
    ] ;

    /**
     * The bind variable of the value a condition compares with.
     */
    private const string BIND_VALUE = 'helpValue' ;

    /**
     * What a language needs to be published. The other words are not needed.
     */
    private const array NEEDED_FIELDS = [ Schema::ALTERNATE_NAME , Schema::DESCRIPTION , Schema::TEXT ] ;

    /**
     * What is read of a guide, as it is stored.
     */
    private const array STORED_GUIDE =
    [
        HelpGuide::ABOUT       => Filter::DEFAULT ,
        HelpGuide::DRAFT       => Filter::DEFAULT ,
        HelpGuide::OUTDATED    => Filter::DEFAULT ,
        HelpGuide::PROFILES    => Filter::DEFAULT ,
        HelpGuide::ROLES       => Filter::DEFAULT ,
        HelpGuide::STATUS      => Filter::DEFAULT ,
        HelpGuide::USERS       => Filter::DEFAULT ,
        Schema::_KEY           => Filter::DEFAULT ,
        Schema::ALTERNATE_NAME => Filter::DEFAULT ,
        Schema::DESCRIPTION    => Filter::DEFAULT ,
        Schema::IN_LANGUAGE    => Filter::DEFAULT ,
        Schema::KEYWORDS       => Filter::DEFAULT ,
        Schema::TEXT           => Filter::DEFAULT ,
    ] ;

    /**
     * The injected clock, if any.
     *
     * @var callable():DateTimeImmutable|null
     */
    private $clock ;

    /**
     * Changes what belongs to a guide, not what it says. It needs no publication.
     *
     * A guide that changes subject comes last in the new one, unless its place is told.
     *
     * `outdated` names the translations to read again, among those that are published : an empty list tells that all of them are right.
     *
     * @param string               $name    The short name of the guide.
     * @param array<string, mixed> $fields  What changes, among {@see self::SETTING_FIELDS}, {@see self::AUDIENCE_FIELDS} and
     *                                      `outdated` ; the rest is left out.
     * @param string|null          $by      The key of the user who changes it.
     * @param bool                 $touched Whether something else of the guide changes, its icon for instance : who changed it, and
     *                                      when, is then kept even without a field.
     *
     * @return void
     *
     * @throws Error404               When there is no such guide.
     * @throws InvalidFieldsException When the subject or a reader is not known, or when `outdated` names something else than a
     *                                translation.
     * @throws Throwable              When the base cannot be read or written.
     */
    public function change( string $name , array $fields , ?string $by , bool $touched = false ) :void
    {
        $guide = $this->read( $name ) ;
        $patch = [ ...self::settings( $fields ) , ...$this->audienceOf( $fields , $guide ) ] ;

        if( array_key_exists( HelpGuide::OUTDATED , $fields ) )
        {
            $patch[ HelpGuide::OUTDATED ] = $this->translationsOf( $guide , $fields[ HelpGuide::OUTDATED ] ?? [] ) ;
        }

        if( $patch === [] && !$touched )
        {
            return ;
        }

        $about = $patch[ HelpGuide::ABOUT ] ?? null ;

        if( $about !== null && $about !== ( $guide->{ HelpGuide::ABOUT } ?? null ) )
        {
            $this->checkSubject( $about ) ;

            $patch += [ Schema::POSITION => $this->lastPosition( $about ) + 1 ] ;
        }

        $this->patch( $name , [ ...$patch , HelpGuide::MODIFIED_BY => $by ] ) ;
    }

    /**
     * Creates a guide, last in its subject. Its readers do not see it until it is published.
     *
     * @param string               $name       Its short name, which never changes.
     * @param array<string, mixed> $fields     What is told of it, among {@see self::SETTING_FIELDS}, its subject at least ; who reads
     *                                         it, {@see self::AUDIENCE_FIELDS}, everybody when nothing tells it ; and what it says,
     *                                         among {@see self::CONTENT_FIELDS}, which makes its first draft. The rest is left out.
     * @param string|null          $by         The key of the user who creates it.
     * @param list<string>|null    $catalogues The catalogues of the media library this user reads ; `null` for all.
     * @param bool                 $closed     Whether nobody reads it when `$fields` names no reader, instead of everybody : its readers
     *                                         are to be chosen.
     *
     * @return void
     *
     * @throws HelpMediaRefusedException When what it says names a media it cannot.
     * @throws HelpRefusedException      When a guide already has this name.
     * @throws InvalidFieldsException    When the subject is missing, when it or a reader is not known, or when the guides have no reader.
     * @throws Throwable                 When the base cannot be read or written.
     */
    public function create( string $name , array $fields , ?string $by , ?array $catalogues = null , bool $closed = false ) :void
    {
        $about = (string) ( $fields[ HelpGuide::ABOUT ] ?? Char::EMPTY ) ;

        $this->checkSubject( $about ) ;

        $audience = $this->audienceOf( $fields ) ;
        $said     = self::only( $fields , self::CONTENT_FIELDS ) ;

        if( $closed && ( $audience[ HelpGuide::RESTRICTED ] ?? false ) !== true )
        {
            $audience = $this->audience?->closed() ?? throw new InvalidFieldsException( [ HelpGuide::RESTRICTED => HelpGuide::RESTRICTED . ' is not expected here' ] ) ;
        }

        $this->checkMedias( null , [ $said[ Schema::TEXT ] ?? null ] , [] , $catalogues ) ;

        $guide =
        [
            HelpGuide::BUTTONS => [] ,
            HelpGuide::PLACES  => [] ,
            ...self::settings( $fields ) ,
            ...$audience ,
            HelpGuide::DRAFT       => $said === [] ? null : [ ...$said , Schema::AUTHOR => $by , Schema::MODIFIED => $this->now() ] ,
            HelpGuide::MODIFIED_BY => $by ,
            HelpGuide::STATUS      => HelpGuideStatus::DRAFT ,
            Schema::_KEY           => $name ,
            Schema::NAME           => $name ,
            ...( $this->search?->drafted( $said === [] ? null : $said ) ?? [] ) ,
        ] ;

        $guide += [ Schema::POSITION => $this->lastPosition( $about ) + 1 ] ;

        try
        {
            $this->guides->insert( [ Arango::DOC => $guide , Arango::OPTIONS => self::exclusive( new InsertOptions() ) ] ) ;
        }
        catch( ArangoException $exception )
        {
            throw $exception->errorNum === ErrorCode::ARANGO_UNIQUE_CONSTRAINT_VIOLATED
                ? new HelpRefusedException( ApiReason::HELP_GUIDE_EXISTS )
                : $exception ;
        }

        $this->linkMedias( $name ) ;
    }

    /**
     * Gives the draft of a guide up. What is online stays.
     *
     * @param string      $name     The short name of the guide.
     * @param string|null $modified The `modified` of the draft, as it was shown to the person who gives it up.
     * @param string|null $by       The key of the user who gives it up.
     *
     * @return void
     *
     * @throws Error404             When there is no such guide, or when it has no draft.
     * @throws HelpRefusedException When the draft is not the one that was shown.
     * @throws Throwable            When the base cannot be read or written.
     */
    public function discard( string $name , ?string $modified , ?string $by ) :void
    {
        $draft = self::draftOf( $this->read( $name ) ) ?? throw self::notFound() ;
        $patch = [ HelpGuide::DRAFT => null , HelpGuide::MODIFIED_BY => $by , ...( $this->search?->drafted( null ) ?? [] ) ] ;

        if( $draft->{ Schema::MODIFIED } !== $modified || !$this->patch( $name , $patch , self::draftDate() , $modified ) )
        {
            throw new HelpRefusedException( ApiReason::HELP_DRAFT_CHANGED ) ;
        }

        $this->linkMedias( $name ) ;
    }

    /**
     * Sorts the guides of a subject : their places become 1, 2, 3… in the order given, all of them in one write.
     *
     * Who changed each guide last, and when, does not change : sorting a list is not correcting its guides.
     *
     * @param string       $about The key of the subject.
     * @param list<string> $names The short names of all its guides, those that are not online included, each once.
     *
     * @return void
     *
     * @throws HelpRefusedException When they are not exactly the guides of the subject.
     * @throws Throwable            When the base cannot be read or written.
     */
    public function order( string $about , array $names ) :void
    {
        $guides = array_column( $this->guidesOf( $about ) , Schema::_KEY ) ;

        if( count( $names ) !== count( $guides ) || array_diff( $guides , $names ) !== [] )
        {
            throw new HelpRefusedException( ApiReason::HELP_ORDER_MISMATCH ) ;
        }

        $places = [] ;

        foreach( $names as $index => $name )
        {
            $places[ $name ] = [ Schema::POSITION => $index + 1 ] ;
        }

        try
        {
            $this->guides->updateMany( [ Arango::DOCUMENTS => $places , Arango::TOUCH => false ] ) ;
        }
        catch( ArangoException $exception )
        {
            throw $exception->errorNum === ErrorCode::ARANGO_DOCUMENT_NOT_FOUND // removed at the same moment
                ? new HelpRefusedException( ApiReason::HELP_ORDER_MISMATCH )
                : $exception ;
        }
    }

    /**
     * Publishes the draft of a guide : it replaces what is online. A guide that was taken offline and has no draft is put online
     * again, as it was.
     *
     * A language is published when its title, its sentence and its content are all written. The first language of the application
     * is needed, the others are not : but one that is begun has to be finished.
     *
     * @param string      $name     The short name of the guide.
     * @param string|null $modified The `modified` of the draft, as it was shown to the person who publishes it ; `null` when there
     *                              was none.
     * @param string|null $by       The key of the user who publishes it.
     *
     * @return void
     *
     * @throws Error404               When there is no such guide.
     * @throws HelpRefusedException   When there is nothing to publish, or when the draft is not the one that was shown.
     * @throws InvalidFieldsException When the draft is not complete.
     * @throws Throwable              When the base cannot be read or written.
     */
    public function publish( string $name , ?string $modified , ?string $by ) :void
    {
        $guide = $this->read( $name ) ;
        $draft = self::draftOf( $guide ) ;

        if( $draft === null )
        {
            $this->putBack( $name , self::said( $guide ) , $modified , $by ) ;
            return ;
        }

        if( $draft->{ Schema::MODIFIED } !== $modified )
        {
            throw new HelpRefusedException( ApiReason::HELP_DRAFT_CHANGED ) ;
        }

        $content =
        [
            ...$this->contentOf( $draft ) ,
            HelpGuide::PUBLISHED_BY => $by ,
            Schema::DATE_PUBLISHED  => $this->now() ,
        ] ;

        // Kept first : a failure here leaves the guide as it was, and nothing that was read online is ever lost.
        $revision = $this->revisions->insert( [ Arango::DOC => [ ...$content , Schema::IS_PART_OF => $name ] ] ) ;

        $patch =
        [
            ...$content ,
            HelpGuide::BUTTONS     => $this->buttonsOf( $content ) ,
            HelpGuide::DRAFT       => null ,
            HelpGuide::MODIFIED_BY => $by ,
            HelpGuide::OUTDATED    => $this->outdatedBy( $guide , $content ) ,
            HelpGuide::STATUS      => HelpGuideStatus::PUBLISHED ,
            ...( $this->search?->drafted( null )       ?? [] ) ,
            ...( $this->search?->published( $content ) ?? [] ) ,
        ] ;

        if( !$this->patch( $name , $patch , self::draftDate() , $modified ) )
        {
            $this->forget( [ $revision->{ Schema::_KEY } ] ) ;

            throw new HelpRefusedException( ApiReason::HELP_DRAFT_CHANGED ) ;
        }

        $this->forget( array_slice( $this->revisionsOf( $name ) , self::MAX_REVISIONS ) ) ;

        $this->linkMedias( $name ) ;
    }

    /**
     * Removes a guide, whatever its state, with its draft and what it said before.
     *
     * @param string $name The short name of the guide.
     *
     * @return void
     *
     * @throws Error404  When there is no such guide.
     * @throws Throwable When the base cannot be read or written.
     */
    public function remove( string $name ) :void
    {
        if( $this->guides->delete( [ Arango::VALUE => $name ] ) === null )
        {
            throw self::notFound() ;
        }

        $this->forget( $this->revisionsOf( $name ) ) ;
    }

    /**
     * Takes a guide offline : its readers no longer find it. What it says is kept.
     *
     * @param string      $name The short name of the guide.
     * @param string|null $by   The key of the user who takes it offline.
     *
     * @return void
     *
     * @throws Error404             When there is no such guide.
     * @throws HelpRefusedException When it is not online.
     * @throws Throwable            When the base cannot be read or written.
     */
    public function unpublish( string $name , ?string $by ) :void
    {
        $this->read( $name ) ;

        $patch =
        [
            HelpGuide::MODIFIED_BY => $by ,
            HelpGuide::STATUS      => HelpGuideStatus::UNPUBLISHED ,
            ...( $this->search?->withdrawn() ?? [] ) ,
        ] ;

        if( !$this->patch( $name , $patch , HelpGuide::STATUS , HelpGuideStatus::PUBLISHED ) )
        {
            throw new HelpRefusedException( ApiReason::HELP_GUIDE_NOT_ONLINE ) ;
        }
    }

    /**
     * Writes the draft of a guide. The first one starts with what is online.
     *
     * What is left out stays. A text by language replaces the former one whole : a language left out is no longer there.
     *
     * @param string               $name       The short name of the guide.
     * @param array<string, mixed> $fields     What is told, among {@see self::CONTENT_FIELDS} ; the rest is left out.
     * @param string|null          $modified   The `modified` of the draft, as it was shown to the person who writes it ; `null` when
     *                                         there was none.
     * @param string|null          $by         The key of the user who writes it : the author of a draft is the last one who wrote it.
     * @param list<string>|null    $catalogues The catalogues of the media library this user reads ; `null` for all.
     *
     * @return void
     *
     * @throws Error404                  When there is no such guide.
     * @throws HelpMediaRefusedException When the draft names a media it cannot.
     * @throws HelpRefusedException      When the draft is not the one that was shown.
     * @throws Throwable                 When the base cannot be read or written.
     */
    public function write( string $name , array $fields , ?string $modified , ?string $by , ?array $catalogues = null ) :void
    {
        $guide = $this->read( $name ) ;
        $draft = self::draftOf( $guide ) ;

        if( ( $draft->{ Schema::MODIFIED } ?? null ) !== $modified )
        {
            throw new HelpRefusedException( ApiReason::HELP_DRAFT_CHANGED ) ;
        }

        $written =
        [
            ...self::said( $draft ?? $guide ) ,
            ...self::only( $fields , self::CONTENT_FIELDS ) ,
            Schema::AUTHOR   => $by ,
            Schema::MODIFIED => $this->now( $modified ) ,
        ] ;

        $online = $guide->{ Schema::TEXT } ?? null ;

        $this->checkMedias( $name , [ $online , $written[ Schema::TEXT ] ?? null ] , [ $online , $draft->{ Schema::TEXT } ?? null ] , $catalogues ) ;

        // The date is asked again when it is written : of two people who write at once, the second one is told.
        $patch = [ HelpGuide::DRAFT => $written , HelpGuide::MODIFIED_BY => $by , ...( $this->search?->drafted( $written ) ?? [] ) ] ;

        if( !$this->patch( $name , $patch , self::draftDate() , $modified ) )
        {
            throw new HelpRefusedException( ApiReason::HELP_DRAFT_CHANGED ) ;
        }

        $this->linkMedias( $name ) ;
    }

    /**
     * Returns what is written of the readers a request tells.
     *
     * @param array<string, mixed> $fields What the request tells.
     * @param object|null          $guide  The guide as it is stored ; `null` when it is about to be created.
     *
     * @return array<string, mixed> Empty when it tells none.
     *
     * @throws InvalidFieldsException When a reader is not known, or when the guides are for everybody here.
     * @throws Throwable              When the base cannot be read.
     */
    private function audienceOf( array $fields , ?object $guide = null ) :array
    {
        $told = self::only( $fields , self::AUDIENCE_FIELDS ) ;

        if( $told === [] )
        {
            return [] ;
        }

        if( $this->audience === null )
        {
            $errors = [] ;

            foreach( array_keys( $told ) as $field )
            {
                $errors[ $field ] = $field . ' is not expected here' ;
            }

            throw new InvalidFieldsException( $errors ) ;
        }

        return $this->audience->chosen( $told[ HelpGuide::ROLES ] ?? [] , $told[ HelpGuide::USERS ] ?? [] , $guide , $told[ HelpGuide::PROFILES ] ?? null ) ;
    }

    /**
     * Returns the buttons of the application a content that is published shows, in all its languages.
     *
     * @param array<string, mixed> $content What is published, by field then by language.
     *
     * @return list<string> Their names, each once, those of the first language of the application first.
     */
    private function buttonsOf( array $content ) :array
    {
        $texts = array_replace( array_fill_keys( $this->languages , null ) , (array) ( $content[ Schema::TEXT ] ?? [] ) ) ;

        return getMarkdownButtons( implode( PHP_EOL , array_filter( $texts , is_string( ... ) ) ) ) ;
    }

    /**
     * Refuses the images and the icons some texts cannot name, before anything is written.
     *
     * @param string|null       $name       The short name of the guide ; null when it is about to be created.
     * @param list<mixed>       $texts      The texts the guide would hold, online and in its draft.
     * @param list<mixed>       $known      Those it holds : what they name is not checked again.
     * @param list<string>|null $catalogues The catalogues the writer reads ; null for all.
     *
     * @return void
     *
     * @throws HelpMediaRefusedException When a media is refused, or when the guide would hold too many.
     * @throws Throwable                 When the base cannot be read.
     */
    private function checkMedias( ?string $name , array $texts , array $known , ?array $catalogues ) :void
    {
        $this->medias?->check     ( $name , HelpMedias::keysOf ( ...$texts ) , HelpMedias::keysOf ( ...$known ) , $catalogues ) ;
        $this->medias?->checkIcons( $name , HelpMedias::iconsOf( ...$texts ) , HelpMedias::iconsOf( ...$known ) , $catalogues ) ;
    }

    /**
     * Refuses a subject that does not exist.
     *
     * @param string $about The key of the subject.
     *
     * @return void
     *
     * @throws InvalidFieldsException When there is no such subject.
     * @throws Throwable              When the base cannot be read.
     */
    private function checkSubject( string $about ) :void
    {
        $found = $about === Char::EMPTY
               ? null
               : $this->subjects->get( [ Arango::VALUE => $about , Arango::QUERY_FIELDS => [ Schema::_KEY => Filter::DEFAULT ] ] ) ;

        if( $found === null )
        {
            throw new InvalidFieldsException([ HelpGuide::ABOUT => HelpGuide::ABOUT . ' is not a known subject' ]) ;
        }
    }

    /**
     * Returns what a draft says, in the languages that are written.
     *
     * @param object $draft The draft.
     *
     * @return array<string, mixed> What it says, by field then by language, and its languages.
     *
     * @throws InvalidFieldsException When a language is not complete, or when the first one is missing.
     */
    private function contentOf( object $draft ) :array
    {
        $errors    = [] ;
        $languages = [] ;
        $said      = array_map( static fn( mixed $byLanguage ) :array => (array) $byLanguage , self::said( $draft ) ) ;

        foreach( $this->languages as $index => $language )
        {
            $lacks   = static fn( string $field ) :bool => self::isBlank( $said[ $field ][ $language ] ?? null ) ;
            $missing = array_filter( self::NEEDED_FIELDS , $lacks ) ;
            $begun   = count( $missing ) < count( self::NEEDED_FIELDS ) || !$lacks( Schema::KEYWORDS ) ;

            if( $missing === [] )
            {
                $languages[] = $language ;
            }
            else if( $begun || $index === 0 )
            {
                foreach( $missing as $field )
                {
                    $errors[ $field . Char::DOT . $language ] = sprintf( '%s.%s is required' , $field , $language ) ;
                }
            }
        }

        if( $errors !== [] )
        {
            throw new InvalidFieldsException( $errors ) ;
        }

        $kept    = array_flip( $languages ) ;
        $content = array_fill_keys( self::CONTENT_FIELDS , null ) ; // what is left out must not stay online

        foreach( $said as $field => $byLanguage )
        {
            $written = array_intersect_key( $byLanguage , $kept ) ;
            $written = array_filter( $written , static fn( mixed $text ) :bool => !self::isBlank( $text ) ) ;

            $content[ $field ] = $written === [] ? null : $written ;
        }

        return [ ...$content , Schema::IN_LANGUAGE => $languages ] ;
    }

    /**
     * Returns the field that holds the date of the draft of a guide.
     *
     * @return string
     */
    private static function draftDate() :string
    {
        return HelpGuide::DRAFT . Char::DOT . Schema::MODIFIED ;
    }

    /**
     * Returns the draft of a guide.
     *
     * @param object $guide The guide, as it was read.
     *
     * @return object|null
     */
    private static function draftOf( object $guide ) :?object
    {
        $draft = $guide->{ HelpGuide::DRAFT } ?? null ;

        return $draft === null ? null : (object) $draft ; // it may be read as a table
    }

    /**
     * Makes two writes wait for one another.
     *
     * @template T of InsertOptions|UpdateOptions
     *
     * @param T $options The options of a write.
     *
     * @return T
     */
    private static function exclusive( InsertOptions|UpdateOptions $options ) :InsertOptions|UpdateOptions
    {
        $options->exclusive = true ;

        return $options ;
    }

    /**
     * Removes some contents published before.
     *
     * @param list<string> $keys Their keys.
     *
     * @return void
     *
     * @throws Throwable When the base cannot be written.
     */
    private function forget( array $keys ) :void
    {
        if( $keys === [] )
        {
            return ;
        }

        try
        {
            $this->revisions->delete( [ Arango::VALUE => $keys ] ) ;
        }
        catch( ConflictException )
        {
            // somebody is removing them right now
        }
    }

    /**
     * Reads the key and the place of the guides of a subject.
     *
     * @param string $about The key of the subject.
     *
     * @return list<object>
     *
     * @throws Throwable When the base cannot be read.
     */
    private function guidesOf( string $about ) :array
    {
        $binds = [] ;

        return $this->guides->list
        ([
            Arango::CONDITIONS   => [ self::where( HelpGuide::ABOUT , $about , $binds ) ] ,
            Arango::BINDS        => $binds ,
            Arango::QUERY_FIELDS => [ Schema::_KEY => Filter::DEFAULT , Schema::POSITION => Filter::DEFAULT ] ,
        ]) ;
    }

    /**
     * Whether nothing is written in a value : a text, or a list of words.
     *
     * @param mixed $value The value.
     *
     * @return bool
     */
    private static function isBlank( mixed $value ) :bool
    {
        return is_string( $value ) ? trim( $value ) === Char::EMPTY : empty( $value ) ;
    }

    /**
     * Returns the greatest place in a subject.
     *
     * @param string $about The key of the subject.
     *
     * @return int 0 when it has no guide.
     *
     * @throws Throwable When the base cannot be read.
     */
    private function lastPosition( string $about ) :int
    {
        $places = array_map( static fn( object $guide ) :int => (int) ( $guide->{ Schema::POSITION } ?? 0 ) , $this->guidesOf( $about ) ) ;

        return max( [ 0 , ...$places ] ) ;
    }

    /**
     * Links a guide to the media it names now, online and in its draft. It is read again : somebody may have written it meanwhile.
     *
     * @param string $name The short name of the guide.
     *
     * @return void
     *
     * @throws Error404  When it was removed meanwhile.
     * @throws Throwable When the base cannot be read or written.
     */
    private function linkMedias( string $name ) :void
    {
        if( $this->medias === null )
        {
            return ;
        }

        $guide = $this->read( $name ) ;
        $draft = self::draftOf( $guide ) ;

        $texts = [ $guide->{ Schema::TEXT } ?? null , $draft->{ Schema::TEXT } ?? null ] ;

        $this->medias->link( $name , HelpMedias::keysOf( ...$texts ) , HelpMedias::iconsOf( ...$texts ) ) ;
    }

    /**
     * Says that there is nothing here.
     *
     * @return Error404
     */
    private static function notFound() :Error404
    {
        return new Error404( 'Not found' ) ;
    }

    /**
     * Returns the current date as it is stored, to the millisecond.
     *
     * @param string|null $after The date it replaces, if any : the new one is another, even in the same millisecond. A draft written
     *                           twice at once would otherwise look unchanged.
     *
     * @return string
     */
    private function now( ?string $after = null ) :string
    {
        $now     = $this->clock === null ? new DateTimeImmutable() : ( $this->clock )() ;
        $now     = $now->setTimezone( new DateTimeZone( Timezone::UTC ) ) ;
        $written = $now->format( DateFormat::ZULU_MILLI ) ;

        return $written === $after ? $now->modify( '+1 millisecond' )->format( DateFormat::ZULU_MILLI ) : $written ;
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
        return array_intersect_key( $fields , array_flip( $allowed ) ) ;
    }

    /**
     * Returns the translations a publication leaves behind the first language of the application.
     *
     * One is behind when the title, the sentence or the content is corrected in the first language, and not in it. It stays so until it
     * changes. The other words do not count : no reader sees them.
     *
     * @param object               $guide   The guide, as it is stored before the publication.
     * @param array<string, mixed> $content What is published.
     *
     * @return list<string>
     */
    private function outdatedBy( object $guide , array $content ) :array
    {
        $changed = static fn( string $language ) :bool => array_any
        (
            self::NEEDED_FIELDS ,
            static fn( string $field ) :bool => ( ( (array) ( $guide->{ $field } ?? [] ) )[ $language ] ?? null ) !== ( $content[ $field ][ $language ] ?? null )
        ) ;

        $first  = $this->languages[ 0 ] ;
        $others = array_diff( $content[ Schema::IN_LANGUAGE ] , [ $first ] ) ;
        $behind = $changed( $first ) ? $others : array_intersect( $others , (array) ( $guide->{ HelpGuide::OUTDATED } ?? [] ) ) ;

        return array_values( array_filter( $behind , static fn( string $language ) :bool => !$changed( $language ) ) ) ;
    }

    /**
     * Changes some fields of a guide, and the date it was modified.
     *
     * @param string               $name  The short name of the guide.
     * @param array<string, mixed> $patch What changes.
     * @param string|null          $field A field the guide has to hold a value in when it is written ; `null` for any guide.
     * @param string|null          $value The value of that field.
     *
     * @return bool False when there is no such guide, or when it does not hold that.
     *
     * @throws Throwable When the base cannot be written.
     */
    private function patch( string $name , array $patch , ?string $field = null , ?string $value = null ) :bool
    {
        $binds   = [] ;
        $options = self::exclusive( new UpdateOptions() ) ;

        $options->mergeObjects = false ; // a language left out would stay

        return $this->guides->update
        ([
            Arango::VALUE      => $name ,
            Arango::CONDITIONS => $field === null ? [] : [ self::where( $field , $value , $binds ) ] ,
            Arango::BINDS      => $binds ,
            Arango::DOC        => $patch ,
            Arango::OPTIONS    => $options ,
        ])
        !== null ;
    }

    /**
     * Puts online again a guide that was taken offline, as it was.
     *
     * @param string               $name     The short name of the guide.
     * @param array<string, mixed> $said     What it says.
     * @param string|null          $modified The `modified` of the draft that was shown ; the guide has none any more.
     * @param string|null          $by       The key of the user who publishes it.
     *
     * @return void
     *
     * @throws HelpRefusedException When it was not taken offline, or when it was asked to publish a draft.
     * @throws Throwable            When the base cannot be written.
     */
    private function putBack( string $name , array $said , ?string $modified , ?string $by ) :void
    {
        $patch =
        [
            HelpGuide::MODIFIED_BY => $by ,
            HelpGuide::STATUS      => HelpGuideStatus::PUBLISHED ,
            ...( $this->search?->published( $said ) ?? [] ) ,
        ] ;

        if( $modified !== null || !$this->patch( $name , $patch , HelpGuide::STATUS , HelpGuideStatus::UNPUBLISHED ) )
        {
            throw new HelpRefusedException( ApiReason::HELP_DRAFT_MISSING ) ;
        }
    }

    /**
     * Reads a guide, as it is stored.
     *
     * @param string $name The short name of the guide.
     *
     * @return object
     *
     * @throws Error404  When there is no such guide.
     * @throws Throwable When the base cannot be read.
     */
    private function read( string $name ) :object
    {
        return $this->guides->get( [ Arango::VALUE => $name , Arango::QUERY_FIELDS => self::STORED_GUIDE ] ) ?? throw self::notFound() ;
    }

    /**
     * Returns the keys of the contents published of a guide, the last one first.
     *
     * @param string $name The short name of the guide.
     *
     * @return list<string>
     *
     * @throws Throwable When the base cannot be read.
     */
    private function revisionsOf( string $name ) :array
    {
        $binds     = [] ;
        $revisions = $this->revisions->list
        ([
            Arango::CONDITIONS   => [ self::where( Schema::IS_PART_OF , $name , $binds ) ] ,
            Arango::BINDS        => $binds ,
            Arango::QUERY_FIELDS => [ Schema::_KEY => Filter::DEFAULT , Schema::DATE_PUBLISHED => Filter::DEFAULT ] ,
        ]) ;

        usort( $revisions , static fn( object $a , object $b ) :int => $b->{ Schema::DATE_PUBLISHED } <=> $a->{ Schema::DATE_PUBLISHED } ) ;

        return array_column( $revisions , Schema::_KEY ) ;
    }

    /**
     * Returns what a guide, or its draft, says.
     *
     * @param object $source The guide, or its draft.
     *
     * @return array<string, mixed> The fields that say something.
     */
    private static function said( object $source ) :array
    {
        $said = [] ;

        foreach( self::CONTENT_FIELDS as $field )
        {
            if( isset( $source->{ $field } ) )
            {
                $said[ $field ] = $source->{ $field } ;
            }
        }

        return $said ;
    }

    /**
     * Keeps what belongs to a guide. One without a page holds an empty list, which a filter can count.
     *
     * @param array<string, mixed> $fields The fields.
     *
     * @return array<string, mixed>
     */
    private static function settings( array $fields ) :array
    {
        $settings = self::only( $fields , self::SETTING_FIELDS ) ;

        if( array_key_exists( HelpGuide::PLACES , $settings ) )
        {
            $settings[ HelpGuide::PLACES ] ??= [] ;
        }

        return $settings ;
    }

    /**
     * Returns the translations of a guide that are named, each once, in the order of the guide.
     *
     * @param object       $guide     The guide, as it is stored.
     * @param list<string> $languages The languages named.
     *
     * @return list<string>
     *
     * @throws InvalidFieldsException When one of them is not a translation that is published : the first language is none.
     */
    private function translationsOf( object $guide , array $languages ) :array
    {
        $translations = array_diff( (array) ( $guide->{ Schema::IN_LANGUAGE } ?? [] ) , [ $this->languages[ 0 ] ] ) ;

        if( array_diff( $languages , $translations ) !== [] )
        {
            throw new InvalidFieldsException([ HelpGuide::OUTDATED => HelpGuide::OUTDATED . ' must only name translations that are published' ]) ;
        }

        return array_values( array_intersect( $translations , $languages ) ) ;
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
}
