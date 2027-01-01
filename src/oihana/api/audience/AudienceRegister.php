<?php

namespace oihana\api\audience ;

use Throwable ;

use oihana\api\enums\AudienceField ;
use oihana\api\exceptions\InvalidFieldsException ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;
use oihana\arango\models\Documents ;
use oihana\enums\Char ;
use oihana\models\interfaces\ListModel ;
use oihana\signals\notices\Payload ;

use org\schema\constants\Schema ;

use Psr\Log\LoggerInterface ;

use function oihana\api\helpers\arrays\documentNames ;
use function oihana\arango\db\binds\aqlBind ;
use function oihana\arango\db\operators\in ;
use function oihana\core\strings\key ;

/**
 * Who reads the things of a model : everybody, or some profiles, some roles and some people ({@see AudienceField}).
 *
 * - Empty lists, sent by somebody, open a thing to everybody. Nothing else does : `restricted` stays when an account or a role is
 *   removed, so a thing whose last reader is gone is read by nobody.
 * - A key that is added must exist. One the thing already holds is not checked again : a role removed since then would keep people from
 *   changing the rest.
 * - An account that is removed leaves every list ({@see self::register()}). The key of a role or of a profile that is removed stays, and
 *   gives nothing to anybody.
 * - A thing is for profiles only where their model is given. Whoever does not know them yet may choose the roles and the people of a
 *   thing that has none, and of no other : they would change its readers without a word.
 *
 * ```php
 * $audience = new AudienceRegister( $guides , $roles , $users , $logger )->register( $users ) ;
 *
 * $audience->chosen( [ '2101' ] , [ '73005' ] ) ; // [ 'roles' => [ '2101' ] , 'users' => [ '73005' ] , 'restricted' => true ]
 * $audience->chosen( [] , [] ) ;                  // [ 'roles' => [] , 'users' => [] , 'restricted' => false ]
 * ```
 *
 * @package oihana\api\audience
 * @author  Marc Alcaraz
 */
class AudienceRegister
{
    /**
     * Creates the register.
     *
     * @param Documents            $things   The model of what is read.
     * @param ListModel            $roles    The model of the roles.
     * @param ListModel            $users    The model of the accounts.
     * @param LoggerInterface|null $logger   Where a failure is told, when an account is removed.
     * @param ListModel|null       $profiles The model of the profiles of accounts ; `null` when nothing is for a profile.
     */
    public function __construct
    (
        private readonly Documents        $things ,
        private readonly ListModel        $roles ,
        private readonly ListModel        $users ,
        private readonly ?LoggerInterface $logger   = null ,
        private readonly ?ListModel       $profiles = null
    )
    {
    }

    /**
     * The bind variable of the keys that are looked for.
     */
    private const string BIND_KEYS = 'audienceKeys' ;

    /**
     * Returns what is written of the readers somebody chose.
     *
     * @param list<string>      $roles    The keys of the roles, each once.
     * @param list<string>      $users    The keys of the accounts, each once.
     * @param object|null       $thing    The thing as it is stored ; `null` when it is about to be created.
     * @param list<string>|null $profiles The keys of the profiles, each once ; `null` when nothing was told of them.
     *
     * @return array{profiles?: list<string>, roles: list<string>, users: list<string>, restricted: bool} The profiles when they were told.
     *
     * @throws InvalidFieldsException When a key that is added does not exist, or when the profiles of the thing are not told.
     * @throws Throwable              When the base cannot be read.
     */
    public function chosen( array $roles , array $users , ?object $thing = null , ?array $profiles = null ) :array
    {
        $errors =
        [
            ...$this->profileErrors( $profiles , $thing ) ,
            ...self::unknown( AudienceField::ROLES , $roles , $thing , $this->roles ) ,
            ...self::unknown( AudienceField::USERS , $users , $thing , $this->users ) ,
        ] ;

        if( $errors !== [] )
        {
            throw new InvalidFieldsException( $errors ) ;
        }

        return
        [
            ...( $profiles === null ? [] : [ AudienceField::PROFILES => $profiles ] ) ,
            AudienceField::ROLES      => $roles ,
            AudienceField::USERS      => $users ,
            AudienceField::RESTRICTED => $roles !== [] || $users !== [] || ( $profiles ?? [] ) !== [] ,
        ] ;
    }

    /**
     * Returns what is written of a thing nobody reads yet : its readers are to be chosen.
     *
     * @return array{roles: list<string>, users: list<string>, restricted: bool}
     */
    public function closed() :array
    {
        return [ AudienceField::ROLES => [] , AudienceField::USERS => [] , AudienceField::RESTRICTED => true ] ;
    }

    /**
     * Takes an account out of every list. Each thing stays closed, even without a reader, and the date it was changed stays too.
     *
     * @param string $userKey The key of the account.
     *
     * @return void
     *
     * @throws Throwable When the base cannot be written.
     */
    public function forget( string $userKey ) :void
    {
        $this->things->arrayPurgeRef
        ([
            Arango::COUNT => true ,
            Arango::FIELD => AudienceField::USERS ,
            Arango::TOUCH => false ,
            Arango::VALUE => $userKey ,
        ]) ;
    }

    /**
     * Whether a thing is for some readers only, as {@see \oihana\api\helpers\audience\audienceCondition()} asks it to the base.
     *
     * @param object $thing The thing as it is stored.
     *
     * @return bool
     */
    public static function isRestricted( object $thing ) :bool
    {
        return ( $thing->{ AudienceField::RESTRICTED } ?? null ) === true
            || ( $thing->{ AudienceField::PROFILES } ?? [] ) !== []
            || ( $thing->{ AudienceField::ROLES    } ?? [] ) !== []
            || ( $thing->{ AudienceField::USERS    } ?? [] ) !== [] ;
    }

    /**
     * Takes the accounts a model has just removed out of every list. A failure is told and stops nothing : a key that is left matches
     * nobody.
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

            if( !is_string( $userKey ) || $userKey === Char::EMPTY )
            {
                continue ;
            }

            try
            {
                $this->forget( $userKey ) ;
            }
            catch( Throwable $error )
            {
                $message = 'The user %s, who was removed, cannot be taken out of the readers they were chosen among : %s' ;

                $this->logger?->error( sprintf( $message , $userKey , $error->getMessage() ) ) ;
            }
        }
    }

    /**
     * Returns the names of the profiles : they may be the same in every installation, their keys are not. Two profiles may have the same
     * name : see {@see self::sharedNames()}.
     *
     * @return array<array-key, string> The names, by key ; empty when nothing is for a profile here.
     *
     * @throws Throwable When the base cannot be read.
     */
    public function profileNames() :array
    {
        return $this->profiles === null ? [] : self::namesOf( $this->profiles ) ;
    }

    /**
     * Takes each account a model removes out of every list.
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
     * Returns the names of the roles : they are the same in every installation, their keys are not.
     *
     * @return array<array-key, string> The names, by key.
     *
     * @throws Throwable When the base cannot be read.
     */
    public function roleNames() :array
    {
        return self::namesOf( $this->roles ) ;
    }

    /**
     * Returns the names several documents have : they do not tell which one is meant.
     *
     * @param array<array-key, string> $names The names, by key.
     *
     * @return list<string> Each once.
     *
     * @example
     * ```php
     * AudienceRegister::sharedNames( [ '4101' => 'Seller' , '4102' => 'Buyer' , '4103' => 'Seller' ] ) ; // [ 'Seller' ]
     * ```
     */
    public static function sharedNames( array $names ) :array
    {
        return array_values( array_unique( array_diff_key( $names , array_unique( $names ) ) ) ) ;
    }

    /**
     * Returns the names of the documents of a model.
     *
     * @param ListModel $model The model.
     *
     * @return array<array-key, string> The names, by key.
     *
     * @throws Throwable When the base cannot be read.
     */
    private static function namesOf( ListModel $model ) :array
    {
        return documentNames( $model->list( [ Arango::QUERY_FIELDS => [ Schema::_KEY => Filter::DEFAULT , Schema::NAME => Filter::DEFAULT ] ] ) ) ;
    }

    /**
     * Tells what is wrong with the profiles somebody chose, or did not tell.
     *
     * @param list<string>|null $profiles The keys of the profiles ; `null` when nothing was told of them.
     * @param object|null       $thing    The thing as it is stored, if any.
     *
     * @return array<string, string> The error, by field ; empty when there is none.
     *
     * @throws Throwable When the base cannot be read.
     */
    private function profileErrors( ?array $profiles , ?object $thing ) :array
    {
        $field = AudienceField::PROFILES ;

        if( $profiles === null )
        {
            return ( $thing->{ $field } ?? [] ) === [] ? [] : [ $field => sprintf( '%s must be sent with %s' , $field , AudienceField::ROLES ) ] ;
        }

        return $this->profiles === null ? [ $field => $field . ' is not expected here' ] : self::unknown( $field , $profiles , $thing , $this->profiles ) ;
    }

    /**
     * Tells which keys do not exist, among those a thing does not hold yet.
     *
     * @param string       $field The field that holds them.
     * @param list<string> $keys  The keys.
     * @param object|null  $thing The thing as it is stored, if any.
     * @param ListModel    $model The model they are looked for in.
     *
     * @return array<string, string> The error, by field ; empty when all of them exist.
     *
     * @throws Throwable When the base cannot be read.
     */
    private static function unknown( string $field , array $keys , ?object $thing , ListModel $model ) :array
    {
        $held  = array_filter( (array) ( $thing->{ $field } ?? [] ) , is_string( ... ) ) ;
        $added = array_values( array_diff( $keys , $held ) ) ;

        if( $added === [] )
        {
            return [] ;
        }

        $binds = [] ;
        $found = $model->list
        ([
            Arango::CONDITIONS   => [ in( key( Schema::_KEY , AQL::DOC ) , aqlBind( $added , $binds , self::BIND_KEYS ) ) ] ,
            Arango::BINDS        => $binds ,
            Arango::LIMIT        => count( $added ) ,
            Arango::QUERY_FIELDS => [ Schema::_KEY => Filter::DEFAULT ] ,
        ]) ;

        $unknown = array_diff( $added , array_filter( array_column( $found , Schema::_KEY ) , is_string( ... ) ) ) ;

        return $unknown === [] ? [] : [ $field => sprintf( '%s names what does not exist : %s' , $field , implode( ', ' , $unknown ) ) ] ;
    }
}
