<?php

namespace oihana\api\auth ;

use Throwable ;

use oihana\api\enums\AccountPhotoOutcome ;
use oihana\api\init\AfterResponse ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;
use oihana\arango\models\Documents ;
use oihana\enums\http\UriScheme ;
use oihana\exceptions\BindException ;
use oihana\medias\MediaPortraitFallback ;
use oihana\zitadel\ZitadelClient ;

use org\schema\constants\Schema ;

use Psr\Log\LoggerInterface ;

use xyz\oihana\schema\auth\User ;

use function oihana\arango\db\binds\aqlBind ;
use function oihana\arango\db\operators\in ;
use function oihana\core\accessors\getKeyValue ;
use function oihana\core\strings\key ;

/**
 * The photo each user has in Zitadel, for one who has none in the media library.
 *
 * Only its address is kept, in the record of the user (`accountImage`) : the photo is never copied, and nothing is ever
 * written in Zitadel. The address is read again each time the user signs in, once the response is sent, so that nobody waits
 * for it. {@see self::refreshAll()} reads those of everyone, for a user who does not come back.
 *
 * A user may leave this photo aside (`accountImageHidden`) : without that choice, taking out the photo of the media library
 * would bring back that of Zitadel, and he could never be shown without one.
 *
 * ```php
 * $photos = new AccountPhotos( $users , $zitadel , $afterResponse ) ;
 *
 * $photos->refresh( '12' ) ;           // he signs in
 * $photos->addresses( [ '12' , '7' ] ) ; // [ '12' => 'https://id.example.org/assets/v1/…/avatar' ]
 * $photos->hide( '12' , true ) ;
 * $photos->addresses( [ '12' , '7' ] ) ; // []
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\auth
 */
final readonly class AccountPhotos implements MediaPortraitFallback
{
    /**
     * Creates the service.
     *
     * @param Documents            $users         The model of the users.
     * @param ZitadelClient|null   $zitadel       The client of Zitadel ; null when there is none : no address is ever read.
     * @param AfterResponse|null   $afterResponse What keeps a task for after the response ; null to run it at once.
     * @param LoggerInterface|null $logger        The logger of a reading that fails.
     */
    public function __construct
    (
        private Documents        $users ,
        private ?ZitadelClient   $zitadel       = null ,
        private ?AfterResponse   $afterResponse = null ,
        private ?LoggerInterface $logger        = null
    )
    {
    }

    /**
     * Where the address of the photo is, in the answer of Zitadel. Zitadel leaves it out for a user without a photo.
     */
    private const string AVATAR = 'user.human.profile.avatarUrl' ;

    /**
     * The bind variable of the keys of the users.
     */
    private const string BIND_KEYS = 'accountPhotosKeys' ;

    /**
     * What is read of a user before asking Zitadel for the photo.
     */
    private const array FIELDS =
    [
        Schema::_KEY        => Filter::DEFAULT ,
        Schema::IDENTIFIER  => Filter::DEFAULT ,
        User::ACCOUNT_IMAGE => Filter::DEFAULT ,
    ] ;

    /**
     * Returns the address of the photo of several users, read at once. One who has none, or left it aside, is left out.
     *
     * @param list<string> $persons The keys of the users.
     *
     * @return array<array-key, string> The addresses, by the key of the user.
     *
     * @throws BindException
     */
    public function addresses( array $persons ) :array
    {
        if ( $persons === [] )
        {
            return [] ;
        }

        $addresses = [] ;
        $binds     = [] ;
        $keys      = array_values( array_unique( $persons ) ) ;

        $users = $this->users->list
        ([
            Arango::CONDITIONS   => [ in( key( Schema::_KEY , AQL::DOC ) , aqlBind( $keys , $binds , self::BIND_KEYS ) ) ] ,
            Arango::BINDS        => $binds ,
            Arango::LIMIT        => count( $keys ) ,
            Arango::QUERY_FIELDS =>
            [
                Schema::_KEY               => Filter::DEFAULT ,
                User::ACCOUNT_IMAGE        => Filter::DEFAULT ,
                User::ACCOUNT_IMAGE_HIDDEN => Filter::DEFAULT ,
            ] ,
        ]) ;

        foreach ( $users as $user )
        {
            $key     = is_object( $user ) ? ( $user->{ Schema::_KEY        } ?? null ) : null ;
            $address = is_object( $user ) ? ( $user->{ User::ACCOUNT_IMAGE } ?? null ) : null ;

            if ( is_object( $user ) && is_string( $key ) && self::isSafe( $address ) && ( $user->{ User::ACCOUNT_IMAGE_HIDDEN } ?? null ) !== true )
            {
                $addresses[ $key ] = $address ;
            }
        }

        return $addresses ;
    }

    /**
     * Leaves the photo of a user aside, or takes it back. His photo in Zitadel is not touched.
     *
     * @param string $user   The key of the user.
     * @param bool   $hidden Whether it is left aside.
     *
     * @return void
     *
     * @throws Throwable When the user cannot be written.
     */
    public function hide( string $user , bool $hidden ) :void
    {
        $this->write( $user , [ User::ACCOUNT_IMAGE_HIDDEN => $hidden ] ) ;
    }

    /**
     * Reads the address of the photo of a user in Zitadel again, once the response is sent.
     *
     * A photo taken out of Zitadel takes its address out too. When Zitadel does not answer, the address stays as it is. A
     * failure is logged, never thrown : it keeps nobody from signing in.
     *
     * @param string $user The key of the user.
     *
     * @return void
     */
    public function refresh( string $user ) :void
    {
        if ( $this->zitadel === null )
        {
            return ;
        }

        $task = function () use ( $user ) :void { $this->read( $user ) ; } ;

        if ( $this->afterResponse === null )
        {
            $task() ;
        }
        else
        {
            $this->afterResponse->defer( $task ) ;
        }
    }

    /**
     * Reads the address of the photo of every user of the API in Zitadel again, one after the other.
     *
     * Zitadel is asked for these users only : an account it holds and the API does not know is never read. Without an answer
     * for a user, the address stays as it is.
     *
     * @param bool $dryRun Whether nothing is written : the outcomes are those a real run would give.
     *
     * @return array<array-key, string> What became of each photo ({@see AccountPhotoOutcome}), by the key of the user.
     *
     * @throws Throwable When the users cannot be read, or one of them written.
     */
    public function refreshAll( bool $dryRun = false ) :array
    {
        $outcomes = [] ;

        foreach ( $this->users->list([ Arango::LIMIT => 0 , Arango::QUERY_FIELDS => self::FIELDS ]) as $record )
        {
            $user = is_object( $record ) ? ( $record->{ Schema::_KEY } ?? null ) : null ;

            if ( is_object( $record ) && is_string( $user ) )
            {
                $outcomes[ $user ] = $this->settle( $user , $record , $dryRun ) ;
            }
        }

        return $outcomes ;
    }

    /**
     * Whether an address may be shown : a page read in `https` shows no other, and an address like `javascript:` must never
     * reach it.
     *
     * @param mixed $address The address.
     *
     * @phpstan-assert-if-true non-empty-string $address
     */
    private static function isSafe( mixed $address ) :bool
    {
        return is_string( $address )
            && filter_var( $address , FILTER_VALIDATE_URL ) !== false
            && strtolower( (string) parse_url( $address , PHP_URL_SCHEME ) ) === UriScheme::HTTPS ;
    }

    /**
     * Reads the address in Zitadel, and writes it when it changed. A failure is logged, never thrown.
     *
     * @param string $user The key of the user.
     */
    private function read( string $user ) :void
    {
        try
        {
            $record = $this->users->get([ Arango::VALUE => $user , Arango::QUERY_FIELDS => self::FIELDS ]) ;

            if ( is_object( $record ) )
            {
                $this->settle( $user , $record ) ;
            }
        }
        catch ( Throwable $error )
        {
            $this->logger?->warning( sprintf( 'The photo of the user %s could not be read in Zitadel : %s' , $user , $error->getMessage() ) ) ;
        }
    }

    /**
     * Compares the address the API knows with the one of Zitadel, and writes it when it changed.
     *
     * @param string $user   The key of the user.
     * @param object $record Its fields {@see self::FIELDS}.
     * @param bool   $dryRun Whether nothing is written.
     *
     * @return string One of {@see AccountPhotoOutcome}.
     *
     * @throws Throwable When the user cannot be written.
     */
    private function settle( string $user , object $record , bool $dryRun = false ) :string
    {
        $identifier = $record->{ Schema::IDENTIFIER } ?? null ;

        if ( !is_string( $identifier ) || $identifier === '' )
        {
            return AccountPhotoOutcome::NO_ACCOUNT ;
        }

        $account = $this->zitadel?->getUser( $identifier ) ;

        if ( $account === null || !is_object( $account->user ?? null ) )
        {
            return AccountPhotoOutcome::UNREAD ; // nothing is known of the photo
        }

        $address = getKeyValue( $account , self::AVATAR ) ;
        $address = self::isSafe( $address ) ? $address : null ;
        $known   = $record->{ User::ACCOUNT_IMAGE } ?? null ;

        if ( $address === $known )
        {
            return AccountPhotoOutcome::KEPT ;
        }

        if ( !$dryRun )
        {
            $this->write( $user , [ User::ACCOUNT_IMAGE => $address ] ) ;
        }

        return match ( true )
        {
            $address === null => AccountPhotoOutcome::REMOVED ,
            $known   === null => AccountPhotoOutcome::ADDED   ,
            default           => AccountPhotoOutcome::CHANGED ,
        } ;
    }

    /**
     * Writes fields of a user.
     *
     * @param string               $user   The key of the user.
     * @param array<string, mixed> $fields The fields.
     *
     * @throws Throwable
     */
    private function write( string $user , array $fields ) :void
    {
        $this->users->update([ Arango::KEY => Schema::_KEY , Arango::VALUE => $user , Arango::DOC => $fields ]) ;
    }
}
