<?php

namespace oihana\api\legal ;

use LogicException ;
use Throwable ;

use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;
use oihana\arango\models\Documents ;
use oihana\arango\models\Edges ;
use oihana\enums\Char ;
use oihana\exceptions\BindException ;
use oihana\exceptions\http\Error404 ;

use org\schema\constants\Schema ;

use xyz\oihana\schema\auth\User ;
use xyz\oihana\schema\constants\UserStatus ;
use xyz\oihana\schema\legal\LegalAgreement ;
use xyz\oihana\schema\legal\LegalRecipient ;
use xyz\oihana\schema\legal\LegalReminder ;

use function oihana\arango\db\binds\aqlBind ;
use function oihana\arango\db\binds\aqlBindCollection ;
use function oihana\arango\db\functions\arrays\length ;
use function oihana\arango\db\operations\aqlAsc ;
use function oihana\arango\db\operations\aqlFilter ;
use function oihana\arango\db\operations\aqlFor ;
use function oihana\arango\db\operations\aqlReturn ;
use function oihana\arango\db\operators\equal ;
use function oihana\arango\db\operators\greaterThan ;
use function oihana\arango\db\operators\in ;
use function oihana\arango\db\operators\logicalOr ;
use function oihana\arango\db\operators\notEqual ;
use function oihana\core\strings\betweenParentheses ;
use function oihana\core\strings\key ;

/**
 * Who a text is for, and who has not answered to it yet : what follows a text, to remind those it waits for.
 *
 * A text is for the active accounts that hold one of its roles and for those it names, or for all of them when it is for everybody.
 * Somebody it names who also holds one of its roles counts once. The roles are those given to the account itself, as for the person who
 * reads their texts. A disabled account is left out, and a machine is not an account.
 *
 * Whether the text waits for somebody is the rule of {@see LegalTimeline::isPending()}, as for {@see LegalAgreements::documents()}.
 * Nothing of it is stored : the base finds who did not answer to one of the versions that suffice, so that the persons are
 * filtered, counted and read page by page, however many they are.
 *
 * It does not look at who asks : the routes do.
 *
 * ```php
 * $recipients = new LegalRecipients( $users , $userHasRoles , $agreements , $reader ) ;
 *
 * $recipients->summary( 'personal-data' ) ;                                    // how many read it, and how many did not
 * $recipients->list   ( 'personal-data' , pending : true , activated : true ) ; // those to remind
 * ```
 *
 * @package oihana\api\legal
 * @author  Marc Alcaraz
 */
class LegalRecipients
{
    /**
     * Creates the service.
     *
     * @param Documents             $users      The model of the accounts : {@see User}.
     * @param Edges                 $userRoles  The bond between the accounts and their roles.
     * @param Documents             $agreements The model of the answers : {@see LegalAgreement}.
     * @param LegalReader           $reader     Reads the texts and their versions.
     * @param LegalReminderLog|null $reminders  The last reminder of each person ; `null` to tell nothing about them.
     */
    public function __construct
    (
        protected readonly Documents         $users ,
        protected readonly Edges             $userRoles ,
        protected readonly Documents         $agreements ,
        protected readonly LegalReader       $reader ,
        protected readonly ?LegalReminderLog $reminders = null
    )
    {
    }

    /**
     * How many persons are read at once, when nothing says otherwise.
     */
    public const int LIMIT = 50 ;

    /**
     * In a summary, the persons who never came. They are not waited for : it is their invitation that is sent again.
     */
    public const string NOT_ACTIVATED = 'notActivated' ;

    /**
     * In a summary, the persons who came at least once and have not answered.
     */
    public const string PENDING = LegalRecipient::PENDING ;

    /**
     * In a summary, every person the text is for.
     */
    public const string TOTAL = 'total' ;

    /**
     * In a summary, the persons who came at least once and for whom nothing waits.
     */
    public const string UP_TO_DATE = 'upToDate' ;

    /**
     * What an answer is called in the part of the query that finds who answered.
     */
    private const string ANSWER = 'answer' ;

    /**
     * What is read of an answer.
     */
    private const array ANSWER_FIELDS =
    [
        LegalAgreement::VERSION => Filter::DEFAULT ,
        Schema::AGENT           => Filter::DEFAULT ,
        Schema::START_TIME      => Filter::DEFAULT ,
    ] ;

    /**
     * The bind variable of the state of an account that came at least once.
     */
    private const string BIND_ACTIVATED = 'legalActivated' ;

    /**
     * The bind variable of the state of an account that is used.
     */
    private const string BIND_ACTIVE = 'legalActive' ;

    /**
     * The bind variable of the collection of the answers.
     */
    private const string BIND_ANSWERS = 'legalAnswers' ;

    /**
     * The bind variable of the collection of the roles of the accounts.
     */
    private const string BIND_BONDS = 'legalBonds' ;

    /**
     * The bind variable of the short name of the text.
     */
    private const string BIND_NAME = 'legalName' ;

    /**
     * The bind variable of an account.
     */
    private const string BIND_PERSON = 'legalPerson' ;

    /**
     * The bind variable of the keys of the accounts.
     */
    private const string BIND_PERSONS = 'legalPersons' ;

    /**
     * The bind variable of the roles the text is for.
     */
    private const string BIND_ROLES = 'legalRoles' ;

    /**
     * The bind variable of the accounts the text names.
     */
    private const string BIND_USERS = 'legalUsers' ;

    /**
     * The bind variable of the versions that suffice.
     */
    private const string BIND_VERSIONS = 'legalVersions' ;

    /**
     * What the role of an account is called in the part of the query that finds who holds one.
     */
    private const string BOND = 'bond' ;

    /**
     * What is read of an account.
     */
    private const array PERSON_FIELDS =
    [
        Schema::_KEY        => Filter::DEFAULT ,
        Schema::FAMILY_NAME => Filter::DEFAULT ,
        Schema::GIVEN_NAME  => Filter::DEFAULT ,
        User::ACTIVATED     => Filter::DEFAULT ,
    ] ;

    /**
     * Reads some persons, among those a text is for.
     *
     * @param LegalAudience $audience The audience of the text.
     * @param list<string>  $persons  The keys of their accounts.
     *
     * @return array<array-key, LegalRecipient> The persons, by the key of the account. Who the text is not for is not there.
     *
     * @throws Throwable When the base cannot be read.
     */
    public function among( LegalAudience $audience , array $persons ) :array
    {
        $scope = $persons === [] ? null : $this->scope( $audience ) ;

        if( $scope === null )
        {
            return [] ;
        }

        $keys = aqlBind( $persons , $scope[ Arango::BINDS ] , self::BIND_PERSONS ) ;

        $scope[ Arango::CONDITIONS ][] = in( key( Schema::_KEY , AQL::DOC ) , $keys ) ;

        return array_column( $this->read( $audience , [ ...$scope , Arango::LIMIT => count( $persons ) ] ) , null , Schema::_KEY ) ;
    }

    /**
     * Counts the persons a text is for.
     *
     * @param string      $name      The short name of the text.
     * @param bool|null   $pending   Those it waits for, or those it does not ; `null` for both.
     * @param bool|null   $activated Those who came at least once, or those who never did ; `null` for both.
     * @param string|null $search    What to look for in their account ; `null` for everybody.
     *
     * @return int
     *
     * @throws Error404  When there is no such text.
     * @throws Throwable When the base cannot be read.
     */
    public function count( string $name , ?bool $pending = null , ?bool $activated = null , ?string $search = null ) :int
    {
        return $this->countIn( $this->reader->audience( $name ) , $pending , $activated , $search ) ;
    }

    /**
     * Reads the persons a text is for, by their names. Each one tells whether the text waits for them, their last answer that still
     * counts, their last reminder, and whether another one may be sent now.
     *
     * @param string      $name      The short name of the text.
     * @param bool|null   $pending   Those it waits for, or those it does not ; `null` for both.
     * @param bool|null   $activated Those who came at least once, or those who never did ; `null` for both.
     * @param string|null $search    What to look for in their account ; `null` for everybody.
     * @param int         $limit     How many to read, one at least.
     * @param int         $offset    How many to leave before.
     *
     * @return list<LegalRecipient>
     *
     * @throws Error404  When there is no such text.
     * @throws Throwable When the base cannot be read.
     */
    public function list
    (
        string  $name ,
        ?bool   $pending   = null ,
        ?bool   $activated = null ,
        ?string $search    = null ,
        int     $limit     = self::LIMIT ,
        int     $offset    = 0
    )
    :array
    {
        $audience = $this->reader->audience( $name ) ;
        $scope    = $this->scope( $audience , $pending , $activated , $search ) ;

        if( $scope === null )
        {
            return [] ;
        }

        return $this->read( $audience ,
        [
            ...$scope ,
            Arango::LIMIT  => max( 1 , $limit ) , // zero would read them all
            Arango::OFFSET => max( 0 , $offset ) ,
        ]) ;
    }

    /**
     * Reads the roles given to an account, as the texts look at them.
     *
     * @param string $userKey The key of the account.
     *
     * @return list<string> The keys of the roles.
     *
     * @throws Throwable When the base cannot be read.
     */
    public function rolesOf( string $userKey ) :array
    {
        $binds = [] ;
        $user  = $this->users->collection . Char::SLASH . $userKey ;

        $bonds = $this->userRoles->list
        ([
            Arango::CONDITIONS   => [ equal( key( Schema::_FROM , AQL::DOC ) , aqlBind( $user , $binds , self::BIND_PERSON ) ) ] ,
            Arango::BINDS        => $binds ,
            Arango::QUERY_FIELDS => [ Schema::_TO => Filter::DEFAULT ] ,
        ]) ;

        return array_map( static fn( string $role ) :string => basename( $role ) , array_column( $bonds , Schema::_TO ) ) ;
    }

    /**
     * Counts the persons a text is for, by where they are with it. The three groups never share anybody, and hold them all.
     *
     * @param string $name The short name of the text.
     *
     * @return array<string, int> The numbers : {@see self::NOT_ACTIVATED}, {@see self::PENDING}, {@see self::TOTAL} and
     *                            {@see self::UP_TO_DATE}.
     *
     * @throws Error404  When there is no such text.
     * @throws Throwable When the base cannot be read.
     */
    public function summary( string $name ) :array
    {
        $audience     = $this->reader->audience( $name ) ;
        $notActivated = $this->countIn( $audience , activated : false ) ;
        $pending      = $this->countIn( $audience , pending : true  , activated : true ) ;
        $upToDate     = $this->countIn( $audience , pending : false , activated : true ) ;

        return
        [
            self::NOT_ACTIVATED => $notActivated ,
            self::PENDING       => $pending ,
            self::TOTAL         => $notActivated + $pending + $upToDate ,
            self::UP_TO_DATE    => $upToDate ,
        ] ;
    }

    /**
     * Writes how many times a person answered to one of the versions that suffice.
     *
     * The answers are found person by person, by the index on their `agent` : a list of all of them, read once, would be read again
     * for each person.
     *
     * @param LegalAudience        $audience The audience of the text.
     * @param array<string, mixed> $binds    The bind variables, completed.
     *
     * @return string
     *
     * @throws Throwable When a bind variable is refused, or when a date of a version cannot be read.
     */
    private function answered( LegalAudience $audience , array &$binds ) :string
    {
        $answers  = aqlBindCollection( $this->agreements->collection , $binds , self::BIND_ANSWERS ) ;
        $name     = aqlBind( $audience->name         , $binds , self::BIND_NAME     ) ;
        $versions = aqlBind( $audience->sufficient() , $binds , self::BIND_VERSIONS ) ;

        return self::found( self::ANSWER , $answers ,
        [
            equal( key( Schema::AGENT            , self::ANSWER ) , key( Schema::_KEY , AQL::DOC ) ) ,
            equal( key( LegalAgreement::DOCUMENT , self::ANSWER ) , $name     ) ,
            in   ( key( LegalAgreement::VERSION  , self::ANSWER ) , $versions ) ,
        ]) ;
    }

    /**
     * Reads what some persons answered to a text.
     *
     * @param string       $name    The short name of the text.
     * @param list<string> $persons The keys of their accounts.
     *
     * @return array<array-key, array<int, object>> The answers, by the key of the account, then by the number of the version.
     *
     * @throws Throwable When the base cannot be read.
     */
    private function answersOf( string $name , array $persons ) :array
    {
        if( $persons === [] )
        {
            return [] ;
        }

        $answers = [] ;
        $binds   = [] ;

        $agreements = $this->agreements->list
        ([
            Arango::CONDITIONS =>
            [
                in   ( key( Schema::AGENT            , AQL::DOC ) , aqlBind( $persons , $binds , self::BIND_PERSONS ) ) ,
                equal( key( LegalAgreement::DOCUMENT , AQL::DOC ) , aqlBind( $name    , $binds , self::BIND_NAME    ) ) ,
            ] ,
            Arango::BINDS        => $binds ,
            Arango::QUERY_FIELDS => self::ANSWER_FIELDS ,
        ]) ;

        foreach( $agreements as $agreement )
        {
            $answers[ $agreement->{ Schema::AGENT } ][ $agreement->{ LegalAgreement::VERSION } ] = $agreement ;
        }

        return $answers ;
    }

    /**
     * Counts the persons of an audience.
     *
     * @param LegalAudience $audience  The audience of the text.
     * @param bool|null     $pending   Those it waits for, or those it does not ; `null` for both.
     * @param bool|null     $activated Those who came at least once, or those who never did ; `null` for both.
     * @param string|null   $search    What to look for in their account ; `null` for everybody.
     *
     * @return int
     *
     * @throws Throwable When the base cannot be read.
     */
    private function countIn
    (
        LegalAudience $audience ,
        ?bool         $pending   = null ,
        ?bool         $activated = null ,
        ?string       $search    = null
    )
    :int
    {
        $scope = $this->scope( $audience , $pending , $activated , $search ) ;

        return $scope === null ? 0 : $this->users->count( $scope ) ;
    }

    /**
     * Writes how many documents of a collection answer some conditions, about the account that is read.
     *
     * @param string       $name       What a document is called in the conditions.
     * @param string       $collection The bind variable of the collection.
     * @param list<string> $conditions The conditions.
     *
     * @return string
     */
    private static function found( string $name , string $collection , array $conditions ) :string
    {
        return length
        ([
            aqlFor([ AQL::DOC_REF => $name , AQL::IN => $collection ]) ,
            aqlFilter( $conditions ) ,
            aqlReturn( 1 ) ,
        ]) ;
    }

    /**
     * Writes how many of the roles a text is for a person holds.
     *
     * @param list<string>         $roles The keys of the roles.
     * @param array<string, mixed> $binds The bind variables, completed.
     *
     * @return string
     *
     * @throws LogicException When the bond does not tell the collection of the roles.
     * @throws BindException  When a bind variable is refused.
     */
    private function held( array $roles , array &$binds ) :string
    {
        $collection = $this->userRoles->to?->collection
                   ?? throw new LogicException( 'The bond of the roles of the accounts does not tell where the roles are' ) ;

        $bonds = aqlBindCollection( $this->userRoles->collection , $binds , self::BIND_BONDS ) ;
        $ids   = array_map( static fn( string $role ) :string => $collection . Char::SLASH . $role , $roles ) ;

        return self::found( self::BOND , $bonds ,
        [
            equal( key( Schema::_FROM , self::BOND ) , key( Schema::_ID , AQL::DOC ) ) ,
            in   ( key( Schema::_TO   , self::BOND ) , aqlBind( $ids , $binds , self::BIND_ROLES ) ) ,
        ]) ;
    }

    /**
     * Writes the condition that a text names somebody, or one of their roles.
     *
     * @param LegalAudience        $audience The audience of the text : it names somebody at least.
     * @param array<string, mixed> $binds    The bind variables, completed.
     *
     * @return string
     *
     * @throws LogicException When the bond does not tell the collection of the roles.
     * @throws BindException  When a bind variable is refused.
     */
    private function named( LegalAudience $audience , array &$binds ) :string
    {
        $roles = $audience->roles === [] ? null : greaterThan( $this->held( $audience->roles , $binds ) , 0 ) ;
        $users = $audience->users === [] ? null : in( key( Schema::_KEY , AQL::DOC ) , aqlBind( $audience->users , $binds , self::BIND_USERS ) ) ;

        return $roles === null || $users === null ? $roles ?? $users ?? 'false' : betweenParentheses( logicalOr( $users , $roles ) ) ;
    }

    /**
     * Writes the order the persons are read in : by their names, then by their key. Two persons of the same name would otherwise
     * change places from one page to the next, and one of them would not be shown.
     *
     * @return list<string>
     */
    private static function order() :array
    {
        $fields = [ Schema::FAMILY_NAME , Schema::GIVEN_NAME , Schema::_KEY ] ;

        return array_map( static fn( string $field ) :string => aqlAsc( key( $field , AQL::DOC ) ) , $fields ) ;
    }

    /**
     * Reads the persons of an audience, with where each one is with the text.
     *
     * @param LegalAudience        $audience The audience of the text.
     * @param array<string, mixed> $options  Which ones : the options of the model.
     *
     * @return list<LegalRecipient>
     *
     * @throws Throwable When the base cannot be read.
     */
    private function read( LegalAudience $audience , array $options ) :array
    {
        $persons = $this->users->list
        ([
            ...$options ,
            Arango::QUERY_FIELDS => self::PERSON_FIELDS ,
            Arango::SORT         => self::order() ,
        ]) ;

        $keys      = array_column( $persons , Schema::_KEY ) ;
        $answers   = $this->answersOf( $audience->name , $keys ) ;
        $reminders = $this->reminders?->of( $keys ) ;

        $tell = function( object $person ) use ( $audience , $answers , $reminders ) :LegalRecipient
        {
            $key       = $person->{ Schema::_KEY } ;
            $recipient = $this->recipient( $person , $audience , $answers[ $key ] ?? [] ) ;

            if( $reminders !== null )
            {
                $this->remindable( $recipient , $reminders[ $key ] ?? null ) ;
            }

            return $recipient ;
        } ;

        return array_map( $tell , $persons ) ;
    }

    /**
     * Tells where a person is with a text.
     *
     * @param object             $person   The account, as it is stored.
     * @param LegalAudience      $audience The audience of the text.
     * @param array<int, object> $answers  Their answers to the text, by the number of the version.
     *
     * @return LegalRecipient
     *
     * @throws Throwable When a date of a version cannot be read.
     */
    private function recipient( object $person , LegalAudience $audience , array $answers ) :LegalRecipient
    {
        $numbers   = array_keys( $answers ) ;
        $last      = $audience->timeline->lastAnswered( $numbers ) ;
        $recipient = new LegalRecipient
        ([
            LegalRecipient::ACTIVATED => ( $person->{ User::ACTIVATED } ?? null ) === true ,
            LegalRecipient::PENDING   => $audience->isPending( $numbers ) ,
            Schema::_KEY              => $person->{ Schema::_KEY } ,
            Schema::FAMILY_NAME       => $person->{ Schema::FAMILY_NAME } ?? null ,
            Schema::GIVEN_NAME        => $person->{ Schema::GIVEN_NAME  } ?? null ,
        ]) ;

        if( $last !== null )
        {
            $recipient->agreement = new LegalAgreement
            ([
                LegalAgreement::VERSION => $last ,
                Schema::START_TIME      => $answers[ $last ]->{ Schema::START_TIME } ,
            ]) ;
        }

        return $recipient ;
    }

    /**
     * Completes a person with their last reminder, and whether another one may be sent now.
     *
     * @param LegalRecipient $recipient The person, completed.
     * @param object|null    $reminder  Their last reminder, as it is stored ; `null` when there is none.
     *
     * @return void
     *
     * @throws Throwable When the date of the reminder cannot be read.
     */
    private function remindable( LegalRecipient $recipient , ?object $reminder ) :void
    {
        $recipient->remindable = $recipient->pending && $recipient->activated && !$this->reminders?->isRecent( $reminder ) ;

        if( $reminder !== null )
        {
            $recipient->reminder = new LegalReminder
            ([
                Schema::ACTION_STATUS => $reminder->{ Schema::ACTION_STATUS } ,
                Schema::START_TIME    => $reminder->{ Schema::START_TIME    } ,
            ]) ;
        }
    }

    /**
     * Writes which accounts are read : what a list and a count share.
     *
     * @param LegalAudience $audience  The audience of the text.
     * @param bool|null     $pending   Those it waits for, or those it does not ; `null` for both.
     * @param bool|null     $activated Those who came at least once, or those who never did ; `null` for both.
     * @param string|null   $search    What to look for in their account ; `null` for everybody.
     *
     * @return array<string, mixed>|null The options of the model ; `null` when nobody can answer to them.
     *
     * @throws Throwable When a bind variable is refused, or when a date of a version cannot be read.
     */
    private function scope
    (
        LegalAudience $audience ,
        ?bool         $pending   = null ,
        ?bool         $activated = null ,
        ?string       $search    = null
    )
    :?array
    {
        $waits = $audience->sufficient() !== [] ;

        $named = $audience->roles !== [] || $audience->users !== [] ;

        if( ( $pending === true && !$waits ) || ( $audience->restricted && !$named ) )
        {
            return null ;
        }

        $binds      = [] ;
        $conditions = [ equal( key( User::STATUS , AQL::DOC ) , aqlBind( UserStatus::ACTIVE , $binds , self::BIND_ACTIVE ) ) ] ;

        if( $named )
        {
            $conditions[] = $this->named( $audience , $binds ) ;
        }

        if( $activated !== null )
        {
            $came         = aqlBind( true , $binds , self::BIND_ACTIVATED ) ;
            $field        = key( User::ACTIVATED , AQL::DOC ) ;
            $conditions[] = $activated ? equal( $field , $came ) : notEqual( $field , $came ) ;
        }

        if( $pending !== null && $waits )
        {
            $answered     = $this->answered( $audience , $binds ) ;
            $conditions[] = $pending ? equal( $answered , 0 ) : greaterThan( $answered , 0 ) ;
        }

        return
        [
            Arango::BINDS      => $binds ,
            Arango::CONDITIONS => $conditions ,
            Arango::SEARCH     => $search ,
        ] ;
    }
}
