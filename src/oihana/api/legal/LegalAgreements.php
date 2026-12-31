<?php

namespace oihana\api\legal ;

use DateTimeImmutable ;
use DateTimeZone ;
use Throwable ;

use oihana\api\audience\AudienceMember ;
use oihana\api\enums\ApiReason ;
use oihana\api\exceptions\LegalInvalidException ;
use oihana\api\exceptions\LegalRefusedException ;
use oihana\arango\clients\exceptions\ArangoException ;
use oihana\arango\clients\exceptions\enums\ErrorCode ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\db\options\InsertOptions ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;
use oihana\arango\models\Documents ;
use oihana\core\date\Timezone ;
use oihana\enums\Char ;
use oihana\exceptions\http\Error404 ;
use oihana\signals\notices\Payload ;

use org\iso\Iso8601Format ;
use org\schema\constants\Schema ;

use Psr\Log\LoggerInterface ;

use xyz\oihana\schema\legal\LegalAgreement ;
use xyz\oihana\schema\legal\LegalDocument ;
use xyz\oihana\schema\legal\LegalDocumentVersion ;

use function oihana\arango\db\binds\aqlBind ;
use function oihana\arango\db\operators\equal ;
use function oihana\core\strings\key ;

/**
 * What people answered to the texts they read or accept : it writes the answers, reads them again, and tells each person which
 * texts wait for them.
 *
 * It keeps the rules that hold whoever asks :
 *
 * - one answers to the version in force, the one that was shown : its number is sent back ;
 * - a person has one answer for each version. A request sent twice receives the first answer, with the first date ;
 * - an answer is never changed. It goes with the account : {@see self::register()} listens to the accounts removed ;
 * - one reads only their own answers.
 *
 * Neither the IP address nor the browser is kept : they prove nothing, and the session holds them already.
 *
 * It does not look at who asks. The routes tell it whether it is a person, their roles, and whether nothing blocks them.
 *
 * ```php
 * $agreements = new LegalAgreements( $model , $reader )->register( $users ) ;
 *
 * $agreements->pending( '42' , fn() => [ '12' ] , 'en' ) ;                            // the texts that wait for the account 42
 * $agreements->agree  ( '42' , 'personal-data' , 2 , 'en' , fn() => [ '12' ] ) ;      // they answered to the version 2
 * $agreements->answers( '42' , 'en' ) ;                                               // what they answered, the last one first
 * ```
 *
 * @package oihana\api\legal
 * @author  Marc Alcaraz
 */
class LegalAgreements
{
    /**
     * Creates the service.
     *
     * @param Documents                         $agreements The model of the answers : {@see LegalAgreement}.
     * @param LegalReader                       $reader     Reads the texts and their versions.
     * @param LoggerInterface|null              $logger     Where a failure to remove the answers of an account is told.
     * @param callable():DateTimeImmutable|null $clock      Returns the current date ; `null` to read the one of the system.
     */
    public function __construct
    (
        protected readonly Documents        $agreements ,
        protected readonly LegalReader      $reader ,
        protected readonly ?LoggerInterface $logger = null ,
        ?callable                           $clock  = null
    )
    {
        $this->clock = $clock ;
    }

    /**
     * What a person reads of their answers. Their own key is not told : they know who they are.
     */
    public const array FIELDS =
    [
        LegalAgreement::DOCUMENT    => Filter::DEFAULT ,
        LegalAgreement::IN_LANGUAGE => Filter::DEFAULT ,
        LegalAgreement::OBJECT      => Filter::DEFAULT ,
        LegalAgreement::SHA256      => Filter::DEFAULT ,
        LegalAgreement::VERSION     => Filter::DEFAULT ,
        Schema::_KEY                => Filter::DEFAULT ,
        Schema::ADDITIONAL_TYPE     => Filter::DEFAULT ,
        Schema::INSTRUMENT          => Filter::DEFAULT ,
        Schema::START_TIME          => Filter::DEFAULT ,
    ] ;

    /**
     * The bind variable of the key of the account.
     */
    private const string BIND_USER = 'legalUser' ;

    /**
     * The injected clock, if any.
     *
     * @var callable():DateTimeImmutable|null
     */
    private $clock ;

    /**
     * Keeps that a person read or accepted the version in force of a text.
     *
     * @param string                 $userKey    The key of their account.
     * @param string                 $name       The short name of the text.
     * @param int                    $number     The number of the version they were shown.
     * @param string                 $language   The language it was shown in.
     * @param callable():list<string> $roles      Returns the keys of their roles.
     * @param string|null            $instrument The application they used, when it is known.
     *
     * @return LegalAnswer The answer, and whether it is a new one.
     *
     * @throws Error404              When there is no such text for them.
     * @throws LegalInvalidException When the version is not written in this language.
     * @throws LegalRefusedException When another version is in force.
     * @throws Throwable             When the base cannot be read or written.
     */
    public function agree
    (
        string   $userKey ,
        string   $name ,
        int      $number ,
        string   $language ,
        callable $roles ,
        ?string  $instrument = null
    )
    :LegalAnswer
    {
        $document = $this->reader->document( $name , self::member( $userKey , $roles ) ) ;
        $version  = $document->{ LegalDocument::CURRENT_VERSION } ;

        if( $version->{ Schema::VERSION } !== $number )
        {
            throw new LegalRefusedException( ApiReason::LEGAL_VERSION_NOT_CURRENT ) ;
        }

        if( !in_array( $language , $version->{ Schema::IN_LANGUAGE } ?? [] , true ) )
        {
            throw new LegalInvalidException
            ([
                LegalAgreement::IN_LANGUAGE => LegalAgreement::IN_LANGUAGE . ' is not a language of this version' ,
            ]) ;
        }

        $object = $version->{ Schema::_KEY } ;
        $key    = $object . Char::UNDERLINE . $userKey ; // no short name holds this character

        $created = $this->insert
        ([
            LegalAgreement::DOCUMENT    => $name ,
            LegalAgreement::IN_LANGUAGE => $language ,
            LegalAgreement::OBJECT      => $object ,
            LegalAgreement::SHA256      => $version->{ LegalDocumentVersion::SHA256 } ,
            LegalAgreement::VERSION     => $number ,
            Schema::_KEY                => $key ,
            Schema::ADDITIONAL_TYPE     => $document->{ LegalDocument::AGREEMENT_TYPE } ,
            Schema::AGENT               => $userKey ,
            Schema::INSTRUMENT          => $instrument ,
            Schema::START_TIME          => $this->now() ,
        ]) ;

        return new LegalAnswer( $this->read( $userKey , $key ) , $created ) ;
    }

    /**
     * Reads an answer of a person, with the text and what its version says, in the language it was shown in.
     *
     * It is found again even once the version was cancelled, or the text retired.
     *
     * @param string $userKey The key of their account.
     * @param string $key     The key of the answer.
     *
     * @return object
     *
     * @throws Error404  When this person has no such answer.
     * @throws Throwable When the base cannot be read.
     */
    public function answer( string $userKey , string $key ) :object
    {
        return $this->reader->answer( $this->read( $userKey , $key ) ) ;
    }

    /**
     * Reads the answers of a person, the last one first, with the text and the version of each, but not what they say.
     *
     * @param string      $userKey  The key of their account.
     * @param string|null $language The language asked ; `null` for all of them.
     *
     * @return list<object>
     *
     * @throws Throwable When the base cannot be read.
     */
    public function answers( string $userKey , ?string $language = null ) :array
    {
        $agreements = $this->agreementsOf( $userKey ) ;

        // Two answers given at the same second keep the same order at each reading.
        usort
        (
            $agreements ,
            static fn( object $a , object $b ) :int => $b->{ Schema::START_TIME } <=> $a->{ Schema::START_TIME }
                                                    ?: strcmp( $a->{ Schema::_KEY } , $b->{ Schema::_KEY } )
        ) ;

        return $this->reader->answers( $agreements , $language ) ;
    }

    /**
     * Reads the texts that are for a person. Each one tells their last answer that still counts, whether it waits for them, and
     * whether the application must not be used before they answer.
     *
     * @param string                  $userKey  The key of their account.
     * @param callable():list<string> $roles    Returns the keys of their roles.
     * @param string|null             $language The language asked ; `null` for all of them.
     * @param bool                    $exempt   Whether nothing ever blocks them : a text that is badly set would close the
     *                                          application to the only one who can correct it. It waits for them all the same.
     *
     * @return list<object>
     *
     * @throws Throwable When the base cannot be read.
     */
    public function documents( string $userKey , callable $roles , ?string $language = null , bool $exempt = false ) :array
    {
        $answers = [] ;

        foreach( $this->agreementsOf( $userKey ) as $agreement )
        {
            $answers[ $agreement->{ LegalAgreement::DOCUMENT } ][ $agreement->{ LegalAgreement::VERSION } ] = $agreement ;
        }

        $complete = static function( object $document , LegalTimeline $timeline ) use ( $answers , $exempt ) :void
        {
            $answered = $answers[ $document->{ Schema::_KEY } ] ?? [] ;
            $numbers  = array_keys( $answered ) ;
            $last     = $timeline->lastAnswered( $numbers ) ;

            $document->{ LegalDocument::AGREEMENT } = $last === null ? null : $answered[ $last ] ;
            $document->{ LegalDocument::BLOCKING }  = !$exempt && $timeline->isBlocking( $numbers ) ;
            $document->{ LegalDocument::PENDING }   = $timeline->isPending( $numbers ) ;
        } ;

        return $this->reader->documents( self::member( $userKey , $roles ) , $language , $complete ) ;
    }

    /**
     * Removes every answer of an account.
     *
     * @param string $userKey The key of the account.
     *
     * @return void
     *
     * @throws Throwable When the answers cannot be removed.
     */
    public function forget( string $userKey ) :void
    {
        $this->agreements->delete( [ Arango::KEY => Schema::AGENT , Arango::VALUE => $userKey ] ) ;
    }

    /**
     * Called when accounts are removed : removes their answers. A failure is logged, and the account is removed in any case.
     *
     * @param Payload $payload The notice of the model ; its `data` is the account removed, or the list of the accounts removed.
     *
     * @return void
     */
    public function onUserDeleted( Payload $payload ) :void
    {
        $data = $payload->data ;

        foreach( is_array( $data ) ? $data : [ $data ] as $user )
        {
            $userKey = is_object( $user ) ? ( $user->{ Schema::_KEY } ?? null ) : null ;

            if( !is_string( $userKey ) || $userKey === '' )
            {
                continue ;
            }

            try
            {
                $this->forget( $userKey ) ;
            }
            catch( Throwable $e )
            {
                $message = 'What the user %s, who was removed, answered to the texts cannot be removed : %s' ;

                $this->logger?->error( sprintf( $message , $userKey , $e->getMessage() ) ) ;
            }
        }
    }

    /**
     * Reads the texts that wait for a person, as {@see self::documents()} gives them.
     *
     * @param string                  $userKey  The key of their account.
     * @param callable():list<string> $roles    Returns the keys of their roles.
     * @param string|null             $language The language asked ; `null` for all of them.
     * @param bool                    $exempt   Whether nothing ever blocks them.
     *
     * @return list<object>
     *
     * @throws Throwable When the base cannot be read.
     */
    public function pending( string $userKey , callable $roles , ?string $language = null , bool $exempt = false ) :array
    {
        $documents = $this->documents( $userKey , $roles , $language , $exempt ) ;

        return array_values( array_filter
        (
            $documents ,
            static fn( object $document ) :bool => $document->{ LegalDocument::PENDING }
        )) ;
    }

    /**
     * Removes the answers of each account a model removes.
     *
     * @param Documents $users The model of the accounts.
     *
     * @return static Returns the current instance for method chaining.
     */
    public function register( Documents $users ) :static
    {
        $users->afterDelete?->connect( fn( Payload $payload ) => $this->onUserDeleted( $payload ) ) ;

        return $this ;
    }

    /**
     * Reads the answers of a person, as they are stored.
     *
     * @param string $userKey The key of their account.
     *
     * @return list<object>
     *
     * @throws Throwable When the base cannot be read.
     */
    private function agreementsOf( string $userKey ) :array
    {
        $binds = [] ;

        return $this->agreements->list
        ([
            Arango::CONDITIONS   => [ self::ownedBy( $userKey , $binds ) ] ,
            Arango::BINDS        => $binds ,
            Arango::QUERY_FIELDS => self::FIELDS ,
        ]) ;
    }

    /**
     * Inserts an answer whose key is given.
     *
     * @param array<string, mixed> $agreement The answer.
     *
     * @return bool False when this person already answered to this version : the first answer stays.
     *
     * @throws Throwable When the base cannot be written.
     */
    private function insert( array $agreement ) :bool
    {
        $options = new InsertOptions() ;

        $options->exclusive = true ; // two requests at once wait for one another

        try
        {
            $this->agreements->insert( [ Arango::DOC => $agreement , Arango::OPTIONS => $options ] ) ;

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
     * Returns what gives a person as one of those a text may be for. Their roles are read when a text needs it, and not before.
     *
     * @param string                  $userKey The key of their account.
     * @param callable():list<string> $roles   Returns the keys of their roles.
     *
     * @return callable():AudienceMember
     */
    private static function member( string $userKey , callable $roles ) :callable
    {
        return static fn() :AudienceMember => new AudienceMember( $userKey , $roles() ) ;
    }

    /**
     * Returns the current date, as it is stored.
     *
     * @return string
     */
    private function now() :string
    {
        $now = $this->clock === null ? new DateTimeImmutable() : ( $this->clock )() ;

        return $now->setTimezone( new DateTimeZone( Timezone::UTC ) )->format( Iso8601Format::DATE_TIME_ZULU ) ;
    }

    /**
     * Writes the condition that an answer is the one of a person.
     *
     * @param string               $userKey The key of their account.
     * @param array<string, mixed> $binds   The bind variables, completed.
     *
     * @return string
     *
     * @throws Throwable When the bind variable is refused.
     */
    private static function ownedBy( string $userKey , array &$binds ) :string
    {
        return equal( key( Schema::AGENT , AQL::DOC ) , aqlBind( $userKey , $binds , self::BIND_USER ) ) ;
    }

    /**
     * Reads an answer of a person, as it is stored.
     *
     * @param string $userKey The key of their account.
     * @param string $key     The key of the answer.
     *
     * @return object
     *
     * @throws Error404  When this person has no such answer. Nothing tells that it is the one of somebody else.
     * @throws Throwable When the base cannot be read.
     */
    private function read( string $userKey , string $key ) :object
    {
        $binds = [] ;

        return $this->agreements->get
        ([
            Arango::VALUE        => $key ,
            Arango::CONDITIONS   => [ self::ownedBy( $userKey , $binds ) ] ,
            Arango::BINDS        => $binds ,
            Arango::QUERY_FIELDS => self::FIELDS ,
        ])
        ?? throw new Error404( 'Not found' ) ;
    }
}
