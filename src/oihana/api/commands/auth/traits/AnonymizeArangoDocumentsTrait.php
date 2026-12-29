<?php

namespace oihana\api\commands\auth\traits ;

use ReflectionException;
use Throwable;

use DI\DependencyException;
use DI\NotFoundException;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

use oihana\arango\clients\exceptions\ArangoException;
use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\Clause;
use oihana\arango\db\enums\Operation;
use oihana\arango\db\options\UpdateOptions;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\enums\Char;
use oihana\exceptions\BindException;
use oihana\exceptions\UnsupportedOperationException;
use oihana\exceptions\http\Error409;

use org\schema\constants\Schema;

use function oihana\arango\db\binds\aqlBind;
use function oihana\arango\db\binds\aqlBindCollection;
use function oihana\arango\db\operations\aqlFilter;
use function oihana\arango\db\operations\aqlFor;
use function oihana\arango\db\operations\aqlReturn;
use function oihana\arango\db\operations\aqlUpdate;

use function oihana\core\strings\compile;

/**
 * Generic GDPR-friendly anonymisation pipeline on top of a {@see Documents}
 * model.
 *
 * The trait is consumed by `AuthSessionsAnonymizeCommand` and
 * `AuthAuditAnonymizeCommand`, which share the same shape :
 *
 *   1. **Count** — total eligible rows, via {@see Documents::count()}.
 *   2. **Walk**  — the same filter read in **capped slices**, each slice rewritten in
 *                  **one** query, until a pass comes back short or writes nothing.
 *
 * The transformer signature is `fn( object $row ) : array`. It returns the attributes to
 * merge ; the `_key` is added to the patch here, since an ArangoDB `UPDATE <document>`
 * reads it to know which row it addresses.
 *
 * `dry-run` mode short-circuits after the count : no row is read past the tally, no row
 * is modified.
 *
 * 🔑 **Why slices rather than one read.** A single unbounded read is a ceiling : the whole
 * result lands in PHP before the first rewrite. Streaming does not lift it — the cursor
 * answers one batch of `arango.batchSize` rows (80 000 in this installation) and holds it
 * whole while it is walked, and `Documents::stream()` cannot ask for a smaller batch. A
 * capped slice bounds the memory by {@see DEFAULT_SLICE_SIZE} whatever the collection
 * holds.
 *
 * 🔑 **Why no `OFFSET`.** The walk relies on the caller's filter naming a row that has
 * *not been anonymised yet* — one attribute left that tells whose it was for the sessions,
 * `anonymized == null` for the audit — and on the transformer changing it. A written row
 * therefore leaves the filter, and the next pass never meets it again. Two stops close the
 * loop : a pass shorter than its slice is the last one, and a pass that writes nothing
 * breaks out, because a slice read without being written would otherwise come back for ever.
 *
 * ⚠️ **The write does not go through {@see Documents::update()}.** It is one AQL query per
 * slice instead of one round-trip per row, which also means the model's write signals do
 * not fire : no `Arango::INVALIDATES` cache invalidation, no edge relation update. Measured
 * harmless for the two collections consuming this trait — neither declares any of them —
 * and the same shortcut, for the same reason, is taken by `AuthSessionsPurgeCommand`. A
 * caller wiring a model that *does* declare them must know this.
 *
 * @package oihana\api\commands\auth\traits
 * @author  Marc Alcaraz
 */
trait AnonymizeArangoDocumentsTrait
{
    /**
     * How many documents a single pass reads and rewrites.
     *
     * The walk is internal, so this is not exposed as a command option : the neighbouring
     * `--batch-size` of `AuthSessionsPurgeCommand` caps what **one run** removes and asks
     * the operator to run again, which is not the same promise. Override it per call when a
     * caller has a reason to.
     */
    public const int DEFAULT_SLICE_SIZE = 1000 ;

    /**
     * The AQL variable the grouped write iterates the patches with.
     */
    private const string PATCH_REF = 'patch' ;

    /**
     * Runs the count, then the slice walk.
     *
     * @param Documents             $model        Arango Documents model already
     *                                            wired with a collection.
     * @param array<int,string>     $conditions   AQL string fragments produced
     *                                            by the operators (`equal`,
     *                                            `notEqual`, ...), joined with
     *                                            logical AND inside FILTER.
     * @param array<array-key,mixed> &$binds      Mutable bind variables — the
     *                                              caller has already accumulated
     *                                              the filter binds via `aqlBind()`.
     * @param callable              $transformer  `fn( object $row ) : array` —
     *                                            returns the attributes to merge.
     *                                            A row it answers nothing for is
     *                                            left untouched.
     * @param bool                  $dryRun       When true, the method counts
     *                                            and returns without reading
     *                                            or updating anything.
     * @param int|null              $sliceSize    Documents per pass. Defaults to
     *                                            {@see DEFAULT_SLICE_SIZE}.
     *
     * @return int In dry-run, how many documents are eligible. Otherwise **how many the
     *             store confirmed written** — a row the transformer skipped is not counted
     *             as anonymized.
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws Error409
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     * @throws UnsupportedOperationException
     */
    protected function anonymizeArangoDocuments
    (
        Documents $model ,
        array     $conditions ,
        array    &$binds ,
        callable  $transformer ,
        bool      $dryRun = false ,
        ?int      $sliceSize = null ,
    )
    :int
    {
        $count = $model->count
        ([
            Arango::CONDITIONS => $conditions ,
            Arango::BINDS      => $binds ,
        ]) ;

        if( $count === 0 || $dryRun )
        {
            return $count ;
        }

        // 🚨 A slice size is a number, so it can arrive as a 0 : the read would then ask for
        // `LIMIT 0` and the command would report success having anonymized nothing.
        $slice   = max( 1 , $sliceSize ?? self::DEFAULT_SLICE_SIZE ) ;
        $written = 0 ;

        // Both queries are built once and replayed : their text never varies from one pass
        // to the next, so the store plans each of them a single time. Only the patches of
        // the write change, and the read answers different rows every pass because the ones
        // it wrote have left the filter.
        $readBinds  = $binds ;
        $readQuery  = $this->anonymizeSliceQuery( $model , $conditions , $readBinds , $slice ) ;

        $writeBinds = [] ;
        $writeQuery = $this->anonymizeWriteQuery( $model , $writeBinds ) ;

        while( true )
        {
            $rows = $model->getDocuments( $readQuery , $readBinds , raw: true ) ;

            if( $rows === [] )
            {
                break ;
            }

            $patches = $this->anonymizePatches( $rows , $transformer ) ;

            if( $patches === [] )
            {
                // Nothing left the filter, so the same slice would come back for ever.
                break ;
            }

            $writeBinds[ Arango::DOCUMENTS ] = $patches ;

            $written += count( $model->getDocuments( $writeQuery , $writeBinds , raw: true ) ) ;

            if( count( $rows ) < $slice )
            {
                break ;
            }
        }

        return $written ;
    }

    /**
     * Turns the rows of a slice into the patches of one grouped write.
     *
     * @param array<array-key,mixed> $rows        The slice as the store answered it.
     * @param callable               $transformer `fn( object $row ) : array`.
     *
     * @return array<int,array<array-key,mixed>> One patch per row to rewrite, each carrying
     *                                           its `_key`. Rows without a key, and rows the
     *                                           transformer answers nothing for, are left out.
     */
    private function anonymizePatches( array $rows , callable $transformer ) :array
    {
        $patches = [] ;

        foreach( $rows as $row )
        {
            if( !is_object( $row ) || empty( $row->_key ) )
            {
                continue ;
            }

            $patch = (array) $transformer( $row ) ;

            if( $patch === [] )
            {
                continue ;
            }

            $patch[ Schema::_KEY ] = (string) $row->_key ;

            $patches[] = $patch ;
        }

        return $patches ;
    }

    /**
     * Builds the query reading one capped slice of the eligible documents.
     *
     * Read **raw** — the transformers want the stored attributes, and neither consuming
     * model declares an alter — and **unsorted**, since the order is irrelevant to a walk
     * whose filter sheds what it writes, while a `SORT` would be paid again on every pass.
     *
     * @param Documents $model
     * @param array<int,string> $conditions
     * @param array<array-key,mixed> &$binds The caller's binds, completed with the
     *                                           collection and the limit.
     * @param int $sliceSize
     *
     * @return string The AQL query, replayed unchanged on every pass.
     *
     * @throws BindException
     * @throws ReflectionException
     */
    private function anonymizeSliceQuery( Documents $model , array $conditions , array &$binds , int $sliceSize ) :string
    {
        return compile
        ([
            aqlFor    ( [ AQL::IN => aqlBindCollection( $model->collection , $binds ) ] ) ,
            aqlFilter ( $conditions ) ,
            // The clause is composed rather than taken from `aqlLimit()` : the slice is
            // guaranteed positive here, so none of that helper's branches apply, and its
            // nullable by-ref `$binds` would loosen a bind map this walk replays as is.
            Operation::LIMIT . Char::SPACE . aqlBind( $sliceSize , $binds , AQL::LIMIT ) ,
            aqlReturn ( AQL::DOC ) ,
        ]) ;
    }

    /**
     * Builds the query rewriting a whole slice at once.
     *
     * An ArangoDB `UPDATE <document>` reads the `_key` of its payload to know which row it
     * addresses, so the patches travel as one bound list and the query never changes.
     *
     * 🔑 **Both write options are stated rather than assumed**, and they decide two different
     * things :
     *
     * - `keepNull` — a `null` the patch carries is **written as null** instead of taking the
     *   attribute away. The anonymisation lives on writing `null` over a user agent and a
     *   token hash, so a store default that dropped them would turn the whole pass into a
     *   no-op on exactly those attributes.
     * - `mergeObjects` — an **object** the patch carries **replaces** the stored one instead
     *   of being merged into it. ArangoDB merges by default, and an empty object names no
     *   key, so `metadata => {}` would leave every key already in place : the intention
     *   « empty the metadata » would be silently refused.
     *
     * @param Documents $model
     * @param array<array-key,mixed> &$binds The collection, and the patches slot the walk
     *                                       replaces on every pass.
     *
     * @return string The AQL query, replayed unchanged on every pass.
     *
     * @throws BindException
     * @throws ReflectionException
     */
    private function anonymizeWriteQuery( Documents $model , array &$binds ) :string
    {
        $options = new UpdateOptions() ;
        $options->keepNull     = true  ;
        $options->mergeObjects = false ;

        return compile
        ([
            aqlFor
            ([
                AQL::DOC_REF => self::PATCH_REF ,
                AQL::IN      => aqlBind( [] , $binds , Arango::DOCUMENTS ) ,
            ]) ,
            aqlUpdate
            ([
                AQL::DOC        => self::PATCH_REF ,
                AQL::COLLECTION => aqlBindCollection( $model->collection , $binds ) ,
                AQL::OPTIONS    => $options ,
            ]) ,
            aqlReturn ( Clause::NEW . Char::DOT . Schema::_KEY ) ,
        ]) ;
    }
}
