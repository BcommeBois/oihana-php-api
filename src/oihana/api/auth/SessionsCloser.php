<?php

namespace oihana\api\auth ;

use Throwable ;

use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;
use oihana\arango\models\Documents ;

use oihana\enums\http\HttpStatusCode ;

use oihana\zitadel\enums\ZitadelOutput ;
use oihana\zitadel\ZitadelClient ;

use org\iso\Iso8601Format ;
use org\schema\constants\Schema ;

use Psr\Log\LoggerInterface ;

use xyz\oihana\schema\auth\Session ;
use xyz\oihana\schema\constants\SessionRevocationReason ;

/**
 * Closes the sessions of everyone at once, after a security incident.
 *
 * It is done in two steps, so that the accesses are cut even when Zitadel does not answer :
 *
 * 1. {@see self::close()} writes the sessions closed in the base, and refuses the access tokens issued until now
 *    (`tokensInvalidBefore`). Both are one query : all of it is written, or nothing is.
 * 2. {@see self::tellZitadel()} closes the same sessions in Zitadel, one by one.
 *
 * ```php
 * $closer = new SessionsCloser( $sessions , $users , $zitadelClient ) ;
 *
 * $closed = $closer->close( keptSession : '9001' , keptTokenIssuedAt : $jwt->iat ) ;
 * $told   = $closer->tellZitadel( $closed->sids , budget : 20 ) ;
 *
 * echo $closed->sessions , ' closed, ' , count( $closed->sids ) - $told , ' still open in Zitadel' ;
 * ```
 *
 * ⚠️ A stolen password still opens a new session, and a service account has a key, not a session : neither is stopped here.
 *
 * @package oihana\api\auth
 * @author  Marc Alcaraz
 */
class SessionsCloser
{
    /**
     * Creates the closer.
     *
     * @param Documents              $sessions The model of the sessions.
     * @param Documents              $users    The model of the accounts.
     * @param ZitadelClient|null     $zitadel  The client of Zitadel ; `null` : no session is closed there.
     * @param int                    $timeout  The seconds Zitadel has to answer for one session.
     * @param LoggerInterface|null   $logger   Where the sessions Zitadel did not close are told.
     * @param callable():float|null  $clock    Returns the current time, in seconds ; `null` to read the one of the system.
     */
    public function __construct
    (
        protected readonly Documents        $sessions ,
        protected readonly Documents        $users ,
        protected readonly ?ZitadelClient   $zitadel = null ,
        protected readonly int              $timeout = self::DEFAULT_TIMEOUT ,
        protected readonly ?LoggerInterface $logger  = null ,
        ?callable                           $clock   = null
    )
    {
        $this->clock = $clock ;
    }

    /**
     * What has to be typed before the sessions of everyone are closed. It is never translated.
     */
    public const string CONFIRMATION_PHRASE = 'REVOKE-ALL' ;

    /**
     * The seconds Zitadel has to answer for one session, by default.
     */
    public const int DEFAULT_TIMEOUT = 2 ;

    /**
     * Closes the sessions and cuts the tokens of the accounts, in one query.
     *
     * `expiresAt` is emptied, as for any session closed : the base removes a session at that date, and a closed one is what tells
     * that a renewal comes from it.
     */
    private const string QUERY = <<<'AQL'
        LET sids =
        (
            FOR s IN @@sessions
                FILTER s.active == true
                FILTER s.userId NOT IN @spared
                FILTER @keptSession == null || ( s._key != @keptSession && ( @keptSid == null || s.id != @keptSid ) )
                UPDATE s WITH { active : false , revokedAt : @now , expiresAt : null , modified : @now , revocationReason : @reason } IN @@sessions
                RETURN OLD.id
        )
        LET accounts =
        (
            FOR u IN @@users
                FILTER u._key NOT IN @spared
                FILTER u._key != @keptAccount || @keptCutoff != null
                UPDATE u WITH { tokensInvalidBefore : u._key == @keptAccount ? @keptCutoff : @cutoff } IN @@users
                RETURN 1
        )
        RETURN { sessions : LENGTH( sids ) , accounts : LENGTH( accounts ) , sids : sids }
        AQL ;

    /**
     * The fields of what the query answers.
     */
    private const string ROW_ACCOUNTS = 'accounts' ;
    private const string ROW_SESSIONS = 'sessions' ;
    private const string ROW_SIDS     = 'sids'     ;

    /**
     * The injected clock, if any.
     *
     * @var callable():float|null
     */
    private $clock ;

    /**
     * Closes the active sessions, and refuses the access tokens issued until now.
     *
     * A session of the same Zitadel sign-in as the kept one is kept too : closing it there would close the kept one, and the
     * next renewal of the kept one would be refused. The account of the kept session loses the tokens issued before the one it
     * uses.
     *
     * @param list<string> $sparedAccounts    The keys of the accounts left as they are.
     * @param string|null  $keptSession       The key of the session to keep ; `null`, or the key of none : no session is kept.
     * @param int|null     $keptTokenIssuedAt When the token used by the kept session was issued, in seconds (`iat`) ; `null` :
     *                                        the tokens of its account are not touched.
     *
     * @return ClosedSessions What was closed.
     *
     * @throws Throwable When the base cannot be read or written : nothing is closed.
     */
    public function close( array $sparedAccounts = [] , ?string $keptSession = null , ?int $keptTokenIssuedAt = null ) :ClosedSessions
    {
        $kept        = $this->keptSession( $keptSession ) ;
        $keptAccount = $this->text( $kept , Session::USER_ID ) ;

        $rows = $this->sessions->getDocuments( self::QUERY ,
        [
            '@sessions'   => $this->sessions->collection ,
            '@users'      => $this->users->collection ,
            'cutoff'      => time() ,
            'keptAccount' => $keptAccount ,
            'keptCutoff'  => $keptTokenIssuedAt ,
            'keptSession' => $this->text( $kept , Schema::_KEY ) ,
            'keptSid'     => $this->text( $kept , Schema::ID ) ,
            'now'         => gmdate( Iso8601Format::DATE_TIME_ZULU ) ,
            'reason'      => SessionRevocationReason::EMERGENCY_REVOKE ,
            'spared'      => $sparedAccounts ,
        ] , [] , true ) ;

        $row  = (array) ( $rows[ 0 ] ?? [] ) ;
        $sids = array_filter( (array) ( $row[ self::ROW_SIDS ] ?? [] ) , static fn( mixed $sid ) :bool => is_string( $sid ) && $sid !== '' ) ;

        return new ClosedSessions
        (
            sessions    : (int) ( $row[ self::ROW_SESSIONS ] ?? 0 ) ,
            accounts    : (int) ( $row[ self::ROW_ACCOUNTS ] ?? 0 ) ,
            sids        : array_values( array_unique( $sids ) ) ,
            keptAccount : $keptAccount ,
        ) ;
    }

    /**
     * Closes sessions in Zitadel, one by one. It never throws : a session Zitadel does not close is logged, and is refused by
     * the API in any case.
     *
     * @param list<string>         $sids   The identifiers of the sessions in Zitadel.
     * @param int|null             $budget The seconds all of them have : once spent, the others are left open there. `null` : no limit.
     * @param callable():void|null $onEach Called after each session.
     *
     * @return int The number of sessions closed there, those already gone included.
     */
    public function tellZitadel( array $sids , ?int $budget = null , ?callable $onEach = null ) :int
    {
        if( $this->zitadel === null )
        {
            return 0 ;
        }

        $closed = 0 ;
        $start  = $this->now() ;

        foreach( $sids as $index => $sid )
        {
            if( $budget !== null && $this->now() - $start >= $budget )
            {
                $this->logger?->warning( sprintf( 'Zitadel was too slow : %d sessions closed here were not closed there.' , count( $sids ) - $index ) ) ;
                break ;
            }

            if( $this->closeInZitadel( $sid ) )
            {
                $closed++ ;
            }

            if( $onEach !== null )
            {
                $onEach() ;
            }
        }

        return $closed ;
    }

    /**
     * Closes one session in Zitadel.
     *
     * @param string $sid The identifier of the session in Zitadel.
     *
     * @return bool Whether it is closed there, or was already gone.
     */
    private function closeInZitadel( string $sid ) :bool
    {
        try
        {
            $result = $this->zitadel?->revokeSession( $sid , $this->timeout ) ?? [] ;
        }
        catch( Throwable $exception )
        {
            $this->logger?->warning( sprintf( 'Zitadel did not close the session %s : %s' , $sid , $exception->getMessage() ) ) ;
            return false ;
        }

        $status = $result[ ZitadelOutput::STATUS ] ?? 0 ;

        if( ( $result[ ZitadelOutput::SUCCESS ] ?? false ) || $status === HttpStatusCode::NOT_FOUND )
        {
            return true ;
        }

        $this->logger?->warning( sprintf( 'Zitadel did not close the session %s : status %s, %s' , $sid , $status , $result[ ZitadelOutput::ERROR ] ?? '?' ) ) ;

        return false ;
    }

    /**
     * Reads the session to keep.
     *
     * @param string|null $key Its key.
     *
     * @return object|null The session, or `null` when none is kept.
     *
     * @throws Throwable When the base cannot be read.
     */
    private function keptSession( ?string $key ) :?object
    {
        if( $key === null || $key === '' )
        {
            return null ;
        }

        $session = $this->sessions->get
        ([
            Arango::KEY          => Schema::_KEY ,
            Arango::VALUE        => $key ,
            Arango::QUERY_FIELDS => array_fill_keys( [ Schema::_KEY , Schema::ID , Session::USER_ID ] , Filter::DEFAULT ) ,
        ]) ;

        return is_object( $session ) ? $session : null ;
    }

    /**
     * Returns the current time.
     *
     * @return float The seconds.
     */
    private function now() :float
    {
        return $this->clock === null ? microtime( true ) : ( $this->clock )() ;
    }

    /**
     * A text field of a session.
     *
     * @param object|null $session The session.
     * @param string      $field   The name of the field.
     *
     * @return string|null The text, `null` when it has none.
     */
    private function text( ?object $session , string $field ) :?string
    {
        $value = $session->{ $field } ?? null ;

        return is_string( $value ) && $value !== '' ? $value : null ;
    }
}
