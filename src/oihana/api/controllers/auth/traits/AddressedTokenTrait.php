<?php

namespace oihana\api\controllers\auth\traits;

use ReflectionClass;
use ReflectionException;
use Stringable;
use Throwable;

use Psr\Log\LoggerAwareTrait;

use oihana\arango\db\enums\AQL;
use oihana\arango\enums\Arango;
use oihana\models\interfaces\DocumentsModel;
use oihana\enums\HashAlgorithm;
use oihana\exceptions\BindException;

use org\iso\Iso8601Format;
use org\schema\constants\Schema;

use function oihana\arango\db\binds\aqlBind;
use function oihana\arango\db\operators\equal;
use function oihana\core\strings\key;

/**
 * The three gestures of a token's life : find it, judge it, write that it has run out.
 *
 * ### What a token is here
 *
 * An invitation and a password reset are both a row carrying a **hash** of a single-use
 * code, a deadline, and a status. The code itself is never stored : the caller hands over
 * the clear code, and the row is looked up by its hash. Two surfaces read a token that way,
 * three write that one has run out, and all three asked the same three questions in their
 * own words.
 *
 * ### The three rules this holds, which is the point
 *
 * Gathering these saves some lines, but what it really does is make three rules single :
 *
 * 1. **The hash is SHA-256, and one row is read.** The day that algorithm changes, it
 *    changes here. A surface still hashing the old way would simply never find a token,
 *    and nothing would fail — the caller would be told their link is invalid.
 * 2. **A row without a deadline has not run out.** That is what lets a token created
 *    without one stay usable, and inverting the comparison would lock people out of
 *    perfectly good links.
 * 3. **Writing the expiry never throws.** It is housekeeping done while answering a read :
 *    a row merely late to be stamped must not turn that read into a `500`. The policy was
 *    settled on 2026-10-10 — log a warning, answer `false` — and the caller decides what
 *    the answer means. Reading an invitation ignores it ; creating the next one refuses.
 *
 * 🔑 **Nothing is configured.** Each surface passes its own collection, its own token
 * property and its own status constant, and keeps the method name its own callers use. No
 * constant is read off the composing class, so no surface can half-declare its vocabulary.
 *
 * @package oihana\api\controllers\auth\traits
 * @author  Marc Alcaraz
 */
trait AddressedTokenTrait
{
    use LoggerAwareTrait ;

    /**
     * Reads the one row whose token hash matches the clear code.
     *
     * @param DocumentsModel|null $model The collection the tokens of this surface live in.
     * @param string $tokenProperty The property carrying the hash, on that collection.
     * @param string $clearCode The code as the caller handed it over.
     *
     * @return object|null The row, or `null` when no token answers that code.
     *
     * @throws BindException
     */
    protected function findByTokenHash( ?DocumentsModel $model , string $tokenProperty , string $clearCode ) :?object
    {
        if( !isset( $model ) || $clearCode === '' )
        {
            return null ;
        }

        $binds   = [] ;
        $results = $model->list
        ([
            AQL::CONDITIONS =>
            [
                equal
                (
                    key     ( $tokenProperty , AQL::DOC ) ,
                    aqlBind ( hash( HashAlgorithm::SHA256 , $clearCode ) , $binds , 'tokenHash' )
                ) ,
            ] ,
            AQL::BINDS => $binds ,
            AQL::LIMIT => 1 ,
        ]) ;

        $row = $results[ 0 ] ?? null ;

        return is_object( $row ) ? $row : null ;
    }

    /**
     * Tells whether a token has run out.
     *
     * 🔑 A row **without** a deadline has not run out : that is what lets a token created
     * without one stay usable. And a deadline the parser cannot read is not treated as past
     * either — refusing a good link over a malformed stamp would lock somebody out for
     * nothing.
     *
     * @param object $document The token row.
     *
     * @return bool `true` only when the deadline is readable and behind us.
     */
    protected function isExpired( object $document ) :bool
    {
        if( empty( $document->endTime ) )
        {
            return false ;
        }

        $endTime = $document->endTime ;

        if( !is_scalar( $endTime ) && !$endTime instanceof Stringable )
        {
            return false ;
        }

        $expiresAt = strtotime( (string) $endTime ) ;

        return $expiresAt !== false && $expiresAt < time() ;
    }

    /**
     * Writes that a token has run out, and never throws.
     *
     * 🔑 The journal names the **schema** of the token rather than a hand-written noun : the
     * surface hands over `Invitation::class` or `PasswordReset::class`, and the line reads
     * « Failed to mark Invitation 42 as expired ». A noun written by hand would be one more
     * word to keep in step, and the model interface does not expose its collection.
     *
     * @param DocumentsModel|null $model The collection the token lives in.
     * @param string|null $key The Arango key of the row, or `null`.
     * @param string $expiredStatus The status this surface writes — an existing
     *                                      constant of its own schema.
     * @param class-string $schema The schema class of the token, for the journal.
     *
     * @return bool `true` when the write landed, `false` when there was nothing to write or
     * the write was refused. The caller decides what that means.
     *
     * @throws ReflectionException
     */
    protected function markTokenExpired( ?DocumentsModel $model , ?string $key , string $expiredStatus , string $schema ) :bool
    {
        if( !$key || !isset( $model ) )
        {
            return false ;
        }

        try
        {
            $model->update
            ([
                Arango::KEY   => Schema::_KEY ,
                Arango::VALUE => $key ,
                Arango::DOC   =>
                [
                    Schema::ACTION_STATUS => $expiredStatus ,
                    Schema::MODIFIED      => gmdate( Iso8601Format::DATE_TIME_ZULU ) ,
                ] ,
            ]) ;

            return true ;
        }
        catch( Throwable $e )
        {
            $this->logger?->warning
            (
                sprintf
                (
                    'Failed to mark %s %s as expired: %s' ,
                    new ReflectionClass( $schema )->getShortName() ,
                    $key ,
                    $e->getMessage()
                )
            ) ;

            return false ;
        }
    }
}
